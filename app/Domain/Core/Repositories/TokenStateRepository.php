<?php
/**
 * Token State Repository: a user's bearer-token state, read so a FAILED
 * read can never pass for an empty one (F-462).
 *
 * Three user-meta values decide whether a signed, unexpired token still
 * counts (JwtToken):
 *   - `bcc_token_version` (tv): the revocation counter, bumped by "sign out
 *     everywhere", a password change and a suspension;
 *   - `bcc_jwt_denylist`: tokens signed out one at a time (F-120);
 *   - `bcc_jwt_retired`: tokens exchanged by a refresh (F-282).
 * And one site-wide value (S2), read by the SAME query:
 *   - the `bcc_session_cut_off` option: every token issued at or before it
 *     is refused, whoever it belongs to (`wp bcc-trust sessions revoke-all`).
 * For that command it also counts and lists the members holding
 * WordPress's own sign-in state (cookie sessions, application passwords),
 * with the same guarded reads.
 *
 * ⚠⚠ WHY NOT get_user_meta(). It reads through WordPress's meta cache,
 * which can't tell a failed read from an empty one. These values decide
 * authentication, so they come from ONE query, through bcc-core's
 * ProbesReads:
 *   - clearLastError(), then query() checked `=== false`;
 *   - then last_error, then the rows (trustedRows());
 *   - never get_col()/get_results() plus last_error, which can hand back
 *     the PREVIOUS query's rows when query() bails before flush().
 * A genuine "no rows" means tv 0 and empty lists, which is correct. A
 * failed read is null, and the caller must refuse the token.
 *
 * Deliberately UNCACHED: a cache in front of this would bring back the
 * ambiguity it exists to remove. It is one indexed query (user_id +
 * meta_key) per token decode.
 *
 * @package BCC\Trust\Core\Repositories
 */

namespace BCC\Trust\Core\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

final class TokenStateRepository
{
    use \BCC\Core\Repositories\ProbesReads;

    public const TOKEN_VERSION_KEY = 'bcc_token_version';
    public const DENYLIST_KEY      = 'bcc_jwt_denylist';
    public const RETIRED_KEY       = 'bcc_jwt_retired';

    /**
     * S2: the site-wide session cut-off, a Unix time in a wp_options row.
     *
     * ⚠ Read ONLY by this class (read() and readCutOff()), straight from the
     * table, never through get_option(): the options cache would bring back
     * the failed-read ambiguity, and the row is written with autoload off so
     * it never enters `alloptions` or the object cache (a test pins both).
     * Written only by raiseCutOff(), and only ever upwards.
     */
    public const CUT_OFF_OPTION = 'bcc_session_cut_off';

    /** S2: WordPress's cookie sessions (WP_User_Meta_Session_Tokens), per member. */
    public const WP_SESSIONS_KEY = 'session_tokens';

    /** S2: WordPress's application passwords (WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS). */
    public const APP_PASSWORDS_KEY = '_application_passwords';

    /**
     * S2: the values that hold nothing. WordPress deletes the sessions row when
     * the last session ends, but keeps an emptied application-password list
     * as a serialised empty array.
     */
    private const EMPTY_VALUES = ['', 'a:0:{}'];

    /**
     * S2: the stored cut-off as a number, in SQL, for every statement that
     * reads it (read(), readCutOff(), raiseCutOff()). The text counts only
     * when it is 1 to 18 digits and nothing else; any other value is 0, "no
     * cut-off". The CAST never meets text it would truncate: under a strict
     * sql_mode a truncating CAST inside a write is an ERROR, which would stop
     * the breach switch at its first step (the integration test runs both
     * modes). 18 digits stay inside SIGNED BIGINT. `[^0-9]` rather than an
     * anchored pattern: an anchor's `$` can match before a final newline.
     */
    private const STORED_CUT_OFF_SQL = "IF(CHAR_LENGTH(option_value) BETWEEN 1 AND 18 AND option_value NOT REGEXP '[^0-9]', CAST(option_value AS SIGNED), 0)";

    /**
     * Rows read at most. Each key normally has one row, so a FULL read means
     * rows may be missing, and read() answers null (unknown) rather than
     * decide on part of the state.
     *
     * Repair (F-508), should it ever happen: that member's bearer requests
     * answer 503 until the extra rows are gone, and each read logs "token
     * state read failed". Ops removes the member's rows for the three keys
     * except the newest of each (`wp user meta list <id>`, then
     * `wp db query` on those umeta_ids), then revokes their sessions.
     */
    private const MAX_ROWS = 30;

    /**
     * The user's token state, or null when it could not be read.
     *
     * ⚠ DUPLICATE ROWS. update_metadata() looks for the key's existing rows
     * with a get_col(); when that SELECT fails it falls through to
     * add_metadata() and INSERTS a second row. Reading the first row only
     * (what get_user_meta(…, true) does) would then silently drop a
     * revocation or sign-out whose insert landed. So every row counts:
     *   - tv is the HIGHEST stored value: a revocation only ever raises it;
     *   - each list comes back as EVERY stored value, oldest row first, and
     *     JwtToken takes their union.
     *
     * S2: the site-wide cut-off comes back in the same query (UNION ALL of
     * its one wp_options row), so it costs no extra query and a failed read
     * refuses the token as before. `cut_off` is 0 when there is none.
     *
     * ⚠ The option row is selected as a LITERAL key and a NUMBER
     * (STORED_CUT_OFF_SQL), never as two text columns: a UNION of
     * wp_usermeta's and wp_options' text columns fails outright ("Illegal mix
     * of collations") on a site whose two tables differ in collation, which
     * would refuse every token. A number and a literal cannot clash; an
     * integration test runs the query over two tables in different
     * collations.
     *
     * @return array{tv: int, denylist: list<mixed>, retired: list<mixed>, cut_off: int}|null null = the read failed, or was full
     */
    public static function read(int $userId): ?array
    {
        global $wpdb;

        $sql = $wpdb->prepare(
            "(SELECT meta_key, meta_value FROM {$wpdb->usermeta}
               WHERE user_id = %d AND meta_key IN (%s, %s, %s)
               ORDER BY umeta_id ASC
               LIMIT %d)
             UNION ALL
             (SELECT %s, " . self::STORED_CUT_OFF_SQL . " FROM {$wpdb->options}
               WHERE option_name = %s)",
            $userId,
            self::TOKEN_VERSION_KEY,
            self::DENYLIST_KEY,
            self::RETIRED_KEY,
            self::MAX_ROWS,
            self::CUT_OFF_OPTION,
            self::CUT_OFF_OPTION
        );
        if (!is_string($sql)) {
            return null;
        }

        $rows = self::trustedRows($sql);
        if ($rows === null) {
            return null;
        }

        $tv       = 0;
        $denylist = [];
        $retired  = [];
        $cutOff   = 0;
        $metaRows = 0;
        foreach ($rows as $row) {
            $key = isset($row->meta_key) ? (string) $row->meta_key : '';
            if ($key === self::CUT_OFF_OPTION) {
                // The meta half reads only the three keys above, so this row
                // can only be the option's.
                $cutOff = self::cutOffFrom($row->meta_value ?? null);
                continue;
            }
            $metaRows++;
            $value = maybe_unserialize($row->meta_value ?? '');
            if ($key === self::TOKEN_VERSION_KEY) {
                $tv = max($tv, (int) $value);
            } elseif ($key === self::DENYLIST_KEY) {
                $denylist[] = $value;
            } elseif ($key === self::RETIRED_KEY) {
                $retired[] = $value;
            }
        }

        if ($metaRows >= self::MAX_ROWS) {
            return null;
        }

        return ['tv' => $tv, 'denylist' => $denylist, 'retired' => $retired, 'cut_off' => $cutOff];
    }

    /**
     * S2: the site-wide cut-off alone (the revoke-all dry run, and the check
     * after a write), or null when it could not be read. 0 = none.
     */
    public static function readCutOff(): ?int
    {
        global $wpdb;

        $sql = $wpdb->prepare(
            "SELECT " . self::STORED_CUT_OFF_SQL . " AS cut_off FROM {$wpdb->options}
              WHERE option_name = %s
              LIMIT 1",
            self::CUT_OFF_OPTION
        );
        if (!is_string($sql)) {
            return null;
        }

        $rows = self::trustedRows($sql);
        if ($rows === null) {
            return null;
        }

        return $rows === [] ? 0 : self::cutOffFrom($rows[0]->cut_off ?? null);
    }

    /**
     * S2: raise the site-wide cut-off to $at, never lower it: one statement,
     * so two concurrent runs cannot cross. GREATEST compares NUMBERS
     * (STORED_CUT_OFF_SQL), so a 9-digit value cannot beat a 10-digit one as
     * text would, and a stored value that is not 1 to 18 digits counts as 0
     * and is replaced, in any sql_mode. The row is created with autoload
     * `off` (WordPress 6.6+'s "never autoload"), and every raise sets it back
     * to `off`, so a row re-created by hand (runbook §9d) is never autoloaded.
     *
     * Answers whether the statement ran. It does NOT prove the value: the
     * caller reads it back (readCutOff()) and checks it reached $at.
     */
    public static function raiseCutOff(int $at): bool
    {
        global $wpdb;

        $sql = $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %d, 'off')
             ON DUPLICATE KEY UPDATE option_value = GREATEST(" . self::STORED_CUT_OFF_SQL . ", %d), autoload = 'off'",
            self::CUT_OFF_OPTION,
            $at,
            $at
        );
        if (!is_string($sql)) {
            return false;
        }

        self::clearLastError();
        $result = $wpdb->query($sql);

        return $result !== false && !self::lastReadFailed();
    }

    /**
     * S2: how many members hold a non-empty value under one of WordPress's
     * sign-in keys (WP_SESSIONS_KEY or APP_PASSWORDS_KEY), or null when the
     * read failed. One guarded COUNT; a failed read never reads as 0.
     */
    public static function countMembersHolding(string $metaKey): ?int
    {
        global $wpdb;

        $sql = $wpdb->prepare(
            "SELECT COUNT(DISTINCT user_id) AS n FROM {$wpdb->usermeta}
              WHERE meta_key = %s AND meta_value NOT IN (%s, %s)",
            self::signInKey($metaKey),
            self::EMPTY_VALUES[0],
            self::EMPTY_VALUES[1]
        );
        if (!is_string($sql)) {
            return null;
        }

        $rows = self::trustedRows($sql);
        if ($rows === null || !isset($rows[0]->n)) {
            return null;
        }
        return (int) $rows[0]->n;
    }

    /**
     * S2: the next members, by id after $afterUserId, holding a non-empty
     * value under one of WordPress's sign-in keys, at most $limit; null when
     * the read failed. Keyset-paged, so a caller walks every holder once.
     *
     * @return list<int>|null
     */
    public static function membersHolding(string $metaKey, int $afterUserId, int $limit): ?array
    {
        global $wpdb;

        $sql = $wpdb->prepare(
            "SELECT DISTINCT user_id FROM {$wpdb->usermeta}
              WHERE meta_key = %s AND meta_value NOT IN (%s, %s) AND user_id > %d
              ORDER BY user_id ASC
              LIMIT %d",
            self::signInKey($metaKey),
            self::EMPTY_VALUES[0],
            self::EMPTY_VALUES[1],
            max(0, $afterUserId),
            max(1, min(1000, $limit))
        );
        if (!is_string($sql)) {
            return null;
        }

        $rows = self::trustedRows($sql);
        if ($rows === null) {
            return null;
        }
        return array_values(array_map(static fn (object $row): int => (int) ($row->user_id ?? 0), $rows));
    }

    /** Only WordPress's two sign-in keys may be counted or listed here. */
    private static function signInKey(string $metaKey): string
    {
        if ($metaKey !== self::WP_SESSIONS_KEY && $metaKey !== self::APP_PASSWORDS_KEY) {
            throw new \InvalidArgumentException('Not a WordPress sign-in key.');
        }
        return $metaKey;
    }

    /**
     * A stored cut-off as read: the number STORED_CUT_OFF_SQL made of it,
     * checked again here. Anything that is not a positive whole number (no
     * row, an empty or non-numeric value, a negative one) is "no cut-off",
     * 0. That is harmless: the value is written only by raiseCutOff(), a
     * stored value that is not a number takes a database write to make, and
     * the next revoke-all repairs it (GREATEST(0, now) is now). Decode counts
     * a cut-off only above 0.
     */
    private static function cutOffFrom(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }
        $value = is_string($value) ? trim($value) : '';
        return ctype_digit($value) ? (int) $value : 0;
    }
}
