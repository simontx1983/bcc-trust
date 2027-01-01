<?php

namespace BCC\Trust\Disputes\Services;

use BCC\Core\Contracts\PageOwnerResolverInterface;
use BCC\Trust\Core\Repositories\PeepSoQueryRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Rank\Repositories\BallotRepository;
use BCC\Trust\Rank\Repositories\ClusterFindingsRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Nobody decides a dispute they are part of.
 *
 * One function for both staff routes. Part of it is: whoever opened it, the
 * member whose downvote is disputed, everyone who runs the page (owner, any
 * other role, team, verified claim, the page's author), and everyone who
 * voted on this dispute, also if they withdrew the vote. The same goes for a
 * staff member whose account is formally found to be linked to one of them.
 *
 * Every read either answers or throws, and the caller refuses the decision
 * when it throws. The answer never says which rule matched.
 */
class DisputeConflictCheck
{
    /** ClaimRepository::verifiedOwnerRowsForEntityStrict()'s own LIMIT. */
    private const OWNER_ROWS_LIMIT = 50;

    /** ClusterFindingsRepository's own LIMIT per level. */
    private const FINDINGS_LIMIT = 200;

    public function __construct(
        private readonly BallotRepository $ballots,
        private readonly ClusterFindingsRepository $clusters,
        private readonly PageOwnerResolverInterface $pageOwners
    ) {
    }

    /** @throws RepositoryReadFailure when one of the checks could not run */
    public function isPartOfCase(DisputeCoreDTO $dispute, int $staffId): bool
    {
        if ($staffId <= 0) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'no staff member to check');
        }

        $accounts = $this->withLinkedAccounts($staffId);

        if (array_intersect($accounts, [$dispute->reporter_id, $dispute->voter_id]) !== []) {
            return true;
        }
        if ($this->ballots->votersAmongOrFail(
            DisputeVoteService::POLL_TYPE,
            DisputeVoteService::SUBJECT_TYPE,
            $dispute->id,
            $accounts
        ) !== []) {
            return true;
        }

        return $this->anyRunsPage($dispute->page_id, $accounts);
    }

    /**
     * The account itself plus every account in a formal finding with it,
     * confirmed or suspected.
     *
     * @return non-empty-list<int>
     */
    private function withLinkedAccounts(int $userId): array
    {
        $confirmed = $this->clusters->listActiveConfirmed();
        $suspected = $this->clusters->listActiveSuspected();
        if (max(count($confirmed), count($suspected)) >= self::FINDINGS_LIMIT) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'there are more findings than one read returns');
        }

        $accounts = [$userId => true];
        foreach ([...$confirmed, ...$suspected] as $finding) {
            $members = json_decode($finding->member_user_ids, true);
            if (!is_array($members)) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the member list of a finding is not readable');
            }
            $members = array_map('intval', array_filter($members, 'is_numeric'));
            if (in_array($userId, $members, true)) {
                foreach ($members as $member) {
                    $accounts[$member] = true;
                }
            }
        }

        return array_keys($accounts);
    }

    /** @param non-empty-list<int> $accounts */
    private function anyRunsPage(int $pageId, array $accounts): bool
    {
        // The vote's own owner check. It cannot report a failed read, so it
        // only ever adds a "yes"; the strict reads below do the rest.
        if (in_array($this->pageOwners->getPageOwner($pageId), $accounts, true)) {
            return true;
        }
        if (MemberSelfPageService::isSelfPage($pageId)) {
            // A member's own page has no post, members or claims.
            return false;
        }

        if (in_array($this->pageAuthor($pageId), $accounts, true)) {
            return true;
        }

        foreach ($accounts as $account) {
            $membership = $this->pageStatusOf($pageId, $account);
            if ($membership === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the page membership could not be read');
            }
            // Anything but "follows the page" is a role on it. A ban counts
            // too: it is ranked first and can hide an owner row.
            if ($membership['status'] !== null && $membership['status'] !== 'member') {
                return true;
            }
        }

        $owners = $this->verifiedOwners($pageId);
        $team   = $this->team($pageId);
        if (count($owners) >= self::OWNER_ROWS_LIMIT || count($team) >= ClaimRepository::TEAM_READ_LIMIT) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the page has more owners or team members than one read returns');
        }

        return array_intersect($accounts, $owners) !== [] || array_intersect($accounts, $team) !== [];
    }

    // ── reads (overridden by unit tests) ─────────────────────────────

    /** @throws RepositoryReadFailure */
    protected function pageAuthor(int $pageId): int
    {
        $post = get_post($pageId);
        if (!$post instanceof \WP_Post) {
            // Deleting a page deletes its disputes, so this was not read.
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the page could not be read');
        }

        return (int) $post->post_author;
    }

    /** @return array{status: ?string}|null null = not read */
    protected function pageStatusOf(int $pageId, int $userId): ?array
    {
        return PeepSoQueryRepository::claimerPageStatus($pageId, $userId);
    }

    /** @return list<int> */
    protected function verifiedOwners(int $pageId): array
    {
        return array_column(ClaimRepository::verifiedOwnerRowsForEntityStrict('page', $pageId), 'user_id');
    }

    /** @return list<int> */
    protected function team(int $pageId): array
    {
        return array_column(ClaimRepository::teamMembershipsForPageStrict($pageId), 'user_id');
    }
}
