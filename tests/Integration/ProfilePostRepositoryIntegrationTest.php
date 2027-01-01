<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\ProfilePostRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FeedActivityFixture.php';

/**
 * Posts on other members' profiles on real rows: the section's reads, the
 * counts behind the daily limits, and that no feed answers with one.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ProfilePostRepository::class)]
final class ProfilePostRepositoryIntegrationTest extends TestCase
{
    use FeedActivityFixture;

    private const OWNER       = 974101;
    private const OTHER_OWNER = 974102;
    private const WRITER      = 974103;
    private const OTHER       = 974104;

    private const PROFILE_POST = '209';
    private const STATUS       = '1';

    private int $nextId = 974200;
    private ProfilePostRepository $posts;
    private HiddenActivityRepository $hidden;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/moderation-integration-stubs.php';
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->posts  = new ProfilePostRepository();
        $this->hidden = new HiddenActivityRepository();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        foreach ($this->seededActivities as [$actId]) {
            $wpdb->delete($wpdb->prefix . 'bcc_hidden_activities', ['act_id' => $actId]);
        }
        $this->removeFeedActivities();
    }

    /** Returns the act id. */
    private function post(int $author = self::WRITER, int $owner = self::OWNER, string $module = self::PROFILE_POST, string $at = '2026-12-24 10:00:00', string $status = 'publish'): int
    {
        global $wpdb;

        $postId = $this->nextId++;
        $actId  = $this->nextId++;
        $this->seedFeedActivity($actId, $postId, $module, $author);
        self::assertNotFalse($wpdb->update($wpdb->posts, ['post_content' => "text {$actId}", 'post_status' => $status, 'post_date_gmt' => $at], ['ID' => $postId]), $wpdb->last_error);
        self::assertNotFalse($wpdb->update($wpdb->prefix . 'peepso_activities', ['act_owner_id' => $owner], ['act_id' => $actId]), $wpdb->last_error);

        return $actId;
    }

    /** @param list<array{act_id: int}> $rows @return list<int> */
    private static function ids(array $rows): array
    {
        return array_column($rows, 'act_id');
    }

    public function testTheSectionHasThisProfilesPostsNewestFirst(): void
    {
        $first  = $this->post();
        $second = $this->post(self::OTHER);
        $this->post(self::WRITER, self::OTHER_OWNER);
        $this->post(self::OWNER, self::OWNER, self::STATUS);

        $rows = $this->posts->pageOn(self::OWNER, 10);
        self::assertSame([$second, $first], self::ids($rows));
        self::assertSame(
            ['act_id' => $first, 'post_id' => $first - 1, 'author_id' => self::WRITER, 'owner_id' => self::OWNER, 'body' => "text {$first}", 'posted_at' => '2026-12-24 10:00:00'],
            $rows[1]
        );

        self::assertSame([$second], self::ids($this->posts->pageOn(self::OWNER, 1)));
        self::assertSame([$first], self::ids($this->posts->pageOn(self::OWNER, 1, $second)));
        self::assertSame([], $this->posts->pageOn(self::OWNER, 1, $first));
    }

    public function testHiddenAndTrashedPostsAreNotShown(): void
    {
        $shown   = $this->post();
        $hidden  = $this->post();
        $trashed = $this->post(status: 'trash');
        self::assertTrue($this->hidden->add($hidden, 0, 'admin_action'));

        self::assertSame([$shown], self::ids($this->posts->pageOn(self::OWNER, 10)));
        self::assertNotNull($this->posts->findShown($shown));
        self::assertNull($this->posts->findShown($hidden));
        self::assertNull($this->posts->findShown($trashed));

        self::assertNotNull($this->posts->findUndeleted($hidden), 'a hidden one can still be deleted');
        self::assertNull($this->posts->findUndeleted($trashed));
    }

    /** Deleting goes by this answer, so it must never name a post of another kind. */
    public function testAPostOfAnotherKindIsNeverFound(): void
    {
        $status = $this->post(module: self::STATUS);

        self::assertNull($this->posts->findUndeleted($status));
        self::assertNull($this->posts->findShown($status));
    }

    public function testTheCountsHoldDeletedPostsAndOnlyThisWritersSinceThen(): void
    {
        $this->post();
        $this->post(status: 'trash');
        $this->post(at: '2026-12-23 09:59:59');
        $this->post(at: '2026-12-23 10:00:00');
        $this->post(self::WRITER, self::OTHER_OWNER);
        $this->post(self::OTHER);
        $this->post(self::WRITER, self::OWNER, self::STATUS);

        self::assertSame(
            ['on_profile' => 3, 'total' => 4],
            $this->posts->writtenSince(self::WRITER, self::OWNER, '2026-12-23 10:00:00')
        );
        self::assertSame(
            ['on_profile' => 0, 'total' => 0],
            $this->posts->writtenSince(self::OWNER, self::WRITER, '2026-12-23 10:00:00')
        );
    }

    public function testAFailedReadThrows(): void
    {
        $id    = $this->post();
        $reads = [
            'page'   => fn () => $this->posts->pageOn(self::OWNER, 10),
            'shown'  => fn () => $this->posts->findShown($id),
            'delete' => fn () => $this->posts->findUndeleted($id),
            'counts' => fn () => $this->posts->writtenSince(self::WRITER, self::OWNER, '2026-12-23 10:00:00'),
        ];
        foreach ($reads as $name => $read) {
            foreach (['failQueriesMatching', 'failSilentlyMatching'] as $fault) {
                $GLOBALS['wpdb']->clearFaultInjection();
                $GLOBALS['wpdb']->{$fault} = '/a\.act_module_id = /';
                try {
                    $read();
                    self::fail("{$name}, {$fault}: answered instead of throwing");
                } catch (RepositoryReadFailure) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testTheWriterStoresItForMembersOnTheOwnersProfile(): void
    {
        global $wpdb;

        $seeded = $this->post(module: self::STATUS);
        $actId  = (new PeepSoActivityWriter())->insert(self::WRITER, self::OWNER, 'profile_post', $seeded - 1, PeepSoActivityWriter::ACCESS_MEMBERS);
        $this->seededActivities[] = [$actId, $seeded - 1];

        $row = $wpdb->get_row($wpdb->prepare("SELECT act_owner_id, act_module_id, act_access FROM {$wpdb->prefix}peepso_activities WHERE act_id = %d", $actId));
        self::assertSame([(string) self::OWNER, '209', '20'], [(string) $row->act_owner_id, (string) $row->act_module_id, (string) $row->act_access]);
    }

    /** With every gate off: what keeps the post out is its kind alone. */
    public function testNoFeedAnswersWithOne(): void
    {
        $profilePost = $this->post();
        $ordinary    = $this->post(self::WRITER, self::WRITER, self::STATUS);

        $reads = [
            'one author, as on a profile' => fn (): array => PeepSoActivityRepository::getActivities(authorIds: [self::WRITER], throwOnReadFailure: true),
            'the owner\'s own feed'       => fn (): array => PeepSoActivityRepository::getActivities(authorIds: [self::OWNER], throwOnReadFailure: true),
            'asked for by its number'     => fn (): array => PeepSoActivityRepository::getActivities(authorIds: [self::WRITER], moduleIds: [209], throwOnReadFailure: true),
            'everything'                  => fn (): array => PeepSoActivityRepository::getActivities(limit: 50, throwOnReadFailure: true),
        ];
        foreach ($reads as $name => $read) {
            $ids = array_map(static fn (object $row): int => (int) $row->act_id, $read());
            self::assertNotContains($profilePost, $ids, $name);
            if ($name === 'one author, as on a profile') {
                self::assertSame([$ordinary], $ids, 'the read itself works');
            }
        }
    }
}
