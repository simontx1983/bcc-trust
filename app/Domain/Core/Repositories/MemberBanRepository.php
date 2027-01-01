<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Exceptions\RepositoryException;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Who is banned in PeepSo: the one place that decides it.
 *
 * PeepSo keeps a ban in two places: `peepso_users.usr_role = 'ban'`, and the
 * user meta `peepso_ban_user_date` with the Unix time the ban ends, empty for
 * a ban without an end. PeepSo itself lifts an ended ban only when the member
 * signs in through WordPress or opens a PeepSo page, which members of this
 * site do not do, so the end date is compared here.
 *
 *   - no PeepSo row, or no PeepSo table → not banned;
 *   - end date reached       → not banned, as in PeepSo;
 *   - no end date, or '0'    → banned, as in PeepSo;
 *   - an end date that is not a plain number → banned. PeepSo would lift it;
 *     here a value nobody can read does not open an account.
 *
 * ⚠ A FAILED READ THROWS, never "not banned". `PeepSoUser::get_user_role()`
 * answers '' for one, so it is not used here.
 */
final class MemberBanRepository
{
    private const END_META = 'peepso_ban_user_date';

    /** Members per read; a longer list is read in chunks of this size. */
    private const CHUNK = 200;

    /** Seconds after which an end date can't be the one just chosen; see {@see removeLeftoverEnd()}. */
    private const LEFTOVER_AFTER = 86400;

    /**
     * What {@see primeFor()} read, for this request only: a ban that ended is
     * remembered nowhere longer than bcc-core remembers its own answer.
     *
     * @var array<int, bool>
     */
    private static array $listed = [];

    /**
     * Answered from {@see primeFor()} when a list has just been read, else by
     * one lookup on the primary key. Does not remember its own answer: the
     * caller, bcc-core's Permissions, does.
     *
     * @throws RepositoryException when it could not be read
     */
    public function isBanned(int $userId): bool
    {
        return self::$listed[$userId] ?? $this->bannedAmong([$userId]) !== [];
    }

    /**
     * Which of $userIds are banned right now.
     *
     * @param list<int> $userIds
     * @return list<int>
     * @throws RepositoryException when it could not be read
     */
    public function bannedAmong(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));

        $banned = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($banned, ...self::readIds('bcc_ban.usr_id IN (' . implode(',', $chunk) . ') AND ' . self::rule(), count($chunk)));
        }

        return $banned;
    }

    /**
     * Everybody who is banned right now, for a question about the whole site.
     * Read CHUNK rows at a time until a read comes back short, so each query
     * is bounded and nobody is cut off.
     *
     * @return list<int>
     * @throws RepositoryException when it could not be read
     */
    public function allBanned(): array
    {
        $banned = [];
        $last   = 0;
        do {
            $page = self::readIds("bcc_ban.usr_id > {$last} AND " . self::rule(), self::CHUNK);
            foreach ($page as $id) {
                $banned[] = $id;
                $last     = max($last, $id);
            }
        } while (count($page) === self::CHUNK);

        return $banned;
    }

    /**
     * Members PeepSo still calls banned although the end of the ban is reached.
     *
     * @return list<int>
     * @throws RepositoryException when it could not be read
     */
    public function runOut(int $limit): array
    {
        return self::readIds("bcc_ban.usr_role = 'ban' AND " . self::endIsReached(), max(1, $limit));
    }

    /**
     * End one ban whose end is reached. The condition is part of the write, so
     * a ban that staff renewed, with an end or without one, goes on.
     *
     * PeepSo does not hear of it from here: the caller announces it
     * ({@see \BCC\Trust\Core\Integration\PeepSoBanListener::announceRunOut()}).
     *
     * @return bool whether this call ended it
     * @throws RepositoryException when it could not be written
     */
    public function endIfRunOut(int $userId): bool
    {
        return self::end($userId, ' AND ' . self::endIsReached());
    }

    /**
     * End one ban because staff say so, whatever its end date.
     *
     * PeepSo does not hear of it from here: the caller sends PeepSo's own
     * `peepso_action_user_role_change`, which also removes the end date
     * ({@see \BCC\Trust\Core\Integration\PeepSoBanListener::onRoleChange()}).
     *
     * @return bool whether this call ended it; false when there was no ban
     * @throws RepositoryException when it could not be written
     */
    public function lift(int $userId): bool
    {
        return self::end($userId, '');
    }

    /**
     * The ban as it is stored, also when its end is reached and the hourly
     * job has not cleared it yet: {@see isBanned()} says no by then, but
     * PeepSo still refuses the WordPress sign-in.
     *
     * @return array{end: int|null, over: bool}|null null = no ban is stored;
     *         `end` is null for a ban without an end, or with one nobody can read
     * @throws RepositoryException when it could not be read
     */
    public function storedBan(int $userId): ?array
    {
        if (self::readIds("bcc_ban.usr_id = {$userId} AND bcc_ban.usr_role = 'ban'", 1) === []) {
            return null;
        }

        $ends = array_filter(
            array_map(static fn ($end): int => is_string($end) && ctype_digit($end) ? (int) $end : 0, (array) get_user_meta($userId, self::END_META)),
            static fn (int $end): bool => $end > 0
        );
        $end = $ends === [] ? null : min($ends);

        return ['end' => $end, 'over' => $end !== null && $end <= time()];
    }

    /**
     * @param string $and a further condition from this class, never input
     * @throws RepositoryException when it could not be written
     */
    private static function end(int $userId, string $and): bool
    {
        global $wpdb;

        self::clearLastError();
        $changed = $wpdb->query(
            "UPDATE {$wpdb->prefix}peepso_users bcc_ban
                SET bcc_ban.usr_role = 'member'
              WHERE bcc_ban.usr_id = {$userId} AND bcc_ban.usr_role = 'ban'" . $and
        );
        if ($changed === false || self::lastReadFailed()) {
            $error = (string) $wpdb->last_error;
            \BCC\Core\Log\Logger::error('[MemberBanRepository] ban not ended', ['error' => $error]);
            throw new RepositoryException('ban not ended' . ($error !== '' ? ': ' . $error : ''));
        }

        return $changed > 0;
    }

    /**
     * @param string $where a condition from this class, never input
     * @return list<int>
     * @throws RepositoryException when it could not be read
     */
    private static function readIds(string $where, int $limit): array
    {
        global $wpdb;

        // query() can fail without setting last_error, and then leaves the
        // previous query's rows in place: both signals are checked.
        self::clearLastError();
        $ok = $wpdb->query(
            "SELECT bcc_ban.usr_id FROM {$wpdb->prefix}peepso_users bcc_ban
              WHERE {$where} ORDER BY bcc_ban.usr_id LIMIT {$limit}"
        );
        if ($ok === false || self::lastReadFailed()) {
            $error = (string) $wpdb->last_error;
            if (self::peepSoTableIsMissing()) {
                return []; // PeepSo was never here: nobody can be banned in it
            }
            \BCC\Core\Log\Logger::error('[MemberBanRepository] ban read failed', [
                'members' => $limit,
                'error'   => $error,
            ]);
            throw new RepositoryException('ban read failed' . ($error !== '' ? ': ' . $error : ''));
        }

        return array_map('intval', array_values($wpdb->get_col(null)));
    }

    /**
     * Read a list of members at once, so that {@see isBanned()} does not ask
     * for each of them. A failed read remembers nothing, and each member is
     * then asked for alone.
     *
     * @param list<int> $userIds
     */
    public function primeFor(array $userIds): void
    {
        $misses = array_values(array_filter(
            array_unique($userIds),
            static fn (int $id): bool => $id > 0 && !isset(self::$listed[$id])
        ));
        if ($misses === []) {
            return;
        }

        try {
            $banned = array_flip($this->bannedAmong($misses));
        } catch (RepositoryException) {
            return; // logged there
        }
        foreach ($misses as $id) {
            self::$listed[$id] = isset($banned[$id]);
        }
    }

    public function forget(int $userId): void
    {
        unset(self::$listed[$userId]);
    }

    /**
     * Remove an end date that belongs to an earlier ban, when PeepSo reports
     * the member's new role.
     *
     * PeepSo's own unban leaves the date behind, and so does a role chosen in
     * its wp-admin member list. A later ban from that list would then count as
     * over. PeepSo's ban() writes the date BEFORE the role, so the date of a
     * new ban is already there: only one that passed more than a day ago is a
     * leftover. PeepSo's dialog offers "until today" and counts the day in
     * UTC, so a date just chosen can have passed, and a ban with an end must
     * not become one without. A date nobody can read, and a failed read,
     * leave everything as it is.
     */
    public function removeLeftoverEnd(int $userId, bool $banned): void
    {
        $this->removeEnds($userId, $banned ? time() - self::LEFTOVER_AFTER : null);
    }

    /** After a ban ran out: the end that is reached goes, one of a new ban stays. */
    public function removeReachedEnd(int $userId): void
    {
        $this->removeEnds($userId, time());
    }

    /** @param int|null $upTo only ends up to this time, or all of them */
    private function removeEnds(int $userId, ?int $upTo): void
    {
        $ends = array_filter((array) get_user_meta($userId, self::END_META), static fn ($end): bool => is_string($end) && $end !== '');
        foreach (array_unique($ends) as $end) {
            if ($upTo !== null && !(ctype_digit($end) && (int) $end >= 1 && (int) $end <= $upTo)) {
                continue;
            }
            // By its value, so a date written in the meantime stays.
            if (!delete_user_meta($userId, self::END_META, $end)) {
                \BCC\Core\Log\Logger::error('[MemberBanRepository] old end date not removed');
            }
        }
    }

    /**
     * The same rule as a condition for another repository's query.
     *
     * @param string $userColumn a column name from code, never input
     */
    public static function bannedSql(string $userColumn): string
    {
        global $wpdb;

        return "EXISTS (SELECT 1 FROM {$wpdb->prefix}peepso_users bcc_ban
                         WHERE bcc_ban.usr_id = {$userColumn} AND " . self::rule() . ')';
    }

    private static function rule(): string
    {
        return "bcc_ban.usr_role = 'ban' AND NOT " . self::endIsReached();
    }

    /** The end of the ban is a plain number, not 0, and not ahead. */
    private static function endIsReached(): string
    {
        global $wpdb;

        return "EXISTS (
                        SELECT 1 FROM {$wpdb->usermeta} bcc_ban_end
                         WHERE bcc_ban_end.user_id = bcc_ban.usr_id
                           AND bcc_ban_end.meta_key = '" . self::END_META . "'
                           AND bcc_ban_end.meta_value REGEXP '^[0-9]+$'
                           AND CAST(bcc_ban_end.meta_value AS UNSIGNED) BETWEEN 1 AND " . time() . '
                    )';
    }

    /**
     * True only when the database says so. PeepSo's table stays when PeepSo is
     * switched off, and a ban then still counts.
     */
    private static function peepSoTableIsMissing(): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . 'peepso_users';

        self::clearLastError();
        $ok = $wpdb->query("SHOW TABLES LIKE '{$table}'");

        return $ok !== false && !self::lastReadFailed() && !in_array($table, $wpdb->get_col(null), true);
    }

    // Separate helpers so static analysis does not narrow last_error to ''
    // across the query() call that mutates it (UserInfoRepository's shape).
    private static function clearLastError(): void
    {
        global $wpdb;
        $wpdb->last_error = '';
    }

    private static function lastReadFailed(): bool
    {
        global $wpdb;
        return (string) $wpdb->last_error !== '';
    }
}
