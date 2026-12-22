<?php
/**
 * The caution/risky list cache's generation, against a real database.
 *
 * ReputationRepository caches the excluding reader's list for five minutes
 * under a generation (CautionListCacheTest pins the reader). Every
 * ScoreRepository write that can change who is on that list must move the
 * generation, or a member who just turned caution or risky would stay in
 * every feed until the entry expired. Pinned here, with the harness's
 * persistent-object-cache switch on:
 *   - each tier writer, and each write that moves or removes a member
 *     self-page row, moves the generation;
 *   - a write to an entity page does not (entity pages are not on the list);
 *   - end to end, a cached list is not served past a tier write;
 *   - reverseVoteDelta() and updateCalculatedScore() now copy the tier onto
 *     user_info, as every other tier writer already did.
 *
 * Sentinel member ids 99081x; other suites' rows may share the tables, so
 * the assertions look at these ids only.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\Services\MemberSelfPageService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ScoreRepository::class)]
#[CoversClass(ReputationRepository::class)]
final class CautionListGenerationIntegrationTest extends TestCase
{
    private const MEMBER = 990811;
    private const OTHER  = 990812;
    /** An entity page id (below MemberSelfPageService::ID_BASE). */
    private const ENTITY = 990813;

    private int $self;
    private ScoreRepository $scores;

    protected function setUp(): void
    {
        parent::setUp();
        // As ScoreCacheGenerationIntegrationTest: a fresh store each test, so
        // no case reads a score another case cached for the same page.
        $GLOBALS['__bcc_test_object_cache']     = [];
        $GLOBALS['__bcc_test_ext_object_cache'] = true;
        $this->self   = MemberSelfPageService::selfPageId(self::MEMBER);
        $this->scores = new ScoreRepository();
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        unset($GLOBALS['__bcc_test_ext_object_cache']);
        $GLOBALS['__bcc_test_object_cache'] = [];
        parent::tearDown();
    }

    // ── which writes move the generation ────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function selfPageWriters(): array
    {
        $writers = [
            'save', 'saveRecalculated', 'applyVoteDeltaUpsert', 'reverseAndReapplyDelta',
            'reverseVoteDelta', 'applyContributionBonus', 'applyAttestationBonus', 'applyPenalty',
            'seedSelfPageFromReputation', 'applyBonusColumn', 'refreshTier', 'updateCalculatedScore',
            'updateOwner', 'releaseOwner', 'delete', 'deleteSelfPage',
        ];

        return array_combine($writers, array_map(static fn (string $w): array => [$w], $writers));
    }

    #[DataProvider('selfPageWriters')]
    public function testAWriteToAMemberSelfPageMovesTheGeneration(string $writer): void
    {
        $this->seedRow($this->self, self::MEMBER, self::rowFor($writer));
        $before = ReputationRepository::cautionListGeneration();

        $this->write($writer, $this->self);

        self::assertGreaterThan($before, ReputationRepository::cautionListGeneration());
    }

    /** @return array<string, array{0: string}> */
    public static function entityPageWriters(): array
    {
        $writers = ['applyPenalty', 'refreshTier', 'updateCalculatedScore', 'updateOwner', 'releaseOwner', 'delete'];

        return array_combine($writers, array_map(static fn (string $w): array => [$w], $writers));
    }

    #[DataProvider('entityPageWriters')]
    public function testAWriteToAnEntityPageLeavesTheGenerationAlone(string $writer): void
    {
        $this->seedRow(self::ENTITY, self::MEMBER);
        $before = ReputationRepository::cautionListGeneration();

        $this->write($writer, self::ENTITY);

        self::assertSame($before, ReputationRepository::cautionListGeneration());
    }

    // ── end to end ──────────────────────────────────────────────────────

    public function testACachedListIsNotServedPastATierWrite(): void
    {
        global $wpdb;
        $this->seedRow($this->self, self::MEMBER);
        $repo = new ReputationRepository();
        self::assertNotContains(self::MEMBER, $repo->getCautionAndRiskyUserIdsForExclusion(), 'neutral: not on the list');

        // A change made around ScoreRepository is not seen: the list is cached.
        self::assertNotFalse($wpdb->update(
            $wpdb->prefix . 'bcc_trust_page_scores',
            ['total_score' => 10.0, 'reputation_tier' => 'risky'],
            ['page_id' => $this->self, 'category_id' => 0]
        ), $wpdb->last_error);
        self::assertNotContains(self::MEMBER, $repo->getCautionAndRiskyUserIdsForExclusion(), 'served from the cache');

        // The same tier through ScoreRepository moves the generation.
        $this->scores->updateCalculatedScore($this->self, ['total_score' => 10.0, 'reputation_tier' => 'risky']);

        self::assertContains(self::MEMBER, $repo->getCautionAndRiskyUserIdsForExclusion());
    }

    // ── the user_info mirror (a behaviour change) ───────────────────────

    /** @return array<string, array{0: string}> */
    public static function newlyMirroredWriters(): array
    {
        return [
            'reverseVoteDelta'      => ['reverseVoteDelta'],
            'updateCalculatedScore' => ['updateCalculatedScore'],
        ];
    }

    #[DataProvider('newlyMirroredWriters')]
    public function testTheWrittenTierIsCopiedOntoUserInfo(string $writer): void
    {
        // A score low enough that recomputing it makes the member risky.
        $this->seedRow($this->self, self::MEMBER, ['negative_score' => 200.0] + self::rowFor($writer));
        $this->seedUserInfo('neutral');

        $this->write($writer, $this->self);

        $tier = $this->scoreTier();
        self::assertSame('risky', $tier, 'precondition: the write changed the tier');
        self::assertSame($tier, $this->userInfoTier());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** One real ScoreRepository write that reaches its after-write step on a seeded row. */
    private function write(string $writer, int $pageId): void
    {
        $s = $this->scores;
        match ($writer) {
            'save'                       => TransactionManager::run(fn () => $s->save($this->score($pageId))),
            'saveRecalculated'           => $s->saveRecalculated($this->score($pageId), 0),
            'applyVoteDeltaUpsert'       => $s->applyVoteDeltaUpsert($pageId, 0, self::MEMBER, 1.0, false, true),
            'reverseAndReapplyDelta'     => $s->reverseAndReapplyDelta($pageId, 0, 1.0, true, 1.0, false),
            'reverseVoteDelta'           => $s->reverseVoteDelta($pageId, 0, 1.0, true),
            'applyContributionBonus'     => $s->applyContributionBonus($pageId, 2.0),
            'applyAttestationBonus'      => $s->applyAttestationBonus($pageId, 2.0),
            'applyPenalty'               => $s->applyPenalty($pageId, -5.0),
            'seedSelfPageFromReputation' => self::assertTrue($s->seedSelfPageFromReputation(self::MEMBER, 20.0), 'precondition: seeded'),
            'applyBonusColumn'           => self::assertTrue($s->applyBonusColumn($pageId, 'onchain_bonus', 3.0), 'precondition: written'),
            'refreshTier'                => self::assertTrue($s->refreshTier($pageId), 'precondition: refreshed'),
            'updateCalculatedScore'      => $s->updateCalculatedScore($pageId, ['total_score' => 20.0, 'reputation_tier' => 'risky']),
            'updateOwner'                => $s->updateOwner($pageId, self::OTHER),
            'releaseOwner'               => self::assertSame(1, $s->releaseOwner($pageId, self::MEMBER, 0), 'precondition: moved'),
            'delete'                     => $s->delete($pageId),
            'deleteSelfPage'             => $s->deleteSelfPage($pageId),
            default                      => self::fail('no case for writer ' . $writer),
        };
    }

    private function score(int $pageId): \BCC\Trust\Core\ValueObjects\PageScore
    {
        $score = $this->scores->getByPageId($pageId, 0);
        self::assertNotNull($score, 'precondition: the seeded row reads back');

        return $score;
    }

    /**
     * The row as $writer meets it in use: a vote is only reversed after one
     * was counted. (vote_count and unique_voters are UNSIGNED, so reversing
     * a vote on a row that counted none is out of range under any SQL mode;
     * seedSelfPageFromReputation needs the row it guards for, with no votes.)
     *
     * @return array<string, float|int>
     */
    private static function rowFor(string $writer): array
    {
        return $writer === 'reverseVoteDelta'
            ? ['vote_count' => 1, 'unique_voters' => 1, 'positive_score' => 1.0]
            : [];
    }

    /** @param array<string, float|int|string> $extra */
    private function seedRow(int $pageId, int $owner, array $extra = []): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_page_scores', $extra + [
            'page_id'            => $pageId,
            'category_id'        => 0,
            'page_owner_id'      => $owner,
            // In the past, so a writer that only re-stamps it still changes the row.
            'last_calculated_at' => '2020-01-01 00:00:00',
            // Set, so save() (which writes every field through prepare()) never
            // writes '' into a DATETIME: the CI MySQL job runs strict SQL mode.
            'last_vote_at'       => '2020-01-01 00:00:00',
        ]), $wpdb->last_error);
    }

    private function seedUserInfo(string $tier): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_user_info', [
            'user_id'         => self::MEMBER,
            'user_login'      => 'b5a' . self::MEMBER,
            'user_email'      => 'b5a' . self::MEMBER . '@example.test',
            'display_name'    => 'B5a',
            'reputation_tier' => $tier,
        ]), $wpdb->last_error);
    }

    private function scoreTier(): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT reputation_tier FROM `{$wpdb->prefix}bcc_trust_page_scores` WHERE page_id = %d AND category_id = 0",
            $this->self
        ));
    }

    private function userInfoTier(): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT reputation_tier FROM `{$wpdb->prefix}bcc_trust_user_info` WHERE user_id = %d",
            self::MEMBER
        ));
    }

    private function purge(): void
    {
        global $wpdb;
        foreach ([$this->self, self::ENTITY] as $pageId) {
            $wpdb->delete($wpdb->prefix . 'bcc_trust_page_scores', ['page_id' => $pageId]);
        }
        $wpdb->delete($wpdb->prefix . 'bcc_trust_user_info', ['user_id' => self::MEMBER]);
        delete_option(ReputationRepository::CAUTION_LAST_GOOD_OPTION);
    }
}
