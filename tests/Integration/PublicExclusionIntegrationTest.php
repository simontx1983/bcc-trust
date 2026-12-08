<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Trust\Core\Repositories\PublicExclusionRepository;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The not-for-public-surfaces account list, against a real `wp_usermeta`.
 *
 * ⚠⚠ WHY THIS CANNOT BE A UNIT TEST. The property under test is that a read
 * which DID NOT RUN is told apart from one that found nobody. A repository
 * double returns whatever the test hands it, so a unit test would assert its
 * own fixture and pass identically with the distinction removed. Telling the
 * two apart requires a real connection that can really fail, which is what
 * {@see MysqliWpdb}'s fault injection provides.
 *
 * ⭐ BOTH FAULT MODES, because they are genuinely different failures and only
 * one of them is the obvious one:
 *
 *   - `failQueriesMatching` — the query returns false AND sets `last_error`.
 *     A `last_error` check alone would catch this one.
 *   - `failSilentlyMatching` — wpdb's PRE-FLUSH BAILS: false is returned, NO
 *     error is recorded, and the PREVIOUS statement's rows are still sitting
 *     in `last_result`. This is the mode that matters. A reader that trusted
 *     `last_error` would read the previous query's rows as its own answer —
 *     here, it would read some unrelated query's rows as "the accounts to
 *     exclude", which is why the repository goes through `ProbesReads`.
 *
 * What a wrong answer costs: `[]` means "no account is excluded", so the
 * shared, publicly cached hot feed and the signed-out landing page publish
 * exactly the test content staff marked as hidden. That is why every read
 * here answers null and the feed turns null into a 503 rather than a page.
 */
#[CoversClass(PublicExclusionRepository::class)]
#[CoversClass(FeedRankingService::class)]
#[Group('mariadb')]
final class PublicExclusionIntegrationTest extends TestCase
{
    /** Sentinel range: the shared cleanup convention in this suite. */
    private const FLAGGED   = 992101;
    private const FLAGGED_2 = 992102;
    private const ORDINARY  = 992103;

    /** Matches the repository's own read and nothing else in the suite. */
    private const READ = '/meta_key\s*=\s*\'?_bcc_excluded_from_public/';

    protected function setUp(): void
    {
        parent::setUp();
        self::wpdb()->clearFaultInjection();
        $this->deleteFlags();
    }

    protected function tearDown(): void
    {
        self::wpdb()->clearFaultInjection();
        $this->deleteFlags();
        parent::tearDown();
    }

    // ── 1. the happy path, which is also the anti-vacuity control ───────

    /**
     * ⚠ THE CONTROL FOR EVERY FAILURE CASE BELOW. Without it, a repository
     * that returned null unconditionally would pass all of them.
     */
    public function testAFlaggedAccountIsListedAndAnOrdinaryOneIsNot(): void
    {
        $this->flag(self::FLAGGED);
        $this->flag(self::FLAGGED_2);

        $ids = PublicExclusionRepository::excludedAuthorIds();

        self::assertIsArray($ids, 'a working read must not answer null');
        self::assertContains(self::FLAGGED, $ids);
        self::assertContains(self::FLAGGED_2, $ids);
        self::assertNotContains(self::ORDINARY, $ids);

        self::assertTrue(PublicExclusionRepository::isExcluded(self::FLAGGED));
        self::assertFalse(PublicExclusionRepository::isExcluded(self::ORDINARY));
    }

    public function testNobodyFlaggedIsAnEmptyListAndNotNull(): void
    {
        $ids = PublicExclusionRepository::excludedAuthorIds();

        self::assertIsArray($ids, '"nobody is flagged" is [], which is NOT the same as null');
        self::assertNotContains(self::FLAGGED, $ids);
    }

    /**
     * ⚠ Only the exact value counts. A meta row holding anything else is not
     * a flag — otherwise a stray or legacy value would silently hide an
     * account, and un-flagging would depend on which falsy string was
     * written.
     */
    public function testOnlyTheExactOnValueCountsAsFlagged(): void
    {
        foreach (['0', '', 'yes', 'true', '2'] as $value) {
            $this->deleteFlags();
            $this->setFlag(self::FLAGGED, $value);

            $ids = PublicExclusionRepository::excludedAuthorIds();
            self::assertIsArray($ids);
            self::assertNotContains(
                self::FLAGGED,
                $ids,
                "meta_value '{$value}' must not count as flagged"
            );
        }
    }

    // ── 2. a read that did not run ──────────────────────────────────────

    /**
     * ⚠⚠ The headline: null, never `[]`, in BOTH fault modes.
     *
     * @return iterable<string, array{string}>
     */
    public static function faultModeProvider(): iterable
    {
        yield 'error (last_error set)'      => ['error'];
        yield 'silent (pre-flush bail)'     => ['silent'];
    }

    /**
     * @param 'error'|'silent' $mode
     */
    #[DataProvider('faultModeProvider')]
    public function testAnUnreadableListAnswersNull(string $mode): void
    {
        $this->flag(self::FLAGGED);
        // Prime the "previous statement" for the silent mode, so last_result
        // holds rows that are NOT this query's answer.
        self::assertIsArray(PublicExclusionRepository::excludedAuthorIds());

        $wpdb = self::wpdb();
        $this->injectFault($mode);

        $ids = PublicExclusionRepository::excludedAuthorIds();

        self::assertNull($ids, 'an unreadable exclusion list must not read as "nobody is excluded"');
        self::assertGreaterThan(
            0,
            $mode === 'error' ? $wpdb->injectedFailures : $wpdb->silentFailures,
            'the fault never fired — this test would pass vacuously'
        );
    }

    /**
     * ⚠ Recovery is immediate: the next read, with the database healthy
     * again, answers properly.
     *
     * The repository holds no cache at all (see its docblock), so there is
     * nothing to hold a stale null — and this test is what keeps that true.
     * If anyone adds memoisation or an object-cache layer without an
     * invalidation path, a failed read would stick and this fails.
     */
    public function testRecoveryIsImmediateAfterAFailedRead(): void
    {
        $this->flag(self::FLAGGED);
        $this->injectFault('error');
        self::assertNull(PublicExclusionRepository::excludedAuthorIds());

        self::wpdb()->clearFaultInjection();

        $ids = PublicExclusionRepository::excludedAuthorIds();
        self::assertIsArray($ids, 'recovery must not wait for the cache TTL');
        self::assertContains(self::FLAGGED, $ids);
    }

    #[DataProvider('faultModeProvider')]
    public function testIsExcludedIsUnknownRatherThanFalseWhenTheReadFails(string $mode): void
    {
        $this->flag(self::FLAGGED);
        $this->injectFault($mode);

        self::assertNull(
            PublicExclusionRepository::isExcluded(self::FLAGGED),
            'a failed read must not answer "this account is not excluded"'
        );
    }

    // ── 3. the feed refuses rather than publishing ──────────────────────

    /**
     * ⚠⚠ The consequence, at the layer that matters: the hot feed's own
     * exclusion read turns null into a read-failure, which the route answers
     * as 503. The alternative — carrying on with an empty exclusion list —
     * would publish the flagged accounts' posts on the shared public page
     * and then CACHE that page for every reader.
     *
     * Exercised through the private reader on a constructorless instance: it
     * touches the static repository and nothing else, so none of the
     * service's five collaborators is involved.
     */
    #[DataProvider('faultModeProvider')]
    public function testTheHotFeedRefusesWhenTheExclusionListCannotBeRead(string $mode): void
    {
        $this->flag(self::FLAGGED);
        self::assertIsArray(PublicExclusionRepository::excludedAuthorIds());

        $this->injectFault($mode);

        $this->expectException(ActivityReadFailedException::class);
        self::callExcludedAuthorsOrThrow();
    }

    /**
     * ⚠ Anti-vacuity for the test above: with the read working, the same
     * call answers the list instead of throwing. Otherwise a reader that
     * always threw would pass.
     */
    public function testTheHotFeedReaderAnswersTheListWhenTheReadWorks(): void
    {
        $this->flag(self::FLAGGED);

        $ids = self::callExcludedAuthorsOrThrow();

        self::assertContains(self::FLAGGED, $ids);
    }

    // ── 4. the cap is a refusal, not a truncation ───────────────────────

    /**
     * ⚠⚠ Past the cap the read answers NULL rather than the first N ids. A
     * truncated exclusion list is the most dangerous possible answer: it
     * looks like a working list, and the accounts past the cap are published
     * with nothing to show anything went wrong.
     *
     * Flags MAX_EXCLUDED + 1 accounts to prove it. The ids are in the
     * sentinel range and removed in tearDown.
     */
    public function testPastTheCapTheListIsRefusedAndNotTruncated(): void
    {
        $cap  = PublicExclusionRepository::MAX_EXCLUDED;
        $base = 993000;

        for ($i = 0; $i <= $cap; $i++) {
            $this->setFlag($base + $i, PublicExclusionRepository::META_ON);
        }

        try {
            self::assertNull(
                PublicExclusionRepository::excludedAuthorIds(),
                'a list past the cap must be refused, never silently truncated'
            );

            // And one fewer is fine — so the refusal is the cap, not a
            // blanket failure at scale.
            $this->clearFlag($base + $cap);

            $ids = PublicExclusionRepository::excludedAuthorIds();
            self::assertIsArray($ids, 'exactly at the cap must still answer');
            self::assertCount($cap, $ids);
        } finally {
            for ($i = 0; $i <= $cap; $i++) {
                $this->clearFlag($base + $i);
            }
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return list<int> */
    private static function callExcludedAuthorsOrThrow(): array
    {
        $service = (new ReflectionClass(FeedRankingService::class))->newInstanceWithoutConstructor();
        $m       = (new ReflectionClass(FeedRankingService::class))->getMethod('excludedAuthorsOrThrow');
        $m->setAccessible(true);

        /** @var list<int> $ids */
        $ids = $m->invoke($service);

        return $ids;
    }

    private function injectFault(string $mode): void
    {
        $wpdb = self::wpdb();
        if ($mode === 'error') {
            $wpdb->failQueriesMatching = self::READ;
            return;
        }
        $wpdb->failSilentlyMatching = self::READ;
    }

    /**
     * ⚠ The meta rows are written with raw SQL rather than
     * `update_user_meta()`, which this suite's bootstrap does not define —
     * the same DB-backed approach `FoldDiscoveryOptOutIntegrationTest` takes
     * over the same real `wp_usermeta`. It also happens to be the honest
     * fixture here: the repository reads that table directly, so a test that
     * went through WordPress's meta cache would be exercising a layer the
     * code under test never touches.
     */
    private function setFlag(int $userId, string $value): void
    {
        global $wpdb;

        $this->clearFlag($userId);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value) VALUES (%d, %s, %s)",
            $userId,
            PublicExclusionRepository::META_KEY,
            $value
        ));
    }

    private function flag(int $userId): void
    {
        $this->setFlag($userId, PublicExclusionRepository::META_ON);
    }

    private function clearFlag(int $userId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
            $userId,
            PublicExclusionRepository::META_KEY
        ));
    }

    private function deleteFlags(): void
    {
        foreach ([self::FLAGGED, self::FLAGGED_2, self::ORDINARY] as $id) {
            $this->clearFlag($id);
        }
    }

    private static function wpdb(): MysqliWpdb
    {
        /** @var MysqliWpdb $wpdb */
        $wpdb = $GLOBALS['wpdb'];

        return $wpdb;
    }
}
