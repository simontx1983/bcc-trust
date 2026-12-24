<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\HelpfulMarkRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The helpful marks of a page, read in one statement: the same numbers the
 * single reads give, and null, never zeros, when the statement did not run.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(HelpfulMarkRepository::class)]
final class HelpfulMarkRepositoryIntegrationTest extends TestCase
{
    private const VIEWER = 1;

    protected function setUp(): void
    {
        $GLOBALS['wpdb']->query("TRUNCATE TABLE {$this->table()}");

        $repo = new HelpfulMarkRepository();
        foreach ([[100, self::VIEWER], [100, 2], [100, 3], [200, 2], [300, self::VIEWER], [900, self::VIEWER]] as [$act, $user]) {
            self::assertGreaterThan(0, $repo->addMark($act, $user));
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $GLOBALS['wpdb']->query("TRUNCATE TABLE {$this->table()}");
    }

    public function testEveryIdAskedAboutGetsItsCountAndTheViewersOwnMark(): void
    {
        $states = (new HelpfulMarkRepository())->statesByActIds([100, 200, 300, 400], self::VIEWER);

        self::assertSame([
            100 => ['helpful_count' => 3, 'viewer_has_marked' => true],
            200 => ['helpful_count' => 1, 'viewer_has_marked' => false],
            300 => ['helpful_count' => 1, 'viewer_has_marked' => true],
            400 => ['helpful_count' => 0, 'viewer_has_marked' => false],
        ], $states);
    }

    public function testItAgreesWithTheSingleReadsTheButtonAnswersWith(): void
    {
        $repo = new HelpfulMarkRepository();
        $ids  = [100, 200, 300, 400, 900];

        foreach ([self::VIEWER, 2, 9] as $viewer) {
            $single = [];
            foreach ($ids as $id) {
                $single[$id] = ['helpful_count' => $repo->countForActivity($id), 'viewer_has_marked' => $repo->viewerHasMarked($id, $viewer)];
            }
            self::assertSame($single, $repo->statesByActIds($ids, $viewer), "viewer {$viewer}");
        }
    }

    public function testSignedOutNobodyHasMarked(): void
    {
        self::assertSame(
            [100 => ['helpful_count' => 3, 'viewer_has_marked' => false]],
            (new HelpfulMarkRepository())->statesByActIds([100], 0)
        );
    }

    public function testAPageCostsOneStatementAndNoIdsCostNone(): void
    {
        global $wpdb;
        $repo = new HelpfulMarkRepository();

        $wpdb->resetQueryCount();
        self::assertSame([], $repo->statesByActIds([], self::VIEWER));
        self::assertSame([], $repo->statesByActIds([0, -5], self::VIEWER));
        self::assertSame(0, $wpdb->queryCount);

        self::assertCount(50, (array) $repo->statesByActIds(range(100, 149), self::VIEWER));
        self::assertSame(1, $wpdb->queryCount);
        self::assertCount(1, (array) $repo->statesByActIds([100, 100, 0], self::VIEWER), 'the same post twice is one entry');
    }

    public function testAReadThatFailsIsNotAZero(): void
    {
        global $wpdb;

        $wpdb->failQueriesMatching = '/bcc_trust_helpful_marks/';
        self::assertNull((new HelpfulMarkRepository())->statesByActIds([100], self::VIEWER));
        self::assertSame(1, $wpdb->injectedFailures, 'the fault must actually have fired');
    }

    /** wpdb can give up before the query and leave no error, only the rows of the query before. */
    public function testAReadThatNeverRanIsNotAZeroEither(): void
    {
        global $wpdb;
        $wpdb->get_results("SELECT 100 AS act_id, 77 AS total, 1 AS mine");

        $wpdb->failSilentlyMatching = '/bcc_trust_helpful_marks/';
        self::assertNull((new HelpfulMarkRepository())->statesByActIds([100], self::VIEWER));
    }

    private function table(): string
    {
        return $GLOBALS['wpdb']->prefix . 'bcc_trust_helpful_marks';
    }
}
