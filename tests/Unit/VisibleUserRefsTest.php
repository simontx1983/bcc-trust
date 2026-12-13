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
            \VisibleRefsWorld::$basicUsers[$id] = ['user_id' => $id, 'user_login' => 'private-login', 'handle' => 'member-' . $id,
                'display_name' => 'Safe name', 'email' => 'private@example.invalid'];
        }
    }

    public function testRealBatchAdmitsBeforePrimingAndMapsOnlyFourNamedFields(): void
    {
        $out = MemberSummaryPrefetcher::visibleUserRefs([51, 53, 52, 51], 41);
        self::assertSame([51, 52], array_keys($out));
        self::assertSame(['user_id' => 51, 'handle' => 'member-51', 'display_name' => 'Safe name', 'avatar_url' => null], $out[51]);
        self::assertSame([['basic_rows', [51, 52]], ['privacy_prime', [51, 52]], ['cached_avatars', [51, 52]]], \VisibleRefsWorld::$calls);
        self::assertCount(1, $GLOBALS['__bcc_fv']['constructed']);
        self::assertTrue($GLOBALS['__bcc_fv']['constructed'][0]['args'][PrivacySettings::ARG_IGNORE_SEARCH_OPTOUT]);
        self::assertSame('', $GLOBALS['__bcc_fv']['constructed'][0]['search']);
        foreach (\VisibleRefsWorld::$calls as $call) { self::assertNotContains(53, $call[1], 'a hidden actor is never primed or summarized'); }
    }

    public function testSharedWrongViewerInvalidAndOverBoundInputsPerformNoPersonalReads(): void
    {
        foreach ([[[51], 0], [[51], 42], [[0], 41], [['51'], 41], [range(1, 101), 41], [array_fill(0, 101, 51), 41]] as [$ids, $viewer]) {
            self::assertSame([], MemberSummaryPrefetcher::visibleUserRefs($ids, $viewer));
        }
        self::assertSame([], \VisibleRefsWorld::$calls);
        self::assertSame([], $GLOBALS['__bcc_fv']['constructed']);
    }

    public function testMissingBasicRowsNeverFallBackOrInventReferences(): void
    {
        \VisibleRefsWorld::$basicUsers = [];
        self::assertSame([], MemberSummaryPrefetcher::visibleUserRefs([51, 52], 41));
        self::assertSame([], array_values(array_filter(\VisibleRefsWorld::$calls, static fn(array $call): bool => $call[0] === 'summary')));
    }

    public function testUnreadableBasicRowsAndPrivacyPrimeNeverRetryOrPartiallyExposeNames(): void
    {
        \VisibleRefsWorld::$basicUnavailable = true;
        self::assertSame([], MemberSummaryPrefetcher::visibleUserRefs([51, 52], 41));
        self::assertSame([['basic_rows', [51, 52]]], \VisibleRefsWorld::$calls);
        \VisibleRefsWorld::$basicUnavailable = false;
        \VisibleRefsWorld::$primeFails = true;
        self::assertSame([], MemberSummaryPrefetcher::visibleUserRefs([51, 52], 41));
        self::assertNotContains('cached_avatars', array_column(\VisibleRefsWorld::$calls, 0));
    }

    public function testOptionalCacheFailureKeepsAdmittedIdentityWithNullAvatar(): void
    {
        \VisibleRefsWorld::$avatarFails = true;
        $out = MemberSummaryPrefetcher::visibleUserRefs([51], 41);
        self::assertSame(['user_id' => 51, 'handle' => 'member-51', 'display_name' => 'Safe name', 'avatar_url' => null], $out[51]);
        self::assertSame(['basic_rows', 'privacy_prime', 'cached_avatars'], array_column(\VisibleRefsWorld::$calls, 0));
    }

    public function testCanonicalNamePrivacyAndLoginFallbackStillApply(): void
    {
        \VisibleRefsWorld::$hiddenNames[51] = true;
        \VisibleRefsWorld::$basicUsers[52]['display_name'] = 'u_retired-handle';
        \VisibleRefsWorld::$basicUsers[52]['handle'] = null;
        \VisibleRefsWorld::$avatars[51] = 'https://images.example.test/avatar.jpg';
        $out = MemberSummaryPrefetcher::visibleUserRefs([51, 52], 41);
        self::assertSame('@member-51', $out[51]['display_name']);
        self::assertSame('member-52', $out[52]['handle']);
        self::assertSame('member-52', $out[52]['display_name']);
        self::assertSame('https://images.example.test/avatar.jpg', $out[51]['avatar_url']);
    }

    public function testMaximumBatchUsesOneCallPerExistingProducerAndOnePrivacyDecision(): void
    {
        $ids = range(101, 200);
        $GLOBALS['__bcc_fv']['visible'] = array_fill_keys($ids, true);
        foreach ($ids as $id) { \VisibleRefsWorld::$basicUsers[$id] = ['user_id' => $id, 'user_login' => 'private', 'handle' => 'member-' . $id, 'display_name' => 'Safe name']; }
        self::assertCount(100, MemberSummaryPrefetcher::visibleUserRefs($ids, 41));
        $counts = array_count_values(array_column(\VisibleRefsWorld::$calls, 0));
        self::assertSame(['basic_rows' => 1, 'privacy_prime' => 1, 'cached_avatars' => 1], $counts);
        foreach ($counts as $producer => $count) { self::assertSame(1, $count, $producer); }
        self::assertCount(1, $GLOBALS['__bcc_fv']['constructed']);
    }

    public function testTheActualViewerKeepsTheirOwnNameUnderTheSamePrivacyPolicy(): void
    {
        $GLOBALS['__bcc_fv']['visible'][41] = true;
        \VisibleRefsWorld::$hiddenNames[41] = true;
        \VisibleRefsWorld::$basicUsers[41] = ['user_id' => 41, 'user_login' => 'private', 'handle' => 'my-handle', 'display_name' => 'My name'];
        $out = MemberSummaryPrefetcher::visibleUserRefs([41], 41);
        self::assertSame('My name', $out[41]['display_name']);
    }
}
