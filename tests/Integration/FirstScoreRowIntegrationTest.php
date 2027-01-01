<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Application\ScoreContributorService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\Services\AttestationScoreSynthesis;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\Vote\VoteWeightCalculator;
use BCC\Trust\Core\Services\Vote\VoteWriter;
use BCC\Trust\Core\ValueObjects\PageScore;
use BCC\Trust\Core\ValueObjects\VoteWeight;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Rank\Support\RankScoringConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * The first review, bonus or vouch of a page somebody owns creates its score
 * row, whatever the shared cache answered a moment ago. A page nobody owns
 * gets no row.
 *
 * Every "request" is a new repository on the shared cache; "no row" is stored
 * there by the first look, as on a site with a persistent object cache.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ScoreRepository::class)]
#[CoversClass(AttestationScoreSynthesis::class)]
final class FirstScoreRowIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const PAGE   = 986701;
    private const NOBODY = 986702;
    private const OWNER  = 986711;
    private const FIRST  = 986712;
    private const SECOND = 986713;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/claim-bonus-stubs.php';
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void {}');
        }
        if (!function_exists('get_post_field')) {
            eval('function get_post_field(string $field, $post = null) { return "2026-01-01 00:00:00"; }');
        }
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', TableRegistry::trustAttestations())) !== TableRegistry::trustAttestations()) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-trust-attestations.php';
            bcc_trust_create_trust_attestations_table();
        }
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        DisputeRepository::install(); // A review asks for disputes about it.
        $this->purge();

        $GLOBALS['__bcc_test_object_cache']     = [];
        $GLOBALS['__bcc_test_ext_object_cache'] = true;
        (new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache'))
            ->setValue(null, [self::PAGE => [self::OWNER], self::NOBODY => []]);

        // Somebody looked at both pages before: "no row" is remembered.
        foreach ([self::PAGE, self::NOBODY] as $pageId) {
            self::assertNull((new ScoreRepository())->getByPageId($pageId));
            self::assertNull((new ScoreRepository())->getByPageId($pageId, 0));
        }
        self::assertContains('null', $GLOBALS['__bcc_test_object_cache']['bcc_trust_scores'], 'precondition: remembered');
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $GLOBALS['wpdb']->query('ROLLBACK');
        unset($GLOBALS['__bcc_test_ext_object_cache']);
        $GLOBALS['__bcc_test_object_cache'] = [];
        $this->purge();
        $this->dropPeepSoUsersTable();
    }

    private function purge(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        foreach ([self::PAGE, self::NOBODY] as $pageId) {
            foreach ([TableRegistry::scores(), TableRegistry::scoreVelocity(), $wpdb->prefix . 'bcc_trust_votes'] as $table) {
                $wpdb->delete($table, ['page_id' => $pageId]);
            }
            $wpdb->delete(TableRegistry::trustAttestations(), ['target_id' => $pageId]);
        }
    }

    private static function review(int $voter): void
    {
        (new VoteWriter(new VoteRepository(), new ScoreRepository(), new UserInfoRepository()))
            ->write($voter, self::PAGE, 0, self::OWNER, 1, new VoteWeight(0.5, 1.0, [], 0.5, 0.5, 'neutral'), true, null);
    }

    private static function vouch(int $targetId, string $targetKind = 'validator_card'): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert(TableRegistry::trustAttestations(), [
            'attestor_user_id' => self::FIRST,
            'target_kind'      => $targetKind,
            'target_id'        => $targetId,
            'kind'             => 'vouch',
            'weight_at_time'   => 1.0,
        ]), $wpdb->last_error);
        $scores = new ScoreRepository();
        (new AttestationScoreSynthesis(new AttestationRepository(), new ReputationRepository(), $scores, new MemberSelfPageService($scores), new VoteWeightCalculator(RankScoringConfig::fromDefaultFile())))
            ->recomputeFor($targetKind, $targetId);
    }

    /** @return object{page_owner_id: string, vote_count: string, positive_score: string, attestation_bonus: string, onchain_bonus: string, endorsement_count: string}|null */
    private static function row(int $pageId): ?object
    {
        $wpdb = $GLOBALS['wpdb'];

        return $wpdb->get_row($wpdb->prepare(
            'SELECT page_owner_id, vote_count, positive_score, attestation_bonus, onchain_bonus, endorsement_count FROM `' . TableRegistry::scores() . '` WHERE page_id = %d',
            $pageId
        ));
    }

    public function testTheFirstReviewIsStoredAlthoughNoRowIsRemembered(): void
    {
        self::review(self::FIRST);

        $row = self::row(self::PAGE);
        self::assertNotNull($row);
        self::assertSame(1, (int) $row->vote_count);
        self::assertSame(self::OWNER, (int) $row->page_owner_id);
    }

    public function testTheNextLookSeesTheNewRow(): void
    {
        (new ScoreRepository())->createIfNotExists(self::PAGE, self::OWNER);

        self::assertNotNull((new ScoreRepository())->getByPageId(self::PAGE));
        self::assertNotNull((new ScoreRepository())->getByPageId(self::PAGE, 0));
    }

    public function testAnExistingRowKeepsWhatIsCachedForIt(): void
    {
        (new ScoreRepository())->createIfNotExists(self::PAGE, self::OWNER);
        $generation = $GLOBALS['__bcc_test_object_cache']['bcc_trust_scores']['score_gen_' . self::PAGE];

        (new ScoreRepository())->createIfNotExists(self::PAGE, self::OWNER);

        self::assertSame($generation, $GLOBALS['__bcc_test_object_cache']['bcc_trust_scores']['score_gen_' . self::PAGE]);
    }

    public function testTwoFirstReviewsAreBothStoredInOneRow(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $attempts = 0;
        // The second request took its view of the table before the first one
        // committed the row. MySQL then ignores the insert; MariaDB 11.8 asks
        // for the transaction to be started again.
        $score = TransactionManager::run(static function () use (&$attempts): PageScore {
            if (++$attempts === 1) {
                self::assertNull(self::row(self::PAGE), 'precondition: the view is taken');
                self::anotherRequestStoresItsFirstReview();
                self::assertNull(self::row(self::PAGE), 'precondition: not in this view');
            }

            return (new ScoreRepository())->createIfNotExists(self::PAGE, self::OWNER);
        });
        self::assertSame(self::PAGE, $score->getPageId());
        self::assertLessThanOrEqual(2, $attempts);

        self::review(self::SECOND);
        self::assertSame(2, (int) (self::row(self::PAGE)->vote_count ?? 0));
    }

    private static function anotherRequestStoresItsFirstReview(): void
    {
        $other = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        $other->query('INSERT INTO `' . TableRegistry::scores() . '` (page_id, category_id, page_owner_id, total_score, vote_count, unique_voters)
            VALUES (' . self::PAGE . ', 0, ' . self::OWNER . ', 50, 1, 1)');
        $other->close();
    }

    public function testAReviewThatLosesADeadlockIsTriedAgain(): void
    {
        $this->loseTheNextInsert();

        self::review(self::FIRST);

        self::assertSame(1, $GLOBALS['wpdb']->injectedFailures, 'precondition: the insert failed once');
        self::assertSame(1, (int) (self::row(self::PAGE)->vote_count ?? 0));
    }

    public function testALostDeadlockIsReportedAlthoughTheRowExists(): void
    {
        (new ScoreRepository())->createIfNotExists(self::PAGE, self::OWNER);
        $this->loseTheNextInsert();

        $this->expectExceptionMessage('Deadlock found when trying to get lock');
        (new ScoreRepository())->createIfNotExists(self::PAGE, self::OWNER);
    }

    private function loseTheNextInsert(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->failQueriesMatching  = '/^\s*INSERT IGNORE INTO `?' . TableRegistry::scores() . '\b/i';
        $wpdb->failQueriesLimit     = 1;
        $wpdb->injectedErrorMessage = 'Deadlock found when trying to get lock; try restarting transaction';
    }

    public function testAVouchForAPageWithoutARowCounts(): void
    {
        self::vouch(self::PAGE);

        $row = self::row(self::PAGE);
        self::assertNotNull($row);
        self::assertSame(self::OWNER, (int) $row->page_owner_id);
        self::assertSame(1, (int) $row->endorsement_count);
        self::assertGreaterThan(0.0, (float) $row->attestation_bonus);
    }

    public function testAVouchChangesNothingElseOnAPageWithARow(): void
    {
        self::review(self::FIRST);
        $before = self::row(self::PAGE);
        self::vouch(self::PAGE);

        $row = self::row(self::PAGE);
        self::assertNotNull($before);
        self::assertNotNull($row);
        self::assertSame($before->positive_score, $row->positive_score);
        self::assertSame($before->vote_count, $row->vote_count);
        self::assertGreaterThan(0.0, (float) $row->attestation_bonus);
    }

    public function testTheFirstBonusIsStored(): void
    {
        self::assertTrue((new ScoreContributorService(new ScoreRepository()))->applyBonus(self::PAGE, 'onchain', 3.0));

        $row = self::row(self::PAGE);
        self::assertNotNull($row);
        self::assertGreaterThan(0.0, (float) $row->onchain_bonus);
    }

    public function testAPageNobodyOwnsNeverGetsARow(): void
    {
        self::vouch(self::NOBODY);
        self::assertNull(self::row(self::NOBODY), 'a vouch');

        self::assertFalse((new ScoreContributorService(new ScoreRepository()))->applyBonus(self::NOBODY, 'onchain', 3.0));
        self::assertNull(self::row(self::NOBODY), 'a bonus');

        $this->expectExceptionMessage('No owner ID found');
        (new ScoreRepository())->createIfNotExists(self::NOBODY);
    }

    public function testAReleasedPageKeepsItsRowWithoutAnOwner(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert(TableRegistry::scores(), ['page_id' => self::NOBODY, 'category_id' => 0, 'page_owner_id' => 0, 'total_score' => 50]), $wpdb->last_error);

        self::vouch(self::NOBODY);

        self::assertSame('1', (string) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `' . TableRegistry::scores() . '` WHERE page_id = %d', self::NOBODY)));
        self::assertSame(0, (int) (self::row(self::NOBODY)->page_owner_id ?? -1));
    }

    public function testAVouchForAMemberUsesTheirOwnRowOnly(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $self = MemberSelfPageService::selfPageId(self::OWNER);
        $wpdb->delete(TableRegistry::scores(), ['page_id' => $self]);
        $before = (int) $wpdb->get_var('SELECT COUNT(*) FROM `' . TableRegistry::scores() . '`');

        self::vouch(self::OWNER, 'user_profile');

        self::assertSame($before + 1, (int) $wpdb->get_var('SELECT COUNT(*) FROM `' . TableRegistry::scores() . '`'));
        self::assertSame(self::OWNER, (int) (self::row($self)->page_owner_id ?? 0));
        self::assertNull(self::row(self::PAGE), 'not the page they own');
        $wpdb->delete(TableRegistry::scores(), ['page_id' => $self]);
        $wpdb->delete(TableRegistry::trustAttestations(), ['target_id' => self::OWNER]);
    }
}
