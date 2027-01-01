<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Support\Encryption;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read and write access to `bcc_removal_request_log`. Rows are only added.
 *
 * Uncached: read when one of the people who answer requests opens one.
 */
final class RemovalRequestLogRepository
{
    use GuardsReadFailures;

    /** The newest steps of one request. */
    private const MAX_STEPS = 200;

    /** @throws RepositoryException when it was not written down; then the step must not happen */
    public function add(int $requestId, int $userId, string $step, #[\SensitiveParameter] string $note, string $at): void
    {
        global $wpdb;

        try {
            $sealed = $note === '' ? null : Encryption::encryptStrict($note);
        } catch (\Throwable) {
            throw new RepositoryException('A step could not be encrypted.');
        }
        $saved = $wpdb->insert(
            TableRegistry::removalRequestLog(),
            ['request_id' => $requestId, 'user_id' => $userId, 'step' => $step, 'note' => $sealed, 'done_at' => $at],
            ['%d', '%d', '%s', '%s', '%s']
        );
        if ($saved !== 1) {
            throw new RepositoryException('A step was not written down.');
        }
    }

    /**
     * The same step for every closed request that needs this block.
     *
     * @throws RepositoryException when it was not written down
     */
    public function addToClosedWith(string $block, int $userId, string $step, string $at): void
    {
        global $wpdb;

        $saved = $wpdb->query((string) $wpdb->prepare(
            'INSERT INTO ' . TableRegistry::removalRequestLog() . ' (request_id, user_id, step, done_at)
             SELECT id, %d, %s, %s FROM ' . TableRegistry::removalRequests() . ' WHERE closed_at IS NOT NULL AND ' . RemovalRequestRepository::needsBlock(),
            $userId,
            $step,
            $at,
            $block,
            $block
        ));
        if ($saved === false) {
            throw new RepositoryException('A step was not written down.');
        }
    }

    /**
     * @return list<array{user_id: int, step: string, note: string, at: string}> newest first
     * @throws RepositoryReadFailure
     */
    public function of(int $requestId): array
    {
        global $wpdb;

        /** @var list<object{user_id: string, step: string, note: string|null, done_at: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT user_id, step, note, done_at FROM ' . TableRegistry::removalRequestLog() . ' WHERE request_id = %d ORDER BY id DESC LIMIT %d',
            $requestId,
            self::MAX_STEPS
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): array => [
            'user_id' => (int) $row->user_id,
            'step'    => $row->step,
            'note'    => $row->note === null ? '' : Encryption::decrypt($row->note),
            'at'      => $row->done_at,
        ], $rows);
    }
}
