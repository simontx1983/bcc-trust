<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\Services\DisputeVoteService;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The dispute room's reads: disputes joined to their votes and to the viewer's
 * own ballots. Nothing here is cached, and every failed read throws: the room
 * never shows "nothing" for "couldn't be read".
 *
 * No read selects a count, or another member's ballot.
 *
 * @phpstan-type OpenDisputeRow array{dispute: DisputeCoreDTO, poll_id: int, reason: string, expires_at: string, choice: string|null}
 * @phpstan-type EndedVoteRow array{dispute_id: int, page_id: int, status: string, choice: string, closed_at: string|null, downvote_result: string|null, review_deleted: bool}
 */
final class DisputeRoomRepository
{
    use GuardsReadFailures;

    /**
     * Disputes with an open vote, the ones that end first on top.
     *
     * Left out: disputes this member opened or that are about their downvote,
     * and disputes whose downvote is no longer on the page (taken back,
     * changed, removed, or hidden by staff). Which pages the member may see is
     * the caller's question.
     *
     * @param string                          $nowSql UTC 'Y-m-d H:i:s'
     * @param array{key: string, id: int}|null $after  end and poll id of the last row seen
     * @phpstan-return list<OpenDisputeRow>
     * @throws RepositoryReadFailure
     */
    public static function openFor(int $viewerId, string $nowSql, ?array $after, int $limit): array
    {
        global $wpdb;
        $disputes = DisputeRepository::disputes_table();
        $polls    = TableRegistry::polls();
        $ballots  = TableRegistry::ballots();
        $votes    = TableRegistry::votes();
        $shown    = (new VoteRepository())->hiddenReviewExclusion('v');

        $params = [$viewerId, DisputeVoteService::POLL_TYPE, DisputeVoteService::SUBJECT_TYPE, $nowSql, $viewerId, $viewerId];
        $next   = '';
        if ($after !== null) {
            $next     = 'AND (p.expires_at > %s OR (p.expires_at = %s AND p.id > %d))';
            $params[] = $after['key'];
            $params[] = $after['key'];
            $params[] = $after['id'];
        }
        $params[] = $limit;

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT d.id, d.status, d.vote_id, d.page_id, d.voter_id, d.reporter_id, d.reason,
                    p.id AS poll_id, p.expires_at, b.choice
               FROM {$polls} p
              INNER JOIN {$disputes} d ON d.id = p.subject_id AND d.status = '" . DisputeStatus::REVIEWING . "'
              INNER JOIN {$votes} v ON v.id = d.vote_id AND v.status = 1 AND v.vote_type < 0
               LEFT JOIN {$ballots} b ON b.poll_id = p.id AND b.voter_user_id = %d AND b.status = 'active'
              WHERE p.status = 'open' AND p.poll_type = %s AND p.subject_type = %s AND p.expires_at > %s
                AND d.reporter_id <> %d AND d.voter_id <> %d
                AND {$shown}
                {$next}
              ORDER BY p.expires_at ASC, p.id ASC
              LIMIT %d",
            ...$params
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): array => [
            'dispute' => new DisputeCoreDTO(
                id:          (int) ($row->id ?? 0),
                status:      (string) ($row->status ?? ''),
                vote_id:     (int) ($row->vote_id ?? 0),
                page_id:     (int) ($row->page_id ?? 0),
                voter_id:    (int) ($row->voter_id ?? 0),
                reporter_id: (int) ($row->reporter_id ?? 0),
            ),
            'poll_id'    => (int) ($row->poll_id ?? 0),
            'reason'     => (string) ($row->reason ?? ''),
            'expires_at' => (string) ($row->expires_at ?? ''),
            'choice'     => isset($row->choice) ? (string) $row->choice : null,
        ], $rows);
    }

    /**
     * Ended votes in which this member's ballot counted as cast (not taken
     * back), the newest first.
     *
     * @phpstan-return list<EndedVoteRow>
     * @throws RepositoryReadFailure
     */
    public static function endedVotesOf(int $viewerId, int $limit): array
    {
        global $wpdb;
        $disputes  = DisputeRepository::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();
        $polls     = TableRegistry::polls();
        $ballots   = TableRegistry::ballots();

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT d.id AS dispute_id, d.page_id, d.status, b.choice, p.closed_at, dd.downvote_result,
                    d.review_deleted_at IS NOT NULL AS review_deleted
               FROM {$ballots} b
              INNER JOIN {$polls} p ON p.id = b.poll_id
              INNER JOIN {$disputes} d ON d.id = p.subject_id
               LEFT JOIN {$decisions} dd ON dd.dispute_id = d.id
              WHERE b.voter_user_id = %d AND b.status = 'active'
                AND p.status <> 'open' AND p.poll_type = %s AND p.subject_type = %s
              ORDER BY p.closed_at DESC, p.id DESC
              LIMIT %d",
            $viewerId,
            DisputeVoteService::POLL_TYPE,
            DisputeVoteService::SUBJECT_TYPE,
            $limit
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): array => [
            'dispute_id'      => (int) ($row->dispute_id ?? 0),
            'page_id'         => (int) ($row->page_id ?? 0),
            'status'          => (string) ($row->status ?? ''),
            'choice'          => (string) ($row->choice ?? ''),
            'closed_at'       => isset($row->closed_at) ? (string) $row->closed_at : null,
            'downvote_result' => isset($row->downvote_result) ? (string) $row->downvote_result : null,
            'review_deleted'  => (int) ($row->review_deleted ?? 0) === 1,
        ], $rows);
    }

    /**
     * What the page owner wrote. Null when the dispute is gone.
     *
     * @return array{reason: string, evidence_url: string|null, created_at: string}|null
     * @throws RepositoryReadFailure
     */
    public static function ownersCase(int $disputeId): ?array
    {
        global $wpdb;

        $row = self::runReadRow((string) $wpdb->prepare(
            'SELECT reason, evidence_url, created_at FROM ' . DisputeRepository::disputes_table() . ' WHERE id = %d LIMIT 1',
            $disputeId
        ), __FUNCTION__, true);

        if ($row === null) {
            return null;
        }
        $evidence = (string) ($row->evidence_url ?? '');

        return [
            'reason'       => (string) ($row->reason ?? ''),
            'evidence_url' => $evidence !== '' ? $evidence : null,
            'created_at'   => (string) ($row->created_at ?? ''),
        ];
    }
}
