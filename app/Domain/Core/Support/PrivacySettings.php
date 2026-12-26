<?php
/**
 * PrivacySettings — central reader/writer for §K2 privacy toggles.
 *
 * Single source of truth for the seven §K2 toggles + the §G1 PeepSo
 * search opt-out. All eight live in `wp_usermeta` under the
 * `bcc_privacy_*` namespace; this class hides the meta-key strings from
 * callers so we can rename without grepping.
 *
 * Two consumers:
 *   - UserViewService::resolvePrivacy — embeds the seven §K2 flags in
 *     the user view-model so the frontend renders "private" placeholders
 *     for hidden surfaces (per §A2: server decides, frontend renders).
 *   - MyPrivacyEndpoint — GET / PATCH /me/privacy, the settings UI.
 *
 * The discovery_optout flag is intentionally NOT in the user view-model
 * — it's a self-only setting that affects search results, not the
 * profile page render. It only ships through /me/privacy.
 *
 * ⭐ ONE FLAG FOR "HIDDEN FROM MEMBER SEARCH" (F-257, option A).
 * `discovery_optout` (here, /me/privacy) and `hide_from_search` (PeepSo's
 * `peepso_is_hide_profile_from_user_listing`, /me/profile-prefs) were two
 * settings with one meaning, stored apart, so they could disagree.
 * PeepSo's key is now the single source of truth: `discovery_optout` is an
 * ALIAS that reads and writes it (KEY_ALIASES), the one-shot migration
 * fold_discovery_optout_v1 copied every ON opt-out into it, and search
 * excludes on it alone. The legacy `bcc_privacy_discovery_optout` rows are
 * left in place but nothing reads them once the migration is done.
 *
 * Boolean-truthy parsing uses FILTER_VALIDATE_BOOLEAN, never a `(bool)`
 * cast — wp_usermeta stores strings, so casting "false" or "0" surfaces
 * phantom truthy values. (This was the convention
 * `UserViewService::metaFlag` carried; that method retired with the
 * F-582 flags, and the rule lives here now.)
 *
 * ⚠ Reads go through bcc-core's UserMetaRepository, never get_user_meta(),
 * so a flag that could not be read is known to be unread, and it reads as
 * hidden; see flag(). Rationale: M3 (private tracker).
 *
 * @package BCC\Trust\Core\Support
 * @since V1 (2026-04, §K2 privacy UI)
 */

namespace BCC\Trust\Core\Support;

use BCC\Core\Log\Logger;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Repositories\DbWriteCheck;

if (!defined('ABSPATH')) {
    exit;
}

final class PrivacySettings
{
    /**
     * §K2 toggles — embedded in the user view-model. Order is canonical;
     * the settings UI consumes this list verbatim.
     */
    public const PROFILE_KEYS = [
        'watching_hidden',
        'reviews_hidden',
        'disputes_hidden',
        'delegations_hidden',
        'follower_count_hidden',
        'real_name_hidden',
        'email_hidden',
    ];

    /**
     * §G1 PeepSo overlap — opt out of being listed in user search.
     * Self-only; never embedded in the user view-model.
     */
    public const DISCOVERY_KEYS = [
        'discovery_optout',
    ];

    /** All keys the /me/privacy endpoint accepts and returns. */
    public const ALL_KEYS = [
        'watching_hidden',
        'reviews_hidden',
        'disputes_hidden',
        'delegations_hidden',
        'follower_count_hidden',
        'real_name_hidden',
        'email_hidden',
        'discovery_optout',
    ];

    /** wp_usermeta key prefix. Renaming requires a migration, not a code edit. */
    private const META_PREFIX = 'bcc_privacy_';

    /**
     * `peepso_users.usr_profile_acc` = 30, "friends only".
     *
     * ⚠ Spelled out rather than referenced from a PeepSo constant because
     * the constant is `PeepSoFriendsPlugin::ACCESS_FRIENDS`, defined in
     * the OPTIONAL peepso-friends plugin — and the clause that uses this
     * exists precisely for the case where that plugin is GONE. Referring
     * to it would make the guard undefined exactly when it is needed.
     * PeepSo core declares only 10, 20 and 40.
     */
    private const PROFILE_ACC_FRIENDS = 30;

    /**
     * The PeepSo user-meta key behind BCC's `hide_from_search` toggle.
     *
     * ⚠ NOT under `META_PREFIX`: this key is PeepSo's own, written by
     * `MyProfilePrefsEndpoint` so PeepSo's surfaces honour it too. The
     * `bcc_privacy_*` namespace is for keys BCC owns outright.
     */
    public const HIDE_FROM_LISTING_META = 'peepso_is_hide_profile_from_user_listing';

    /**
     * Public keys stored under a meta key other than `bcc_privacy_<key>`.
     * `discovery_optout` IS `hide_from_search` (F-257): the field stays on
     * /me/privacy for compatibility, but reads and writes the one flag.
     */
    private const KEY_ALIASES = [
        'discovery_optout' => self::HIDE_FROM_LISTING_META,
    ];

    /** The pre-F-257 discovery opt-out key. Read only until the fold migration is done. */
    public const LEGACY_DISCOVERY_OPTOUT_META = 'bcc_privacy_discovery_optout';

    /**
     * Done-marker of fold_discovery_optout_v1 (migration-runner.php). Until
     * it is set, search ALSO honours the legacy key, so nobody hidden before
     * the deploy is listed while the migration is still copying.
     */
    public const FOLD_DONE_OPTION = 'bcc_trust_discovery_optout_folded';

    /**
     * Is the legacy discovery opt-out still read? The one answer every
     * listing gives (search here, and the listing fragment
     * UserSyncRepository::listingOptOutSql() that the public index and the
     * directory share): true until fold_discovery_optout_v1's done-marker
     * reads as set. The runner stores time(), so "set" is truthy.
     *
     * Missing, falsy or unreadable (get_option() then answers false) all
     * give true: keep honouring the legacy key, the side that cannot list
     * someone who opted out. After the fold it must be false, because the
     * fold left the legacy rows in place and a member who later turned
     * listing back on still holds a legacy '1'.
     */
    public static function legacyOptOutStillRead(): bool
    {
        return !get_option(self::FOLD_DONE_OPTION);
    }

    /**
     * Read the §K2 flags for the user view-model. Always returns a
     * complete array — missing meta defaults to false (V1 baseline:
     * everything public per §K2).
     *
     * @return array{
     *   watching_hidden: bool,
     *   reviews_hidden: bool,
     *   disputes_hidden: bool,
     *   delegations_hidden: bool,
     *   follower_count_hidden: bool,
     *   real_name_hidden: bool,
     *   email_hidden: bool
     * }
     */
    public static function readProfile(int $userId): array
    {
        $flags = self::flagsOrClosed($userId);

        return [
            'watching_hidden'       => $flags['watching_hidden'],
            'reviews_hidden'        => $flags['reviews_hidden'],
            'disputes_hidden'       => $flags['disputes_hidden'],
            'delegations_hidden'    => $flags['delegations_hidden'],
            'follower_count_hidden' => $flags['follower_count_hidden'],
            'real_name_hidden'      => $flags['real_name_hidden'],
            'email_hidden'          => $flags['email_hidden'],
        ];
    }

    /**
     * All flags as stored, for the member's own settings page (/me/privacy),
     * or null when they could not be read. That page says so: every toggle
     * ON, the answer everyone else gets ({@see flag()}), would tell the
     * member something is hidden that may be public.
     *
     * @return array<string, bool>|null
     */
    public static function readAllOrUnknown(int $userId): ?array
    {
        // `discovery_optout` answers as search applies it (searchOptOut()).
        $flags = self::flagsOrUnknown($userId, true);
        if ($flags === null) {
            return null;
        }

        $out = [];
        foreach (self::ALL_KEYS as $key) {
            $out[$key] = $flags[$key];
        }
        return $out;
    }

    /**
     * Read many members' flags in one query (per UserMetaRepository::BATCH_MAX),
     * so a list that renders each member through {@see flag()} or
     * {@see readProfile()} costs one read rather than one per member.
     * Optional: an unprimed member is read on first use.
     *
     * @param list<int> $userIds
     */
    public static function prime(array $userIds): void
    {
        $ids = [];
        foreach ($userIds as $id) {
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        foreach (array_chunk(array_values($ids), UserMetaRepository::BATCH_MAX) as $chunk) {
            UserMetaRepository::valuesOrUnknown($chunk, self::metaKeys());
        }
    }

    /**
     * {@see prime()}, plus the legacy key that `discovery_optout` needs.
     *
     * ⚠⚠ WHY THIS EXISTS AND `prime()` IS NOT ENOUGH. `prime()` batches
     * `metaKeys()`. A read of `discovery_optout` asks for `metaKeys()` PLUS
     * {@see LEGACY_DISCOVERY_OPTOUT_META} — see {@see flagOrUnknown()} and
     * {@see flagsOrUnknown()} — and the memo is per (member, key), so a set
     * primed WITHOUT the legacy key leaves every later call short of one
     * key and it reads again. A list that primes with `prime()` and then
     * asks each member for the search opt-out is therefore still N+1, and
     * silently so: it works, it is just one query per member.
     *
     * So a list surface that reads the search opt-out primes with THIS.
     * The legacy key is added unconditionally, exactly as the two readers
     * above add it — whether it still counts is decided inside
     * {@see searchOptOut()} by {@see legacyOptOutStillRead()}, not by which
     * keys were fetched, and a prime that guessed differently from the
     * reader would be the N+1 again.
     *
     * A prime, not a cache of its own: the return value is deliberately
     * nothing, and an unprimed member is still read on first use.
     *
     * @param list<int> $userIds
     */
    public static function primeWithSearchOptOut(array $userIds): void
    {
        $ids = [];
        foreach ($userIds as $id) {
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        $keys   = self::metaKeys();
        $keys[] = self::LEGACY_DISCOVERY_OPTOUT_META;

        foreach (array_chunk(array_values($ids), UserMetaRepository::BATCH_MAX) as $chunk) {
            UserMetaRepository::valuesOrUnknown($chunk, $keys);
        }
    }

    /**
     * Write a partial set of flags. Only keys in ALL_KEYS are written;
     * unknown keys are silently dropped (validation is the endpoint's
     * job — by the time we get here the input is already filtered).
     *
     * Each write is checked on its own ({@see DbWriteCheck}). The first one
     * the database refuses stops the rest; earlier ones stay.
     *
     * @param array<string, bool> $partial
     * @return array{saved: list<string>, failed: string|null}
     */
    public static function writePartial(int $userId, array $partial): array
    {
        $saved  = [];
        $failed = null;
        if ($userId <= 0) {
            return ['saved' => $saved, 'failed' => $failed];
        }

        // ⚠ BEFORE anything is written: the action below fires only for
        // keys whose value actually MOVED, which cannot be decided after
        // the write. `update_user_meta()` is no help — it answers false
        // both for an unchanged value and for a failure, so the codebase
        // deliberately ignores its return.
        [$before, $beforeKnown] = self::readBefore($userId, $partial);

        foreach ($partial as $key => $value) {
            if (!in_array($key, self::ALL_KEYS, true)) {
                continue;
            }
            // Store as "1" / "0" strings (matches WP's boolean meta convention
            // and round-trips through FILTER_VALIDATE_BOOLEAN cleanly).
            $written = $key === 'discovery_optout'
                ? self::writeSearchOptOut($userId, $value)
                : DbWriteCheck::run(static fn () => update_user_meta($userId, self::metaKey($key), $value ? '1' : '0'));
            if (!$written) {
                $failed = $key;
                Logger::error('[bcc-trust] a privacy setting could not be saved; stopped', [
                    'user_id' => $userId,
                    'setting' => $key,
                    'saved'   => $saved,
                    'error'   => DbWriteCheck::lastError(),
                ]);
                break;
            }
            $saved[] = $key;
        }
        // The repository also forgets on the user-meta write hooks; this
        // covers a runtime where those hooks are not wired.
        UserMetaRepository::forget($userId);

        // F-294: let caches that embed a member's name or listing react to
        // a privacy change. ONE listener today: `FeedRankingService`, which
        // forgets the anon hot feed's entry on `real_name_hidden`.
        //
        // ⚠⚠ ONLY THE KEYS WHOSE VALUE ACTUALLY MOVED, which is not what
        // this used to pass: it passed every key the call TOUCHED. A
        // settings form resends all of them, so the action fired on every
        // save and the listener dropped its entry for nothing each time.
        //
        // ⚠ The point is not the work saved — one cache entry is cheap.
        // It is that the comment now describes what the code does. The
        // previous wording ("only the keys this call actually wrote") was
        // a guarantee the code did not give, and the next listener would
        // have been written against it.
        // A key whose write failed did not move, but the first of the two
        // writes behind `discovery_optout` may have landed: it counts.
        $written = array_intersect_key($partial, array_flip($saved));
        if ($failed === 'discovery_optout') {
            $written[$failed] = $partial[$failed];
        }
        $changed = self::changedAmong($written, $before, $beforeKnown);
        if ($changed !== []) {
            do_action('bcc_privacy_settings_changed', $userId, $changed);
        }

        return ['saved' => $saved, 'failed' => $failed];
    }

    /**
     * The stored value of each key this call will touch, read ONCE.
     *
     * ⭐ One read, not one per key: the first call primes
     * `UserMetaRepository`'s memo for every public key (plus the legacy
     * opt-out row, which `discovery_optout` is resolved from), and the
     * per-key {@see flagOrUnknown()} calls below are then memo hits. That
     * also means each key keeps its own storage convention instead of
     * this method re-deciding it.
     *
     * The boolean is whether the before-state is TRUSTED. A read that
     * could not be trusted — or a single key that answers unknown — makes
     * the whole comparison untrustworthy, and {@see changedAmong()} then
     * treats every touched key as changed.
     *
     * @param  array<string, bool> $partial
     * @return array{0: array<string, bool>, 1: bool}
     */
    private static function readBefore(int $userId, array $partial): array
    {
        $touched = array_values(array_intersect(array_keys($partial), self::ALL_KEYS));
        if ($touched === []) {
            return [[], true];
        }

        $keys   = self::metaKeys();
        $keys[] = self::LEGACY_DISCOVERY_OPTOUT_META;
        if (UserMetaRepository::valuesOrUnknown([$userId], $keys) === null) {
            return [[], false];
        }

        $before = [];
        foreach ($touched as $key) {
            $value = self::flagOrUnknown($userId, $key);
            if ($value === null) {
                return [[], false];
            }
            $before[$key] = $value;
        }

        return [$before, true];
    }

    /**
     * Which of the touched keys actually moved.
     *
     * ⚠ With an untrusted before-state, EVERY touched key counts as
     * changed. Over-firing drops a cache entry that did not need
     * dropping; under-firing leaves a stale member listing being served
     * to everyone for the rest of its TTL. Only one of those is a
     * correctness problem.
     *
     * @param  array<string, bool> $partial
     * @param  array<string, bool> $before
     * @return list<string>
     */
    private static function changedAmong(array $partial, array $before, bool $beforeKnown): array
    {
        $touched = array_values(array_intersect(array_keys($partial), self::ALL_KEYS));
        if (!$beforeKnown) {
            return $touched;
        }

        $changed = [];
        foreach ($touched as $key) {
            if (($before[$key] ?? null) !== (bool) $partial[$key]) {
                $changed[] = $key;
            }
        }

        return $changed;
    }

    /**
     * Write the hide-from-search flag: `discovery_optout` here, `hide_from_search`
     * on /me/profile-prefs. Both endpoints write it through this one method.
     *
     * Switching it OFF also writes the legacy opt-out '0'. While the legacy
     * key is still read ({@see legacyOptOutStillRead()}) a legacy on row
     * would keep the member out of search, and fold_discovery_optout_v1
     * copies a legacy on row into the flag. With both at '0' the member is
     * listed whatever the fold's state. Switching it ON leaves the legacy
     * key alone: the flag alone hides.
     *
     * Each write is checked on its own ({@see DbWriteCheck}), because wpdb
     * clears last_error on every statement: one check around both would read
     * a failed first write as saved once the second succeeded. It stops at
     * the first failure and answers whether every write landed. If the first
     * fails nothing changed. If the second does, the member stays hidden
     * only while a legacy on row still counts.
     */
    public static function writeSearchOptOut(int $userId, bool $hidden): bool
    {
        $flagWritten = DbWriteCheck::run(
            static fn () => update_user_meta($userId, self::HIDE_FROM_LISTING_META, $hidden ? '1' : '0')
        );
        if (!$flagWritten || $hidden) {
            return $flagWritten;
        }

        return DbWriteCheck::run(
            static fn () => update_user_meta($userId, self::LEGACY_DISCOVERY_OPTOUT_META, '0')
        );
    }

    /** Flag reads this request that could not be trusted and read as hidden. */
    private static int $unreadReads = 0;

    /**
     * How many flag reads this request could not be trusted, each read as
     * hidden. Monotonic within a request, so a cache shared by everyone
     * snapshots it around a build and declines to keep a page whose names
     * were masked that way (FeedRankingService's hot feed). Never decreases.
     */
    public static function unreadReads(): int
    {
        return self::$unreadReads;
    }

    /**
     * Single-flag read, with the boolean-truthy parsing described in the
     * class docblock above.
     *
     * ⚠⚠ AN UNREADABLE FLAG READS AS ON, i.e. HIDDEN. Every key here is a
     * "hide this" switch, so ON is the closed answer. {@see flagOrUnknown()}
     * gives the three-way answer for a caller that wants to choose.
     * Rationale: M3 (private tracker).
     */
    public static function flag(int $userId, string $key): bool
    {
        $flag = self::flagOrUnknown($userId, $key);
        if ($flag === null) {
            self::$unreadReads++;

            return true;
        }

        return $flag;
    }

    /**
     * true / false when the member's setting was READ; null when the read
     * cannot be trusted (see UserMetaRepository). No member (id <= 0) has
     * nothing hidden, as before.
     *
     * Duplicate rows for one key: the strictest wins (any ON row means
     * ON), the direction that hides rather than leaks. WordPress's
     * update_user_meta() rewrites every row, so they only diverge when
     * something called add_user_meta() directly.
     *
     * `discovery_optout` answers as search applies it: {@see searchOptOut()}.
     */
    public static function flagOrUnknown(int $userId, string $key): ?bool
    {
        if ($userId <= 0) {
            return false;
        }
        $metaKey = self::metaKey($key);
        $keys    = self::metaKeys();
        if (!in_array($metaKey, $keys, true)) {
            $keys = [$metaKey];
        }
        $isSearchOptOut = $key === 'discovery_optout';
        if ($isSearchOptOut) {
            $keys[] = self::LEGACY_DISCOVERY_OPTOUT_META;
        }

        $values = UserMetaRepository::valuesOrUnknown([$userId], $keys);
        if ($values === null) {
            return null;
        }

        $byKey = $values[$userId] ?? [];

        return $isSearchOptOut ? self::searchOptOut($byKey) : self::strictest($byKey[$metaKey] ?? []);
    }

    /**
     * {@see flagsOrUnknown()} for what other people see: an unreadable set
     * reads as ALL HIDDEN, as {@see flag()} does.
     *
     * @return array<string, bool> public key => hidden
     */
    private static function flagsOrClosed(int $userId): array
    {
        $flags = self::flagsOrUnknown($userId);
        if ($flags === null) {
            self::$unreadReads++;

            return array_fill_keys(self::ALL_KEYS, true);
        }

        return $flags;
    }

    /**
     * Every public flag for one member, read once, or null when the read
     * cannot be trusted.
     *
     * `$withSearchOptOut` also reads the legacy opt-out, so that
     * `discovery_optout` answers as search applies it
     * ({@see searchOptOut()}). Without it, as for {@see readProfile()},
     * which never returns that key, the read stays the ALL_KEYS one that
     * {@see prime()} batches.
     *
     * @return array<string, bool>|null public key => hidden
     */
    private static function flagsOrUnknown(int $userId, bool $withSearchOptOut = false): ?array
    {
        if ($userId <= 0) {
            return array_fill_keys(self::ALL_KEYS, false);
        }

        $keys = self::metaKeys();
        if ($withSearchOptOut) {
            $keys[] = self::LEGACY_DISCOVERY_OPTOUT_META;
        }
        $values = UserMetaRepository::valuesOrUnknown([$userId], $keys);
        if ($values === null) {
            return null;
        }

        $byKey = $values[$userId] ?? [];
        $flags = [];
        foreach (self::ALL_KEYS as $key) {
            $flags[$key] = self::strictest($byKey[self::metaKey($key)] ?? []);
        }
        if ($withSearchOptOut) {
            $flags['discovery_optout'] = self::searchOptOut($byKey);
        }

        return $flags;
    }

    /**
     * `discovery_optout` (= /me/profile-prefs `hide_from_search`) as search
     * applies it: the per-member form of
     * {@see \BCC\Trust\Core\Repositories\UserSyncRepository::listingOptOutSql()}.
     * Hidden when any row of the one flag reads as on, or, until the F-257
     * fold has completed ({@see legacyOptOutStillRead()}), any row of the
     * legacy opt-out does. So the setting a member is shown is what search
     * does to them (F-519).
     *
     * Rows match exactly as the SQL matches them,
     * {@see \BCC\Trust\Core\Repositories\UserSyncRepository::anyRowOn()}:
     * the same set, nothing trimmed. The fold-done option is read only when
     * the one flag is off and a legacy row is on.
     *
     * @param array<string, list<string>> $byKey
     */
    private static function searchOptOut(array $byKey): bool
    {
        if (\BCC\Trust\Core\Repositories\UserSyncRepository::anyRowOn($byKey[self::HIDE_FROM_LISTING_META] ?? [])) {
            return true;
        }

        return \BCC\Trust\Core\Repositories\UserSyncRepository::anyRowOn($byKey[self::LEGACY_DISCOVERY_OPTOUT_META] ?? [])
            && self::legacyOptOutStillRead();
    }

    /**
     * True when ANY stored row reads as on (FILTER_VALIDATE_BOOLEAN), so a
     * member with both an off and an on row is treated as on: the side that
     * hides more. For PHP-only flag reads. A read that must agree with an
     * SQL filter uses UserSyncRepository::anyRowOn() instead (the SQL's
     * exact truthy set, nothing trimmed).
     *
     * Public for the moderation flags (UserViewService::resolveFlags() and
     * the public index's meta pass, F-518), which read every row the same way.
     *
     * @param list<string> $rawValues
     */
    public static function strictest(array $rawValues): bool
    {
        foreach ($rawValues as $raw) {
            if (filter_var($raw, FILTER_VALIDATE_BOOLEAN)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The meta keys behind ALL_KEYS, read together so one query (and one
     * memo entry) serves every flag of a member.
     *
     * @return list<string>
     */
    private static function metaKeys(): array
    {
        $keys = [];
        foreach (self::ALL_KEYS as $key) {
            $keys[] = self::metaKey($key);
        }

        return $keys;
    }


    /** The wp_usermeta key a public flag is stored under. */
    private static function metaKey(string $key): string
    {
        return self::KEY_ALIASES[$key] ?? self::META_PREFIX . $key;
    }

    /**
     * Hook the hidden-from-search flag into PeepSo's user-search filter.
     *
     * Called once at plugin boot. PeepSo's UserSearch class fires
     * `peepso_user_search_args` to let consumers narrow the WP_User_Query
     * args; we flag the query there, and `pre_user_query` excludes in SQL
     * any user whose hide_from_search (= discovery_optout, F-257) is on.
     *
     * Stays inside bcc-trust per §A4 — privacy decisions live in one
     * place, even when they affect a sibling plugin's surface.
     */
    /**
     * `PeepSoUserSearch` arg: leave the search opt-out (hide_from_search)
     * out of this listing. Not a search and not the directory — see
     * {@see filterPeepSoSearchArgs()}.
     */
    public const ARG_IGNORE_SEARCH_OPTOUT = '_bcc_ignore_search_optout';

    /**
     * F-519: the query var {@see filterPeepSoSearchArgs()} sets on a search
     * or directory query that must leave out members who opted out of
     * search; {@see filterPeepSoUserQuery()} then excludes them in SQL.
     * PeepSoUserSearch hands its filtered args to `new WP_User_Query($args)`,
     * which keeps an unknown var in `query_vars`, as it does PeepSo's own
     * `_peepso_user_id`.
     */
    public const QV_EXCLUDE_SEARCH_OPTOUT = '_bcc_exclude_search_optout';

    public static function registerSearchFilter(): void
    {
        add_filter('peepso_user_search_args', [self::class, 'filterPeepSoSearchArgs'], 20, 1);

        // ⚠ TWO HOOKS, ONE PLACE FOR THE SQL:
        //
        //   the args filter     → decides WHETHER the search opt-out
        //                         applies (not for admins, not for rosters
        //                         that pass ARG_IGNORE_SEARCH_OPTOUT) and
        //                         flags the query.
        //   `pre_user_query`    → applies it, and the profile level, in SQL.
        //                         Both are SQL: the profile level is
        //                         `peepso_users.usr_profile_acc`, not
        //                         usermeta, and the opt-out (F-519)
        //                         excludes on ANY stored row that reads
        //                         as on; the strictest row wins.
        //
        // Priority 20 so it runs AFTER PeepSo's own `pre_user_query`
        // (registered at the default 10 inside `PeepSoUserSearch`). The
        // clause below brings its own join rather than reusing PeepSo's
        // `acc` alias, so it does not actually depend on that ordering —
        // but a predictable order is worth having anyway.
        add_action('pre_user_query', [self::class, 'filterPeepSoUserQuery'], 20, 1);

        // F-295: ONE block system. BCC enforces blocks always (it reads
        // peepso_blocks directly through PeepSoBlockRepository), but
        // PeepSo's own SQL honours them only while its admin option
        // `user_blocking_enable` is on: the user search behind our member
        // search and the mention gate, plus PeepSo activity, photos and
        // messages. Pin the option ON so both agree whatever the toggle
        // says. Same posture as the hide-from-listing args filter above.
        add_filter('peepso_filter_get_option_user_blocking_enable', [self::class, 'pinBlockingEnabled'], 20, 1);
    }

    /**
     * F-295: PeepSo's `user_blocking_enable` always reads as ON.
     *
     * PeepSoConfigSettings::get_option() applies
     * `peepso_filter_get_option_{name}` on every read, and both
     * PeepSo::get_option() and PeepSo::get_option_new() go through it. So
     * PeepSo's admin toggle also READS as on even when it is saved off,
     * which is intended: blocks are not optional on BCC.
     *
     * @param mixed $stored the saved value (ignored)
     */
    public static function pinBlockingEnabled($stored): int
    {
        unset($stored);
        return 1;
    }

    /**
     * BCC's own profile-level exclusion for PeepSo's user search.
     *
     * ⚠⚠ WHY THIS EXISTS: PeepSo CORE's search only excludes level 40
     * (`usr_profile_acc <> ACCESS_PRIVATE`) and gates level 20
     * (`IF(= ACCESS_MEMBERS, $viewer > 0, TRUE)`). The level-30 clause
     * came ONLY from the peepso-friends plugin
     * (`peepsofriends.php`, `IF(usr_profile_acc = 30, ps_fnd.fnd_id IS
     * NOT NULL, TRUE)`). With that add-on removed, nothing excludes 30 —
     * so a "friends only" profile becomes UNREACHABLE on its profile
     * routes (the gate denies it) while still being LISTED in the member
     * directory and its search. Listed but unreachable is precisely the
     * inconsistency F-02 exists to remove, and it would arrive by plugin
     * removal rather than by any code change.
     *
     * BCC exposes `profile_visibility` through its own API and documents
     * what each level means, so the guarantee has to be ours and must not
     * depend on which PeepSo add-ons happen to be installed.
     *
     * ⚠ ONLY APPLIED WHEN peepso-friends IS ABSENT. While that plugin is
     * present its clause already handles 30 correctly — a friend SEES a
     * level-30 user — and adding a blanket exclusion on top would hide
     * level-30 users from their own friends, which is stricter than the
     * setting means. So this fills a gap rather than duplicating a rule:
     *   plugin present → PeepSo's friends clause governs level 30;
     *   plugin absent  → this clause governs it, as owner + admins only,
     *                    which is the user's stated intent for a product
     *                    with no friends feature.
     *
     * Scoped to PeepSo's own searches by the `_peepso_user_id` query var
     * that `PeepSoUserSearch` always sets. ⚠ That scoping is load-bearing:
     * `pre_user_query` fires for EVERY `WP_User_Query` in the request,
     * including wp-admin's user list and other plugins' lookups, and a
     * privacy clause leaking into those would be a bug of its own.
     *
     * @param \WP_User_Query $query
     */
    public static function filterPeepSoUserQuery(\WP_User_Query $query): void
    {
        // Not a PeepSo search ⇒ not ours to touch. `query_vars` is always
        // an array on WP_User_Query, so this is the only guard needed.
        if (!array_key_exists('_peepso_user_id', $query->query_vars)) {
            return;
        }
        // F-519: the search opt-out, whatever happens to level 30 below
        // (it does not depend on peepso-friends). Admins and rosters never
        // carry the flag: filterPeepSoSearchArgs() decides that.
        self::excludeSearchOptOuts($query);

        // Accounts staff marked as not-for-public-surfaces, on the same
        // query var and therefore the same surfaces.
        self::excludePublicExclusions($query);

        // Members who blocked each other don't appear in each other's
        // searches and member lists.
        self::excludeBlocked($query);

        // peepso-friends present ⇒ its own clause owns level 30.
        if (class_exists('\\PeepSoFriendsPlugin')) {
            return;
        }
        // Site administrators see everyone, by the profile gate's own rule.
        if (ProfileAccess::viewerIsExemptFromVisibility()) {
            return;
        }

        $viewerId = (int) ($query->query_vars['_peepso_user_id'] ?? 0);

        // Own join and own alias, so this does not depend on PeepSo's
        // `acc` join existing or on hook ordering. The SQL itself belongs
        // to the repository that owns `peepso_users`; this method decides
        // WHETHER to exclude and what "friends only" means.
        $clause = \BCC\Trust\Core\Repositories\UserSyncRepository::listingProfileAccessClause(
            $viewerId,
            self::PROFILE_ACC_FRIENDS
        );

        // ⚠ `pre_user_query` is not guaranteed to fire once per query:
        // `WP_User_Query::prepare_query()` can run again on the same
        // object. A second copy of the join is not a cosmetic duplicate —
        // MySQL rejects the entire statement with "Not unique
        // table/alias", so the listing fails hard rather than returning
        // slightly wrong rows.
        if (str_contains($query->query_from, $clause['alias'])) {
            return;
        }

        $query->query_from  .= $clause['from'];
        $query->query_where .= $clause['where'];
    }

    /**
     * F-519: leave out every member who opted out of search, in SQL.
     *
     * One shared predicate, {@see \BCC\Trust\Core\Repositories\UserSyncRepository::listingOptOutSql()}
     * (the sitemap uses it too). It excludes a member when ANY stored row
     * of `hide_from_search` reads as on; the strictest row wins, failing
     * closed.
     *
     * ⚠ The legacy opt-out counts only while fold_discovery_optout_v1 has
     * not completed ({@see legacyOptOutStillRead()}). The fold copied every
     * ON legacy opt-out into the one flag but LEFT THE LEGACY ROWS IN
     * PLACE, so reading them after it would hide again a member who has
     * since turned search visibility back on.
     *
     * Only on a query {@see filterPeepSoSearchArgs()} flagged, and once:
     * `pre_user_query` can fire again on the same object.
     */
    private static function excludeSearchOptOuts(\WP_User_Query $query): void
    {
        if (empty($query->query_vars[self::QV_EXCLUDE_SEARCH_OPTOUT])) {
            return;
        }
        $clause = \BCC\Trust\Core\Repositories\UserSyncRepository::listingOptOutSqlForUserQuery(
            self::legacyOptOutStillRead()
        );
        if (str_contains($query->query_where, $clause)) {
            return;
        }
        $query->query_where .= ' AND ' . $clause;
    }

    /**
     * Leave out every account staff marked as not-for-public-surfaces, in
     * SQL.
     *
     * ⭐ ONE CHANGE COVERS THREE SURFACES, because they already share this
     * path. `pre_user_query` fires for every PeepSo-flagged `WP_User_Query`,
     * and both the member directory (`GET /users/members`, including its `q`
     * search) and bcc-search's member search construct their query through
     * `PeepSoUserSearch` — bcc-search references no bcc-trust class at all,
     * so it inherits this clause rather than needing its own copy. The
     * sitemap and the profile's `indexable` flag are the one surface NOT on
     * this path; they take the same predicate directly, in
     * {@see \BCC\Trust\Core\Repositories\PublicIndexRepository}.
     *
     * ⚠ ON THE SAME QUERY VAR as the search opt-out above, deliberately. It
     * gives both rules identical gating — the admin exemption and the
     * group-roster carve-out that {@see filterPeepSoSearchArgs()} decides —
     * so the two can never drift about WHICH surfaces they cover, only about
     * who they hide. A second var would be a second thing to keep in step
     * for no behavioural gain.
     *
     * ⚠ Admins are exempt, through that gating: staff have to be able to
     * find the accounts they flagged, which is the same reason the opt-out
     * exempts them.
     *
     * ⚠ Group rosters are NOT covered, matching `hide_from_search` (user
     * decision 2026-11-12: rosters follow profile privacy instead). A
     * flagged account is still listed to the members of a group it belongs
     * to; this rule is about public surfaces.
     *
     * ⚠ SQL, not a `meta_query`, and not a filter over the returned page —
     * for the reason the directory's own comment gives: a post-filter
     * under-fills the page (ask for 20, get 14) and leaves `total` counting
     * rows the viewer may not see. In the query, both stay exact.
     *
     * Once only: `pre_user_query` can fire again on the same object.
     */
    private static function excludePublicExclusions(\WP_User_Query $query): void
    {
        if (empty($query->query_vars[self::QV_EXCLUDE_SEARCH_OPTOUT])) {
            return;
        }
        $clause = \BCC\Trust\Core\Repositories\UserSyncRepository::publicExclusionSqlForUserQuery();
        if (str_contains($query->query_where, $clause)) {
            return;
        }
        $query->query_where .= ' AND ' . $clause;
    }

    /**
     * Leave out every member who has a block with the viewer, in either
     * direction, in SQL: the page stays full and `total` stays exact.
     *
     * Every member search and every list that asks PeepSoUserSearch who the
     * viewer may see (ProfileAccess::filterVisible(), MentionPolicy) gets the
     * rule here. Staff are exempt, as from the other rules in this class.
     * PeepSo's own list of the members a viewer blocked is left as it is.
     *
     * Once only: `pre_user_query` can fire again on the same object.
     */
    private static function excludeBlocked(\WP_User_Query $query): void
    {
        if (ProfileAccess::viewerIsExemptFromVisibility()) {
            return;
        }
        $filters = $query->query_vars['_peepso_args'] ?? null;
        if (is_array($filters) && array_key_exists('blocked', $filters)) {
            return;
        }
        $clause = \BCC\Trust\Core\Repositories\UserSyncRepository::withoutBlockedSqlForUserQuery(
            (int) ($query->query_vars['_peepso_user_id'] ?? 0)
        );
        if ($clause === '' || str_contains($query->query_where, $clause)) {
            return;
        }
        $query->query_where .= ' AND ' . $clause;
    }

    /**
     * Mark a PeepSo search or directory query so that members who opted out
     * of search are left out; {@see filterPeepSoUserQuery()} applies it in
     * SQL (F-519). The caller's args, `meta_query` included, are otherwise
     * handed back untouched.
     *
     * ⚠ A caller that is NOT a search or the directory passes
     * {@see self::ARG_IGNORE_SEARCH_OPTOUT}: hide_from_search scopes to
     * member search and the directory only (user decision 2026-11-12,
     * F-257 copy). Group rosters follow profile privacy instead, so they
     * keep every other leg of PeepSo's listing rule and skip just this one.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function filterPeepSoSearchArgs(array $args): array
    {
        if (!empty($args[self::ARG_IGNORE_SEARCH_OPTOUT])) {
            unset($args[self::ARG_IGNORE_SEARCH_OPTOUT]);
            return $args;
        }

        // ── hide_from_search, honoured unconditionally ────────────────
        //
        // ⚠ PeepSo HAS a clause for this, but it is gated on its own
        // admin option: `1 === intval(get_option('allow_hide_user_from_user_listing', 0))`.
        // That option is OFF on production, so the setting never worked
        // through PeepSo, while BCC's contract has promised since v1.64
        // that it "excludes the user from directory + member search".
        // The promise is OURS (the toggle is BCC's `PATCH /me/profile-prefs`),
        // so this does not depend on a third-party admin checkbox. If the
        // PeepSo option is ever enabled, both apply and agree.
        //
        // ⚠ F-519: the exclusion is SQL in filterPeepSoUserQuery(), not a
        // `meta_query` here: it excludes on ANY stored row that reads as
        // on, so the strictest row wins. The legacy opt-out is read too
        // until the F-257 fold has completed, as before.
        //
        // ⚠ ADMINS ARE EXEMPT, per the user's "admins exempt" rule:
        // otherwise a moderator cannot find a hidden or opted-out member
        // in member search, the one job that rule exists for. "Admin" is a
        // site administrator, the one rule the profile gate and the level-30
        // clause use too, so they cannot drift. (§F-190 widened it to the
        // legacy opt-out too.)
        //
        // ⚠ An admin gets the caller's args back EXACTLY: no flag and no
        // rewrapping of a `meta_query` the caller set (PeepSo's own VIP
        // filter, for one).
        if (ProfileAccess::viewerIsExemptFromVisibility()) {
            return $args;
        }

        $args[self::QV_EXCLUDE_SEARCH_OPTOUT] = true;

        return $args;
    }
}
