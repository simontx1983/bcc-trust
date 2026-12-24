<?php
/**
 * Members' earned points for suites that count votes or refuse one, without a
 * database. The option read is faked in its own namespace and falls through to
 * whatever global get_option() the process has, so other suites keep theirs.
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support {
    if (!function_exists(__NAMESPACE__ . '\\get_option')) {
        function get_option(string $name, mixed $default = false): mixed
        {
            if (\array_key_exists($name, $GLOBALS['__voting_points_options'] ?? [])) {
                return $GLOBALS['__voting_points_options'][$name];
            }
            return \function_exists('get_option') ? \get_option($name, $default) : $default;
        }
    }
}

namespace BCC\Trust\Tests\Stubs {

    use BCC\Trust\Core\Repositories\AttestationRepository;
    use BCC\Trust\Core\Repositories\ReputationRepository;
    use BCC\Trust\Core\Repositories\ScoreRepository;
    use BCC\Trust\Core\Services\AttestationScoreSynthesis;
    use BCC\Trust\Core\Services\MemberSelfPageService;
    use BCC\Trust\Core\Services\TrustScoreService;
    use BCC\Trust\Core\Services\VotingPoints;
    use BCC\Trust\Core\ValueObjects\PageScore;
    use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

    /** Vouches of the members somebody new has vouched for. Everybody else is not listed. */
    final class StoredVouchesRepository extends AttestationRepository
    {
        /** @var array<int, list<object>> member id => the rows that count */
        public array $withoutNewGivers = [];

        /** @var list<array{list<int>, string}> member ids and join-date limit of every read */
        public array $asked = [];

        public bool $fail = false;

        public function listActiveWithoutNewGivers(array $memberIds, string $joinedBy): array
        {
            $this->asked[] = [$memberIds, $joinedBy];
            if ($this->fail) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'simulated');
            }
            return array_intersect_key($this->withoutNewGivers, array_flip($memberIds));
        }
    }

    final class StoredTiersRepository extends ReputationRepository
    {
        /** @var array<int, string>|null null = could not be read */
        public ?array $tiers = [];

        public function __construct()
        {
        }

        public function getTiersForUsersOrUnknown(array $userIds): ?array
        {
            return $this->tiers === null ? null : array_intersect_key($this->tiers, array_flip($userIds));
        }
    }

    /** Score rows by member. A member without one has no score row. */
    final class StoredPointsRepository extends ScoreRepository
    {
        public const PARTS = ['positive_score', 'negative_score', 'attestation_bonus', 'penalty_adjustment', 'contribution_bonus'];

        /** On every row, and never a point. */
        private const WALLET_POINTS = 20.0;

        /** @var array<int, array<string, float>> user id => stored parts */
        public array $parts = [];

        /** What a member not listed in $parts got from vouches; null = no row. */
        public ?float $everyoneElse = null;

        public bool $fail = false;

        /** Added to every stored total, so that it no longer matches its parts. */
        public float $totalIsOffBy = 0.0;

        /** @var list<list<int>> the page ids of every read for several members */
        public array $batches = [];

        public int $singleReads = 0;

        public readonly StoredVouchesRepository $vouches;

        public readonly StoredTiersRepository $tiers;

        public function __construct()
        {
            $this->vouches = new StoredVouchesRepository();
            $this->tiers   = new StoredTiersRepository();
        }

        /** Everybody has enough, for suites about something else. */
        public static function enoughForAll(): self
        {
            $scores               = new self();
            $scores->everyoneElse = 5.0;
            return $scores;
        }

        public function points(): VotingPoints
        {
            $synthesis = (new \ReflectionClass(AttestationScoreSynthesis::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty($synthesis, 'attestationRepo'))->setValue($synthesis, $this->vouches);
            (new \ReflectionProperty($synthesis, 'reputationRepo'))->setValue($synthesis, $this->tiers);

            return new VotingPoints($this, $synthesis);
        }

        public function getByPageIdOrFail(int $pageId, ?int $categoryId = null): ?PageScore
        {
            $this->singleReads++;
            $this->failIfAsked(__FUNCTION__);
            \PHPUnit\Framework\Assert::assertSame(0, $categoryId, 'a member\'s own score is category 0');

            $row = $this->row($pageId);
            if ($row === null) {
                return null;
            }
            $total = TrustScoreService::compute(
                (float) $row['positive_score'],
                (float) $row['negative_score'],
                self::WALLET_POINTS,
                (float) $row['contribution_bonus'],
                (float) $row['penalty_adjustment'],
                (float) $row['attestation_bonus']
            );
            return PageScore::fromDatabaseRow((object) ($row + [
                'category_id' => '0', 'page_owner_id' => '1', 'total_score' => (string) ($total + $this->totalIsOffBy),
                'onchain_bonus' => (string) self::WALLET_POINTS,
                'vote_count' => '0', 'unique_voters' => '0', 'confidence_score' => '0', 'reputation_tier' => 'neutral',
                'endorsement_count' => '0', 'last_vote_at' => null, 'last_calculated_at' => '2026-01-01 00:00:00',
                'fraud_metadata' => null, 'recalculate_required' => '0', 'recalc_failures' => '0',
            ]));
        }

        public function earnedPartsOrFail(array $pageIds): array
        {
            $this->batches[] = $pageIds;
            $this->failIfAsked(__FUNCTION__);

            $rows = [];
            foreach ($pageIds as $pageId) {
                $row = $this->row($pageId);
                if ($row !== null) {
                    $rows[$pageId] = (object) $row;
                }
            }
            return $rows;
        }

        /** @return array<string, string>|null as the driver returns it: strings */
        private function row(int $pageId): ?array
        {
            $parts = $this->parts[MemberSelfPageService::ownerOfSelfPage($pageId)]
                ?? ($this->everyoneElse === null ? null : ['attestation_bonus' => $this->everyoneElse]);
            if ($parts === null) {
                return null;
            }
            $row = ['page_id' => (string) $pageId];
            foreach (self::PARTS as $part) {
                $row[$part] = (string) ($parts[$part] ?? 0.0);
            }
            return $row;
        }

        private function failIfAsked(string $method): void
        {
            if ($this->fail) {
                throw new RepositoryReadFailure(self::class, $method, 'simulated');
            }
        }
    }
}
