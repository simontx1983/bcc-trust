<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\MemberSummaryPrefetcher;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Services\ValidatorPublicTeamView;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real roster composition and canonical ProfileAccess, with driven reads. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorPublicTeamViewTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-public-team-view-stubs.php';
        require_once __DIR__ . '/../Stubs/filter-visible-stubs.php';
        $GLOBALS['__bcc_fv_viewer'] = 711;
        $GLOBALS['__bcc_fv'] = ['visible' => [712 => true, 713 => true, 714 => true], 'admin' => false, 'constructed' => []];
        foreach ([712, 713, 714, 715] as $id) {
            Plugin::$summaries[$id] = ['id' => $id, 'handle' => 'team-' . $id, 'display_name' => 'Team fixture', 'avatar_url' => '',
                'joined_at' => 'private fixture', 'user_login' => 'private fixture', 'wallets' => ['private fixture']];
        }
    }

    /** @return array<string,mixed> */
    private static function member(int $id, string $status = 'active', bool $shown = true, bool $staff = false): array
    {
        return ['user_id' => $id, 'role' => 'representative', 'status' => $status, 'show_publicly' => $shown, 'added_by_staff' => $staff];
    }

    public function testOnlyActiveOptedInVisibleMembersReachThePublicNamedShape(): void
    {
        ClaimRepository::$members = [self::member(712), self::member(713, 'active', true, true), self::member(714, 'active', false), self::member(715)];
        $rows = ValidatorPublicTeamView::forPage(710, 711);
        self::assertCount(2, $rows);
        self::assertSame(['user' => ['user_id' => 712, 'handle' => 'team-712', 'display_name' => 'Team fixture', 'avatar_url' => null], 'role' => 'representative', 'label' => 'team'], $rows[0]);
        self::assertSame('staff', $rows[1]['label']);
        self::assertSame([[712, 713]], MemberSummaryPrefetcher::$calls, 'one summary batch only for admitted users');
        self::assertCount(1, $GLOBALS['__bcc_fv']['constructed'], 'the existing profile policy runs once');
        self::assertSame([712, 713, 715], $GLOBALS['__bcc_fv']['constructed'][0]['args']['include']);
        self::assertStringNotContainsString('private fixture', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function testAnInviteAndAHiddenProfileNeverCreateAPublicRosterEntry(): void
    {
        ClaimRepository::$members = [self::member(712, 'invited'), self::member(715)];
        self::assertSame([], ValidatorPublicTeamView::forPage(710, 711));
        self::assertSame([], MemberSummaryPrefetcher::$calls);
    }

    public function testUnknownOrOverflowIsOmittedRatherThanReportedAsAnEmptyRoster(): void
    {
        ClaimRepository::$unavailable = true;
        self::assertNull(ValidatorPublicTeamView::forPage(710, 711));
        ClaimRepository::$unavailable = false;
        ClaimRepository::$members = array_map(static fn (int $id): array => self::member($id), range(1000, 1050));
        self::assertNull(ValidatorPublicTeamView::forPage(710, 711));
        self::assertSame([], $GLOBALS['__bcc_fv']['constructed']);
    }

    public function testAnOffViewerProjectionDoesNotRunTheCurrentViewerPrivacyPolicy(): void
    {
        self::assertNull(ValidatorPublicTeamView::forPage(710, 712));
        self::assertSame(0, ClaimRepository::$calls);
        self::assertSame([], $GLOBALS['__bcc_fv']['constructed']);
    }
}
