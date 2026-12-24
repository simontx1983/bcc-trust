<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PhotoRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\REST\UserAlbumPhotosEndpoint;
use BCC\Trust\Core\REST\UserAlbumsEndpoint;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\GroupsService;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Support\PeepSoAlbumAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * Profile albums follow each post's audience, proved on REAL ROWS through the
 * two routes:
 *   - GET /users/{slug}/albums/{id}/photos lists a photo exactly when the
 *     viewer may see the post it came from;
 *   - GET /users/{slug}/albums counts those same photos, and its cover is one
 *     of them or none.
 *
 * Every photo sits in ONE public album, so any difference between two viewers
 * is the audience of the posts. Real: posts, activities, group, membership,
 * block, profile-level, score and hidden rows, bcc-core's queries and the
 * whole service path. Doubled: PeepSo's runtime classes and the session.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(UserAlbumPhotosEndpoint::class)]
#[CoversClass(UserAlbumsEndpoint::class)]
#[CoversClass(PeepSoAlbumAccess::class)]
#[CoversClass(PhotoRepository::class)]
final class AlbumPhotoAudienceIntegrationTest extends TestCase
{
    private const AUTHOR     = 5301;
    private const MEMBER     = 5302; // active in the open, closed and secret groups
    private const OUTSIDER   = 5303; // signed in, in no group
    private const BANNED     = 5304; // a member row AND a banned row in every group
    private const FORMER     = 5305; // was a member, left
    private const BLOCKER    = 5306; // blocks the author
    private const BLOCKED    = 5307; // the author blocks them
    private const ADMIN      = 5308;
    private const BANNED_ONLY = 5309; // a banned row in every group, no other
    private const ANONYMOUS  = 0;

    private const G_OPEN   = 95301;
    private const G_CLOSED = 95302;
    private const G_SECRET = 95303;

    private const ALBUM = 7301;

    /** The feed's activity query (bcc-core getActivities()). */
    private const FEED_READ = '/SELECT DISTINCT a\.act_id/';

    /** @var array<string, int> fixture name => pho_id */
    private array $photo = [];

    /** @var array<string, int> fixture name => wp_post id */
    private array $post = [];

    /** @var list<int> */
    private array $postIds = [];

    /** @var list<int> */
    private array $hiddenActIds = [];

    private int $clock = 0;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/album-photo-audience-stubs.php';

        $GLOBALS['__bcc_actions']        = [];
        $GLOBALS['__bcc_throttle_calls'] = [];
        $GLOBALS['__bcc_test_caps']      = [];
        $GLOBALS['__bcc_primed_posts']   = [];
        Logger::reset();

        $this->buildTables();
        $this->removeFixtures();

        $this->insertGroup(self::G_OPEN, '0');
        $this->insertGroup(self::G_CLOSED, '1');
        $this->insertGroup(self::G_SECRET, '2');
        foreach ([self::G_OPEN, self::G_CLOSED, self::G_SECRET] as $g) {
            $this->joinGroup(self::MEMBER, $g, 'member');
            $this->joinGroup(self::BANNED, $g, 'member');
            $this->joinGroup(self::BANNED, $g, 'banned');
            $this->joinGroup(self::BANNED_ONLY, $g, 'banned');
        }

        $this->insert('peepso_photos_album', [
            'pho_album_id'     => self::ALBUM,
            'pho_owner_id'     => self::AUTHOR,
            'pho_post_id'      => 0,
            'pho_album_acc'    => PeepSoAlbumAccess::ACCESS_PUBLIC,
            'pho_album_name'   => 'Stream Photos',
            'pho_system_album' => 3,
        ]);

        // Outside any group, one per audience.
        $this->photoPost('everyone', access: 10);
        $this->photoPost('members', access: 20);
        $this->photoPost('friends', access: 30);
        $this->photoPost('onlyMe', access: 40);

        // In a group, by the post's own visibility.
        $this->photoPost('openMembers', self::G_OPEN, 'members_only');
        $this->photoPost('openGroup', self::G_OPEN, 'public_group');
        $this->photoPost('closedMembers', self::G_CLOSED, 'members_only');
        $this->photoPost('closedGroup', self::G_CLOSED, 'public_group');
        $this->photoPost('closedNoMarker', self::G_CLOSED, null);
        // Shared with everyone while the group was closed (1), and while it was still open (0).
        $this->photoPost('closedShared', self::G_CLOSED, 'public_all', privacyAtPost: '1');
        $this->photoPost('closedSharedWhenOpen', self::G_CLOSED, 'public_all', privacyAtPost: '0');
        $this->photoPost('secretMembers', self::G_SECRET, 'members_only');
        $this->photoPost('secretGroup', self::G_SECRET, 'public_group');

        // Posts no feed shows.
        $this->photoPost('trashed', status: 'trash');
        $this->photoPost('draft', status: 'draft');
        $this->photoPost('moderated');
        $this->hide($this->post['moderated']);
        $this->photoPost('comment', commentOn: $this->post['everyone']);
        $this->photoPost('pagePost', module: 207, postType: 'bcc_page_post');
        $this->photoPost('erased');
        $this->eraseFixturePost($this->post['erased']);

        // No post at all: the album's own access is all there is.
        $this->photo['noPost'] = $this->insertPhoto(0);

        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->removeFixtures();
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        unset($GLOBALS['__bcc_current_user'], $GLOBALS['__bcc_test_caps'], $GLOBALS['__bcc_primed_posts']);
    }

    // ── who sees what ───────────────────────────────────────────────────

    /** @return array<string, array{0: int, 1: list<string>}> */
    public static function viewers(): array
    {
        $anonymous = ['noPost', 'everyone', 'openGroup', 'closedShared'];
        $signedIn  = [...$anonymous, 'members'];

        return [
            'signed out'                    => [self::ANONYMOUS, $anonymous],
            'signed in, not in the groups'  => [self::OUTSIDER, $signedIn],
            'a former member'               => [self::FORMER, $signedIn],
            'a member of the groups'        => [self::MEMBER, [
                ...$signedIn,
                'openMembers',
                'closedMembers', 'closedGroup', 'closedNoMarker', 'closedSharedWhenOpen',
                'secretMembers', 'secretGroup',
            ]],
            // The ranked membership (F-354): the ban wins, so both are no member. What
            // is left is every non-member's: the public_group photo of the OPEN group,
            // and nothing that needs membership of the closed or the secret one.
            'banned, no other row'          => [self::BANNED_ONLY, $signedIn],
            'banned beside a member row'    => [self::BANNED, $signedIn],
            'a viewer who blocks the owner' => [self::BLOCKER, []],
            'a viewer the owner blocks'     => [self::BLOCKED, []],
            // §F-02's exemption, and only that: a group they are not in stays the group's.
            'an administrator'              => [self::ADMIN, [...$signedIn, 'friends', 'onlyMe']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('viewers')]
    public function testTheAlbumListsAndCountsExactlyTheViewersPhotos(int $viewer, array $expected): void
    {
        $this->actAs($viewer);
        if ($viewer === self::ADMIN) {
            $GLOBALS['__bcc_test_caps'] = ['manage_options'];
        }

        self::assertEqualsCanonicalizing($expected, $this->photoNames());
        self::assertSame(count($expected), $this->album()['photo_count'], 'the count is of the same photos');
    }

    /** Every photo, whatever became of its post or of the author's own membership. */
    public function testTheOwnerSeesEveryPhotoOfTheirOwn(): void
    {
        $this->actAs(self::AUTHOR);

        self::assertEqualsCanonicalizing(array_keys($this->photo), $this->photoNames());
        self::assertSame(count($this->photo), $this->album()['photo_count']);
    }

    /** The two tabs of the same profile are the reference: nothing here that neither shows. */
    public function testEveryListedPhotoOutsideTheGroupsIsOnTheActivityTab(): void
    {
        foreach ([self::ANONYMOUS, self::OUTSIDER] as $viewer) {
            $this->actAs($viewer);
            $wall = [];
            foreach (Plugin::instance()->feedRankingService()->getActivityForAuthor(self::AUTHOR, $viewer, null, 50)['items'] as $item) {
                $wall[] = (int) $item['external_id'];
            }

            $expected = array_diff($this->photoNames(), ['noPost', 'openGroup']);
            self::assertEqualsCanonicalizing(
                array_map(fn (string $name): int => $this->post[$name], array_values($expected)),
                $wall,
                "viewer {$viewer}"
            );
        }
    }

    /** @return array<string, array{0: string}> */
    public static function notPublished(): array
    {
        // `unpublish` is the status PeepSo's bulk action writes.
        return ['unpublish' => ['unpublish'], 'trash' => ['trash'], 'private' => ['private'], 'draft' => ['draft']];
    }

    /**
     * ⭐ While the groups are not published, their photos are in the album for
     * the owner alone, their posts leave the owner's Activity tab, and no
     * viewer opens one by its link, the author included; one shared with
     * everyone while its group was closed is no exception. Published again,
     * everyone has exactly what they had. bcc-core's own status listener
     * drops the list cached before each change.
     */
    #[DataProvider('notPublished')]
    public function testPhotosOfGroupsThatAreNotPublishedAreShownOnlyToTheirOwner(string $status): void
    {
        $this->photoPost('openShared', self::G_OPEN, 'public_all', privacyAtPost: '0');
        foreach ([self::G_OPEN, self::G_CLOSED, self::G_SECRET] as $g) {
            $this->joinGroup(self::AUTHOR, $g, 'member_owner');
        }
        $names   = ['openShared', 'openGroup', 'openMembers', 'closedShared', 'closedGroup', 'closedMembers', 'closedSharedWhenOpen', 'secretGroup', 'secretMembers'];
        $viewers = [self::AUTHOR, self::MEMBER, self::OUTSIDER, self::ANONYMOUS];
        $seen    = function () use ($viewers, $names): array {
            $out = [];
            foreach ($viewers as $viewer) {
                $this->actAs($viewer);
                $out[$viewer] = [
                    'album'  => $this->photoNames(),
                    'count'  => $this->album()['photo_count'],
                    'wall'   => $this->wallNames($viewer),
                    'direct' => $this->directlyVisible($viewer, $names),
                ];
            }

            return $out;
        };

        $before = $seen();
        self::assertContains('openShared', $before[self::ANONYMOUS]['album'], 'control');
        self::assertContains('openShared', $before[self::ANONYMOUS]['wall'], 'control');
        self::assertSame($names, $before[self::MEMBER]['direct'], 'control: a member opens them all');
        self::assertSame($names, $before[self::AUTHOR]['direct'], 'control: so does their author');

        foreach ([self::G_OPEN, self::G_CLOSED, self::G_SECRET] as $g) {
            $this->setGroupStatus($g, $status);
        }
        $offline = $seen();

        self::assertSame($before[self::AUTHOR]['album'], $offline[self::AUTHOR]['album'], 'the owner keeps their own album');
        self::assertSame($before[self::AUTHOR]['count'], $offline[self::AUTHOR]['count']);
        self::assertEqualsCanonicalizing(['noPost', 'everyone'], $offline[self::ANONYMOUS]['album']);
        foreach ([self::OUTSIDER, self::MEMBER] as $viewer) {
            self::assertEqualsCanonicalizing(['noPost', 'everyone', 'members'], $offline[$viewer]['album'], "viewer {$viewer}");
            self::assertSame(3, $offline[$viewer]['count'], "viewer {$viewer}");
        }
        foreach ($viewers as $viewer) {
            self::assertSame([], array_values(array_intersect($names, $offline[$viewer]['wall'])), "viewer {$viewer}, Activity tab");
            self::assertSame([], $offline[$viewer]['direct'], "viewer {$viewer}, direct link");
        }

        foreach ([self::G_OPEN, self::G_CLOSED, self::G_SECRET] as $g) {
            $this->setGroupStatus($g, 'publish');
        }

        self::assertSame($before, $seen(), 'published again');
    }

    /** Membership is read now, not as it was when the photo was posted. */
    public function testJoiningTheGroupLaterBringsItsEarlierPhotos(): void
    {
        $this->actAs(self::OUTSIDER);
        self::assertNotContains('closedMembers', $this->photoNames(), 'control: not a member yet');

        $this->joinGroup(self::OUTSIDER, self::G_CLOSED, 'member');

        self::assertContains('closedMembers', $this->photoNames());
    }

    public function testLeavingTheGroupTakesItsPhotosAway(): void
    {
        global $wpdb;
        $this->actAs(self::MEMBER);
        self::assertContains('closedMembers', $this->photoNames(), 'control: a member');

        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}peepso_group_members WHERE gm_user_id = %d", self::MEMBER));
        $names = $this->photoNames();

        self::assertNotContains('closedMembers', $names);
        self::assertNotContains('openMembers', $names);
        self::assertContains('openGroup', $names);
    }

    /** @return iterable<string, array{0: int, 1: list<string>, 2: list<string>}> group, its photos left in the album, its photos gone */
    public static function groupsToDelete(): iterable
    {
        yield 'the open group'   => [self::G_OPEN, [], ['openMembers', 'openGroup']];
        yield 'the closed group' => [self::G_CLOSED, ['closedShared'], ['closedMembers', 'closedGroup', 'closedNoMarker']];
        yield 'the secret group' => [self::G_SECRET, [], ['secretMembers', 'secretGroup']];
    }

    /**
     * A group that no longer exists: what its author shared with everyone
     * stays in the album, everything else of it is the owner's alone. No
     * post of it opens by its own link: a group that is gone is not published.
     *
     * @param list<string> $stays
     * @param list<string> $leaves
     */
    #[DataProvider('groupsToDelete')]
    public function testADeletedGroupsPhotosStayOnlyWhenSharedWithEveryone(int $group, array $stays, array $leaves): void
    {
        $this->actAs(self::MEMBER);
        self::assertSame([], array_diff([...$stays, ...$leaves], $this->photoNames()), 'control: the group is there');

        $this->statement("DELETE FROM {$GLOBALS['wpdb']->posts} WHERE ID = {$group}");
        $this->statement("DELETE FROM {$GLOBALS['wpdb']->postmeta} WHERE post_id = {$group}");
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        foreach ([self::MEMBER, self::OUTSIDER, self::ANONYMOUS] as $viewer) {
            $this->actAs($viewer);
            $names = $this->photoNames();
            self::assertSame([], array_intersect($leaves, $names), "viewer {$viewer}");
            self::assertSame([], array_diff([...$stays, 'everyone', 'noPost'], $names), "viewer {$viewer}");
            self::assertSame(count($names), $this->album()['photo_count'], "viewer {$viewer}: the count is of the same photos");

            $byLink = array_filter([...$stays, ...$leaves], fn (string $name): bool => Plugin::instance()->feedRankingService()
                ->getActivityById($this->actId($name), $viewer) !== null);
            self::assertSame([], array_values($byLink), "viewer {$viewer}: by link");
        }

        $this->actAs(self::AUTHOR);
        self::assertSame([], array_diff([...$stays, ...$leaves], $this->photoNames()), 'the owner');
    }

    /** The profile's shadow-limit: the Activity tab is empty, so only photos without a post remain. */
    public function testAShadowLimitedOwnersPostsLeaveTheAlbumAsTheyLeaveTheWall(): void
    {
        $this->insert('bcc_trust_page_scores', [
            'page_id'         => MemberSelfPageService::ID_BASE + self::AUTHOR,
            'category_id'     => 0,
            'page_owner_id'   => self::AUTHOR,
            'reputation_tier' => 'caution',
        ]);

        $this->actAs(self::OUTSIDER);
        self::assertSame(['noPost'], $this->photoNames());
        self::assertSame(1, $this->album()['photo_count']);

        $this->actAs(self::AUTHOR);
        self::assertCount(count($this->photo), $this->photoNames(), 'the owner still sees all of theirs');
    }

    /** A stricter profile narrows the posts written under it, on the profile as on the feed. */
    public function testTheProfileGateStillAnswersFirst(): void
    {
        $this->insert('peepso_users', ['usr_id' => self::AUTHOR, 'usr_profile_acc' => 20]);

        $this->actAs(self::ANONYMOUS);
        self::assertSame(403, $this->photosResponse()->get_status());
        self::assertSame(403, $this->albumsResponse()->get_status());

        $this->actAs(self::OUTSIDER);
        self::assertContains('everyone', $this->photoNames());
    }

    // ── the cover ───────────────────────────────────────────────────────

    public function testTheCoverIsShownToTheViewersOfItsPhotoOnly(): void
    {
        $url = 'https://example.test/peepso/users/' . self::AUTHOR . '/photos/closedMembers.jpg';
        $this->setCover('closedMembers');

        foreach ([self::MEMBER => $url, self::AUTHOR => $url, self::OUTSIDER => '', self::ANONYMOUS => ''] as $viewer => $cover) {
            $this->actAs($viewer);
            self::assertSame($cover, $this->album()['cover_url'], "viewer {$viewer}");
        }
    }

    public function testACoverEveryoneMaySeeIsShownToEveryone(): void
    {
        $this->setCover('everyone');
        $this->actAs(self::ANONYMOUS);

        self::assertStringEndsWith('/photos/everyone.jpg', $this->album()['cover_url']);
    }

    // ── size ────────────────────────────────────────────────────────────

    /** The filter runs before the LIMIT: newer photos of another audience never use up the page. */
    public function testVisiblePhotosAreNotLostBehindThePageLimit(): void
    {
        for ($i = 0; $i < 210; $i++) {
            $this->insertPhoto($this->post['closedMembers']);
        }

        $this->actAs(self::ANONYMOUS);
        self::assertEqualsCanonicalizing(self::viewers()['signed out'][1], $this->photoNames());

        $this->actAs(self::MEMBER);
        self::assertCount(200, $this->photosResponse()->get_data()['data']['items'], 'control: the page limit applies');
    }

    /** More photo posts than one read returns: the walk goes on to the older ones. */
    public function testAPhotoPostBeyondTheFirstReadIsStillShown(): void
    {
        global $wpdb;
        $posts = [];
        for ($i = 0; $i < 501; $i++) {
            $this->clock++;
            $posts[] = $wpdb->prepare("('peepso-post', 'publish', 'bulk', '', %d, '', '', %s)", self::AUTHOR, $this->time());
        }
        $this->statement(
            "INSERT INTO {$wpdb->posts} (post_type, post_status, post_name, post_title, post_author, post_excerpt, post_content, post_date_gmt) VALUES "
            . implode(',', $posts)
        );
        $this->statement($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}peepso_activities (act_owner_id, act_module_id, act_external_id, act_access)
             SELECT post_author, 4, ID, 10 FROM {$wpdb->posts} WHERE post_name = 'bulk' AND post_author = %d",
            self::AUTHOR
        ));

        $this->actAs(self::ANONYMOUS);
        self::assertContains('everyone', $this->photoNames());
    }

    /** The statements do not grow with the album. */
    public function testTheQueryCountDoesNotDependOnTheNumberOfPhotos(): void
    {
        $this->actAs(self::MEMBER);
        $this->photosResponse(); // warm the request's shared lists
        $few  = [$this->queriesOf($this->photosResponse(...)), $this->queriesOf($this->albumsResponse(...))];

        for ($i = 0; $i < 180; $i++) {
            $this->photoPost('extra' . $i);
        }
        $many = [$this->queriesOf($this->photosResponse(...)), $this->queriesOf($this->albumsResponse(...))];

        self::assertSame($few, $many);

        $GLOBALS['__bcc_primed_posts'] = [];
        $items = $this->photosResponse()->get_data()['data']['items'];
        self::assertCount(1, $GLOBALS['__bcc_primed_posts'], 'the source posts are loaded in one read');
        self::assertEqualsCanonicalizing(
            array_values(array_unique(array_filter(array_map(static fn (array $i): int => (int) ($i['source_post']['id'] ?? 0), $items)))),
            $GLOBALS['__bcc_primed_posts'][0]
        );
    }

    // ── a read that did not run ─────────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function decidingReads(): array
    {
        return [
            'the feed read'          => [self::FEED_READ],
            'the exact block read'   => ['/WHERE \(blk_user_id = \d+ AND blk_blocked_id IN/'],
            'the ranked memberships' => ['/GROUP BY gm\.gm_group_id/'],
            'the ranked statuses'    => ['/SELECT gm_group_id, gm_user_status\s+FROM/'],
            'the non-open groups'    => ['/peepso_group_privacy/'],
            'the photo rows'         => ['/FROM wp_peepso_photos\s+WHERE .*pho_post_id IN/s'],
        ];
    }

    /** "Try again" on both routes, logged and not kept: never an empty or shorter album. */
    #[DataProvider('decidingReads')]
    public function testAReadThatDidNotRunAnswersUnavailable(string $statement): void
    {
        global $wpdb;
        $this->setCover('everyone');
        $this->actAs(self::MEMBER);
        self::assertNotSame([], $this->photoNames(), 'control');
        self::assertNotSame('', $this->album()['cover_url'], 'control');

        foreach (['photos' => $this->photosResponse(...), 'albums' => $this->albumsResponse(...)] as $route => $call) {
            foreach (['failQueriesMatching' => 'injectedFailures', 'failSilentlyMatching' => 'silentFailures'] as $mode => $hits) {
                $wpdb->clearFaultInjection();
                $wpdb->{$mode} = $statement;
                $GLOBALS['__bcc_test_object_cache'] = [];
                $response = $call();

                self::assertGreaterThan(0, $wpdb->{$hits}, "{$route}/{$mode}: precondition, the statement was failed");
                self::assertSame(503, $response->get_status(), "{$route}/{$mode}");
                self::assertSame('bcc_unavailable', $response->get_data()['error']['code'] ?? null, "{$route}/{$mode}");
                self::assertArrayNotHasKey('data', $response->get_data(), "{$route}/{$mode}: no items at all");
                self::assertSame('private, no-store', $response->get_headers()['Cache-Control'] ?? null, "{$route}/{$mode}");
            }
        }
    }

    /** @return array<string, array{0: string}> */
    public static function albumListReads(): array
    {
        return [
            'the count alone' => ['/SELECT pho_album_id, COUNT\(\*\) AS photo_count\s+FROM wp_peepso_photos\s+WHERE pho_owner_id/'],
            'the cover alone' => ['/FROM wp_peepso_photos\s+WHERE pho_id IN/'],
        ];
    }

    /** One of the two is enough: no album list with a wrong count or a missing cover. */
    #[DataProvider('albumListReads')]
    public function testTheAlbumListNeedsBothItsCountAndItsCover(string $statement): void
    {
        global $wpdb;
        $this->setCover('everyone');
        $this->actAs(self::MEMBER);
        $wpdb->failQueriesMatching = $statement;

        $response = $this->albumsResponse();

        self::assertSame(1, $wpdb->injectedFailures, 'precondition');
        self::assertSame(503, $response->get_status());
    }

    /** The owner's own albums do not ask the audience, so its outage is not theirs. */
    #[DataProvider('decidingReads')]
    public function testTheOwnersAlbumsDoNotDependOnTheAudienceReads(string $statement): void
    {
        global $wpdb;
        $this->actAs(self::AUTHOR);
        $all = $this->photoNames();
        $wpdb->failQueriesMatching = $statement;

        self::assertSame($all, $this->photoNames());
        self::assertSame(count($all), $this->album()['photo_count']);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function actAs(int $viewer): void
    {
        $GLOBALS['__bcc_current_user'] = $viewer;
    }

    private function photosResponse(): \WP_REST_Response
    {
        return (new UserAlbumPhotosEndpoint())->getList(new \WP_REST_Request([
            'slug'     => 'member-' . self::AUTHOR,
            'album_id' => self::ALBUM,
        ]));
    }

    private function albumsResponse(): \WP_REST_Response
    {
        return (new UserAlbumsEndpoint())->getList(new \WP_REST_Request(['slug' => 'member-' . self::AUTHOR]));
    }

    /** @return list<string> the fixture names of the listed photos */
    private function photoNames(): array
    {
        $response = $this->photosResponse();
        self::assertSame(200, $response->get_status());
        $names = array_flip($this->photo);

        return array_values(array_map(
            static fn (array $item): string => $names[$item['id']] ?? 'unnamed ' . $item['id'],
            $response->get_data()['data']['items']
        ));
    }

    /** @return array<string, mixed> */
    private function album(): array
    {
        $response = $this->albumsResponse();
        self::assertSame(200, $response->get_status());
        $items = $response->get_data()['data']['items'];
        self::assertCount(1, $items, 'fixture: one album');

        return $items[0];
    }

    /** @return list<string> the fixture posts on the owner's Activity tab, as $viewer sees it */
    private function wallNames(int $viewer): array
    {
        $names = array_flip($this->post);
        $items = Plugin::instance()->feedRankingService()->getActivityForAuthor(self::AUTHOR, $viewer, null, 50)['items'];

        return array_values(array_map(static fn (array $item): string => $names[(int) $item['external_id']] ?? 'unnamed', $items));
    }

    /**
     * Which of these posts $viewer may open by link. A new resolver each
     * time: it remembers a group for one request, and each call is one.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private function directlyVisible(int $viewer, array $names): array
    {
        $rule = new FeedItemReportVisibility(
            new GroupsService(new ReputationRepository(), new GroupContextResolver()),
            new HiddenActivityRepository(),
            null,
            new CommentRepository()
        );

        return array_values(array_filter(
            $names,
            fn (string $name): bool => $rule->canSeeHydratedItem($viewer, ['external_id' => $this->post[$name]])
        ));
    }

    /**
     * The status write, then what WordPress runs on it: bcc-core's listener.
     * The reads after it are a new request: the plugin's group resolver
     * remembers a group for one request, so it starts empty again.
     */
    private function setGroupStatus(int $groupId, string $status): void
    {
        global $wpdb;
        $old = (string) get_post($groupId)?->post_status;
        $this->statement($wpdb->prepare("UPDATE {$wpdb->posts} SET post_status = %s WHERE ID = %d", $status, $groupId));
        PeepSoGroupRepository::bustOnGroupStatusChange($status, $old, get_post($groupId));
        (new \ReflectionProperty(Plugin::class, 'instance'))->setValue(null, null);
    }

    private function queriesOf(callable $call): int
    {
        global $wpdb;
        $wpdb->resetQueryCount();
        $call();

        return $wpdb->queryCount;
    }

    private function photoPost(
        string $name,
        ?int $groupId = null,
        ?string $visibility = null,
        int $access = 10,
        string $status = 'publish',
        ?string $privacyAtPost = null,
        int $commentOn = 0,
        int $module = 4,
        string $postType = 'peepso-post'
    ): void {
        global $wpdb;
        $this->clock++;
        $postId = $this->insert('posts', [
            'post_type'     => $postType,
            'post_status'   => $status,
            'post_name'     => $name,
            'post_title'    => '',
            'post_author'   => self::AUTHOR,
            'post_excerpt'  => '',
            'post_content'  => $name,
            'post_date_gmt' => $this->time(),
        ]);
        $this->postIds[]   = $postId;
        $this->post[$name] = $postId;

        foreach (['peepso_group_id' => $groupId, '_bcc_post_visibility' => $visibility, '_bcc_post_group_privacy_at_post' => $privacyAtPost] as $key => $value) {
            if ($value !== null) {
                $this->insert('postmeta', ['post_id' => $postId, 'meta_key' => $key, 'meta_value' => (string) $value]);
            }
        }
        $this->insert('peepso_activities', [
            'act_owner_id'          => self::AUTHOR,
            'act_module_id'         => $module,
            'act_external_id'       => $postId,
            'act_access'            => $access,
            'act_comment_object_id' => $commentOn,
        ]);
        $this->photo[$name] = $this->insertPhoto($postId, $name . '.jpg');
        self::assertSame('', $wpdb->last_error);
    }

    private function insertPhoto(int $postId, string $file = 'x.jpg'): int
    {
        return $this->insert('peepso_photos', [
            'pho_album_id'        => self::ALBUM,
            'pho_owner_id'        => self::AUTHOR,
            'pho_post_id'         => $postId,
            'pho_filesystem_name' => $file,
        ]);
    }

    private function setCover(string $name): void
    {
        global $wpdb;
        $this->statement($wpdb->prepare(
            "UPDATE {$wpdb->prefix}peepso_photos_album SET pho_cover = %d WHERE pho_album_id = %d",
            $this->photo[$name],
            self::ALBUM
        ));
    }

    private function hide(int $postId): void
    {
        global $wpdb;
        $actId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT act_id FROM {$wpdb->prefix}peepso_activities WHERE act_external_id = %d",
            $postId
        ));
        self::assertTrue(Plugin::instance()->hiddenActivityRepository()->add($actId, self::OUTSIDER, 'spam'));
        $this->hiddenActIds[] = $actId;
    }

    private function actId(string $name): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT act_id FROM {$wpdb->prefix}peepso_activities WHERE act_external_id = %d",
            $this->post[$name]
        ));
    }

    private function eraseFixturePost(int $postId): void
    {
        global $wpdb;
        $this->statement($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID = %d", $postId));
        $this->statement($wpdb->prepare("DELETE FROM {$wpdb->prefix}peepso_activities WHERE act_external_id = %d", $postId));
    }

    private function insertGroup(int $groupId, string $privacy): void
    {
        $this->insert('posts', [
            'ID'          => $groupId,
            'post_type'   => 'peepso-group',
            'post_status' => 'publish',
            'post_name'   => 'g-' . $groupId,
            'post_title'  => 'Group ' . $groupId,
            'post_author' => 0,
        ]);
        $this->insert('postmeta', ['post_id' => $groupId, 'meta_key' => 'peepso_group_privacy', 'meta_value' => $privacy]);
    }

    private function joinGroup(int $userId, int $groupId, string $status): void
    {
        $this->insert('peepso_group_members', [
            'gm_group_id'    => $groupId,
            'gm_user_id'     => $userId,
            'gm_user_status' => $status,
            'gm_joined'      => '2026-01-01 00:00:00',
        ]);
    }

    /** @param array<string, scalar> $row */
    private function insert(string $table, array $row): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . $table, $row), "{$table} fixture: {$wpdb->last_error}");

        return (int) $wpdb->insert_id;
    }

    private function statement(string $sql): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query($sql), 'fixture: ' . $wpdb->last_error);
    }

    private function time(): string
    {
        return gmdate('Y-m-d H:i:s', strtotime('2026-03-01 00:00:00') + $this->clock * 60);
    }

    /** Only this suite's rows, by their own ids; the shared schema is left alone. */
    private function removeFixtures(): void
    {
        global $wpdb;
        foreach ($this->hiddenActIds as $actId) {
            Plugin::instance()->hiddenActivityRepository()->remove($actId);
        }
        $this->hiddenActIds = [];

        $groups = implode(',', [self::G_OPEN, self::G_CLOSED, self::G_SECRET]);
        $users  = implode(',', [self::AUTHOR, self::MEMBER, self::OUTSIDER, self::BANNED, self::FORMER, self::BLOCKER, self::BLOCKED, self::ADMIN, self::BANNED_ONLY]);
        $p      = $wpdb->prefix;
        $posts  = "SELECT ID FROM {$wpdb->posts} WHERE post_author = " . self::AUTHOR . " OR ID IN ({$groups})";
        foreach ([
            "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$posts})",
            "DELETE FROM {$p}peepso_activities WHERE act_owner_id = " . self::AUTHOR,
            "DELETE FROM {$wpdb->posts} WHERE post_author = " . self::AUTHOR . " OR ID IN ({$groups})",
            "DELETE FROM {$p}peepso_photos WHERE pho_owner_id = " . self::AUTHOR,
            "DELETE FROM {$p}peepso_photos_album WHERE pho_owner_id = " . self::AUTHOR,
            "DELETE FROM {$p}peepso_group_members WHERE gm_user_id IN ({$users})",
            "DELETE FROM {$p}peepso_blocks WHERE blk_user_id IN ({$users}) OR blk_blocked_id IN ({$users})",
            "DELETE FROM {$p}peepso_users WHERE usr_id IN ({$users})",
            "DELETE FROM {$p}bcc_trust_page_scores WHERE page_id = " . (MemberSelfPageService::ID_BASE + self::AUTHOR),
        ] as $sql) {
            $this->statement($sql);
        }
        $this->insert('peepso_blocks', ['blk_user_id' => self::BLOCKER, 'blk_blocked_id' => self::AUTHOR]);
        $this->insert('peepso_blocks', ['blk_user_id' => self::AUTHOR, 'blk_blocked_id' => self::BLOCKED]);
    }

    private function buildTables(): void
    {
        global $wpdb;

        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        foreach ([
            'post_author'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_content'  => 'LONGTEXT NULL',
            'post_excerpt'  => 'TEXT NULL',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $this->statement("ALTER TABLE {$wpdb->posts} ADD COLUMN {$column} {$definition}");
            }
        }

        $p = $wpdb->prefix;
        foreach ([
            "{$p}peepso_blocks (
                blk_user_id BIGINT UNSIGNED NOT NULL,
                blk_blocked_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (blk_user_id, blk_blocked_id))",
            "{$p}peepso_users (
                usr_id BIGINT UNSIGNED NOT NULL,
                usr_profile_acc TINYINT NOT NULL DEFAULT 10,
                PRIMARY KEY (usr_id))",
            "{$p}peepso_group_members (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_group_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                gm_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00',
                PRIMARY KEY (gm_id))",
            // PeepSo's own columns, as its installer declares them, for what BCC reads.
            "{$p}peepso_photos (
                pho_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                pho_album_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                pho_owner_id BIGINT UNSIGNED NOT NULL,
                pho_post_id BIGINT UNSIGNED NOT NULL,
                pho_stored TINYINT UNSIGNED DEFAULT 0,
                pho_filesystem_name VARCHAR(100),
                pho_token VARCHAR(200) NULL,
                pho_thumbs TEXT,
                pho_ext VARCHAR(10),
                pho_module_id INT UNSIGNED DEFAULT 0,
                PRIMARY KEY (pho_id), INDEX album_id (pho_album_id), INDEX post_id (pho_post_id), INDEX owner (pho_owner_id))",
            "{$p}peepso_photos_album (
                pho_album_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                pho_owner_id BIGINT UNSIGNED NOT NULL,
                pho_post_id BIGINT UNSIGNED NOT NULL,
                pho_album_acc TINYINT UNSIGNED DEFAULT 0,
                pho_album_name VARCHAR(100),
                pho_album_desc TEXT,
                pho_created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                pho_system_album TINYINT UNSIGNED DEFAULT 0,
                pho_module_id INT UNSIGNED DEFAULT 0,
                pho_cover BIGINT UNSIGNED DEFAULT 0,
                PRIMARY KEY (pho_album_id), INDEX owner (pho_owner_id))",
        ] as $table) {
            $this->statement("CREATE TABLE IF NOT EXISTS {$table} DEFAULT CHARSET=utf8mb4");
        }
        PeepSoActivitiesTable::ensure();

        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();
    }
}
