<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\ProfilePostAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The one rule for posts on other members' profiles: who sees them, who may
 * write. ProfileAccess is the real class; PeepSo's answers are given.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ProfilePostAccess::class)]
final class ProfilePostAccessTest extends TestCase
{
    private const OWNER  = 11;
    private const WRITER = 12;
    private const READER = 13;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/profile-post-stubs.php';
        \ProfilePostWorld::reset([self::OWNER, self::WRITER, self::READER]);
        \ProfilePostWorld::actAs(self::WRITER);
    }

    private static function refusal(): ?string
    {
        return ProfilePostAccess::writeRefusal(self::WRITER, self::OWNER, true);
    }

    /** @return list<int>|null */
    private static function seenBy(int $viewer, bool $admin = false): ?array
    {
        \ProfilePostWorld::actAs($viewer, $admin);
        $authors = ProfilePostAccess::visibleAuthors($viewer, self::OWNER, [self::WRITER]);

        return $authors === null ? null : array_keys($authors);
    }

    // ── opening the section ─────────────────────────────────────────────

    public function testASignedInMemberWhoCanOpenTheProfileOpensTheSection(): void
    {
        self::assertTrue(ProfilePostAccess::mayOpen(self::WRITER, self::OWNER));
    }

    public function testNobodyOpensItSignedOutOrInAnotherMembersName(): void
    {
        self::assertFalse(ProfilePostAccess::mayOpen(self::READER, self::OWNER), 'not the member of this request');
        self::assertSame([], ProfilePostAccess::visibleAuthors(self::READER, self::OWNER, [self::WRITER]));

        \ProfilePostWorld::actAs(0);
        self::assertFalse(ProfilePostAccess::mayOpen(0, self::OWNER));
        self::assertSame([], ProfilePostAccess::visibleAuthors(0, self::OWNER, [self::WRITER]));
    }

    public function testAClosedProfileClosesTheSection(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'][self::OWNER] = 40;

        self::assertFalse(ProfilePostAccess::mayOpen(self::WRITER, self::OWNER));
        self::assertSame(ProfilePostAccess::REFUSED_PROFILE_CLOSED, self::refusal());
    }

    // ── whose posts show ────────────────────────────────────────────────

    public function testAnAuthorTheViewerMayNotSeeIsLeftOut(): void
    {
        self::assertSame([self::WRITER], self::seenBy(self::READER));

        unset($GLOBALS['__bcc_fv']['visible'][self::WRITER]);
        self::assertSame([], self::seenBy(self::READER));
    }

    /** @return iterable<string, array{array{int, int}}> */
    public static function bothDirections(): iterable
    {
        yield 'the owner blocks the author' => [[self::OWNER, self::WRITER]];
        yield 'the author blocks the owner' => [[self::WRITER, self::OWNER]];
    }

    /** @param array{int, int} $block */
    #[DataProvider('bothDirections')]
    public function testABlockBetweenAuthorAndOwnerHidesThePostFromEveryone(array $block): void
    {
        \ProfilePostWorld::$blocks = [$block];

        self::assertSame([], self::seenBy(self::READER), 'a third member');
        self::assertSame([], self::seenBy(self::OWNER));
        self::assertSame([], self::seenBy(self::WRITER));
        self::assertSame([], self::seenBy(self::READER, true), 'staff');
    }

    public function testASuspendedAuthorShowsToThemselvesAndStaffOnly(): void
    {
        $GLOBALS['__bcc_profile_access']['suspended'][self::WRITER] = true;

        self::assertSame([], self::seenBy(self::READER));
        self::assertSame([], self::seenBy(self::OWNER));
        self::assertSame([self::WRITER], self::seenBy(self::WRITER));
        self::assertSame([self::WRITER], self::seenBy(self::READER, true));
    }

    public function testUnreadableBlocksAreNotAnswered(): void
    {
        \ProfilePostWorld::$fails = ['blocks'];

        self::assertNull(self::seenBy(self::READER));
    }

    public function testHideMeFromSearchDoesNotHideAPost(): void
    {
        self::seenBy(self::READER);

        $search = $GLOBALS['__bcc_fv']['constructed'][0]['args'];
        self::assertTrue($search[\BCC\Trust\Core\Support\PrivacySettings::ARG_IGNORE_SEARCH_OPTOUT] ?? false);
    }

    // ── who may write ───────────────────────────────────────────────────

    /** @return iterable<string, array{string|null, string|null}> */
    public static function ownerChoices(): iterable
    {
        yield 'never chosen'         => [null, null];
        yield 'stored empty'         => ['', null];
        yield 'stored 0'             => ['0', null];
        yield 'members'              => ['20', null];
        yield 'friends'              => ['30', ProfilePostAccess::REFUSED_OWNER_CLOSED];
        yield 'only me'              => ['40', ProfilePostAccess::REFUSED_OWNER_CLOSED];
        yield 'not a level'          => ['private', ProfilePostAccess::REFUSED_OWNER_CLOSED];
        yield 'a number with a sign' => ['-1', ProfilePostAccess::REFUSED_OWNER_CLOSED];
    }

    #[DataProvider('ownerChoices')]
    public function testTheOwnersOwnSettingDecides(?string $stored, ?string $expected): void
    {
        if ($stored !== null) {
            \ProfilePostWorld::$ownerSetting[self::OWNER] = $stored;
        }

        self::assertSame($expected, self::refusal());
    }

    public function testTheOwnersSettingIsReadAgainRightBeforeWriting(): void
    {
        self::refusal();
        self::assertContains('setting:fresh', \ProfilePostWorld::$log);

        \ProfilePostWorld::$log = [];
        ProfilePostAccess::writeRefusal(self::WRITER, self::OWNER, false);
        self::assertContains('setting:kept', \ProfilePostWorld::$log);
    }

    public function testTheSiteSettingIsOffUnlessItSaysOn(): void
    {
        foreach ([null, '0', '', 'no', false] as $stored) {
            \ProfilePostWorld::$options = $stored === null ? [] : ['bcc_trust_profile_posts_enabled' => $stored];
            self::assertSame(ProfilePostAccess::REFUSED_OFF, self::refusal(), var_export($stored, true));
        }
    }

    public function testNobodyWritesOnTheirOwnProfile(): void
    {
        self::assertSame(
            ProfilePostAccess::REFUSED_OWN_PROFILE,
            ProfilePostAccess::writeRefusal(self::WRITER, self::WRITER, true)
        );
    }

    /** @param array{int, int} $block */
    #[DataProvider('bothDirections')]
    public function testABlockReadsLikeAProfileThatTakesNoPosts(array $block): void
    {
        \ProfilePostWorld::$blocks = [$block];

        self::assertSame(ProfilePostAccess::REFUSED_OWNER_CLOSED, self::refusal());
    }

    /** @return iterable<string, array{int, string|null}> */
    public static function writerLevels(): iterable
    {
        yield 'public'  => [10, null];
        yield 'members' => [20, null];
        yield 'friends' => [30, ProfilePostAccess::REFUSED_WRITER_PRIVATE];
        yield 'only me' => [40, ProfilePostAccess::REFUSED_WRITER_PRIVATE];
    }

    #[DataProvider('writerLevels')]
    public function testAWriterWithAClosedProfileCannotWrite(int $level, ?string $expected): void
    {
        $GLOBALS['__bcc_profile_access']['levels'][self::WRITER] = $level;

        self::assertSame($expected, self::refusal());
    }

    public function testASuspendedOrBannedMemberCannotWrite(): void
    {
        foreach ([true, 'unknown'] as $state) {
            $GLOBALS['__bcc_profile_access']['suspended'][self::WRITER] = $state;
            self::assertSame(ProfilePostAccess::REFUSED_RESTRICTED, self::refusal(), var_export($state, true));
        }

        unset($GLOBALS['__bcc_profile_access']['suspended']);
        $GLOBALS['__bcc_profile_access']['roles'][self::WRITER] = 'ban';
        self::assertSame(ProfilePostAccess::REFUSED_RESTRICTED, self::refusal());
    }

    public function testASuspendedAdministratorCannotWriteEither(): void
    {
        \ProfilePostWorld::actAs(self::WRITER, true);
        $GLOBALS['__bcc_profile_access']['suspended'][self::WRITER] = true;

        self::assertSame(ProfilePostAccess::REFUSED_RESTRICTED, self::refusal());
        $asked = array_filter($GLOBALS['__bcc_profile_access']['susp_calls'], static fn (array $c): bool => $c['user_id'] === self::WRITER);
        self::assertFalse(array_values($asked)[0]['bypass'], 'administrators get no exception');
    }

    /** @return iterable<string, array{string}> */
    public static function reads(): iterable
    {
        yield 'the owner\'s setting' => ['setting'];
        yield 'blocks'               => ['blocks'];
    }

    #[DataProvider('reads')]
    public function testACheckThatCannotBeReadRefuses(string $read): void
    {
        \ProfilePostWorld::$fails = [$read];

        self::assertSame(ProfilePostAccess::REFUSED_UNKNOWN, self::refusal());
    }

    public function testAnUnreadableLevelOfTheWriterRefuses(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'][self::WRITER] = null;

        self::assertSame(ProfilePostAccess::REFUSED_UNKNOWN, self::refusal());
    }

    // ── one post, for its comments, stokes and reports ──────────────────

    /** @param array<string, int> $columns */
    private static function post(array $columns = []): object
    {
        return (object) ($columns + ['act_id' => 900, 'act_module_id' => 209, 'act_owner_id' => self::OWNER, 'act_user_id' => self::WRITER]);
    }

    public function testOnlyAPostOfThisKindHasAProfileOwner(): void
    {
        self::assertTrue(ProfilePostAccess::isProfilePost(self::post()));
        self::assertTrue(ProfilePostAccess::isProfilePost((object) ['act_module_id' => '209']), 'as the database gives it');
        self::assertSame(self::OWNER, ProfilePostAccess::profileOwnerOf(self::post()));

        foreach ([null, (object) [], self::post(['act_module_id' => 1]), self::post(['act_module_id' => 206])] as $other) {
            self::assertFalse(ProfilePostAccess::isProfilePost($other));
            self::assertSame(0, ProfilePostAccess::profileOwnerOf($other));
        }
    }

    public function testWhoSeesThePostSeesWhatHangsOnIt(): void
    {
        $sees = static function (int $viewer, bool $admin = false): ?bool {
            \ProfilePostWorld::actAs($viewer, $admin);

            return ProfilePostAccess::maySee($viewer, self::post());
        };
        self::assertTrue($sees(self::READER));
        self::assertFalse($sees(0), 'signed out');
        \ProfilePostWorld::actAs(self::WRITER);
        self::assertFalse(ProfilePostAccess::maySee(self::READER, self::post()), 'not the member of this request');

        $GLOBALS['__bcc_profile_access']['levels'][self::OWNER] = 40;
        self::assertFalse($sees(self::READER));
        self::assertFalse($sees(self::WRITER), 'who wrote it, on a closed profile');
        self::assertTrue($sees(self::OWNER));
        self::assertTrue($sees(self::READER, true), 'staff');
        $GLOBALS['__bcc_profile_access']['levels'] = [];

        unset($GLOBALS['__bcc_fv']['visible'][self::WRITER]);
        self::assertFalse($sees(self::READER), 'an author they may not see');
        $GLOBALS['__bcc_fv']['visible'][self::WRITER] = true;

        \ProfilePostWorld::$blocks = [[self::WRITER, self::OWNER]];
        self::assertFalse($sees(self::READER));
        self::assertFalse($sees(self::READER, true));

        \ProfilePostWorld::$fails = ['blocks'];
        self::assertNull($sees(self::READER), 'no answer, not a no');
    }

    // ── who may comment ─────────────────────────────────────────────────

    public function testTheOwnerAlwaysAnswersOnTheirOwnProfile(): void
    {
        \ProfilePostWorld::$ownerSetting[self::OWNER] = '40';

        self::assertNull(ProfilePostAccess::commentRefusal(self::OWNER, self::OWNER));
        self::assertSame(ProfilePostAccess::REFUSED_OWNER_CLOSED, ProfilePostAccess::commentRefusal(self::WRITER, self::OWNER), 'who wrote the post');
        self::assertContains('setting:fresh', \ProfilePostWorld::$log);
    }

    public function testAClosedProfileOfOnesOwnDoesNotStopAComment(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'][self::WRITER] = 40;

        self::assertNull(ProfilePostAccess::commentRefusal(self::WRITER, self::OWNER));
    }

    public function testWhatRefusesAComment(): void
    {
        $refused = static fn (int $who = self::READER): ?string => ProfilePostAccess::commentRefusal($who, self::OWNER);
        self::assertNull($refused());

        \ProfilePostWorld::$blocks = [[self::READER, self::OWNER]];
        self::assertSame(ProfilePostAccess::REFUSED_OWNER_CLOSED, $refused());
        \ProfilePostWorld::$blocks = [];

        foreach (['setting', 'blocks'] as $read) {
            \ProfilePostWorld::$fails = [$read];
            self::assertSame(ProfilePostAccess::REFUSED_UNKNOWN, $refused(), $read);
        }
        \ProfilePostWorld::$fails = [];

        $GLOBALS['__bcc_profile_access']['suspended'] = [self::READER => true, self::OWNER => true];
        self::assertSame(ProfilePostAccess::REFUSED_RESTRICTED, $refused());
        self::assertSame(ProfilePostAccess::REFUSED_RESTRICTED, $refused(self::OWNER));

        \ProfilePostWorld::$options = [];
        self::assertSame(ProfilePostAccess::REFUSED_OFF, $refused());
        self::assertSame(ProfilePostAccess::REFUSED_OFF, $refused(self::OWNER));
    }

    // ── who a bell goes to ──────────────────────────────────────────────

    public function testABellAsksAboutItsReaderNotAboutTheMemberOfThisRequest(): void
    {
        $rings = static fn (int $who): bool => ProfilePostAccess::wouldShowTo($who, self::post());
        \ProfilePostWorld::actAs(self::WRITER, true);

        self::assertTrue($rings(self::READER));
        self::assertTrue($rings(self::OWNER));
        self::assertFalse($rings(0));
        self::assertFalse(ProfilePostAccess::wouldShowTo(self::READER, self::post(['act_module_id' => 1])), 'another kind of post');

        foreach ([self::OWNER, self::WRITER] as $closed) {
            foreach ([30, 40, null] as $level) {
                $GLOBALS['__bcc_profile_access']['levels'] = [$closed => $level];
                self::assertFalse($rings(self::READER), $closed . ' at ' . var_export($level, true));
            }
        }
        $GLOBALS['__bcc_profile_access']['levels'] = [self::OWNER => 40];
        self::assertTrue($rings(self::OWNER), 'their own profile');
        $GLOBALS['__bcc_profile_access']['levels'] = [];

        $GLOBALS['__bcc_profile_access']['suspended'] = [self::WRITER => true];
        self::assertFalse($rings(self::READER));
        $GLOBALS['__bcc_profile_access']['suspended'] = [];

        foreach ([[self::OWNER, self::WRITER], [self::WRITER, self::READER], [self::READER, self::OWNER]] as $block) {
            \ProfilePostWorld::$blocks = [$block];
            self::assertFalse($rings(self::READER), implode(' blocks ', $block));
        }
        \ProfilePostWorld::$blocks = [];
        \ProfilePostWorld::$fails  = ['blocks'];
        self::assertFalse($rings(self::READER), 'can\'t tell');
    }
}
