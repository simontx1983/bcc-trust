<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\ProfilePostRepository;
use BCC\Trust\Core\REST\CommentStokeEndpoint;
use BCC\Trust\Core\REST\StokeEndpoint;
use BCC\Trust\Core\Services\AutoHideService;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\ModerationQueueService;
use BCC\Trust\Core\Services\NotificationViewService;
use BCC\Trust\Core\Services\ProfilePostService;
use BCC\Trust\Core\Support\GroupInteractionGate;
use BCC\Trust\Core\Support\NotificationType;
use BCC\Trust\Core\Support\ProfilePostAccess;
use BCC\Trust\Core\Support\ProfilePostSettings;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Rank\Services\RankCredibilityGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';
require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * What hangs on a post on somebody's profile, over the real services,
 * repositories and rows: its comments, stokes, counts, reports and links.
 * All of it follows the rule for the post itself: the owner's profile, an
 * author the reader may see, and no block between author and owner.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(CommentService::class)]
#[CoversClass(ProfilePostService::class)]
#[CoversClass(ProfilePostAccess::class)]
#[CoversClass(ModerationQueueService::class)]
final class ProfilePostThreadIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const OWNER  = 979701; // whose profile it is
    private const WRITER = 979702; // wrote the post
    private const TALKER = 979703; // comments
    private const READER = 979704;
    private const ADMIN  = 979705;

    private const POST     = 979800; // on OWNER's profile: act and post id
    private const ORDINARY = 979801; // WRITER's own, in the feed
    private const FIRST    = 979810; // comments

    /** Only the question whether writer and owner block each other. */
    private const THEIR_BLOCK = '/peepso_blocks(?=.*' . self::OWNER . ').*' . self::WRITER . '/s';

    private const NOT_FOUND = ['error' => 'bcc_not_found', 'message' => 'Post not found.'];

    protected function setUp(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Stubs/profile-post-thread-stubs.php';
        $this->buildTables();
        $this->clean();
        foreach ([self::OWNER, self::WRITER, self::TALKER, self::READER, self::ADMIN] as $user) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $user, 'user_login' => 'u' . $user, 'display_name' => 'U' . $user]), $wpdb->last_error);
            $this->level($user, 20);
        }
        $this->row(self::POST, self::WRITER, 'peepso-post', 0, ['act_module_id' => '209', 'act_owner_id' => self::OWNER, 'act_access' => 20]);
        $this->row(self::ORDINARY, self::WRITER, 'peepso-post', 0);
        update_option(ProfilePostSettings::OPTION, '1');
        $GLOBALS['__bcc_site_admins'] = [self::ADMIN];
        $GLOBALS['__bcc_actions']     = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->clean();
        $this->removePeepSoBlocksTable();
        unset($GLOBALS['__bcc_current_user'], $GLOBALS['__bcc_site_admins'], $GLOBALS['__bcc_test_caps'], $GLOBALS['__bcc_add_comment']);
    }

    // ── who reads the thread ─────────────────────────────────────────

    public function testTheThreadIsForWhoeverSeesThePost(): void
    {
        $this->comment(0, self::TALKER);

        foreach ([self::OWNER, self::WRITER, self::TALKER, self::READER, self::ADMIN] as $viewer) {
            self::assertSame(['comment_979810'], $this->shown($viewer), (string) $viewer);
        }
        self::assertSame(self::NOT_FOUND, $this->thread(0), 'signed out');

        $this->level(self::OWNER, 40);
        self::assertSame(self::NOT_FOUND, $this->thread(self::READER), 'the owner closed the profile');
        self::assertSame(self::NOT_FOUND, $this->thread(self::WRITER), 'for the writer too');
        self::assertSame(['comment_979810'], $this->shown(self::OWNER));
        self::assertSame(['comment_979810'], $this->shown(self::ADMIN));

        $this->level(self::OWNER, 20);
        $this->level(self::WRITER, 40);
        self::assertSame(self::NOT_FOUND, $this->thread(self::READER), 'the writer closed theirs');
    }

    public function testABlockBetweenWriterAndOwnerClosesItForEverybody(): void
    {
        $this->comment(0, self::TALKER);
        $this->seedBlock(self::WRITER, self::OWNER);

        foreach ([self::OWNER, self::WRITER, self::READER, self::ADMIN] as $viewer) {
            self::assertSame(self::NOT_FOUND, $this->thread($viewer), (string) $viewer);
        }
    }

    public function testUnreadableBlocksAreNoAnswerAndNoEmptyThread(): void
    {
        $this->comment(0, self::TALKER);
        foreach (['/peepso_blocks/', self::THEIR_BLOCK] as $read) {
            $GLOBALS['wpdb']->failQueriesMatching = $read;

            self::assertSame('bcc_unavailable', $this->thread(self::READER)['error'] ?? null, $read);
        }
    }

    /** The owner's blocks count for every reader, in the thread and in each count. */
    public function testAMemberTheOwnerBlocksIsGoneFromTheThreadAndTheCounts(): void
    {
        $this->comment(0, self::READER);
        $this->comment(1, self::TALKER, 0);
        $this->comment(2, self::TALKER);
        self::assertSame(3, $this->section(self::WRITER)['comment_count'], 'control');

        $this->seedBlock(self::OWNER, self::TALKER);

        foreach ([self::OWNER, self::WRITER, self::READER] as $viewer) {
            $thread = $this->thread($viewer);
            self::assertSame(['comment_979810' => 0], array_column($thread['items'], 'reply_count', 'id'), (string) $viewer);
            self::assertSame(1, $this->section($viewer)['comment_count'], (string) $viewer);
        }
        self::assertCount(3, $this->shown(self::ADMIN), 'staff see the whole thread');
        self::assertSame(3, $this->section(self::ADMIN)['comment_count']);
    }

    public function testACommentHereHasNoHelpfulMark(): void
    {
        $this->comment(0, self::TALKER);
        $this->comment(1, self::TALKER, null, self::ORDINARY, 1);

        self::assertArrayNotHasKey('helpful_count', $this->thread(self::READER)['items'][0]);
        self::assertArrayHasKey('helpful_count', $this->thread(self::READER, self::ORDINARY)['items'][0], 'control: under an ordinary post');
    }

    // ── commenting ───────────────────────────────────────────────────

    public function testACommentSendsItsOwnSignalSoItEarnsNothing(): void
    {
        $created = $this->write(self::TALKER);
        self::assertSame('comment_979810', $created['comment']['id'] ?? null, (string) ($created['message'] ?? ''));
        self::assertArrayNotHasKey('helpful_count', $created['comment']);
        self::assertSame(
            [['bcc_profile_post_comment_created', self::TALKER, self::POST, self::FIRST, self::FIRST, self::OWNER]],
            $this->actions()
        );

        $repo = Plugin::instance()->commentRepository();
        self::assertSame(0, $repo->countByAuthorSince(self::TALKER, '2025-01-01 00:00:00'));
        $this->comment(1, self::TALKER, null, self::ORDINARY, 1);
        self::assertSame(1, $repo->countByAuthorSince(self::TALKER, '2025-01-01 00:00:00'), 'control: an ordinary one counts');
    }

    public function testTheOwnersChoiceAndTheSiteSettingDecide(): void
    {
        update_option(ProfilePostSettings::OPTION, '0');
        foreach ([self::TALKER, self::OWNER] as $who) {
            self::assertSame('bcc_feature_disabled', $this->write($who)['error'] ?? null, 'switched off');
        }
        update_option(ProfilePostSettings::OPTION, '1');

        $this->seedBlock(self::OWNER, self::TALKER);
        $refused = $this->write(self::TALKER);
        self::assertSame(['bcc_forbidden', 'owner_closed'], [$refused['error'] ?? null, $refused['data']['reason_code'] ?? null], 'the owner blocks them');
        self::assertSame([], $this->actions());

        self::assertArrayHasKey('comment', $this->write(self::OWNER), 'the owner answers');
    }

    public function testNobodyCommentsOnAPostTheyDoNotSee(): void
    {
        $this->level(self::OWNER, 40);

        self::assertSame(self::NOT_FOUND, $this->write(self::TALKER));
    }

    /** A comment the thread leaves out is not there to answer either. */
    public function testNoReplyToSomebodyTheOwnerBlocks(): void
    {
        $this->comment(5, self::TALKER);
        $this->seedBlock(self::TALKER, self::OWNER);

        $reply = $this->write(self::READER, 'comment_' . (self::FIRST + 5));
        self::assertSame('The comment you are replying to no longer exists.', $reply['message'] ?? null);
    }

    // ── deleting ─────────────────────────────────────────────────────

    public function testTheOwnerMayDeleteAnyCommentOnTheirProfileAndNowhereElse(): void
    {
        $this->comment(0, self::TALKER);
        $this->comment(1, self::TALKER, null, self::ORDINARY, 1);
        $this->row(979802, self::WRITER, 'peepso-post', 0, ['act_module_id' => '209', 'act_owner_id' => self::READER]);
        $this->comment(2, self::TALKER, null, 979802);

        $offered = fn (int $viewer): bool => $this->thread($viewer)['items'][0]['permissions']['can_delete']['allowed'];
        self::assertTrue($offered(self::OWNER));
        self::assertTrue($offered(self::TALKER));
        self::assertTrue($offered(self::ADMIN));
        self::assertFalse($offered(self::WRITER), 'not the writer of the post');
        self::assertFalse($offered(self::READER));

        self::assertSame('bcc_forbidden', $this->delete(self::WRITER, 0)['error'] ?? null);
        self::assertSame('bcc_forbidden', $this->delete(self::OWNER, 1, self::ORDINARY)['error'] ?? null, 'under a post elsewhere');
        self::assertSame('bcc_forbidden', $this->delete(self::WRITER, 1, self::ORDINARY)['error'] ?? null, 'under one of their own, as before');
        self::assertSame('bcc_forbidden', $this->delete(self::OWNER, 2, 979802)['error'] ?? null, 'on another profile');

        self::assertTrue($this->delete(self::OWNER, 0)['ok'] ?? false);
        self::assertSame(
            [['bcc_comment_deleted', self::OWNER, self::POST, self::FIRST, self::FIRST, 'profile_owner']],
            $this->actions()
        );
        self::assertSame(['profile_owner_delete_comment'], $this->logged(self::OWNER));
    }

    public function testTheOwnerDeletesOnlyWhatTheThreadShowsThem(): void
    {
        $this->comment(0, self::TALKER);
        $this->comment(1, self::READER);
        $missing = $this->delete(self::OWNER, 40);
        self::assertSame('bcc_not_found', $missing['error'] ?? null);

        $this->seedBlock(self::OWNER, self::TALKER);
        self::assertSame($missing, $this->delete(self::OWNER, 0), 'a block');
        self::assertTrue(Plugin::instance()->hiddenActivityRepository()->add(self::FIRST + 1, self::ADMIN, 'admin_action'));
        self::assertSame($missing, $this->delete(self::OWNER, 1), 'hidden by moderation');
        self::assertSame([], $this->actions());

        self::assertTrue($this->delete(self::ADMIN, 0)['ok'] ?? false, 'an administrator sees both');
        self::assertTrue($this->delete(self::ADMIN, 1)['ok'] ?? false);
    }

    public function testTheOwnersDeletionWaitsWhenItCannotBeSaidWhatTheySee(): void
    {
        $this->comment(0, self::TALKER);
        foreach (['/peepso_blocks.*' . self::TALKER . '/s', '/' . TableRegistry::hiddenActivities() . '.*' . self::FIRST . '/s'] as $read) {
            $GLOBALS['wpdb']->failQueriesMatching = $read;

            self::assertSame('bcc_unavailable', $this->delete(self::OWNER, 0)['error'] ?? null, $read);
        }
        self::assertSame([], $this->actions());
    }

    public function testACommentOutOfReachAnswersAsAMissingOne(): void
    {
        $this->comment(0, self::TALKER);
        $missing = $this->delete(self::READER, 40);
        self::assertSame('bcc_not_found', $missing['error'] ?? null);

        $this->seedBlock(self::OWNER, self::TALKER);
        self::assertSame($missing, $this->delete(self::READER, 0), 'left out of the thread');

        $this->level(self::OWNER, 40);
        self::assertSame($missing, $this->delete(self::WRITER, 0), 'on a closed profile');
    }

    // ── stokes and marks ─────────────────────────────────────────────

    public function testStokesFollowTheSameRuleAndHelpfulMarksAreRefused(): void
    {
        $this->comment(0, self::TALKER);
        $post    = fn (int $viewer, bool $profilePosts): ?int => $this->gate($viewer, static fn () => GroupInteractionGate::check($viewer, self::POST, false, $profilePosts));
        $comment = fn (int $viewer, bool $profilePosts): ?int => $this->gate($viewer, static fn () => GroupInteractionGate::checkComment($viewer, self::FIRST, false, $profilePosts));

        foreach ([$post, $comment] as $gate) {
            self::assertNull($gate(self::READER, true));
            self::assertSame(404, $gate(self::READER, false), 'a mark, a repost');
        }

        $this->seedBlock(self::OWNER, self::TALKER);
        self::assertSame(404, $comment(self::READER, true), 'the comment is gone from the thread');
        self::assertNull($post(self::READER, true));

        $this->level(self::OWNER, 40);
        foreach ([$post, $comment] as $gate) {
            self::assertSame(404, $gate(self::READER, true), 'a closed profile');
        }
    }

    public function testUnreadableBlocksRefuseAStokeForNow(): void
    {
        foreach (['/peepso_blocks/', self::THEIR_BLOCK] as $read) {
            $GLOBALS['wpdb']->failQueriesMatching = $read;

            self::assertSame(503, $this->gate(self::READER, static fn () => GroupInteractionGate::check(self::READER, self::POST, false, true)), $read);
        }
    }

    /** Without its row nobody can say whether the post is on a profile. */
    public function testAnUnreadablePostTakesNoStokeForNow(): void
    {
        $this->comment(0, self::TALKER);
        $stokes = [
            'the post'    => static fn () => GroupInteractionGate::check(self::READER, self::POST, false, true),
            'its comment' => static fn () => GroupInteractionGate::checkComment(self::READER, self::FIRST, false, true),
            'taking back' => static fn () => GroupInteractionGate::check(self::READER, self::POST, true, true),
        ];
        foreach ($stokes as $what => $ask) {
            self::assertNull($this->gate(self::READER, $ask), $what);
        }

        // The plain read of the row, not the two before it: is it a feed item, and who is its audience.
        $GLOBALS['wpdb']->failQueriesMatching = "/<> 'invalid'\\s+LIMIT 1/";
        foreach ($stokes as $what => $ask) {
            self::assertSame(503, $this->gate(self::READER, $ask), $what);
        }
    }

    /** A block doesn't hold on to somebody's stoke; a closed profile does. */
    public function testAStokeCanBeTakenBackAfterABlock(): void
    {
        $this->comment(0, self::TALKER);
        $this->seedBlock(self::WRITER, self::OWNER);
        foreach ([
            static fn () => GroupInteractionGate::check(self::READER, self::POST, true, true),
            static fn () => GroupInteractionGate::checkComment(self::READER, self::FIRST, true, true),
        ] as $takeBack) {
            $this->level(self::OWNER, 20);
            self::assertNull($this->gate(self::READER, $takeBack));
            $this->level(self::OWNER, 40);
            self::assertSame(404, $this->gate(self::READER, $takeBack));
        }
    }

    /** Both stoke routes let these posts in; nothing else does. */
    public function testOnlyTheStokeRoutesAskForThesePosts(): void
    {
        $app = dirname(__DIR__, 2) . '/app/Domain/Core/';
        $who = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($app, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('/GroupInteractionGate::check(Comment)?\([^;]*, true\);/', (string) file_get_contents((string) $file)) === 1) {
                $who[] = $file->getFilename();
            }
        }
        sort($who);
        self::assertSame(['CommentStokeEndpoint.php', 'StokeEndpoint.php'], $who);
        self::assertTrue(class_exists(CommentStokeEndpoint::class) && class_exists(StokeEndpoint::class));
    }

    public function testTheSectionCountsStokesAndSaysWhatTheReaderMayDo(): void
    {
        $stokes = Plugin::instance()->stokeRepository();
        foreach ([self::READER, self::TALKER] as $who) {
            $stokes->addStoke(self::POST, $who);
        }

        $post = $this->section(self::READER);
        self::assertSame(['feed_979800', 2, true], [$post['feed_id'], $post['stoke_count'], $post['viewer_has_stoked']]);
        self::assertSame(
            ['can_delete' => false, 'can_report' => true, 'can_comment' => true, 'can_stoke' => true],
            array_map(static fn (array $p): bool => $p['allowed'], $post['permissions'])
        );
        self::assertFalse($this->section(self::OWNER)['viewer_has_stoked']);
        self::assertFalse($this->section(self::WRITER)['permissions']['can_report']['allowed']);
    }

    // ── reported ─────────────────────────────────────────────────────

    public function testThreeReportsHideThePostAndRestoringBringsItBackWithItsComments(): void
    {
        $this->comment(0, self::TALKER);
        self::assertSame('bcc_invalid_request', $this->report(self::WRITER, self::POST)['error'] ?? null, 'their own');

        $reports = [];
        foreach ([self::OWNER, self::READER, self::TALKER] as $reporter) {
            self::assertSame(['comment_979810'], $this->shown(self::READER), 'not hidden yet');
            $filed = $this->report($reporter, self::POST);
            self::assertSame('created', $filed['status'] ?? null, (string) ($filed['message'] ?? ''));
            $reports[] = $filed['report_id'];
        }
        self::assertSame(self::NOT_FOUND, $this->thread(self::READER));
        self::assertNull($this->sectionOrNull(self::READER));

        self::assertTrue(Plugin::instance()->moderationQueueService()->resolve($reports[0], ModerationQueueService::ACTION_RESTORE, self::ADMIN)['ok'] ?? false);
        self::assertSame(['comment_979810'], $this->shown(self::READER));
        self::assertSame(1, $this->section(self::READER)['comment_count']);
    }

    public function testOnlyWhoSeesItCanReportIt(): void
    {
        $this->comment(0, self::TALKER);
        $this->level(self::OWNER, 40);

        foreach ([self::POST, self::FIRST] as $id) {
            self::assertSame('bcc_not_found', $this->report(self::READER, $id)['error'] ?? null, (string) $id);
        }
        self::assertSame('created', $this->report(self::OWNER, self::POST)['status'] ?? null);
    }

    public function testStaffSeeWhatItIsAndOpenItOnTheProfile(): void
    {
        global $wpdb;
        $this->comment(0, self::TALKER);
        foreach ([self::POST, self::FIRST, self::ORDINARY] as $id) {
            self::assertTrue($this->report(self::READER, $id)['ok'] ?? false);
        }

        $link = '/u/m979701?tab=activity&profile_post=979800';
        $all  = $this->queue();
        self::assertSame(
            ['profile_post', 'text', self::WRITER, $link],
            [$all[self::POST]['post_kind'], $all[self::POST]['preview'], $all[self::POST]['author_id'], $all[self::POST]['post_url']]
        );
        self::assertSame(['comment', $link], [$all[self::FIRST]['post_kind'], $all[self::FIRST]['post_url']]);
        self::assertStringContainsString('/post/', $all[self::ORDINARY]['post_url'], 'control: an ordinary post keeps its page');
        self::assertSame(
            [(string) self::ORDINARY],
            $wpdb->get_col('SELECT act_id FROM ' . TableRegistry::postShortcodes() . ' WHERE act_id BETWEEN 979800 AND 979899'),
            'nothing on a profile gets a link of its own'
        );

        self::assertSame([self::POST], array_keys($this->queue('profile_post')));
        self::assertSame([self::ORDINARY], array_keys($this->queue('status')));
    }

    // ── links ────────────────────────────────────────────────────────

    public function testOwnersOfNamesOnlyPostsOnProfiles(): void
    {
        $this->comment(0, self::TALKER);
        $repo = new ProfilePostRepository();

        self::assertSame([self::POST => self::OWNER], $repo->ownersOf([self::POST, self::ORDINARY, self::FIRST, 0, 979899]));
        self::assertSame([], $repo->ownersOf([]));

        $GLOBALS['wpdb']->failQueriesMatching = '/act_owner_id/';
        $this->expectException(RepositoryReadFailure::class);
        $repo->ownersOf([self::POST]);
    }

    public function testABellAboutACommentHereOpensTheProfile(): void
    {
        $links = new \ReflectionMethod(NotificationViewService::class, 'profilePostLinks');
        $view  = new NotificationViewService(Plugin::instance()->notificationRepository(), null, new ProfilePostRepository());
        $rows  = [
            (object) ['not_type' => NotificationType::COMMENT_RECEIVED, 'not_act_id' => (string) self::POST],
            (object) ['not_type' => NotificationType::MENTION, 'not_act_id' => (string) self::ORDINARY],
        ];

        self::assertSame([self::POST => '/u/m979701?tab=activity&profile_post=979800'], $links->invoke($view, $rows));

        $GLOBALS['wpdb']->failQueriesMatching = '/act_owner_id/';
        self::assertSame([], $links->invoke($view, $rows), 'the list still answers');
    }

    public function testTheBellAboutANewPostOpensTheReadersOwnProfile(): void
    {
        $row = (object) [
            'not_id'           => '1',
            'not_type'         => NotificationType::PROFILE_POST,
            'not_user_id'      => (string) self::OWNER,
            'not_from_user_id' => (string) self::WRITER,
            'not_act_id'       => (string) self::POST,
            'not_message'      => 'posted on your profile',
        ];
        $shape = (new \ReflectionMethod(NotificationViewService::class, 'shapeRow'))->invoke(null, $row);

        self::assertSame('/u/m979701?tab=activity&profile_post=979800', $shape['link'] ?? null);
    }

    public function testABellGoesOnlyToWhoWouldSeeThePost(): void
    {
        $post  = \BCC\Core\Repositories\PeepSoActivityRepository::getById(self::POST);
        self::assertNotNull($post);
        $would = static fn (int $who): bool => ProfilePostAccess::wouldShowTo($who, $post);

        self::assertSame([true, true, true], array_map($would, [self::OWNER, self::WRITER, self::READER]));

        $this->seedBlock(self::OWNER, self::READER);
        self::assertSame([true, true, false], array_map($would, [self::OWNER, self::WRITER, self::READER]));

        $this->level(self::OWNER, 40);
        self::assertSame([true, false], array_map($would, [self::OWNER, self::TALKER]));
    }

    /** The question the bells really ask, as the plugin wires it. */
    public function testTheBellsAskTheProfilesRule(): void
    {
        $dispatcher = Plugin::instance()->notificationDispatcher();
        $asks       = (new \ReflectionProperty($dispatcher, 'canViewActivity'))->getValue($dispatcher);

        self::assertTrue($asks(self::POST, self::READER));
        $this->seedBlock(self::OWNER, self::READER);
        self::assertFalse($asks(self::POST, self::READER));
    }

    // ── fixture ──────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function thread(int $viewer, int $on = self::POST): array
    {
        $this->actAs($viewer);

        return Plugin::instance()->commentService()->listByFeedId('feed_' . $on, $viewer, 'new', null, 50);
    }

    /** @return list<string> */
    private function shown(int $viewer): array
    {
        $thread = $this->thread($viewer);
        self::assertArrayNotHasKey('error', $thread, (string) ($thread['message'] ?? ''));

        return array_column($thread['items'], 'id');
    }

    /** @return array<string, mixed>|null the post as the section shows it */
    private function sectionOrNull(int $viewer): ?array
    {
        $this->actAs($viewer);
        $page = Plugin::instance()->profilePostService()->page($viewer, self::OWNER, 10, 0, 0);
        self::assertArrayNotHasKey('error', $page, (string) ($page['message'] ?? ''));

        return array_column($page['items'], null, 'id')[self::POST] ?? null;
    }

    /** @return array<string, mixed> */
    private function section(int $viewer): array
    {
        $post = $this->sectionOrNull($viewer);
        self::assertNotNull($post);

        return $post;
    }

    /** What PeepSo stores for a comment here: under kind 209, in the profile owner's stream. @return array<string, mixed> */
    private function write(int $author, ?string $replyTo = null): array
    {
        $this->actAs($author);
        $GLOBALS['__bcc_add_comment'] = function () use ($author): int {
            $this->comment(0, $author);

            return self::FIRST;
        };

        return Plugin::instance()->commentService()->createComment('feed_' . self::POST, $author, 'text', null, null, $replyTo);
    }

    /** @return array<string, mixed> */
    private function delete(int $viewer, int $n, int $on = self::POST): array
    {
        $this->actAs($viewer);

        return Plugin::instance()->commentService()->deleteComment('feed_' . $on, 'comment_' . (self::FIRST + $n), $viewer);
    }

    /** @param \Closure(): ?\WP_REST_Response $ask @return int|null the status of the refusal */
    private function gate(int $viewer, \Closure $ask): ?int
    {
        $this->actAs($viewer);

        return $ask()?->get_status();
    }

    /** @return array<string, mixed> */
    private function report(int $reporter, int $actId): array
    {
        $this->actAs($reporter);
        $filed = Plugin::instance()->contentReportService()->fileReport($reporter, 'feed_item', $actId, 'spam', '');
        if (isset($filed['report_id'])) {
            $credible = $this->createStub(RankCredibilityGate::class);
            $credible->method('isCredible')->willReturn(true);
            (new AutoHideService(Plugin::instance()->contentReportRepository(), Plugin::instance()->hiddenActivityRepository(), $credible))
                ->onContentReported($reporter, 'feed_item', $actId, $filed['report_id'], 'spam');
        }

        return $filed;
    }

    /** @return array<int, array<string, mixed>> this suite's targets, by id */
    private function queue(?string $kind = null): array
    {
        $targets = array_column(Plugin::instance()->moderationQueueService()->getQueue(0, 1, 50, ['post_kind' => $kind])['items'], 'target');
        $targets = array_column($targets, null, 'target_id');
        ksort($targets);

        return array_filter($targets, static fn (int $id): bool => $id >= self::POST && $id < self::POST + 100, ARRAY_FILTER_USE_KEY);
    }

    /** @return list<array<int, mixed>> what was sent about comments */
    private function actions(): array
    {
        return array_values(array_filter(
            $GLOBALS['__bcc_actions'],
            static fn (array $sent): bool => str_starts_with((string) $sent[0], 'bcc_') && str_contains((string) $sent[0], 'comment')
        ));
    }

    /** @return list<string> what the security log holds about this member */
    private function logged(int $member): array
    {
        global $wpdb;

        return $wpdb->get_col($wpdb->prepare('SELECT action FROM ' . TableRegistry::activity() . ' WHERE user_id = %d', $member));
    }

    private function actAs(int $viewer): void
    {
        $GLOBALS['__bcc_current_user'] = $viewer;
        $GLOBALS['__bcc_test_caps']    = $viewer === self::ADMIN ? ['manage_options'] : [];
    }

    private function level(int $member, int $level): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "REPLACE INTO {$wpdb->prefix}peepso_users (usr_id, usr_profile_acc) VALUES (%d, %d)",
            $member,
            $level
        )), $wpdb->last_error);
    }

    private function comment(int $n, int $author, ?int $replyTo = null, int $on = self::POST, int $module = 209): void
    {
        $this->row(self::FIRST + $n, $author, 'peepso-comment', $on, ['act_comment_module_id' => $module, 'act_owner_id' => self::OWNER]);
        if ($replyTo !== null) {
            update_post_meta(self::FIRST + $n, CommentRepository::PARENT_META_KEY, (string) (self::FIRST + $replyTo));
        }
    }

    /** @param array<string, int|string> $act */
    private function row(int $id, int $author, string $type, int $commentOn, array $act = []): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => $id, 'post_type' => $type, 'post_status' => 'publish', 'post_author' => $author,
            'post_excerpt' => '', 'post_content' => 'text', 'post_date_gmt' => '2026-01-01 10:00:00',
        ]), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert(PeepSoActivitiesTable::name(), $act + [
            'act_id' => $id, 'act_external_id' => $id, 'act_module_id' => '1', 'act_owner_id' => $author,
            'act_comment_object_id' => $commentOn, 'act_comment_module_id' => 0,
        ]), $wpdb->last_error);
    }

    private function buildTables(): void
    {
        global $wpdb;
        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        foreach (['post_excerpt' => 'TEXT NULL', 'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'"] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN {$column} {$definition}"), $wpdb->last_error);
            }
        }
        PeepSoActivitiesTable::ensure();
        $this->ensurePeepSoBlocksTable();
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_users (
            usr_id BIGINT UNSIGNED NOT NULL,
            usr_role VARCHAR(32) NOT NULL DEFAULT 'member',
            usr_profile_acc TINYINT NOT NULL DEFAULT 10,
            PRIMARY KEY (usr_id)
        ) DEFAULT CHARSET=utf8mb4"), $wpdb->last_error);
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}peepso_users");
        if (!in_array('usr_profile_acc', $columns, true)) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->prefix}peepso_users ADD COLUMN usr_profile_acc TINYINT NOT NULL DEFAULT 10"), $wpdb->last_error);
        }
        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();
        require_once dirname(__DIR__, 2) . '/includes/database/schema-post-shortcodes.php';
        bcc_trust_create_post_shortcodes_table();
        TableRegistry::flushExistenceCache();
    }

    /** Only this suite's own rows. */
    private function clean(): void
    {
        global $wpdb;
        $acts = PeepSoActivitiesTable::name();
        foreach ([
            "{$wpdb->users} WHERE ID BETWEEN 979701 AND 979799",
            "{$wpdb->prefix}peepso_users WHERE usr_id BETWEEN 979701 AND 979799",
            "{$wpdb->posts} WHERE ID BETWEEN 979800 AND 979899",
            "{$wpdb->postmeta} WHERE post_id BETWEEN 979800 AND 979899",
            "{$acts} WHERE act_id BETWEEN 979800 AND 979899",
            "{$wpdb->prefix}bcc_trust_stokes WHERE act_id BETWEEN 979800 AND 979899",
            TableRegistry::contentReports() . ' WHERE target_id BETWEEN 979800 AND 979899',
            TableRegistry::hiddenActivities() . ' WHERE act_id BETWEEN 979800 AND 979899',
            TableRegistry::postShortcodes() . ' WHERE act_id BETWEEN 979800 AND 979899',
            TableRegistry::activity() . ' WHERE user_id BETWEEN 979701 AND 979799',
        ] as $rows) {
            self::assertNotFalse($wpdb->query("DELETE FROM {$rows}"), $wpdb->last_error);
        }
    }
}
