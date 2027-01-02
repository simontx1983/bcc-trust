<?php
/**
 * Finishes the deletions that a request could not finish: every minute, for
 * at most ten seconds, the rows that are due.
 *
 * With nothing to do it reads one index range and writes nothing. A member
 * whose steps keep failing waits longer each time and never keeps the next
 * one waiting.
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Core\Observability\DegradationMetrics;
use BCC\Trust\Core\Repositories\MemberErasureRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type ErasureRow from MemberErasureRepository
 */
final class MemberErasureJob
{
    public const CRON_HOOK = 'bcc_trust_member_erasure';

    private const LOCK    = 'bcc_trust_member_erasure';
    private const SECONDS = 10.0;
    private const ROWS    = 20;

    /** Failed runs in a row from which a person should look. */
    private const FAILING_FROM = 5;

    /** Everything should be gone long before this. */
    private const OVERDUE_AFTER = 86400;

    /** The WP-Cron entry point. */
    public static function run(): void
    {
        try {
            $rows = (new MemberErasureRepository())->soonest(self::ROWS);
        } catch (\Throwable $e) {
            Logger::error('[bcc-trust] the erasure job could not read its list', ['error' => $e->getMessage()]);
            DegradationMetrics::record('member_erasure', 'stuck');

            return;
        }

        foreach ($rows as $row) {
            if (self::isStuck($row)) {
                // Once per run; a lasting problem sends the operator a mail.
                DegradationMetrics::record('member_erasure', 'stuck');
                break;
            }
        }

        $now = gmdate('Y-m-d H:i:s', time());
        $due = array_filter($rows, static fn (array $row): bool => (string) $row['next_run_at'] <= $now);
        if ($due === [] || !AdvisoryLock::acquire(self::LOCK, 0)) {
            return;
        }

        $deadline = microtime(true) + self::SECONDS;
        try {
            foreach ($due as $row) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                MemberErasure::resume($row['user_id'], $deadline);
            }
        } finally {
            AdvisoryLock::release(self::LOCK);
        }
    }

    /**
     * `bcc_system_health`: counts and step names. An account's number only
     * where staff have to do something about that account.
     *
     * @param array<string, mixed> $health
     * @return array<string, mixed>
     */
    public static function contributeHealth(array $health): array
    {
        $repository = new MemberErasureRepository();
        try {
            $block = $repository->counters(self::FAILING_FROM, self::overdueBefore());
            $steps = [];
            $staff = [];
            if ($block['open'] > 0) {
                foreach ($repository->soonest(200) as $row) {
                    if (self::needsStaff($row)) {
                        $staff[] = sprintf('Account %d is only half deleted. Delete it once more under Users in wp-admin; the rest follows by itself.', $row['user_id']);
                        continue;
                    }
                    $steps += array_filter($row['open_steps'], static fn (string $answer): bool => $answer === MemberErasureSteps::FAILED);
                }
            }
            $health['member_erasure'] = [
                'state'         => $staff !== [] || $block['failing'] + $block['overdue'] > 0 ? 'stuck' : 'ok',
                'needs_staff'   => $staff,
                'failing_steps' => array_keys($steps),
            ] + $block;
        } catch (\Throwable) {
            $health['member_erasure'] = ['state' => 'unknown'];
        }

        return $health;
    }

    /** @param ErasureRow $row */
    private static function isStuck(array $row): bool
    {
        return self::needsStaff($row) || $row['tries'] >= self::FAILING_FROM || $row['requested_at'] < self::overdueBefore();
    }

    /** @param ErasureRow $row */
    private static function needsStaff(array $row): bool
    {
        return ($row['open_steps'][MemberErasureSteps::ACCOUNT] ?? '') === MemberErasureSteps::FAILED;
    }

    private static function overdueBefore(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::OVERDUE_AFTER);
    }
}
