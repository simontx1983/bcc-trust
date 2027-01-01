<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\ProfilePostRepository;
use BCC\Trust\Core\Repositories\StokeRepository;
use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Services\ProfilePostService;
use BCC\Trust\Core\Services\UserViewService;
use BCC\Trust\Core\Support\ProfilePostAccess;
use BCC\Trust\Core\Support\ProfilePostSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * "Posts from others": reading, writing and deleting. The access rule, the
 * activity writer and the add-post guard are the real ones.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ProfilePostService::class)]
#[CoversClass(PeepSoActivityWriter::class)]
final class ProfilePostServiceTest extends TestCase
{
    private const OWNER  = 11;
    private const WRITER = 12;
    private const READER = 13;
    private const OTHERS = [21, 22, 23, 24];

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/profile-post-stubs.php';
        \ProfilePostWorld::reset([self::OWNER, self::WRITER, self::READER, ...self::OTHERS]);
        \ProfilePostWorld::actAs(self::WRITER);
    }

    private static function service(): ProfilePostService
    {
        return new ProfilePostService(new ProfilePostRepository(), new PeepSoActivityWriter(), new UserMiniRepository(), new UserViewService(), new CommentRepository(), new StokeRepository());
    }

    /** @return array<string, mixed> */
    private static function write(string $body = 'Nice work!', int $owner = self::OWNER): array
    {
        return self::service()->create(self::WRITER, $owner, $body);
    }

    /** @return array<string, mixed> */
    private static function readAs(int $viewer, int $limit = 10, int $before = 0, int $linked = 0): array
    {
        \ProfilePostWorld::actAs($viewer);

        return self::service()->page($viewer, self::OWNER, $limit, $before, $linked);
    }

    /** @return array<string, mixed> */
    private static function deleteAs(int $viewer, int $actId, bool $admin = false): array
    {
        \ProfilePostWorld::actAs($viewer, $admin);

        return self::service()->delete($viewer, $actId);
    }

    /**
     * @param array<string, mixed> $page
     * @return list<int>
     */
    private static function ids(array $page): array
    {
        self::assertArrayNotHasKey('error', $page);

        return array_column($page['items'], 'id');
    }

    private static function assertNothingWritten(): void
    {
        self::assertSame([], \ProfilePostWorld::$posts);
        self::assertSame([], \ProfilePostWorld::$acts);
        self::assertSame([], \ProfilePostWorld::$actions);
    }

    // ── writing ─────────────────────────────────────────────────────────

    public function testAPostIsStoredAsItsOwnKindForMembersOnTheOwnersProfile(): void
    {
        $out = self::write("  A good \\ one\nsecond line ");

        self::assertCount(1, \ProfilePostWorld::$posts);
        $post = array_values(\ProfilePostWorld::$posts)[0];
        self::assertSame(self::WRITER, $post['author']);
        self::assertSame('peepso-post', $post['type']);
        self::assertSame('publish', $post['status']);
        self::assertSame("A good \\ one\nsecond line", $post['body'], 'text only, with its own backslash');

        $act = array_values(\ProfilePostWorld::$acts)[0];
        self::assertSame(
            ['act_id' => $act['act_id'], 'act_owner_id' => self::OWNER, 'act_module_id' => 209, 'act_external_id' => array_key_first(\ProfilePostWorld::$posts), 'act_access' => 20],
            $act
        );

        self::assertSame($act['act_id'], $out['post']['id']);
        self::assertSame(self::WRITER, $out['post']['author']['id']);
        self::assertTrue($out['post']['permissions']['can_delete']['allowed']);
    }

    /** `bcc_post_created` would earn points and ring feed bells. */
    public function testWritingSendsItsOwnSignalAndNoOther(): void
    {
        $id = self::write()['post']['id'];

        self::assertSame([['bcc_profile_post_created', [self::WRITER, self::OWNER, $id]]], \ProfilePostWorld::$actions);
    }

    public function testEveryPostGetsATitleOfItsOwn(): void
    {
        self::write();
        self::write();

        $titles = array_column(\ProfilePostWorld::$posts, 'title');
        self::assertCount(2, array_unique($titles));
    }

    public function testTheRequestIsNeutralWhileThePostIsWrittenAndTrashed(): void
    {
        $_GET  = ['mood' => '3', 'location' => 'x'];
        $_POST = ['anon_id' => '7'];
        $id    = self::write()['post']['id'];
        self::deleteAs(self::WRITER, $id);

        self::assertCount(2, \ProfilePostWorld::$requestAtWrite);
        foreach (\ProfilePostWorld::$requestAtWrite as $seen) {
            self::assertEmpty($seen['get']['mood'] ?? null);
            self::assertEmpty($seen['get']['location'] ?? null);
            self::assertEmpty($seen['post']['anon_id'] ?? null);
        }
        self::assertSame('7', $_POST['anon_id'], 'and given back');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function bodies(): iterable
    {
        yield 'empty'                => ['', false];
        yield 'only spaces'          => ["  \n\t", false];
        yield 'broken characters'    => ["caf\xC3", false];
        yield 'exactly 1,000'        => [str_repeat('é', 1000), true];
        yield '1,001'                => [str_repeat('é', 1001), false];
        yield 'as typed, not coded'  => [str_repeat('<', 1000), true];
    }

    public function testTheTextIsKeptAsItWasTyped(): void
    {
        $typed = 'https://example.org/a%20b 1 < 2, AT&T, a <b>tag</b>, "quotes" and a typed &lt;';
        $out   = self::write($typed);

        $stored = array_values(\ProfilePostWorld::$posts)[0]['body'];
        self::assertSame($typed, htmlspecialchars_decode($stored, ENT_NOQUOTES));
        self::assertSame($stored, $out['post']['body'] ?? null, 'the answer and a later read say the same');
        self::assertSame($stored, self::readAs(self::READER)['items'][0]['body'] ?? null);
    }

    #[DataProvider('bodies')]
    public function testTheTextHasOneToAThousandCharacters(string $body, bool $accepted): void
    {
        $out = self::write($body);

        self::assertSame($accepted ? null : 'bcc_invalid_request', $out['error'] ?? null);
        if (!$accepted) {
            self::assertNothingWritten();
        }
    }

    public function testTheFourthPostOnOneProfileInADayIsRefusedAlsoAfterDeletingOne(): void
    {
        self::write();
        self::write();
        $third = self::write()['post']['id'];
        self::deleteAs(self::WRITER, $third);

        $out = self::write();
        self::assertSame('bcc_rate_limited', $out['error']);
        self::assertSame('profile_limit', $out['data']['reason_code']);
        self::assertSame('You can write to the same member 3 times a day. Try again tomorrow.', $out['message']);
        self::assertArrayNotHasKey('error', self::write('hi', self::READER), 'another profile still works');
    }

    public function testTheEleventhPostInADayIsRefused(): void
    {
        foreach ([...self::OTHERS, ...self::OTHERS, self::READER, self::READER] as $owner) {
            \ProfilePostWorld::seed(self::WRITER, $owner);
        }

        $out = self::write();
        self::assertSame('bcc_rate_limited', $out['error']);
        self::assertSame('daily_limit', $out['data']['reason_code']);
        self::assertSame('You can write 10 posts a day on other profiles. Try again tomorrow.', $out['message']);
    }

    public function testADayIsTheLast24Hours(): void
    {
        foreach ([86500, 86500, 86500] as $ago) {
            \ProfilePostWorld::seed(self::WRITER, self::OWNER, 'old', $ago);
        }
        self::assertArrayNotHasKey('error', self::write());

        \ProfilePostWorld::seed(self::WRITER, self::OWNER, 'x', 86300);
        \ProfilePostWorld::seed(self::WRITER, self::OWNER, 'x', 86300);
        self::assertSame('profile_limit', self::write()['data']['reason_code']);
    }

    public function testRuleAndLimitsAreAskedInsideTheWritersOwnLockRightBeforeWriting(): void
    {
        self::write();

        $log = \ProfilePostWorld::$log;
        self::assertSame([
            'throttle:profile_post',
            'acquire:bcc_profile_post_' . self::WRITER,
            'setting:fresh',
            'accounts',
            'wp_insert_post',
            'insert:wp_peepso_activities',
            'accounts',
            'release:bcc_profile_post_' . self::WRITER,
        ], $log);
    }

    public function testABusyLockWritesNothing(): void
    {
        \ProfilePostWorld::$lockBusy = true;

        self::assertSame('bcc_unavailable', self::write()['error']);
        self::assertNothingWritten();
        self::assertNotContains('release:bcc_profile_post_' . self::WRITER, \ProfilePostWorld::$log, 'someone else holds it');
    }

    public function testARefusedWriteGivesTheLockBack(): void
    {
        \ProfilePostWorld::$ownerSetting[self::OWNER] = '40';
        self::write();

        self::assertContains('release:bcc_profile_post_' . self::WRITER, \ProfilePostWorld::$log);
        self::assertNothingWritten();
    }

    public function testTheBurstLimitRunsBeforeAnythingIsLookedUp(): void
    {
        \ProfilePostWorld::$throttled = true;

        self::assertSame('bcc_rate_limited', self::write()['error']);
        self::assertSame(['throttle:profile_post'], \ProfilePostWorld::$log);
    }

    public function testTheOwnersNoIsSaidInTheOwnersName(): void
    {
        \ProfilePostWorld::$ownerSetting[self::OWNER] = '40';

        $out = self::write();
        self::assertSame('bcc_forbidden', $out['error']);
        self::assertSame('Mara doesn’t take posts from others right now.', $out['message']);
    }

    // ── an account that is being deleted ────────────────────────────────

    /** @return iterable<string, array{int}> */
    public static function eitherAccount(): iterable
    {
        yield 'the profile\'s owner' => [self::OWNER];
        yield 'the writer'           => [self::WRITER];
    }

    #[DataProvider('eitherAccount')]
    public function testNoPostWhenTheAccountIsGoneBeforeWriting(int $gone): void
    {
        unset(\ProfilePostWorld::$accounts[$gone]);

        self::assertSame('bcc_unavailable', self::write()['error']);
        self::assertNotContains('wp_insert_post', \ProfilePostWorld::$log);
        self::assertNothingWritten();
    }

    #[DataProvider('eitherAccount')]
    public function testThePostGoesAgainWhenTheAccountWentWhileWriting(int $gone): void
    {
        \ProfilePostWorld::$afterPostWrite = static function () use ($gone): void {
            unset(\ProfilePostWorld::$accounts[$gone]);
        };

        self::assertSame('bcc_unavailable', self::write()['error']);
        self::assertContains('wp_insert_post', \ProfilePostWorld::$log, 'it was written');
        self::assertNothingWritten();
    }

    public function testThePostGoesAgainWhenTheSecondLookCannotBeRead(): void
    {
        \ProfilePostWorld::$afterPostWrite = static function (): void {
            \ProfilePostWorld::$fails = ['accounts'];
        };

        self::assertSame('bcc_unavailable', self::write()['error']);
        self::assertNothingWritten();
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        foreach (['posts', 'accounts', 'blocks', 'setting', 'post_write', 'act_write'] as $what) {
            yield $what => [$what];
        }
    }

    #[DataProvider('failures')]
    public function testAnythingThatFailsLeavesNothingBehind(string $what): void
    {
        \ProfilePostWorld::$fails = [$what];

        self::assertSame('bcc_unavailable', self::write()['error']);
        self::assertNothingWritten();
    }

    // ── reading ─────────────────────────────────────────────────────────

    public function testTheSectionShowsTheNewestFirstInPages(): void
    {
        $ids = [];
        foreach (self::OTHERS as $author) {
            $ids[] = \ProfilePostWorld::seed($author, self::OWNER);
        }
        \ProfilePostWorld::seed(self::WRITER, self::READER, 'on another profile');

        $first = self::readAs(self::READER, 3);
        self::assertSame([$ids[3], $ids[2], $ids[1]], self::ids($first));
        self::assertSame((string) $ids[1], $first['pagination']['next_cursor']);

        $second = self::readAs(self::READER, 3, (int) $first['pagination']['next_cursor']);
        self::assertSame([$ids[0]], self::ids($second));
        self::assertNull($second['pagination']['next_cursor']);
    }

    public function testOneAuthorLookupForAPage(): void
    {
        foreach ([...self::OTHERS, ...self::OTHERS] as $author) {
            \ProfilePostWorld::seed($author, self::OWNER);
        }
        self::readAs(self::READER);

        self::assertCount(1, \ProfilePostWorld::$prefetches);
        self::assertCount(4, \ProfilePostWorld::$prefetches[0]);
        self::assertCount(1, $GLOBALS['__bcc_fv']['constructed']);
    }

    public function testHiddenAndTrashedPostsAreNotShownNorIsAnAuthorWithoutAccount(): void
    {
        $hidden = \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        \ProfilePostWorld::$hidden[$hidden] = true;
        \ProfilePostWorld::seed(self::WRITER, self::OWNER, 'x', 60, 'trash');
        $shown = \ProfilePostWorld::seed(self::OTHERS[0], self::OWNER);
        \ProfilePostWorld::seed(self::OTHERS[1], self::OWNER);
        unset(\ProfilePostWorld::$accounts[self::OTHERS[1]]);

        self::assertSame([$shown], self::ids(self::readAs(self::READER)));
    }

    public function testAPageOfPostsNotForThisViewerDoesNotEndTheList(): void
    {
        $old = \ProfilePostWorld::seed(self::OTHERS[0], self::OWNER);
        \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        \ProfilePostWorld::$blocks = [[self::OWNER, self::WRITER]];

        self::assertSame([$old], self::ids(self::readAs(self::READER, 1)));
    }

    public function testTheReadsForOnePageAreBounded(): void
    {
        for ($i = 0; $i < 9; $i++) {
            \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        }
        \ProfilePostWorld::$blocks = [[self::OWNER, self::WRITER]];

        $page = self::readAs(self::READER, 1);
        self::assertSame([], self::ids($page));
        self::assertNotNull($page['pagination']['next_cursor'], 'there is more to ask for');
        self::assertSame(3, count(array_keys(\ProfilePostWorld::$log, 'page', true)));
    }

    public function testThePostFromABellStandsApartHoweverOldItIs(): void
    {
        $old = \ProfilePostWorld::seed(self::WRITER, self::OWNER, 'the one from the bell');
        $new = [];
        foreach (self::OTHERS as $author) {
            $new[] = \ProfilePostWorld::seed($author, self::OWNER);
        }

        $page = self::readAs(self::OWNER, 2, 0, $old);
        self::assertSame($old, $page['linked_post']['id']);
        self::assertSame([$new[3], $new[2]], self::ids($page));

        $all = self::readAs(self::OWNER, 10, 0, $old);
        self::assertSame($old, $all['linked_post']['id']);
        self::assertNotContains($old, self::ids($all), 'not twice');

        // The website sends the post's number along with every page.
        $last = self::readAs(self::OWNER, 2, $new[1], $old);
        self::assertSame([$new[0]], self::ids($last), 'not on the page it would be on either');
        self::assertNull($last['pagination']['next_cursor']);
    }

    public function testTheProfileSaysWhetherItHasTheSection(): void
    {
        $shows = static function (int $viewer): bool {
            \ProfilePostWorld::actAs($viewer);

            return self::service()->showsOn($viewer, self::OWNER);
        };

        self::assertTrue($shows(self::READER));
        self::assertTrue($shows(self::OWNER));
        self::assertFalse($shows(0), 'signed out');

        $GLOBALS['__bcc_profile_access']['levels'][self::OWNER] = 40;
        self::assertFalse($shows(self::READER), 'a closed profile');
        unset($GLOBALS['__bcc_profile_access']['levels'][self::OWNER]);

        \ProfilePostWorld::$options[ProfilePostSettings::OPTION] = '0';
        self::assertFalse($shows(self::READER), 'switched off, nothing there');

        \ProfilePostWorld::$fails = ['posts'];
        self::assertTrue($shows(self::READER), 'a failed read is not "no section"');
        \ProfilePostWorld::$fails = [];

        \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        self::assertTrue($shows(self::READER), 'switched off, older posts stay readable');
    }

    public function testNothingIsReadForTheSectionBeforeTheSwitchWasEverSaved(): void
    {
        \ProfilePostWorld::$options = [];
        \ProfilePostWorld::$fails   = ['posts'];
        \ProfilePostWorld::actAs(self::READER);

        self::assertFalse(self::service()->showsOn(self::READER, self::OWNER));
    }

    public function testOnlyTheOwnerIsToldWhetherTheyTakePosts(): void
    {
        self::assertTrue(self::readAs(self::OWNER)['owner_allows']);
        self::assertNull(self::readAs(self::READER)['owner_allows']);

        \ProfilePostWorld::$ownerSetting[self::OWNER] = '40';
        self::assertFalse(self::readAs(self::OWNER)['owner_allows']);
        self::assertNull(self::readAs(self::READER)['owner_allows'], 'it would tell a block apart');

        \ProfilePostWorld::$fails = ['setting'];
        self::assertNull(self::readAs(self::OWNER)['owner_allows'], 'unread is not a no');
    }

    public function testALinkedPostIsNullWhenItIsNotForThisPage(): void
    {
        $elsewhere = \ProfilePostWorld::seed(self::WRITER, self::READER);
        $trashed   = \ProfilePostWorld::seed(self::WRITER, self::OWNER, 'x', 60, 'trash');
        $hidden    = \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        \ProfilePostWorld::$hidden[$hidden] = true;
        $blocked = \ProfilePostWorld::seed(self::OTHERS[0], self::OWNER);
        \ProfilePostWorld::$blocks = [[self::OWNER, self::OTHERS[0]]];

        foreach ([$elsewhere, $trashed, $hidden, $blocked, 999999] as $id) {
            self::assertNull(self::readAs(self::OWNER, 10, 0, $id)['linked_post'], (string) $id);
        }
    }

    public function testWithTheSiteSettingOffPostsStayReadableAndNewOnesAreRefused(): void
    {
        $id = \ProfilePostWorld::seed(self::OTHERS[0], self::OWNER);
        \ProfilePostWorld::$options = [];

        $page = self::readAs(self::WRITER);
        self::assertSame([$id], self::ids($page));
        self::assertFalse($page['posting_enabled']);
        self::assertSame('feature_off', $page['permissions']['can_write']['reason_code']);
        self::assertSame('bcc_feature_disabled', self::write()['error']);
    }

    public function testThePageSaysWhetherTheViewerMayWriteAndWhyNot(): void
    {
        self::assertSame(
            ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null],
            self::readAs(self::WRITER)['permissions']['can_write']
        );

        $GLOBALS['__bcc_profile_access']['levels'][self::WRITER] = 40;
        self::assertSame(
            [
                'allowed'     => false,
                'unlock_hint' => 'Your profile is set to “Only me”, so others couldn’t see who wrote. Change it in Privacy to write here.',
                'reason_code' => 'writer_private',
            ],
            self::readAs(self::WRITER)['permissions']['can_write']
        );
        self::assertSame('own_profile', self::readAs(self::OWNER)['permissions']['can_write']['reason_code']);
    }

    // ── what hangs on a post ────────────────────────────────────────────

    public function testEachPostComesWithItsCountsInOneReadEach(): void
    {
        $a = \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        $b = \ProfilePostWorld::seed(self::OTHERS[0], self::OWNER);
        \ProfilePostWorld::$commentCounts = [\ProfilePostWorld::$acts[$a]['act_external_id'] => 4];
        \ProfilePostWorld::$stokes        = [$a => [self::READER, self::OWNER], $b => [self::OWNER]];

        $items = array_column(self::readAs(self::READER)['items'], null, 'id');
        $shown = static fn (int $id): array => array_intersect_key($items[$id], array_flip(['feed_id', 'comment_count', 'stoke_count', 'viewer_has_stoked']));
        self::assertSame(['feed_id' => 'feed_' . $a, 'comment_count' => 4, 'stoke_count' => 2, 'viewer_has_stoked' => true], $shown($a));
        self::assertSame(['feed_id' => 'feed_' . $b, 'comment_count' => 0, 'stoke_count' => 1, 'viewer_has_stoked' => false], $shown($b));
        self::assertSame(
            [['comments', [2, self::READER, self::OWNER]], ['stokes', 2], ['stoked', 2]],
            \ProfilePostWorld::$counted,
            'this reader\'s count, without whom the owner blocks'
        );

        \ProfilePostWorld::$counted = [];
        \ProfilePostWorld::$posts   = [];
        self::readAs(self::READER);
        self::assertSame([], \ProfilePostWorld::$counted, 'an empty section counts nothing');
    }

    public function testEverybodyElsesPostCanBeReported(): void
    {
        $id = \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        $may = static fn (int $viewer): array => self::readAs($viewer)['items'][0]['permissions']['can_report'];

        self::assertTrue($may(self::OWNER)['allowed']);
        self::assertTrue($may(self::READER)['allowed']);
        self::assertSame(['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'own_post'], $may(self::WRITER));
        self::assertTrue(self::readAs(self::WRITER, 10, 0, $id)['linked_post']['permissions']['can_stoke']['allowed']);
    }

    /** The button follows the rule of the comment route, for everyone on the page. */
    public function testCanCommentSaysWhatTheCommentRouteWouldAnswer(): void
    {
        \ProfilePostWorld::seed(self::OTHERS[0], self::OWNER);
        $worlds = [
            'open'                  => static function (): void {},
            'the owner takes none'  => static function (): void { \ProfilePostWorld::$ownerSetting[self::OWNER] = '40'; },
            'switched off'          => static function (): void { \ProfilePostWorld::$options = []; },
            'a block'               => static function (): void { \ProfilePostWorld::$blocks = [[self::OWNER, self::READER]]; },
            'an unreadable setting' => static function (): void { \ProfilePostWorld::$fails = ['setting']; },
            'a closed writer'       => static function (): void { $GLOBALS['__bcc_profile_access']['levels'][self::READER] = 40; },
            'nobody may write more' => static function (): void {
                for ($i = 0; $i < 3; $i++) {
                    \ProfilePostWorld::seed(self::READER, self::OWNER);
                }
            },
        ];
        $seen = [];
        foreach ($worlds as $name => $change) {
            foreach ([self::READER, self::OWNER] as $viewer) {
                $this->setUp();
                \ProfilePostWorld::seed(self::OTHERS[0], self::OWNER);
                $change();
                $may      = self::readAs($viewer)['items'][0]['permissions']['can_comment'];
                $expected = ProfilePostAccess::commentRefusal($viewer, self::OWNER);
                self::assertSame([$expected === null, $expected], [$may['allowed'], $may['reason_code']], "{$name}, {$viewer}");
                self::assertSame($expected === null, $may['unlock_hint'] === null, "{$name}, {$viewer}: a no comes with its sentence");
                $seen[$expected ?? 'allowed'] = true;
            }
        }
        self::assertCount(4, $seen, 'yes, closed, off and unreadable all came up');
    }

    public function testAFailedReadIsNotAnEmptySection(): void
    {
        \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        foreach (['posts', 'blocks'] as $read) {
            \ProfilePostWorld::$fails = [$read];
            self::assertSame('bcc_unavailable', self::readAs(self::READER)['error'], $read);
        }
    }

    // ── deleting ────────────────────────────────────────────────────────

    /** @return iterable<string, array{int, bool, string|null}> */
    public static function deleters(): iterable
    {
        yield 'the author'              => [self::WRITER, false, null];
        yield 'the profile\'s owner'    => [self::OWNER, false, 'profile_owner'];
        yield 'a site administrator'    => [self::READER, true, 'admin'];
    }

    #[DataProvider('deleters')]
    public function testAuthorOwnerAndAdministratorsMoveItToTheTrash(int $who, bool $admin, ?string $auditedAs): void
    {
        $id = \ProfilePostWorld::seed(self::WRITER, self::OWNER);

        self::assertSame(['deleted' => true], self::deleteAs($who, $id, $admin));
        self::assertSame('trash', \ProfilePostWorld::statusOf($id));
        self::assertSame([], \ProfilePostWorld::$actions, 'nobody is told, and no points are taken');
        self::assertSame($auditedAs, \ProfilePostWorld::$audits[0][1]['deleted_as'] ?? null);
        self::assertSame('bcc_not_found', self::deleteAs($who, $id, $admin)['error'], 'a second time');
    }

    public function testAnotherMemberGets403ForAPostTheySeeAnd404ForAnyOther(): void
    {
        $seen   = \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        $hidden = \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        \ProfilePostWorld::$hidden[$hidden] = true;

        self::assertSame('bcc_forbidden', self::deleteAs(self::READER, $seen)['error']);
        $missing = self::deleteAs(self::READER, 999999);
        self::assertSame('bcc_not_found', $missing['error']);
        self::assertSame($missing, self::deleteAs(self::READER, $hidden));

        unset($GLOBALS['__bcc_fv']['visible'][self::WRITER]);
        self::assertSame($missing, self::deleteAs(self::READER, $seen), 'an author they may not see');

        $GLOBALS['__bcc_fv']['visible'][self::WRITER]          = true;
        $GLOBALS['__bcc_profile_access']['levels'][self::OWNER] = 40;
        self::assertSame($missing, self::deleteAs(self::READER, $seen), 'a profile they may not open');
        self::assertSame('publish', \ProfilePostWorld::statusOf($seen));
    }

    public function testAuthorAndOwnerStillDeleteAfterABlock(): void
    {
        \ProfilePostWorld::$blocks = [[self::OWNER, self::WRITER]];
        foreach ([self::WRITER, self::OWNER] as $who) {
            $id = \ProfilePostWorld::seed(self::WRITER, self::OWNER);
            self::assertSame(['deleted' => true], self::deleteAs($who, $id));
        }
    }

    public function testDeletingFollowsTheSwitchAndTheBudgetOfEveryOtherPost(): void
    {
        $id = \ProfilePostWorld::seed(self::WRITER, self::OWNER);

        \ProfilePostWorld::$options['bcc_post_delete_enabled'] = false;
        self::assertSame('bcc_feature_disabled', self::deleteAs(self::WRITER, $id)['error']);

        unset(\ProfilePostWorld::$options['bcc_post_delete_enabled']);
        \ProfilePostWorld::$throttled = true;
        self::assertSame('bcc_rate_limited', self::deleteAs(self::WRITER, $id)['error']);
        self::assertSame(['throttle:post_delete_' . self::WRITER], \ProfilePostWorld::$log);
    }

    public function testAFailedTrashIsNotReportedAsDeleted(): void
    {
        $id = \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        foreach (['posts', 'trash'] as $what) {
            \ProfilePostWorld::$fails = [$what];
            self::assertSame('bcc_unavailable', self::deleteAs(self::OWNER, $id)['error'], $what);
        }
        self::assertSame([], \ProfilePostWorld::$audits);
    }
}
