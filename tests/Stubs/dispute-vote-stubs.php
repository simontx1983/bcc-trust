<?php
/**
 * Shared unit-test stubs for the Wave 3 dispute-vote layer
 * (DisputePanelRetirementTest).
 *
 * TestableDisputeVoteService overrides every delegate seam so the REAL
 * eligibility ordering, vocabulary mapping, and poll-close routing run
 * against the in-memory poll engine (poll-engine-stubs.php) with no
 * WP/DB. Guarded FQN stubs cover the bcc-core statics the unit
 * bootstrap never loads (house convention: "fake-at-FQN, guarded").
 *
 * Depends on rank-unit-stubs.php (Logger + do_action fakes),
 * poll-engine-stubs.php (in-memory poll repositories) and
 * voting-points-stubs.php (members' points) — require all.
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

// ── Guarded FQN stubs for bcc-core statics ───────────────────────────

namespace BCC\Core\DTO {
    if (!class_exists(DTOAssert::class, false)) {
        /**
         * Minimal mirror of the canonical bcc-core assertions — same
         * throw-on-violation contract, enough surface for the dispute
         * DTOs the retirement suite constructs.
         */
        class DTOAssert
        {
            public static function positiveInt(int $value, string $dto, string $field): void
            {
                if ($value <= 0) {
                    throw new \LogicException("{$dto}: {$field} must be a positive int (got {$value})");
                }
            }

            /** @param list<string> $allowed */
            public static function enum(string $value, array $allowed, string $dto, string $field): void
            {
                if (!in_array($value, $allowed, true)) {
                    throw new \LogicException("{$dto}: {$field} must be one of the known values (got {$value})");
                }
            }

            public static function nonNegativeInt(int $value, string $dto, string $field): void
            {
                if ($value < 0) {
                    throw new \LogicException("{$dto}: {$field} must be non-negative (got {$value})");
                }
            }

            public static function datetime(string $value, string $dto, string $field): void
            {
                if (strtotime($value) === false) {
                    throw new \LogicException("{$dto}: {$field} must be a datetime (got {$value})");
                }
            }

            public static function nullableDatetime(?string $value, string $dto, string $field): void
            {
                if ($value !== null) {
                    self::datetime($value, $dto, $field);
                }
            }
        }
    }
}

// ── The testable service ─────────────────────────────────────────────

namespace BCC\Trust\Tests\Stubs {

    use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
    use BCC\Trust\Disputes\Services\DisputeVoteService;

    class TestableDisputeVoteService extends DisputeVoteService
    {
        /** @var array<int, DisputeCoreDTO> */
        public array $disputes = [];

        /** @var array<int, object> user_id => rank_state-shaped row */
        public array $rankRows = [];

        /** @var array<int, string|null> user_id => reputation tier; null = unreadable (F-469) */
        public array $tiers = [];

        /** @var list<int> F-469: voters whose weight snapshot cannot be read */
        public array $snapshotFails = [];

        /** @var list<int> voters whose weight was taken, which also stores their device */
        public array $snapshotsTaken = [];

        /** Unset = every member has enough points. */
        public ?StoredPointsRepository $scores = null;

        /** @var list<int> */
        public array $suspended = [];

        /** @var array<int, int|list<int>|null> page_id => its owner, its owners, or null for "could not be read" */
        public array $pageOwners = [];

        /** @var array<int, array<string, float|string|null>> user_id => §16.6 snapshot override */
        public array $snapshots = [];

        /** @var list<int> Disputes handed to staff, in order. */
        public array $moved = [];

        /** False = somebody else moved it first, or it is no longer 'reviewing'. */
        public bool $moveResult = true;

        /** @var list<int> One entry per staff mail. */
        public array $staffTold = [];

        /** The dispute's status in the database; null = the dispute is gone. */
        public ?string $databaseStatus = 'reviewing';

        public bool $statusReadFails = false;

        /** Had the writer already taken the downvote back? null = unreadable. */
        public ?bool $downvoteGone = false;

        /** @var list<int> members who may not open the page */
        public array $pageHiddenFrom = [];

        /** Is the downvote still on the page? */
        public bool $downvoteShown = true;

        public bool $admin = false;

        /** The reads that fail: 'dispute', 'page', 'case', 'rank'. @var list<string> */
        public array $unreadable = [];

        /** @var list<array{string, int, int, array<string, string>}> action, dispute, voter, details */
        public array $audited = [];

        /** Runs when the audit line is written: after the vote, before the answer. */
        public ?\Closure $afterVote = null;

        protected function audit(string $action, int $disputeId, int $voterId, array $details = []): void
        {
            $this->audited[] = [$action, $disputeId, $voterId, $details];
            if ($this->afterVote !== null) {
                ($this->afterVote)();
            }
        }

        private function read(string $what): void
        {
            if (in_array($what, $this->unreadable, true)) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, $what, 'simulated');
            }
        }

        protected function pageSeenBy(int $pageId, int $viewerId): ?array
        {
            $this->read('page');
            return in_array($viewerId, $this->pageHiddenFrom, true)
                ? null
                : ['kind' => 'validator', 'title' => "Page {$pageId}", 'url' => "/v/page-{$pageId}"];
        }

        protected function caseText(DisputeCoreDTO $dispute): array
        {
            $this->read('case');
            return [
                'reason'       => 'The reason',
                'evidence_url' => null,
                'filed_at'     => '2026-08-01T00:00:00Z',
                'downvote'     => $this->downvoteShown ? ['text' => 'The downvote'] : null,
            ];
        }

        protected function viewerIsAdmin(): bool
        {
            return $this->admin;
        }

        protected function getDispute(int $disputeId): ?DisputeCoreDTO
        {
            $this->read('dispute');
            return $this->disputes[$disputeId] ?? null;
        }

        protected function rankRow(int $userId): ?object
        {
            $this->read('rank');
            return $this->rankRows[$userId] ?? null;
        }

        protected function tierOf(int $userId): ?string
        {
            return array_key_exists($userId, $this->tiers) ? $this->tiers[$userId] : 'neutral';
        }

        protected function pointsOf(int $userId): \BCC\Trust\Core\DTO\VotingPointsDTO
        {
            return ($this->scores ?? StoredPointsRepository::enoughForAll())->points()->forMember($userId);
        }

        protected function notSuspended(int $userId): bool
        {
            return !in_array($userId, $this->suspended, true);
        }

        protected function pageOwnersOf(int $pageId): array
        {
            if (array_key_exists($pageId, $this->pageOwners) && $this->pageOwners[$pageId] === null) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(
                    \BCC\Trust\Core\Repositories\PeepSoQueryRepository::class,
                    'ownersOrFail',
                    'test: the owner could not be read'
                );
            }

            return array_values(array_filter((array) ($this->pageOwners[$pageId] ?? 0)));
        }

        /**
         * @return array{rank_slug: string|null, maturity: float, rank_multiplier: float, trust_multiplier: float, trust_score: float, fraud_discount: float, effective_weight: float}
         */
        protected function weightSnapshot(int $userId): array
        {
            $this->snapshotsTaken[] = $userId;
            if (in_array($userId, $this->snapshotFails, true)) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(
                    \BCC\Trust\Core\Repositories\ReputationRepository::class,
                    'getByUserIdOrFail',
                    'test: the reputation row could not be read'
                );
            }
            /** @var array{rank_slug: string|null, maturity: float, rank_multiplier: float, trust_multiplier: float, trust_score: float, fraud_discount: float, effective_weight: float} */
            return $this->snapshots[$userId] ?? [
                'rank_slug'        => 'apprentice',
                'maturity'         => 1.0,
                'rank_multiplier'  => 1.0,
                'trust_multiplier' => 1.0,
                'trust_score'      => 50.0,
                'fraud_discount'   => 1.0,
                'effective_weight' => 1.0,
            ];
        }

        protected function currentStatusOrFail(int $disputeId): ?string
        {
            if ($this->statusReadFails) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'simulated');
            }
            return $this->databaseStatus;
        }

        /** Did the writer delete the review? Null is a failed read. */
        public ?bool $endedByDeletion = false;

        protected function endedByDeletion(int $disputeId): bool
        {
            return $this->endedByDeletion ?? throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure('DisputeRepository', 'endedByDeletion', 'gone away');
        }

        protected function downvoteWasGone(int $disputeId): bool
        {
            return $this->downvoteGone
                ?? throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'simulated');
        }

        protected function moveToAwaitingStaff(int $disputeId): bool
        {
            $this->moved[] = $disputeId;
            return $this->moveResult;
        }

        protected function tellStaff(int $disputeId): void
        {
            $this->staffTold[] = $disputeId;
        }
    }
}

// ── WP_REST_Response, for DisputeController's error mapping (F-469) ───
//
// ⚠ `class_exists(..., false)`: a plain class_exists() runs the autoloader.
// Guarded, so a suite that loaded another WP_REST_Response stub first keeps
// it; this file no longer depends on that happening.
namespace {
    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            /** @var mixed */
            private $data;
            private int $status;
            /** @var array<string, string> */
            private array $headers = [];

            /** @param mixed $data */
            public function __construct($data = null, int $status = 200)
            {
                $this->data   = $data;
                $this->status = $status;
            }

            /** @return mixed */
            public function get_data()
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }

            public function header(string $key, string $value, bool $replace = true): void
            {
                unset($replace);
                $this->headers[$key] = $value;
            }
        }
    }
}
