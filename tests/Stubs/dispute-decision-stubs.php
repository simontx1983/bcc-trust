<?php
/**
 * Test doubles for the staff decision (DisputeDecisionServiceTest,
 * DisputeConflictCheckTest). The real rules run; only the reads and writes
 * are replaced. Load dispute-vote-stubs.php and poll-engine-stubs.php first.
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

namespace BCC\Core\Contracts {
    if (!interface_exists(__NAMESPACE__ . '\\PageOwnerResolverInterface', false)) {
        interface PageOwnerResolverInterface
        {
            public function getPageOwner(int $pageId): int;
        }
    }
}

namespace BCC\Trust\Tests\Stubs {

use BCC\Core\Contracts\PageOwnerResolverInterface;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\Services\DisputeConflictCheck;
use BCC\Trust\Disputes\Services\DisputeDecisionService;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

class TestableDisputeDecisionService extends DisputeDecisionService
{
    public ?DisputeCoreDTO $dispute = null;
    public ?DisputeDecisionDTO $stored = null;
    public ?object $downvote = null;
    public bool $downvoteReadFails = false;
    public bool $hidden = false;
    public bool $hiddenReadFails = false;
    /** False = another decision was written in between (the unique key). */
    public bool $insertWins = true;

    /** @var list<array<string, mixed>> */
    public array $inserted = [];
    /** @var list<int> Decisions that were queued to be carried out. */
    public array $queued = [];
    public bool $inTransaction = false;

    protected function inTransaction(callable $work): array
    {
        $this->inTransaction = true;
        try {
            return $work();
        } finally {
            $this->inTransaction = false;
        }
    }

    protected function lockDispute(int $disputeId): ?DisputeCoreDTO
    {
        return $this->inTransaction ? $this->dispute : throw new \LogicException('read outside the transaction');
    }

    protected function storedDecision(int $disputeId): ?DisputeDecisionDTO
    {
        return $this->stored;
    }

    protected function currentDownvote(int $voteId): ?object
    {
        if ($this->downvoteReadFails) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'simulated');
        }
        return $this->downvote;
    }

    protected function isReviewHidden(int $voteId): bool
    {
        if ($this->hiddenReadFails) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'simulated');
        }
        return $this->hidden;
    }

    protected function insertDecision(array $row): int
    {
        if (!$this->inTransaction || !$this->insertWins) {
            return 0;
        }
        $this->inserted[] = $row;
        return 7;
    }

    protected function afterDecision(int $disputeId, int $decisionId, int $staffId, array $meta): void
    {
        $this->queued[] = $decisionId;
    }
}

class StubPageOwnerResolver implements PageOwnerResolverInterface
{
    public int $owner = 0;

    public function getPageOwner(int $pageId): int
    {
        return $this->owner;
    }
}

class TestableDisputeConflictCheck extends DisputeConflictCheck
{
    public int $author = 0;
    public bool $authorFails = false;
    /** @var array<int, string|null> user id => status on the page */
    public array $statuses = [];
    public bool $statusFails = false;
    /** @var list<int> */
    public array $owners = [];
    public bool $ownersFail = false;
    /** @var list<int> */
    public array $members = [];
    public bool $teamFails = false;

    protected function pageAuthor(int $pageId): int
    {
        return $this->authorFails ? $this->unreadable() : $this->author;
    }

    protected function pageStatusOf(int $pageId, int $userId): ?array
    {
        return $this->statusFails ? null : ['status' => $this->statuses[$userId] ?? null];
    }

    protected function verifiedOwners(int $pageId): array
    {
        return $this->ownersFail ? $this->unreadable() : $this->owners;
    }

    protected function team(int $pageId): array
    {
        return $this->teamFails ? $this->unreadable() : $this->members;
    }

    private function unreadable(): never
    {
        throw new RepositoryReadFailure(self::class, 'read', 'simulated');
    }
}
}
