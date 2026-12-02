<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Support\RelationshipLogAnchor;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The ONE lock runner for every validator relationship write: owner links
 * and ends (ValidatorRelationshipService) and team membership
 * (ValidatorTeamService) take the same locks in the same order, so neither
 * can interleave with the other.
 *
 *   GET_LOCK bcc_vrl_append → GET_LOCK bcc_claim:validator:{V}:operator
 *   → GET_LOCK bcc_claim:page:{P}:operator… (ascending) → START TRANSACTION
 *   → the work (claim rows and log rows only) → COMMIT / ROLLBACK
 *   → RELEASE the claim locks → advance the log anchor (only after a COMMIT)
 *   → RELEASE vrl (finally) → the after-commit steps
 *
 * A lock that cannot be taken means no write (503 busy). The work refuses by
 * throwing RelationshipRefusal, which rolls the transaction back.
 *
 * @package BCC\Trust\Onchain\Services
 */
final class ValidatorRelationshipLocks
{
    private const LOCK_TIMEOUT = 5;

    /**
     * Run $work under the lock order with the claim lock of $validatorId,
     * then the page claim lock of each of $pageIds (ascending: the lock a
     * collection's page mirror takes, so page rows are written under the
     * same page lock wherever they come from), inside one transaction; after
     * the COMMIT, advance the anchor while the vrl lock is still held, then
     * (locks released) run $after.
     *
     *   vrl → bcc_claim:validator:{V}:operator → bcc_claim:page:{P}:operator…
     *
     * @param callable(): array<string, mixed> $work returns ['appended' => array{seq: int, row_hash: string}] when it appended
     * @param callable(array<string, mixed>): array<string, mixed> $after
     * @param list<int> $pageIds pages whose rows $work may write
     * @return array<string, mixed> $after's result, or a refusal ['ok' => false, 'reason', 'status']
     */
    public static function underLocks(int $validatorId, callable $work, callable $after, array $pageIds = []): array
    {
        $claimLock = 'bcc_claim:validator:' . $validatorId . ':operator';
        $pages     = array_values(array_unique(array_filter(array_map('intval', $pageIds), static fn (int $p): bool => $p > 0)));
        sort($pages);
        if (!AdvisoryLock::acquire(Log::LOCK_NAME, self::LOCK_TIMEOUT)) {
            \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'log_lock_unavailable');
            return self::refused('busy', 503);
        }
        try {
            if (!AdvisoryLock::acquire($claimLock, self::LOCK_TIMEOUT)) {
                \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'claim_lock_unavailable');
                return self::refused('busy', 503);
            }
            $heldPageLocks = [];
            try {
                foreach ($pages as $page) {
                    $pageLock = 'bcc_claim:page:' . $page . ':operator';
                    if (!AdvisoryLock::acquire($pageLock, self::LOCK_TIMEOUT)) {
                        \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'claim_lock_unavailable');
                        return self::refused('busy', 503);
                    }
                    $heldPageLocks[] = $pageLock;
                }
                /** @var array<string, mixed> $done */
                $done = TransactionManager::run($work);
            } catch (RelationshipRefusal $refusal) {
                return self::refused($refusal->reason, $refusal->status);
            } catch (\Throwable $e) {
                \BCC\Core\Log\Logger::error('[bcc-trust] validator relationship change failed', ['error' => $e->getMessage()]);
                return self::refused('unavailable', 503);
            } finally {
                foreach (array_reverse($heldPageLocks) as $heldPageLock) {
                    AdvisoryLock::release($heldPageLock);
                }
                AdvisoryLock::release($claimLock);
            }

            // Committed; the vrl lock is still held. (An idempotent run
            // appended nothing and moves nothing.)
            if (isset($done['appended'])) {
                /** @var array{seq: int, row_hash: string} $appended */
                $appended = $done['appended'];
                RelationshipLogAnchor::advance($appended['seq'], $appended['row_hash']);
            }
        } finally {
            AdvisoryLock::release(Log::LOCK_NAME);
        }

        return $after($done);
    }

    /** @return array{ok: false, reason: string, status: int} */
    private static function refused(string $reason, int $status): array
    {
        return ['ok' => false, 'reason' => $reason, 'status' => $status];
    }
}
