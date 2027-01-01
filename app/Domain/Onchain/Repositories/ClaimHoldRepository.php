<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The holds staff put on wallet claims (see schema-claim-holds.php).
 *
 * Every read is fail-closed: a read that did not run throws, because "no
 * hold" lets somebody claim a page.
 *
 * Written only inside ValidatorRelationshipLocks, under the lock every
 * owner change takes, so a claim is wholly before or wholly after a hold.
 *
 * @phpstan-type ClaimHold array{id: int, page_id: int, validator_id: int, claim_key: string, owner_key: string|null, source: string, named_address: string, note: string, owner_yes: string, set_by: int, set_at: string, last_try_at: string|null, last_try_by: int|null}
 */
final class ClaimHoldRepository
{
    use GuardsReadFailures;

    /** More than this at once is refused as unreadable, never cut off. */
    public const MAX_ACTIVE = 500;

    private const COLUMNS = 'id, page_id, validator_id, claim_key, owner_key, source, named_address, note, owner_yes,
                             set_by, set_at, last_try_at, last_try_by';

    /** @var list<ClaimHold>|null this request's holds, for a list of cards */
    private static ?array $active = null;

    public static function table(): string
    {
        return DB::table('onchain_claim_holds');
    }

    /**
     * Every hold that has not ended, newest first; read once per request.
     *
     * @return list<ClaimHold>
     * @throws RepositoryReadFailure
     */
    public static function active(): array
    {
        return self::$active ??= self::readActive();
    }

    /**
     * The same, read now: for a claim and every write.
     *
     * @return list<ClaimHold>
     * @throws RepositoryReadFailure
     */
    public static function readActive(): array
    {
        $rows = self::runRead(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::table() . ' WHERE ended_at IS NULL ORDER BY id DESC LIMIT ' . (self::MAX_ACTIVE + 1),
            __FUNCTION__,
            true
        );
        if (count($rows) > self::MAX_ACTIVE) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'claim_holds_bound_exceeded');
        }

        return array_map(self::hold(...), $rows);
    }

    /** Forget this request's holds (after a write, and between tests). */
    public static function forget(): void
    {
        self::$active = null;
    }

    /**
     * @param array{page_id: int, validator_id: int, claim_key: string, owner_key: string|null, source: string, named_address: string, note: string, owner_yes: string, set_by: int, set_at: string} $hold
     * @throws \RuntimeException when the insert fails
     */
    public static function insert(array $hold): int
    {
        global $wpdb;
        self::forget();
        $ok = $wpdb->insert(self::table(), $hold, ['%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s']);
        if ($ok !== 1) {
            throw new \RuntimeException('Claim hold could not be stored: ' . (string) $wpdb->last_error);
        }

        return (int) $wpdb->insert_id;
    }

    /**
     * End a hold; false when it has already ended.
     *
     * @throws \RuntimeException when the update fails
     */
    public static function end(int $id, int $endedBy, string $reason, string $nowUtc): bool
    {
        global $wpdb;
        self::forget();

        return self::changedOne($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET ended_by = %d, ended_at = %s, end_reason = %s WHERE id = %d AND ended_at IS NULL',
            $endedBy,
            $nowUtc,
            $reason,
            $id
        ));
    }

    /**
     * Remember the last member refused with the held key connected.
     *
     * @throws \RuntimeException when the update fails
     */
    public static function noteTry(int $id, int $userId, string $nowUtc): bool
    {
        global $wpdb;
        self::forget();

        return self::changedOne($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET last_try_at = %s, last_try_by = %d WHERE id = %d AND ended_at IS NULL',
            $nowUtc,
            $userId,
            $id
        ));
    }

    /** @throws \RuntimeException when the update fails */
    private static function changedOne(string $sql): bool
    {
        global $wpdb;
        $wpdb->last_error = '';
        $affected = $wpdb->query($sql);
        if ($affected === false || self::lastReadError() !== '') {
            throw new \RuntimeException('Claim hold update failed: ' . (string) $wpdb->last_error);
        }

        return (int) $affected === 1;
    }

    /** @return ClaimHold */
    private static function hold(object $row): array
    {
        $v    = get_object_vars($row);
        $text = static fn (string $key): string => is_scalar($v[$key] ?? null) ? (string) $v[$key] : '';
        $maybe = static fn (string $key): ?string => isset($v[$key]) && is_scalar($v[$key]) ? (string) $v[$key] : null;

        return [
            'id'            => (int) $text('id'),
            'page_id'       => (int) $text('page_id'),
            'validator_id'  => (int) $text('validator_id'),
            'claim_key'     => $text('claim_key'),
            'owner_key'     => $maybe('owner_key'),
            'source'        => $text('source'),
            'named_address' => $text('named_address'),
            'note'          => $text('note'),
            'owner_yes'     => $text('owner_yes'),
            'set_by'        => (int) $text('set_by'),
            'set_at'        => $text('set_at'),
            'last_try_at'   => $maybe('last_try_at'),
            'last_try_by'   => $maybe('last_try_by') === null ? null : (int) $text('last_try_by'),
        ];
    }
}
