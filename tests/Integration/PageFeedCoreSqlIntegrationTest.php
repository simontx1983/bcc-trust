<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\PeepSoActivityRepository as Activities;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FeedActivityFixture.php';

/** Generated Core page-classification SQL, on both disposable CI engines. */
#[Group('integration')]
#[Group('mariadb')]
final class PageFeedCoreSqlIntegrationTest extends TestCase
{
    use FeedActivityFixture;

    private const BASE = 1322101;
    private const ACTOR = 1322301;
    private const COMMENTER = 1322302;

    protected function setUp(): void
    {
        $this->seedFeedActivity(self::BASE, self::BASE, '1', self::ACTOR);
        $this->seedFeedActivity(self::BASE + 1, self::BASE + 1, '207', self::ACTOR);
        $this->seedFeedActivity(self::BASE + 2, self::BASE + 2, '208', self::ACTOR);
        $this->page(1, 'bcc_page_post', 'page_status');
        $this->page(2, 'bcc_announcement', 'page_announcement');
        global $wpdb;
        foreach ([self::BASE, self::BASE + 1, self::BASE + 2] as $post) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post,
                'meta_key' => Activities::PAGE_TARGET_META, 'meta_value' => '1322501']));
        }
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_users (usr_id BIGINT UNSIGNED NOT NULL, usr_profile_acc SMALLINT NULL, PRIMARY KEY (usr_id))"));
        if ($wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}peepso_users LIKE 'usr_profile_acc'") === null) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->prefix}peepso_users ADD COLUMN usr_profile_acc SMALLINT NULL"));
        }
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->removeFeedActivities();
        $wpdb->delete($wpdb->prefix . 'peepso_users', ['usr_id' => self::ACTOR]);
    }

    public function testBothPageClassesHaveActualNamedRowsAndIdenticalMarkerDuplicatesRemainValid(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::BASE + 1,
            'meta_key' => '_bcc_activity_module', 'meta_value' => 'page_status']));
        self::assertSame('page_status', Activities::getById(self::BASE + 1, throwOnReadFailure: true)->bcc_page_class);
        self::assertSame('page_announcement', Activities::getById(self::BASE + 2, throwOnReadFailure: true)->bcc_page_class);
        self::assertSame('personal', Activities::getById(self::BASE, throwOnReadFailure: true)->bcc_page_class);
        $rows = Activities::getActivities(moduleIds: [1, 207, 208], onlyForPageId: 1322501, throwOnReadFailure: true);
        self::assertSame([self::BASE + 2, self::BASE + 1, self::BASE], array_map(static fn(object $row): int => (int) $row->act_id, $rows));
    }

    public function testMissingNullConflictNoncanonicalOrWrongModulePageMarkersNeverBecomePersonal(): void
    {
        global $wpdb;
        $post = self::BASE + 1;
        foreach ([[], [null], ['page_status', 'page_announcement'], ['PAGE_STATUS'], ['page_status ']] as $values) {
            $wpdb->delete($wpdb->postmeta, ['post_id' => $post, 'meta_key' => '_bcc_activity_module']);
            foreach ($values as $value) {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => '_bcc_activity_module', 'meta_value' => $value]));
            }
            self::assertNull(Activities::getById($post, throwOnReadFailure: true));
            self::assertSame([self::BASE], array_map(static fn(object $row): int => (int) $row->act_id,
                Activities::getActivities(moduleIds: [1, 207], limit: 1, onlyForPageId: 1322501, throwOnReadFailure: true)), 'Invalid page rows are excluded before LIMIT.');
        }
        $this->page(1, 'bcc_page_post', 'page_status');
        self::assertNotFalse($wpdb->update(PeepSoActivitiesTable::name(), ['act_module_id' => '205'], ['act_id' => $post]));
        self::assertNull(Activities::getById($post, throwOnReadFailure: true), 'A page marker on another public module cannot select personal normalization.');
        self::assertNotFalse($wpdb->update(PeepSoActivitiesTable::name(), ['act_module_id' => '207', 'act_owner_id' => self::ACTOR], ['act_id' => $post]));
        self::assertNull(Activities::getById($post, throwOnReadFailure: true), 'Page activity owner must remain neutral.');
    }

    public function testPersonalAuthorAndEveryGroupScopeExcludePageRowsBeforeLimit(): void
    {
        global $wpdb;
        self::assertSame([self::BASE], array_map(static fn(object $row): int => (int) $row->act_id,
            Activities::getActivities(authorIds: [self::ACTOR], moduleIds: [1, 207, 208], limit: 1, throwOnReadFailure: true)));
        foreach ([self::BASE, self::BASE + 1, self::BASE + 2] as $post) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => 'peepso_group_id', 'meta_value' => '1322401']));
        }
        foreach ([['onlyForGroupId' => 1322401], ['onlyForGroupIds' => [1322401]]] as $scope) {
            $rows = Activities::getActivities(...array_merge(['moduleIds' => [1, 207, 208], 'limit' => 1, 'throwOnReadFailure' => true], $scope));
            self::assertSame([self::BASE], array_map(static fn(object $row): int => (int) $row->act_id, $rows));
        }
    }

    public function testPageOwnAccessKeepsTheCanonicalLadderAndDoesNotUsePersonalProfileLevel(): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->prefix . 'peepso_users', ['usr_id' => self::ACTOR]);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => self::ACTOR, 'usr_profile_acc' => 40]));
        foreach ([0 => [true, true, true], 10 => [true, true, true], 20 => [false, true, true],
            30 => [false, false, true], 40 => [false, false, false], 99 => [false, false, false]] as $level => $expected) {
            foreach ([1, 2] as $offset) {
                self::assertNotFalse($wpdb->update(PeepSoActivitiesTable::name(), ['act_access' => $level], ['act_id' => self::BASE + $offset]));
                foreach ([[0, null], [self::COMMENTER, []], [self::COMMENTER, [self::ACTOR]]] as $index => [$viewer, $friends]) {
                    $row = Activities::getById(self::BASE + $offset, viewerFriendIds: $friends, enforcePostVisibility: true,
                        viewerId: $viewer, throwOnReadFailure: true);
                    self::assertSame($expected[$index], $row !== null, "offset={$offset}, level={$level}, viewer-index={$index}");
                }
            }
        }
        self::assertNull(Activities::getById(self::BASE, enforcePostVisibility: true, viewerId: self::COMMENTER, throwOnReadFailure: true), 'Legacy personal profile privacy remains unchanged.');
    }

    public function testPageArtifactsGainNoPersonalContributionWhileOtherMembersCommentsRemainTheirOwn(): void
    {
        global $wpdb;
        $this->seedFeedActivity(self::BASE + 3, self::BASE + 3, '205', self::ACTOR);
        $this->seedFeedActivity(self::BASE + 4, self::BASE + 4, '1', self::COMMENTER);
        self::assertNotFalse($wpdb->update(PeepSoActivitiesTable::name(), ['act_owner_id' => 0,
            'act_comment_object_id' => self::BASE + 1, 'act_comment_module_id' => 207], ['act_id' => self::BASE + 4]));
        $modules = Activities::aggregateByModule(self::ACTOR, '1999-01-01 00:00:00');
        ksort($modules);
        self::assertSame([1 => 1, 205 => 1], $modules);
        self::assertSame([1 => 1], Activities::aggregateByModule(self::COMMENTER, '1999-01-01 00:00:00'));
        self::assertSame(2, array_sum(array_column(Activities::aggregateByDay(self::ACTOR, '1999-01-01 00:00:00'), 'count')));
    }

    private function page(int $offset, string $type, string $marker): void
    {
        global $wpdb;
        $post = self::BASE + $offset;
        self::assertNotFalse($wpdb->update($wpdb->posts, ['post_type' => $type], ['ID' => $post]));
        self::assertNotFalse($wpdb->update(PeepSoActivitiesTable::name(), ['act_owner_id' => 0], ['act_id' => $post]));
        $wpdb->delete($wpdb->postmeta, ['post_id' => $post, 'meta_key' => '_bcc_activity_module']);
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => '_bcc_activity_module', 'meta_value' => $marker]));
    }
}
