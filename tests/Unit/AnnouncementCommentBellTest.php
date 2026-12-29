<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Services\AnnouncementCommentService;
use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\PushDispatcher;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * E-700: a comment under an announcement rings one bell, for whoever operates
 * the page now, and no second one until that bell was read.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AnnouncementCommentBellTest extends TestCase
{
    private const MEMBER       = 5;
    private const OPERATOR     = 70;
    private const NEW_OPERATOR = 71;
    private const PAGE         = 901;
    private const NOTICE       = 5002;
    private const SECOND       = 5003;

    protected function setUp(): void
    {
        foreach (['announcement-comment-bell', 'mention-audience', 'announcement-standing-scripted', 'announcement-endpoint', 'profile-access', 'secret-page-announcement'] as $stubs) {
            require_once dirname(__DIR__) . "/Stubs/{$stubs}-stubs.php";
        }
        $bare       = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $dispatcher = new NotificationDispatcher(
            $bare(PageOwnerResolver::class),
            new PushDispatcher($bare(PushSubscriptionRepository::class)),
            $bare(CommentRepository::class),
            static fn (int $actId, int $viewerId): bool => true
        );

        $GLOBALS['wpdb']      = new \AnnouncementCommentBellWpdb();
        $GLOBALS['__bcc_mna'] = [
            'meta'   => [self::MEMBER => ['bcc_handle' => 'member'], 6 => ['bcc_handle' => 'other'], self::OPERATOR => ['bcc_handle' => 'operator']]
                + [self::NEW_OPERATOR => []],
            'transients' => [], 'bells' => [], 'pushes' => [], 'logs' => [],
        ];
        $GLOBALS['__bcc_acb'] = [
            'operators'  => [self::PAGE => ['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::OPERATOR]],
            'events'     => [],
            'listener'   => $dispatcher->onAnnouncementComment(...),
            'read_fails' => false,
            'blocked'    => [],
            'read'       => [],
        ];
        $GLOBALS['__bcc_options']         = ['bcc_announcements_enabled' => '1'];
        $GLOBALS['__bcc_profile_access']  = ['viewer_id' => self::MEMBER, 'is_admin' => false];
        $GLOBALS['__bcc_viewer_standing'] = [
            'authenticated' => true, 'suspended' => false, 'fraud_locked' => false,
            'good_standing' => true, 'standing_known' => true, 'user_id' => self::MEMBER,
        ];
        $GLOBALS['__bcc_posts'] = [self::PAGE => \bcc_ann_post(self::PAGE, 'peepso-page', self::OPERATOR, 0, 'open-page')];
        $GLOBALS['__bcc_ann']   = ['rows' => [], 'public' => [], 'secret' => [], 'calls' => []];
        foreach ([self::NOTICE => 'Upgrade &amp; restart', self::SECOND => 'Second notice'] as $id => $title) {
            $GLOBALS['__bcc_posts'][$id]             = \bcc_ann_post($id, 'bcc_announcement', self::OPERATOR, self::PAGE);
            $GLOBALS['__bcc_posts'][$id]->post_title = $title;
            $GLOBALS['__bcc_ann']['public'][self::PAGE . ':' . $id] = \bcc_ann_row($id, $title);
        }
    }

    private static function comment(int $from = self::MEMBER, int $notice = self::NOTICE, string $body = 'hello'): void
    {
        (new AnnouncementCommentService())->create($notice, $from, $body, false);
    }

    /** @return list<int> who was told, in order */
    private static function told(): array
    {
        return array_column($GLOBALS['__bcc_mna']['bells'], 'to');
    }

    public function testACommentTellsTheOperatorOnce(): void
    {
        self::comment();

        self::assertSame([[self::MEMBER, self::NOTICE, self::PAGE, 77]], $GLOBALS['__bcc_acb']['events']);
        self::assertSame([[
            'to'          => self::OPERATOR,
            'from'        => self::MEMBER,
            'type'        => 'bcc_comment_received',
            'external_id' => self::NOTICE,
            'act_id'      => 0,
            'message'     => '@member commented on your announcement "Upgrade & restart".',
        ]], $GLOBALS['__bcc_mna']['bells']);
        self::assertSame([], $GLOBALS['__bcc_mna']['pushes'], 'no push, and no time window either');
    }

    public function testMoreCommentsStayQuietUntilTheBellIsRead(): void
    {
        self::comment();
        self::comment(6);
        self::comment();
        self::assertSame([self::OPERATOR], self::told());

        self::comment(6, self::SECOND);
        self::assertSame([self::NOTICE, self::SECOND], array_column($GLOBALS['__bcc_mna']['bells'], 'external_id'), 'each announcement has its own bell');

        $GLOBALS['__bcc_acb']['read'] = [0];
        self::comment(6);
        self::assertCount(3, self::told(), 'read, so the next comment rings again');
    }

    public function testAfterAHandOverTheNewOperatorIsTold(): void
    {
        self::comment();
        $GLOBALS['__bcc_acb']['operators'][self::PAGE]['user_id'] = self::NEW_OPERATOR;
        self::comment();

        self::assertSame([self::OPERATOR, self::NEW_OPERATOR], self::told());
    }

    public function testNobodyIsToldOfTheirOwnCommentOrOfAPageWithoutOneOperator(): void
    {
        self::comment(self::OPERATOR);
        foreach ([ClaimRepository::OPERATOR_UNCLAIMED, ClaimRepository::OPERATOR_AMBIGUOUS] as $state) {
            $GLOBALS['__bcc_acb']['operators'][self::PAGE] = ['state' => $state, 'user_id' => null];
            self::comment();
        }

        self::assertCount(3, $GLOBALS['__bcc_acb']['events'], 'all three comments were stored');
        self::assertSame([], self::told());
    }

    /** The operator can't see that bell any more, so they could never read it. */
    public function testABellFromABlockedMemberDoesNotSilenceTheOthers(): void
    {
        self::comment(6);
        $GLOBALS['__bcc_acb']['blocked'] = [6];
        self::comment();

        self::assertSame([6, self::MEMBER], array_column($GLOBALS['__bcc_mna']['bells'], 'from'));
    }

    public function testAnUnreadableBellListRingsAnyway(): void
    {
        self::comment();
        $GLOBALS['__bcc_acb']['read_fails'] = true;
        self::comment();

        self::assertCount(2, self::told());
    }

    public function testTheSwitchForCommentsAppliesHereToo(): void
    {
        $GLOBALS['__bcc_mna']['meta'][self::OPERATOR]['bcc_notif_pref_bell_bcc_comment_received'] = '0';
        self::comment();

        self::assertCount(1, $GLOBALS['__bcc_acb']['events']);
        self::assertSame([], self::told());
    }

    public function testARefusedCommentTellsNobody(): void
    {
        self::comment(body: '   ');
        $GLOBALS['__bcc_viewer_standing']['good_standing'] = false;
        self::comment();

        self::assertSame([], $GLOBALS['__bcc_acb']['events']);
        self::assertSame([], self::told());
    }

    public function testThePluginListens(): void
    {
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Plugin.php');

        self::assertSame(1, preg_match(
            "/add_action\('bcc_announcement_comment_created', function \(int (\\\$\w+), int (\\\$\w+), int (\\\$\w+)\): void \{\s+"
            . "\\\$this->notificationDispatcher\(\)->onAnnouncementComment\(\\1, \\2, \\3\);\s+\}, 30, 3\);/",
            $plugin
        ));
    }
}
