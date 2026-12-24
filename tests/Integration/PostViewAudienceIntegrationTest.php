<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PostReachRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\GroupsService;
use BCC\Trust\Core\Services\PostViewRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FeedActivityFixture.php';

/**
 * A view counts only when this viewer may see the post: the recorder, the
 * visibility check and every read behind it against real SQL.
 *
 * Only the WordPress reads of the COMMUNITY's own post come from the
 * halls-gate fixture stubs (the harness has no `get_post`), hence the
 * separate processes. What it costs is pinned too: a view is recorded for
 * every rendered post.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(PostViewRecorder::class)]
#[CoversClass(FeedItemReportVisibility::class)]
final class PostViewAudienceIntegrationTest extends TestCase
{
    use FeedActivityFixture;

    private const ACT_ID   = 2400000201;
    private const POST_ID  = 2400000201;
    private const GROUP_ID = 2400000301;
    private const AUTHOR   = 970201;
    private const MEMBER   = 970202;
    private const STRANGER = 970203;

    /** @var list<string> PeepSo tables this test created */
    private array $ours = [];

    protected function setUp(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Stubs/halls-gate-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/moderation-integration-stubs.php';
        $GLOBALS['__bcc_halls_gate_fixture'] = [];
        $GLOBALS['__bcc_test_actions']       = [];
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'integration-key-for-post-view-tests');
        }

        $base = dirname(__DIR__, 2) . '/includes/database/';
        // Only where no other suite built it: this harness prints "already
        // exists", and output from a separate process is an error.
        foreach ([
            'post-reach-daily'  => ['bcc_trust_post_reach_daily', 'bcc_trust_create_post_reach_daily_table'],
            'post-view-dedupe'  => ['bcc_trust_post_view_dedupe', 'bcc_trust_create_post_view_dedupe_table'],
            'hidden-activities' => ['bcc_hidden_activities', 'bcc_trust_create_hidden_activities_table'],
        ] as $file => [$table, $create]) {
            if (!self::tableExists($wpdb->prefix . $table)) {
                require_once $base . 'schema-' . $file . '.php';
                $create();
            }
        }
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_trust_post_reach_daily WHERE post_id = " . self::ACT_ID);

        $this->ensure('peepso_users', 'usr_id BIGINT UNSIGNED NOT NULL, usr_profile_acc TINYINT NOT NULL DEFAULT 10, PRIMARY KEY (usr_id)');
        $this->ensure('peepso_group_members', "gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, gm_user_id BIGINT UNSIGNED NOT NULL, gm_group_id BIGINT UNSIGNED NOT NULL, gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member', PRIMARY KEY (gm_id)");
        $this->seedFeedActivity(self::ACT_ID, self::POST_ID, '1', self::AUTHOR);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_trust_post_reach_daily WHERE post_id = " . self::ACT_ID);
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id = " . self::AUTHOR);
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_group_members WHERE gm_group_id = " . self::GROUP_ID);
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id = " . self::GROUP_ID);
        foreach ($this->ours as $table) {
            $wpdb->query("DROP TABLE IF EXISTS {$table}");
        }
        $this->removeFeedActivities();
    }

    public function testAnOrdinaryPostCountsForEverybody(): void
    {
        self::assertSame('counted', $this->view(self::STRANGER));
        self::assertSame('counted', $this->view(0));
        self::assertSame(2, $this->views());
    }

    public function testAMembersOnlyPostCountsForAMemberAndNotSignedOut(): void
    {
        $this->audience(20);

        self::assertSame('ignored', $this->view(0));
        self::assertSame('counted', $this->view(self::STRANGER));
        self::assertSame(1, $this->views());
    }

    public function testAPostOnlyItsAuthorSeesCountsForNobody(): void
    {
        $this->audience(40);

        self::assertSame('ignored', $this->view(self::STRANGER));
        self::assertSame('ignored', $this->view(0));
        self::assertSame('ignored_author', PostViewRecorder::record(self::ACT_ID, 'feed', self::AUTHOR));
        self::assertSame(0, $this->views());
    }

    public function testAClosedCommunitysPostCountsForItsMembersOnly(): void
    {
        $this->community(privacy: 1);

        self::assertSame('ignored', $this->view(self::STRANGER));
        self::assertSame('counted', $this->view(self::MEMBER));
        self::assertSame(1, $this->views());
    }

    /** In a community the community decides, not the author's own profile level. */
    public function testAFellowMembersViewCountsWhenTheAuthorsProfileIsPrivate(): void
    {
        global $wpdb;
        $this->community(privacy: 1);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => self::AUTHOR, 'usr_profile_acc' => 40]), $wpdb->last_error);

        self::assertSame('ignored', $this->view(self::STRANGER));
        self::assertSame('counted', $this->view(self::MEMBER));
    }

    public function testAnOfflineCommunitysPostCountsForNobody(): void
    {
        $this->community(privacy: 0, status: 'unpublish');

        self::assertSame('ignored', $this->view(self::STRANGER));
        self::assertSame('ignored', $this->view(self::MEMBER));
        self::assertSame(0, $this->views());
    }

    public function testACommentsActIsNotAPost(): void
    {
        global $wpdb;
        $wpdb->update(PeepSoActivitiesTable::name(), ['act_comment_object_id' => 77, 'act_comment_module_id' => 1], ['act_id' => self::ACT_ID]);

        self::assertSame('ignored', $this->view(self::STRANGER));
    }

    /**
     * The check runs once per rendered post. An ordinary post takes three
     * reads, as many as before the audience was asked; a community's post
     * three more (its kind, its privacy, the viewer's membership).
     */
    public function testWhatTheCheckReads(): void
    {
        self::assertSame(3, $this->readsOfTheCheck(self::STRANGER), 'an ordinary post');

        $this->community(privacy: 1);
        self::assertSame(6, $this->readsOfTheCheck(self::MEMBER), "a community's post");
    }

    /** @return 'counted'|'ignored'|string both kinds of event must agree */
    private function view(int $viewer): string
    {
        $view  = PostViewRecorder::record(self::ACT_ID, 'feed', $viewer);
        $visit = PostViewRecorder::recordProfileVisit(self::ACT_ID, 'feed', $viewer);

        if ($view === 'ignored_unknown_post' && $visit === 'ignored_unknown_post') {
            return 'ignored';
        }

        // A second call for the same reader, or a reader without any code
        // (signed out, no address), is a repeat: it still got past the check.
        return in_array($view, ['counted_unique', 'counted_repeat'], true) && in_array($visit, ['counted', 'ignored_repeat'], true)
            ? 'counted'
            : "{$view}/{$visit}";
    }

    private function views(): int
    {
        $reach = PostReachRepository::reachForPost(self::ACT_ID);
        self::assertNotNull($reach);

        return $reach['views'];
    }

    private function readsOfTheCheck(int $viewer): int
    {
        global $wpdb;
        $check = new FeedItemReportVisibility(
            new GroupsService(new ReputationRepository(), new GroupContextResolver()),
            new HiddenActivityRepository()
        );
        $wpdb->resetQueryCount();
        self::assertNotNull($check->visibleRow($viewer, self::ACT_ID));

        return $wpdb->queryCount;
    }

    private function audience(int $level): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->update(PeepSoActivitiesTable::name(), ['act_access' => $level], ['act_id' => self::ACT_ID]), $wpdb->last_error);
    }

    /** The post becomes a members-only post of a community MEMBER belongs to. */
    private function community(int $privacy, string $status = 'publish'): void
    {
        global $wpdb;
        $GLOBALS['__bcc_halls_gate_fixture'][self::GROUP_ID] = [
            'post_type'   => 'peepso-group',
            'post_status' => $status,
            'meta'        => ['_bcc_group_kind' => '', 'peepso_group_privacy' => (string) $privacy],
        ];
        foreach ([
            [self::GROUP_ID, 'peepso_group_privacy', (string) $privacy],
            [self::POST_ID, 'peepso_group_id', (string) self::GROUP_ID],
            [self::POST_ID, '_bcc_post_visibility', 'members_only'],
        ] as [$post, $key, $value]) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
        }
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', [
            'gm_user_id' => self::MEMBER, 'gm_group_id' => self::GROUP_ID, 'gm_user_status' => 'member',
        ]), $wpdb->last_error);
    }

    private static function tableExists(string $table): bool
    {
        global $wpdb;

        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }

    /** A PeepSo-owned table, created only where no other suite built it. */
    private function ensure(string $name, string $columns): void
    {
        global $wpdb;
        $table = $wpdb->prefix . $name;
        if (self::tableExists($table)) {
            return;
        }
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS `{$table}` ({$columns})"), $wpdb->last_error);
        $this->ours[] = $table;
    }
}
