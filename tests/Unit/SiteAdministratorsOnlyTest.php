<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\ProfileAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Private profiles and lists are open to site administrators only
 * (`manage_options`). One rule for the profile gate, the list filter and the
 * member search, so a listed row always has a profile that opens.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SiteAdministratorsOnlyTest extends TestCase
{
    private const VIEWER  = 5;
    private const PUBLIC  = 61;
    private const MEMBERS = 62;
    private const FRIENDS = 63;
    private const PRIVATE = 64;

    protected function setUp(): void
    {
        $stubs = dirname(__DIR__) . '/Stubs/';
        // First: the friends filter, not the fixed answers of profile-access-stubs.php.
        require_once $stubs . 'accessible-filter-stub.php';
        require_once $stubs . 'filter-visible-stubs.php';
        require_once $stubs . 'profile-access-stubs.php';
        require_once $stubs . 'listing-privacy-stubs.php';
        $GLOBALS['__bcc_friends_of_viewer'] = [];
    }

    /** @return iterable<string, array{int, bool, bool, list<int>}> viewer, site administrator, PeepSo's answer, profiles that open */
    public static function viewers(): iterable
    {
        $everyone = [self::PUBLIC, self::MEMBERS, self::FRIENDS, self::PRIVATE];

        yield 'signed out'           => [0, false, false, [self::PUBLIC]];
        // PeepSo keeps its staff answer for the whole request.
        yield 'signed out, answer kept' => [0, false, true, [self::PUBLIC]];
        yield 'a member'             => [self::VIEWER, false, false, [self::PUBLIC, self::MEMBERS]];
        yield 'a PeepSo role only'   => [self::VIEWER, false, true, [self::PUBLIC, self::MEMBERS]];
        yield 'a site administrator' => [self::VIEWER, true, true, $everyone];
        yield 'a site administrator, answer kept' => [self::VIEWER, true, false, $everyone];
    }

    /** @param list<int> $opens */
    #[DataProvider('viewers')]
    public function testTheProfileGateAndTheListsAgree(int $viewer, bool $siteAdmin, bool $peepSo, array $opens): void
    {
        $this->viewAs($viewer, $siteAdmin, $peepSo);
        $everyone = [self::PUBLIC, self::MEMBERS, self::FRIENDS, self::PRIVATE];

        self::assertSame($opens, array_values(array_filter($everyone, ProfileAccess::canViewProfile(...))));
        self::assertSame($opens, ProfileAccess::filterVisible($everyone));
    }

    /** @param list<int> $opens */
    #[DataProvider('viewers')]
    public function testTheMemberSearchFollowsTheSameRule(int $viewer, bool $siteAdmin, bool $peepSo, array $opens): void
    {
        $this->viewAs($viewer, $siteAdmin, $peepSo);
        $filtered = !in_array(self::PRIVATE, $opens, true);

        $args = PrivacySettings::filterPeepSoSearchArgs(['number' => 10]);
        self::assertSame($filtered, isset($args[PrivacySettings::QV_EXCLUDE_SEARCH_OPTOUT]), 'the search opt-out');

        $query = new \WP_User_Query();
        $query->query_vars = ['_peepso_user_id' => $viewer];
        PrivacySettings::filterPeepSoUserQuery($query);
        self::assertSame($filtered, str_contains($query->query_where, '<> 30'), 'the friends-only level');
        self::assertSame($filtered && $viewer > 0, str_contains($query->query_where, 'peepso_blocks'), 'blocks');
    }

    public function testTheOwnerAndAFriendStillOpenTheProfile(): void
    {
        $this->viewAs(self::VIEWER, false, true);
        $GLOBALS['__bcc_profile_access']['levels'][self::VIEWER] = 40;
        self::assertTrue(ProfileAccess::canViewProfile(self::VIEWER), 'their own');

        $GLOBALS['__bcc_friends_of_viewer'] = [self::FRIENDS, self::PRIVATE];
        self::assertTrue(ProfileAccess::canViewProfile(self::FRIENDS), 'friends only, and they are friends');
        self::assertFalse(ProfileAccess::canViewProfile(self::PRIVATE), 'only me');
    }

    /** The level is read first: a profile whose level can't be read stays closed, also for a site administrator. */
    public function testALevelThatCannotBeReadStaysClosed(): void
    {
        $this->viewAs(self::VIEWER, true, true);
        $GLOBALS['__bcc_profile_access']['levels'][self::PUBLIC] = null;

        self::assertFalse(ProfileAccess::canViewProfile(self::PUBLIC));
        self::assertTrue(ProfileAccess::canViewProfile(self::PRIVATE));
    }

    /** The profile is closed by its level, as it is for any member. */
    public function testAClosedProfileCountsAsClosedByItsLevel(): void
    {
        require_once dirname(__DIR__) . '/Stubs/profile-level-block-wpdb.php';
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/ProbesReads.php');
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/PeepSoBlockRepository.php');
        $GLOBALS['wpdb'] = new \BccProfileLevelBlockWpdb();
        $this->viewAs(self::VIEWER, false, true);

        self::assertSame([self::PRIVATE], ProfileAccess::hiddenOnlyByProfileLevel([self::PUBLIC, self::PRIVATE]));
    }

    private function viewAs(int $viewer, bool $siteAdmin, bool $peepSo): void
    {
        $GLOBALS['__bcc_profile_access'] = [
            'viewer_id' => $viewer,
            'is_admin'  => $siteAdmin,
            'levels'    => [self::PUBLIC => 10, self::MEMBERS => 20, self::FRIENDS => 30, self::PRIVATE => 40],
        ];
        $GLOBALS['__bcc_fv'] = [
            'visible'     => array_filter([self::PUBLIC => true, self::MEMBERS => $viewer > 0]),
            'admin'       => $peepSo,
            'constructed' => [],
        ];
        $GLOBALS['__bcc_fv_viewer'] = $viewer;
    }
}
