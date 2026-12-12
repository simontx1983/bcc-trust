<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\MemberSummaryPrefetcher;
use BCC\Trust\Core\Support\PrivacySettings;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class VisibleUserRefsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/visible-user-refs-stubs.php';
        require_once __DIR__ . '/../Stubs/filter-visible-stubs.php';
        $GLOBALS['__bcc_fv_viewer'] = 41;
        $GLOBALS['__bcc_fv'] = ['visible' => [51 => true, 52 => true], 'admin' => false, 'constructed' => []];
        foreach ([51, 52] as $id) {
            \VisibleRefsWorld::$summaries[$id] = ['id' => $id, 'handle' => 'member-' . $id, 'display_name' => 'Safe name', 'avatar_url' => '',
                'email' => 'private@example.invalid', 'wallets' => ['private'], 'joined_at' => 'private', 'rank' => 77];
        }
    }

    public function testRealBatchAdmitsBeforePrimingAndMapsOnlyFourNamedFields(): void
    {
        $out = MemberSummaryPrefetcher::visibleUserRefs([51, 53, 52, 51], 41);
        self::assertSame([51, 52], array_keys($out));
        self::assertSame(['user_id' => 51, 'handle' => 'member-51', 'display_name' => 'Safe name', 'avatar_url' => null], $out[51]);
        self::assertSame([['cache_users', [51, 52]]], array_values(array_filter(\VisibleRefsWorld::$calls, static fn(array $call): bool => $call[0] === 'cache_users')));
        self::assertCount(1, $GLOBALS['__bcc_fv']['constructed']);
        self::assertTrue($GLOBALS['__bcc_fv']['constructed'][0]['args'][PrivacySettings::ARG_IGNORE_SEARCH_OPTOUT]);
        self::assertSame('', $GLOBALS['__bcc_fv']['constructed'][0]['search']);
        foreach (\VisibleRefsWorld::$calls as $call) { self::assertNotContains(53, $call[1], 'a hidden actor is never primed or summarized'); }
    }

    public function testSharedWrongViewerInvalidAndOverBoundInputsPerformNoPersonalReads(): void
    {
        foreach ([[[51], 0], [[51], 42], [[0], 41], [['51'], 41], [range(1, 101), 41]] as [$ids, $viewer]) {
            self::assertSame([], MemberSummaryPrefetcher::visibleUserRefs($ids, $viewer));
        }
        self::assertSame([], \VisibleRefsWorld::$calls);
        self::assertSame([], $GLOBALS['__bcc_fv']['constructed']);
    }

    public function testMissingPrimedFactsAndUnreadableSummariesNeverFallBackOrInventReferences(): void
    {
        \VisibleRefsWorld::$missingUsers[51] = true;
        \VisibleRefsWorld::$missingStates[52] = true;
        self::assertSame([], MemberSummaryPrefetcher::visibleUserRefs([51, 52], 41));
        self::assertSame([], array_values(array_filter(\VisibleRefsWorld::$calls, static fn(array $call): bool => $call[0] === 'summary')));
    }

    public function testAFailedPrimeOrSummaryKeepsReferencesOptionalAndDoesNotRetry(): void
    {
        \VisibleRefsWorld::$primeFails = true;
        self::assertSame([], MemberSummaryPrefetcher::visibleUserRefs([51, 52], 41));
        \VisibleRefsWorld::$primeFails = false;
        \VisibleRefsWorld::$failedSummaries[51] = true;
        \VisibleRefsWorld::$summaries[52]['id'] = 999;
        self::assertSame([], MemberSummaryPrefetcher::visibleUserRefs([51, 52], 41));
        self::assertCount(2, array_filter(\VisibleRefsWorld::$calls, static fn(array $call): bool => $call[0] === 'summary'));
    }

    public function testMaximumBatchUsesOneCallPerExistingProducerAndOnePrivacyDecision(): void
    {
        $ids = range(101, 200);
        $GLOBALS['__bcc_fv']['visible'] = array_fill_keys($ids, true);
        foreach ($ids as $id) { \VisibleRefsWorld::$summaries[$id] = ['id' => $id, 'handle' => 'member-' . $id, 'display_name' => 'Safe name', 'avatar_url' => '']; }
        self::assertCount(100, MemberSummaryPrefetcher::visibleUserRefs($ids, 41));
        $counts = array_count_values(array_column(\VisibleRefsWorld::$calls, 0));
        self::assertSame(100, $counts['summary']);
        unset($counts['summary']);
        foreach ($counts as $producer => $count) { self::assertSame(1, $count, $producer); }
        self::assertCount(1, $GLOBALS['__bcc_fv']['constructed']);
    }
}
