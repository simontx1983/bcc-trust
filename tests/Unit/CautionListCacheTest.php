<?php
/**
 * The caution/risky excluding reader's list cache:
 * ReputationRepository::getCautionAndRiskyUserIdsForExclusion() with a
 * persistent object cache.
 *
 * Every per-viewer feed, the permalink, the anonymous hot feed and member
 * suggestions read this list, so it is cached for five minutes under a
 * generation that ScoreRepository moves on every tier or owner write. The
 * fail-closed rules of CautionListFailClosedTest still hold, and are pinned
 * again here with the cache on:
 *   - only a successful read is ever stored; a failed read serves the
 *     last-good list (or throws) and stores nothing, so the next request
 *     goes back to the database;
 *   - the generation is read BEFORE the database, so a write that lands
 *     during the read is not hidden behind the entry it produced;
 *   - a list cut at the ceiling records `ceiling_reached` on every request
 *     it serves, as before; the error line is logged on fresh reads only;
 *   - an entry that is not exactly what the reader stores is re-read;
 *   - without a persistent cache nothing is cached or bumped.
 *
 * Which ScoreRepository writes move the generation, on a real database:
 * CautionListGenerationIntegrationTest.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Log\Logger;
use BCC\Core\Observability\DegradationMetrics;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Tests\Stubs\CautionListWpdb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReputationRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CautionListCacheTest extends TestCase
{
    /** "group:key" of a list entry, before its generation. */
    private const LIST_PREFIX = 'bcc_trust:caution_list:exclusion_list:';

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/caution-list-stubs.php';
        require_once __DIR__ . '/../Stubs/caution-list-cache-stubs.php';
        $GLOBALS['__caution_options']       = [];
        $GLOBALS['__caution_option_writes'] = [];
        $GLOBALS['__caution_ext_cache']     = true;
        $GLOBALS['__caution_cache']         = [];
        $GLOBALS['__caution_cache_down']    = false;
        DegradationMetrics::$recorded       = [];
        Logger::$errors                     = [];
        global $wpdb;
        $wpdb = new CautionListWpdb();
        $wpdb->owners = [9, 5, 2];
    }

    // ── a healthy read ──────────────────────────────────────────────────

    public function testAGoodReadIsCachedForFiveMinutesAndServedWithoutAQuery(): void
    {
        self::assertSame([9, 5, 2], (new ReputationRepository())->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(1, $this->db()->queries);

        $key = self::LIST_PREFIX . ReputationRepository::cautionListGeneration();
        self::assertSame([$key], array_keys(self::listEntries()), 'one entry, under the current generation');
        self::assertSame(300, $GLOBALS['__caution_cache'][$key]['ttl']);
        self::assertSame(['ids' => [9, 5, 2], 'ceiling' => false, 'risky_fills' => false], $GLOBALS['__caution_cache'][$key]['v']);

        // The rows change with no write through ScoreRepository: the next
        // request (a new repository) is still served from the entry.
        $this->db()->owners = [7];
        self::assertSame([9, 5, 2], (new ReputationRepository())->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(1, $this->db()->queries, 'no query on a hit');
        self::assertSame([], DegradationMetrics::$recorded, 'a healthy hit records nothing');
    }

    public function testATierWriteSendsTheNextReadToTheDatabase(): void
    {
        $repo = new ReputationRepository();
        $repo->getCautionAndRiskyUserIdsForExclusion();
        $this->db()->owners = [9, 2];

        self::assertSame([9, 5, 2], $repo->getCautionAndRiskyUserIdsForExclusion(), 'cached until a write');

        ReputationRepository::bumpCautionListGeneration();

        self::assertSame([9, 2], $repo->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(2, $this->db()->queries);
    }

    /**
     * A write that lands while the list is being read: the entry that read
     * stores must not be served after the write. It is not, because the
     * generation was read before the database.
     */
    public function testAWriteDuringTheReadIsNotHiddenBehindTheEntryItProduced(): void
    {
        $repo = new ReputationRepository();
        $this->db()->onQuery = static function (): void {
            ReputationRepository::bumpCautionListGeneration();
        };
        self::assertSame([9, 5, 2], $repo->getCautionAndRiskyUserIdsForExclusion(), 'the read saw the rows from before the write');

        $this->db()->onQuery = null;
        $this->db()->owners  = [9, 2];

        self::assertSame([9, 2], $repo->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(2, $this->db()->queries);
    }

    // ── a failed read: never cached ─────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function failures(): array
    {
        return [
            'an error'           => ['failNext'],
            'the silent failure' => ['failSilentNext'],
        ];
    }

    #[DataProvider('failures')]
    public function testAFailedReadServesTheLastGoodListAndStoresNothing(string $failure): void
    {
        $repo = new ReputationRepository();
        $repo->getCautionAndRiskyUserIdsForExclusion(); // the last-good list
        ReputationRepository::bumpCautionListGeneration(); // a tier write

        $this->db()->{$failure} = 1;
        self::assertSame([9, 5, 2], $repo->getCautionAndRiskyUserIdsForExclusion(), 'the last-good list, as without a cache');
        self::assertContains('caution_list:list_read_failed', DegradationMetrics::$recorded);
        self::assertArrayNotHasKey(
            self::LIST_PREFIX . ReputationRepository::cautionListGeneration(),
            $GLOBALS['__caution_cache'],
            'the failed read stored nothing under the current generation'
        );

        $this->db()->owners = [9, 2];
        self::assertSame([9, 2], $repo->getCautionAndRiskyUserIdsForExclusion(), 'the next request reads the database again');
        self::assertSame(3, $this->db()->queries);
    }

    #[DataProvider('failures')]
    public function testWithNoLastGoodListAFailedReadThrowsAndStoresNothing(string $failure): void
    {
        $this->db()->{$failure} = 1;
        try {
            (new ReputationRepository())->getCautionAndRiskyUserIdsForExclusion();
            self::fail('a failed read with no last-good list must throw');
        } catch (RepositoryException) {
            // expected: the caller answers "unavailable"
        }
        self::assertSame([], self::listEntries());

        self::assertSame([9, 5, 2], (new ReputationRepository())->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(2, $this->db()->queries);
    }

    // ── cautionAndRiskyUserIdsOrUnknown: the same list, without the last-good copy ──

    #[DataProvider('failures')]
    public function testUnknownIsSaidInsteadOfServingTheLastGoodList(string $failure): void
    {
        $repo = new ReputationRepository();
        self::assertSame([9, 5, 2], $repo->cautionAndRiskyUserIdsOrUnknown());
        self::assertSame([9, 5, 2], $GLOBALS['__caution_options'][ReputationRepository::CAUTION_LAST_GOOD_OPTION]['ids'], 'a good read is remembered as before');
        ReputationRepository::bumpCautionListGeneration();

        $this->db()->{$failure} = 1;
        self::assertNull($repo->cautionAndRiskyUserIdsOrUnknown());
        self::assertSame(['caution_list:list_read_failed'], DegradationMetrics::$recorded, 'and no last-good list was served');

        self::assertSame([9, 5, 2], $repo->cautionAndRiskyUserIdsOrUnknown(), 'the failure was not cached');
        self::assertSame([9, 5, 2], $repo->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(3, $this->db()->queries, 'one cache for both readers');
    }

    /** A fresh read sees the change another request made, and leaves the cached list as it is. */
    public function testAFreshReadGoesPastTheCachedList(): void
    {
        $repo = new ReputationRepository();
        $repo->getCautionAndRiskyUserIdsForExclusion();
        $cache = $GLOBALS['__caution_cache'];
        $this->db()->owners = [9, 5, 2, 7];

        self::assertSame([9, 5, 2], $repo->cautionAndRiskyUserIdsOrUnknown(), 'the cached list');
        self::assertSame([9, 5, 2, 7], $repo->cautionAndRiskyUserIdsOrUnknown(fresh: true));
        self::assertSame($cache, $GLOBALS['__caution_cache']);
    }

    // ── the ceiling ─────────────────────────────────────────────────────

    /** @return array<string, array{0: bool}> */
    public static function ceilingCuts(): array
    {
        return [
            'caution members past the ceiling' => [false],
            'risky members fill the ceiling'   => [true],
        ];
    }

    #[DataProvider('ceilingCuts')]
    public function testACeilingCutListRecordsTheCeilingOnEveryRequestItServes(bool $riskyFills): void
    {
        $this->db()->owners = range(1, ReputationRepository::CAUTION_LIST_CEILING + 1);
        if ($riskyFills) {
            $this->db()->tiers = array_fill_keys(range(1, ReputationRepository::CAUTION_LIST_CEILING), 'risky');
        }
        $events = $riskyFills
            ? ['caution_list:ceiling_reached', ReputationRepository::RISKY_CEILING_SUBSYSTEM . ':risky_fills_ceiling']
            : ['caution_list:ceiling_reached'];

        $repo = new ReputationRepository();
        self::assertCount(ReputationRepository::CAUTION_LIST_CEILING, $repo->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame($events, DegradationMetrics::$recorded);
        self::assertCount(1, self::ceilingLogs());

        self::assertSame(range(1, ReputationRepository::CAUTION_LIST_CEILING), $repo->getCautionAndRiskyUserIdsForExclusion(), 'the cut list, from the cache');
        self::assertSame(1, $this->db()->queries);
        self::assertSame([...$events, ...$events], DegradationMetrics::$recorded, 'counted per request, as before the cache');
        self::assertCount(1, self::ceilingLogs(), 'the error line on fresh reads only');
    }

    // ── what is trusted from the cache ──────────────────────────────────

    /** @return array<string, array{0: mixed}> */
    public static function malformedEntries(): array
    {
        $ok = ['ceiling' => false, 'risky_fills' => false];

        return [
            'not an array'        => ['9,5,2'],
            'no ids'              => [$ok],
            'null ids'            => [['ids' => null] + $ok],
            'ids not a list'      => [['ids' => '9'] + $ok],
            'a zero id'           => [['ids' => [9, 0]] + $ok],
            'a negative id'       => [['ids' => [9, -5]] + $ok],
            'a word for an id'    => [['ids' => [9, 'five']] + $ok],
            'a float id'          => [['ids' => [9, 5.0]] + $ok],
            'a signed string id'  => [['ids' => [9, '-5']] + $ok],
            'no ceiling flag'     => [['ids' => [9], 'risky_fills' => false]],
            'a ceiling flag of 1' => [['ids' => [9], 'ceiling' => 1, 'risky_fills' => false]],
            'no risky flag'       => [['ids' => [9], 'ceiling' => false]],
            'a risky flag of "1"' => [['ids' => [9], 'ceiling' => false, 'risky_fills' => '1']],
        ];
    }

    #[DataProvider('malformedEntries')]
    public function testAMalformedEntryIsReReadNeverTrusted(mixed $entry): void
    {
        $key = self::LIST_PREFIX . ReputationRepository::cautionListGeneration();
        $GLOBALS['__caution_cache'][$key] = ['v' => $entry, 'ttl' => 300];

        self::assertSame([9, 5, 2], (new ReputationRepository())->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(1, $this->db()->queries);
        self::assertSame(['ids' => [9, 5, 2], 'ceiling' => false, 'risky_fills' => false], $GLOBALS['__caution_cache'][$key]['v'], 'replaced by the fresh read');
    }

    /** A cache that hands back digit strings (a serialiser's choice) is still served. */
    public function testDigitStringIdsAreServedAsIntegers(): void
    {
        $key = self::LIST_PREFIX . ReputationRepository::cautionListGeneration();
        $GLOBALS['__caution_cache'][$key] = ['v' => ['ids' => ['4', '8'], 'ceiling' => false, 'risky_fills' => false], 'ttl' => 300];

        self::assertSame([4, 8], (new ReputationRepository())->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(0, $this->db()->queries);
    }

    // ── no usable cache ─────────────────────────────────────────────────

    public function testWithoutAPersistentObjectCacheNothingIsCachedOrBumped(): void
    {
        $GLOBALS['__caution_ext_cache'] = false;
        $repo = new ReputationRepository();

        $repo->getCautionAndRiskyUserIdsForExclusion();
        $this->db()->owners = [9, 2];
        self::assertSame([9, 2], $repo->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(2, $this->db()->queries);

        ReputationRepository::bumpCautionListGeneration();
        self::assertSame([], $GLOBALS['__caution_cache'], 'no list and no generation key');
    }

    public function testACacheThatRefusesWritesReadsTheDatabaseEveryTime(): void
    {
        $GLOBALS['__caution_cache_down'] = true;
        $repo = new ReputationRepository();

        self::assertSame([9, 5, 2], $repo->getCautionAndRiskyUserIdsForExclusion());
        $this->db()->owners = [9, 2];
        self::assertSame([9, 2], $repo->getCautionAndRiskyUserIdsForExclusion());
        self::assertSame(2, $this->db()->queries);
        self::assertSame([], DegradationMetrics::$recorded);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array<string, array{v: mixed, ttl: int}> the stored list entries, by "group:key" */
    private static function listEntries(): array
    {
        return array_filter(
            $GLOBALS['__caution_cache'],
            static fn (string $k): bool => str_starts_with($k, self::LIST_PREFIX),
            ARRAY_FILTER_USE_KEY
        );
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private static function ceilingLogs(): array
    {
        return array_values(array_filter(Logger::$errors, static fn (array $e): bool => str_contains($e[0], 'ceiling reached')));
    }

    private function db(): CautionListWpdb
    {
        /** @var CautionListWpdb $wpdb */
        global $wpdb;

        return $wpdb;
    }
}
