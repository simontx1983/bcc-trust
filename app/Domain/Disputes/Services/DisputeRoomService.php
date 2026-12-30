<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Services;

use BCC\Trust\Core\Support\KeysetCursor;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\Repositories\DisputeRoomRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `GET /disputes/open`: the disputes a member may vote on, and the ended ones
 * they voted on.
 *
 * It asks the same rules as the vote (DisputeVoteService, DisputeSubjects). It
 * never takes the weight snapshot: that also stores the member's device, so
 * `fraud_blocked` is only said after the click. It never says who gave a
 * downvote, who voted, or how a vote stands.
 *
 * @phpstan-import-type SubjectPage from DisputeSubjects
 * @phpstan-import-type OpenDisputeRow from DisputeRoomRepository
 * @phpstan-import-type EndedVoteRow from DisputeRoomRepository
 *
 * @phpstan-type DisputeRoom array{
 *     viewer: array{can_vote: array{allowed: bool, unlock_hint: string|null, reason_code: string|null, points: float|null, minimum: float|null}},
 *     items: list<array{id: int, page: SubjectPage, reason: string, expires_at: string|null, my_choice: string|null}>,
 *     ended: list<array{id: int, page: SubjectPage, my_choice: string|null, awaiting_staff: bool, outcome: string|null, downvote_gone: bool, review_deleted: bool, closed_at: string|null}>,
 *     pagination: array{next_cursor: string|null, has_more: bool}
 * }
 */
class DisputeRoomService
{
    public const MAX_LIMIT = 20;

    /** Ended votes shown. */
    public const ENDED_LIMIT = 10;

    /**
     * Rows read for one page of each list. More than are shown, because the
     * ones this member may not see are left out afterwards. A page can
     * therefore be shorter than asked while `has_more` is true. Together
     * never more than the 100 pages one privacy read takes
     * (PageAccess::HIDDEN_LIST_CAP).
     */
    public const OPEN_SCAN  = 60;
    public const ENDED_SCAN = 40;

    public function __construct(private readonly DisputeVoteService $votes)
    {
    }

    /**
     * @phpstan-return DisputeRoom
     * @throws DisputeVoteException  when the member's standing can't be read
     * @throws RepositoryReadFailure when a list can't be read
     */
    public function forMember(int $viewerId, ?string $cursor, int $limit): array
    {
        $after = self::decodeCursor($cursor);
        $can   = $this->votes->memberPermission($viewerId);
        $open  = $can['allowed'] ? $this->openRows($viewerId, $after) : [];
        $ended = $after === null ? $this->endedRows($viewerId) : [];

        // The row after OPEN_SCAN only says that there is more: its page isn't asked for.
        $pages = $this->pagesSeenBy([
            ...array_map(static fn (array $row): int => $row['dispute']->page_id, array_slice($open, 0, self::OPEN_SCAN)),
            ...array_column($ended, 'page_id'),
        ], $viewerId);

        return ['viewer' => ['can_vote' => $can]]
            + $this->openPage($open, $pages, $viewerId, max(1, min(self::MAX_LIMIT, $limit)))
            + ['ended' => self::endedItems($ended, $pages)];
    }

    /**
     * @phpstan-param list<OpenDisputeRow>    $rows OPEN_SCAN + 1 at most
     * @phpstan-param array<int, SubjectPage> $pages
     * @return array{items: list<array{id: int, page: SubjectPage, reason: string, expires_at: string|null, my_choice: string|null}>, pagination: array{next_cursor: string|null, has_more: bool}}
     */
    private function openPage(array $rows, array $pages, int $viewerId, int $limit): array
    {
        $hasMore = count($rows) > self::OPEN_SCAN;
        $rows    = array_slice($rows, 0, self::OPEN_SCAN);
        $last    = $rows === [] ? null : $rows[count($rows) - 1];

        $shown = array_values(array_filter(
            $rows,
            static fn (array $row): bool => isset($pages[$row['dispute']->page_id])
        ));
        $this->primeOwners(array_map(static fn (array $row): int => $row['dispute']->page_id, $shown));
        $shown = array_values(array_filter(
            $shown,
            fn (array $row): bool => $this->votes->isOutsider($row['dispute'], $viewerId)
        ));

        if (count($shown) > $limit) {
            $shown   = array_slice($shown, 0, $limit);
            $last    = $shown[$limit - 1];
            $hasMore = true;
        }

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'         => $row['dispute']->id,
                'page'       => $pages[$row['dispute']->page_id],
                'reason'     => $row['reason'],
                'expires_at' => DisputeVoteService::iso($row['expires_at']),
                'my_choice'  => DisputeVoteService::choiceForViewer($row['choice']),
            ], $shown),
            'pagination' => [
                'next_cursor' => $hasMore && $last !== null
                    ? KeysetCursor::encode(KeysetCursor::SURFACE_DISPUTE_ROOM, $last['expires_at'], $last['poll_id'])
                    : null,
                'has_more' => $hasMore,
            ],
        ];
    }

    /**
     * @phpstan-param list<EndedVoteRow>      $rows
     * @phpstan-param array<int, SubjectPage> $pages
     * @return list<array{id: int, page: SubjectPage, my_choice: string|null, awaiting_staff: bool, outcome: string|null, downvote_gone: bool, review_deleted: bool, closed_at: string|null}>
     */
    private static function endedItems(array $rows, array $pages): array
    {
        $items = [];
        foreach ($rows as $row) {
            if (!isset($pages[$row['page_id']])) {
                continue;
            }
            $outcome = DisputeVoteService::outcomeForViewer($row['status']);
            $items[] = [
                'id'             => $row['dispute_id'],
                'page'           => $pages[$row['page_id']],
                'my_choice'      => DisputeVoteService::choiceForViewer($row['choice']),
                'awaiting_staff' => DisputeStatus::isOpen($row['status']),
                'outcome'        => $outcome,
                'downvote_gone'  => $outcome !== null && $row['downvote_result'] === DisputeDecisionDTO::DOWNVOTE_GONE,
                'review_deleted' => $row['review_deleted'] && $row['status'] === DisputeStatus::DISMISSED,
                'closed_at'      => DisputeVoteService::iso($row['closed_at']),
            ];
            if (count($items) === self::ENDED_LIMIT) {
                break;
            }
        }

        return $items;
    }

    /**
     * Anything but a cursor of this list starts at the top.
     *
     * @return array{key: string, id: int}|null
     */
    private static function decodeCursor(?string $cursor): ?array
    {
        $after = KeysetCursor::decode(KeysetCursor::SURFACE_DISPUTE_ROOM, $cursor);

        return $after !== null && DisputeVoteService::iso($after['key']) !== null ? $after : null;
    }

    // ── delegate seams (overridden by unit tests) ────────────────────

    /**
     * @param array{key: string, id: int}|null $after
     * @phpstan-return list<OpenDisputeRow>
     */
    protected function openRows(int $viewerId, ?array $after): array
    {
        return DisputeRoomRepository::openFor($viewerId, gmdate('Y-m-d H:i:s'), $after, self::OPEN_SCAN + 1);
    }

    /** @phpstan-return list<EndedVoteRow> */
    protected function endedRows(int $viewerId): array
    {
        return DisputeRoomRepository::endedVotesOf($viewerId, self::ENDED_SCAN);
    }

    /**
     * @param list<int> $pageIds
     * @phpstan-return array<int, SubjectPage>
     */
    protected function pagesSeenBy(array $pageIds, int $viewerId): array
    {
        return DisputeSubjects::forViewer($pageIds, $viewerId);
    }

    /** @param list<int> $pageIds */
    protected function primeOwners(array $pageIds): void
    {
        \BCC\Trust\Core\Plugin::instance()->pageOwnerResolver()->primeOwnerCache($pageIds);
    }
}
