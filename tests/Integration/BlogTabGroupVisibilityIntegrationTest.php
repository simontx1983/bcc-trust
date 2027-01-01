<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\PeepSo\OrphanedPostRepair;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Services\BlogService;
use BCC\Trust\Core\Services\PostsService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * Who can see a group blog on the author's profile Blog tab — proved on
 * REAL ROWS, not on a statement's shape.
 *
 * This suite exists because the unit layers each prove half of the answer
 * and neither proves the whole: bcc-core pins the SQL against a rendering
 * `$wpdb` double, and bcc-trust pins which gate inputs the caller sends.
 * Both passed at a point when the failure detection underneath them was
 * dead code, because the double modelled an error the way the bug assumed
 * rather than the way WPDB reports it. So here the group rows, the
 * membership rows, the per-post markers, the deny list and the predicate
 * are all real and in MySQL, and the assertion is on WHICH POSTS COME BACK.
 *
 * Doubled: the session identity and the author display block only. Neither
 * is consulted by the gate.
 *
 * ⚠ Requires bcc-core's `getNonOpenGroupIdsStrict()` and the
 * `$groupGateMode` / `$viewerMemberGroupIds` / `$viewerId` params, i.e.
 * bcc-core at or after the group-blogs change, resolved from the adjacent
 * checkout the harness autoloads.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(BlogService::class)]
final class BlogTabGroupVisibilityIntegrationTest extends TestCase
{
    private const AUTHOR     = 501;
    private const MEMBER     = 502;
    private const NON_MEMBER = 503;

    private const OPEN_GROUP   = 9100;
    private const SECRET_GROUP = 9200;
    private const CLOSED_GROUP = 9300;
    private const OPEN_HALL    = 9400;
    private const OLD_HALL     = 9500;

    /** post ids, assigned in setUp */
    private int $pNoGroup       = 0;
    private int $pOpenMembers   = 0;
    private int $pOpenPublic    = 0;
    private int $pSecretPublic  = 0;
    private int $pSecretMembers = 0;

    /** @var list<int> groups and articles a single case added, for teardown */
    private array $extraPostIds = [];

    /** @var list<int> parked drafts this case created, for teardown */
    private array $parkedDraftIds = [];

    protected function setUp(): void
    {
        require_once __DIR__ . '/blog-tab-visibility-integration-stubs.php';

        $this->buildTables();

        // Groups. Privacy '0' is open; '1' closed and '2' secret are the
        // two the non-open lookup treats as restricted.
        $this->insertGroup(self::OPEN_GROUP, 'open-group', '0');
        $this->insertGroup(self::SECRET_GROUP, 'secret-group', '2');

        // MEMBER belongs to both; NON_MEMBER to neither; the AUTHOR starts
        // as a member of both and leaves in the leaving case.
        $this->joinGroup(self::MEMBER, self::OPEN_GROUP);
        $this->joinGroup(self::MEMBER, self::SECRET_GROUP);
        $this->joinGroup(self::AUTHOR, self::OPEN_GROUP);
        $this->joinGroup(self::AUTHOR, self::SECRET_GROUP);

        // Five blogs by the same author, differing only in group and
        // visibility, so any difference in what comes back is the gate.
        $this->pNoGroup       = $this->insertBlog('no-group', 0, null);
        $this->pOpenMembers   = $this->insertBlog('open-members', self::OPEN_GROUP, 'members_only');
        $this->pOpenPublic    = $this->insertBlog('open-public', self::OPEN_GROUP, 'public_group');
        $this->pSecretPublic  = $this->insertBlog('secret-public', self::SECRET_GROUP, 'public_group');
        $this->pSecretMembers = $this->insertBlog('secret-members', self::SECRET_GROUP, 'members_only');

        // The lookup is generation-cached; each case re-reads real rows.
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        // ⚠ HARNESS CONTROL — prove the shim in effect is the faithful one.
        //
        // Several tests/Stubs/ files also declare get_post / WP_Post /
        // _prime_post_caches behind function_exists guards, and whichever
        // loads FIRST wins. Today the rival in page-posts-stubs.php reads
        // the real row too, so a collision would be harmless — but if a
        // less faithful one ever won, get_post would hand back an empty or
        // fabricated object, hydrateForPostId's `instanceof \WP_Post` guard
        // would fall through to an empty body, and every assertion below
        // would still pass while proving nothing. So establish it rather
        // than assume it.
        $probe = get_post($this->pNoGroup);
        self::assertInstanceOf(\WP_Post::class, $probe, 'the get_post shim is not returning a WP_Post');
        self::assertSame(
            self::AUTHOR,
            (int) $probe->post_author,
            'get_post is not reading the real wp_posts row — a different stub won the race'
        );
        self::assertSame('peepso-post', $probe->post_type);
    }

    /**
     * ⚠ The next suite inherits this database — only the bootstrap rebuilds
     * it. Leftover group and activity rows read as real data to anything
     * that counts them, so this suite cleans up after itself.
     *
     * ⚠⚠ BUT IT CLEANS UP ONLY ITS OWN ROWS. An earlier version of this
     * method ran `DELETE FROM wp_postmeta`, `DELETE FROM wp_posts`,
     * `DROP TABLE` on two shared tables and `ALTER TABLE … DROP COLUMN`
     * four times. In a shared integration database that is not cleanup,
     * it is sabotage of whatever suite runs next: it removes rows and
     * COLUMNS another suite's fixtures depend on, and because the shared
     * tables are created with `IF NOT EXISTS` and the columns added only
     * when missing, leaving them in place is harmless while dropping them
     * is not. A suite that can only pass by emptying the database is also
     * a suite whose own result cannot be trusted.
     *
     * So: delete the fixture rows by THEIR OWN IDS, leave the schema
     * alone, and never touch a row this suite did not insert.
     */
    protected function tearDown(): void
    {
        global $wpdb;

        $postIds = array_values(array_filter([
            self::OPEN_GROUP,
            self::SECRET_GROUP,
            $this->pNoGroup,
            $this->pOpenMembers,
            $this->pOpenPublic,
            $this->pSecretPublic,
            $this->pSecretMembers,
            ...$this->extraPostIds,
        ]));
        $this->extraPostIds = [];

        if ($postIds !== []) {
            $in = implode(',', array_map('intval', $postIds));
            // Activity rows first — they reference the posts by external id.
            $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_activities WHERE act_external_id IN ({$in})");
            $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in})");
            $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID IN ({$in})");
        }

        foreach ($this->parkedDraftIds as $pid) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}peepso_activities WHERE act_external_id = %d", $pid));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", $pid));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID = %d", $pid));
        }
        $this->parkedDraftIds = [];

        $userIds = implode(',', [self::AUTHOR, self::MEMBER, self::NON_MEMBER]);
        $wpdb->clearFaultInjection();
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_blocks WHERE blk_user_id IN ({$userIds})");
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_group_members WHERE gm_user_id IN ({$userIds})");
        $wpdb->query("DELETE FROM {$wpdb->prefix}usermeta WHERE user_id IN ({$userIds})");

        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        unset($GLOBALS['__bcc_current_user'], $GLOBALS['__bcc_test_caps']);
    }

    // ── the cases ────────────────────────────────────────────────────

    /**
     * A members_only blog in a group belongs to that group's members. The
     * author sees it on their own tab, and so does a fellow member.
     */
    public function testAMembersOnlyGroupBlogIsVisibleToTheAuthorAndToAMember(): void
    {
        $asAuthor = $this->blogIdsFor(self::AUTHOR);
        self::assertContains($this->pOpenMembers, $asAuthor, 'the author must see their own members_only blog');
        self::assertContains($this->pSecretMembers, $asAuthor);

        $asMember = $this->blogIdsFor(self::MEMBER);
        self::assertContains($this->pOpenMembers, $asMember, 'a member of the group must see it');
        self::assertContains($this->pSecretMembers, $asMember);
    }

    /**
     * THE M2 CASE. members_only means members_only even in an OPEN group:
     * a non-member can SEE the group and still must not read the post. The
     * deny list alone would have let this through, because an open group is
     * not restricted.
     */
    public function testAMembersOnlyBlogInAnOpenGroupIsHiddenFromANonMember(): void
    {
        $asNonMember = $this->blogIdsFor(self::NON_MEMBER);

        self::assertNotContains($this->pOpenMembers, $asNonMember);
        self::assertContains($this->pOpenPublic, $asNonMember, 'a public_group post in an open group is readable');
        self::assertContains($this->pNoGroup, $asNonMember, 'a blog in no group is unaffected');
    }

    public function testAMembersOnlyBlogInAnOpenGroupIsHiddenFromAnonymous(): void
    {
        $anon = $this->blogIdsFor(0);

        self::assertNotContains($this->pOpenMembers, $anon);
        self::assertContains($this->pNoGroup, $anon);
    }

    /**
     * THE DENY-LIST CASE. public_group is readable to a non-member of an
     * OPEN group, but a SECRET group's existence is not public, so the same
     * visibility must not leak out of it.
     */
    public function testAPublicGroupBlogInASecretGroupIsHiddenFromANonMember(): void
    {
        $asNonMember = $this->blogIdsFor(self::NON_MEMBER);

        self::assertNotContains($this->pSecretPublic, $asNonMember);
        self::assertNotContains($this->pSecretMembers, $asNonMember);
    }

    public function testAPublicGroupBlogInASecretGroupIsHiddenFromAnonymous(): void
    {
        $anon = $this->blogIdsFor(0);

        self::assertNotContains($this->pSecretPublic, $anon);
        self::assertNotContains($this->pSecretMembers, $anon);
    }

    public function testASecretGroupBlogIsVisibleToAMemberOfThatGroup(): void
    {
        self::assertContains($this->pSecretPublic, $this->blogIdsFor(self::MEMBER));
    }

    /** @return array<string, array{int, int}> who blocked whom */
    public static function blockDirections(): array
    {
        return ['the author blocked them' => [self::AUTHOR, self::MEMBER], 'they blocked the author' => [self::MEMBER, self::AUTHOR]];
    }

    /** A block works both ways, for that pair only. */
    #[DataProvider('blockDirections')]
    public function testABlockEmptiesTheTabForThatMemberOnly(int $blocker, int $blocked): void
    {
        $others = [$this->blogIdsFor(self::AUTHOR), $this->blogIdsFor(self::NON_MEMBER), $this->blogIdsFor(0)];
        self::assertNotSame([], $this->blogIdsFor(self::MEMBER), 'precondition');

        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_blocks', ['blk_user_id' => $blocker, 'blk_blocked_id' => $blocked]), $wpdb->last_error);

        self::assertSame([], $this->blogIdsFor(self::MEMBER));
        self::assertSame($others, [$this->blogIdsFor(self::AUTHOR), $this->blogIdsFor(self::NON_MEMBER), $this->blogIdsFor(0)]);
    }

    public function testAnUnreadableBlockListRefusesTheTab(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = '/peepso_blocks/';
        self::assertNotSame([], $this->blogIdsFor(0), 'a signed-out visitor has no blocks to read');

        $this->expectException(\BCC\Core\Contracts\ActivityReadFailedException::class);
        $this->blogIdsFor(self::MEMBER);
    }

    /** @return iterable<string, array{0: bool}> which of the pair's two rows is the older one */
    public static function rowOrders(): iterable
    {
        yield 'the member row is older' => [true];
        yield 'the banned row is older' => [false];
    }

    /**
     * Membership is the pair's RANKED status, as in the group feeds: beside a
     * banned row, a member row counts for nothing, in an open group too.
     */
    #[DataProvider('rowOrders')]
    public function testAMemberRowBesideABannedRowIsNoMembership(bool $memberFirst): void
    {
        foreach ([self::OPEN_GROUP, self::SECRET_GROUP] as $group) {
            foreach ($memberFirst ? ['member', 'banned'] : ['banned', 'member'] as $status) {
                $this->joinGroup(self::NON_MEMBER, $group, $status);
            }
        }

        self::assertEqualsCanonicalizing([$this->pNoGroup, $this->pOpenPublic], $this->blogIdsFor(self::NON_MEMBER));
    }

    /** A group that is not published gives nobody a membership. */
    public function testAMemberOfAnUnpublishedGroupReadsAsANonMember(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_status = 'trash' WHERE ID = %d", self::SECRET_GROUP));
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        $asMember = $this->blogIdsFor(self::MEMBER);

        self::assertNotContains($this->pSecretPublic, $asMember);
        self::assertNotContains($this->pSecretMembers, $asMember);
        self::assertContains($this->pOpenMembers, $asMember, 'the published group is unaffected');
    }

    /** @return iterable<string, array{0: int, 1: string}> */
    public static function groupsNotPublished(): iterable
    {
        // `unpublish` is the status PeepSo's bulk action writes.
        foreach (['unpublish', 'trash', 'private', 'draft'] as $status) {
            yield "an open group, {$status}"   => [self::OPEN_GROUP, $status];
            yield "a secret group, {$status}"  => [self::SECRET_GROUP, $status];
        }
    }

    /**
     * ⭐ While a group is not published, its articles are on this tab for
     * their author alone: not for a member, a non-member or a signed-out
     * reader. The other group's articles are untouched, and publishing the
     * group again gives everyone exactly what they had. The list cached
     * before each change is dropped by bcc-core's own status listener.
     */
    #[DataProvider('groupsNotPublished')]
    public function testArticlesOfAGroupThatIsNotPublishedAreShownOnlyToTheirAuthor(int $groupId, string $status): void
    {
        $shared = $this->insertExtraBlog(self::OPEN_GROUP, 'public_all');
        $inGroup = $groupId === self::OPEN_GROUP
            ? [$this->pOpenMembers, $this->pOpenPublic, $shared]
            : [$this->pSecretMembers, $this->pSecretPublic];
        $viewers = [self::AUTHOR, self::MEMBER, self::NON_MEMBER, 0];

        $before = [];
        foreach ($viewers as $viewer) {
            $before[$viewer] = $this->blogIdsFor($viewer);
        }
        self::assertSame([], array_diff($inGroup, $before[self::MEMBER]), 'control: a member reads them all');
        if ($groupId === self::OPEN_GROUP) {
            self::assertContains($shared, $before[0], 'control: shared with everyone');
        }

        $this->setGroupStatus($groupId, $status);

        self::assertSame($before[self::AUTHOR], $this->blogIdsFor(self::AUTHOR), 'the author keeps their own tab');
        foreach ([self::MEMBER, self::NON_MEMBER, 0] as $viewer) {
            self::assertSame(array_values(array_diff($before[$viewer], $inGroup)), $this->blogIdsFor($viewer), "viewer {$viewer}");
            foreach ($inGroup as $postId) {
                self::assertFalse($this->readsInFull($viewer, $postId), "viewer {$viewer}, post {$postId}, its own page");
            }
        }
        foreach ($inGroup as $postId) {
            self::assertTrue($this->readsInFull(self::AUTHOR, $postId), "the author, post {$postId}, its own page");
        }

        $this->setGroupStatus($groupId, 'publish');

        foreach ($viewers as $viewer) {
            self::assertSame($before[$viewer], $this->blogIdsFor($viewer), "viewer {$viewer}, published again");
        }
        foreach ($inGroup as $postId) {
            self::assertTrue($this->readsInFull(self::MEMBER, $postId), "a member, post {$postId}, its own page, published again");
        }
    }

    /** @return iterable<string, array{0: int}> */
    public static function groupsToDelete(): iterable
    {
        yield 'an open group'  => [self::OPEN_GROUP];
        yield 'a secret group' => [self::SECRET_GROUP];
    }

    /**
     * A group that no longer exists shows its articles to nobody else, whatever
     * it was, except one its author shared with everyone. The author keeps all.
     */
    #[DataProvider('groupsToDelete')]
    public function testADeletedGroupsArticlesStayOnlyWhenSharedWithEveryone(int $group): void
    {
        global $wpdb;
        $this->parkedDraftIds = [ // for teardown
            $members  = $this->insertBlog('gone-members', $group, 'members_only'),
            $public   = $this->insertBlog('gone-public', $group, 'public_group'),
            $noMark   = $this->insertBlog('gone-no-mark', $group, null),
            $everyone = $this->insertBlog('gone-everyone', $group, 'public_all'),
        ];
        $gone = [$members, $public, $noMark, $everyone];
        self::assertContains($public, $this->blogIdsFor(self::MEMBER), 'control: the group is there');

        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID = %d", $group));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", $group));
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        foreach (['a former member' => self::MEMBER, 'a non-member' => self::NON_MEMBER, 'signed out' => 0] as $who => $viewer) {
            $listed = $this->blogIdsFor($viewer);
            self::assertSame([$everyone], array_values(array_intersect($gone, $listed)), $who);
            self::assertContains($this->pNoGroup, $listed, "{$who}: an article in no group is unaffected");
        }
        self::assertEqualsCanonicalizing($gone, array_intersect($gone, $this->blogIdsFor(self::AUTHOR)), 'the author');
    }

    /** @return iterable<string, array{0: string}> */
    public static function membershipReads(): iterable
    {
        yield 'the candidate groups' => ['/GROUP BY gm\.gm_group_id/'];
        yield 'their statuses'       => ['/SELECT gm_group_id, gm_user_status\s+FROM/'];
    }

    /** The tab then keeps the stricter gate: only articles outside every group. */
    #[DataProvider('membershipReads')]
    public function testUnreadableMembershipsShowNoGroupArticle(string $statement): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = $statement;
        try {
            $ids = $this->blogIdsFor(self::MEMBER);
            self::assertGreaterThan(0, $wpdb->injectedFailures, 'precondition: the statement was failed');
        } finally {
            $wpdb->clearFaultInjection();
        }

        self::assertSame([$this->pNoGroup], $ids);
    }

    /**
     * THE LEAVING CASE. The author keeps their own writing. After leaving
     * the secret group the group is restricted FOR them, and their own post
     * must still appear on their own tab — which is what the author-scoped
     * mode is for, and why it may not be reduced to the deny list.
     */
    public function testTheAuthorStillSeesTheirOwnGroupBlogAfterLeavingTheGroup(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}peepso_group_members WHERE gm_user_id = %d",
            self::AUTHOR
        ));
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        // Control: the group really is restricted for them now, which is
        // what a non-author in the same position would experience.
        self::assertNotContains(
            $this->pSecretMembers,
            $this->blogIdsFor(self::NON_MEMBER),
            'control: a non-member is refused the same row'
        );

        $asAuthor = $this->blogIdsFor(self::AUTHOR);
        self::assertContains($this->pSecretMembers, $asAuthor, 'the author does not lose their own writing');
        self::assertContains($this->pSecretPublic, $asAuthor);
    }

    /**
     * EVERY post is reachable by the author, so a later case asserting
     * absence is asserting the gate and not a broken fixture.
     */
    public function testTheFixtureIsSoundBecauseTheAuthorSeesAllFive(): void
    {
        $asAuthor = $this->blogIdsFor(self::AUTHOR);

        self::assertCount(5, array_intersect($asAuthor, [
            $this->pNoGroup,
            $this->pOpenMembers,
            $this->pOpenPublic,
            $this->pSecretPublic,
            $this->pSecretMembers,
        ]), 'if the author cannot see all five, an absence elsewhere proves nothing');
    }

    /**
     * A FAILED non-open lookup must leak nothing.
     *
     * ⚠ SIMULATED AT THE `$wpdb` BOUNDARY, deliberately and narrowly: the
     * decorator errors ONLY the non-open-groups query and passes every
     * other statement through to real MySQL. Dropping `wp_postmeta` would
     * destroy the fixtures along with the lookup and prove nothing.
     *
     * It fails the way WPDB actually fails — `query()` returns false and
     * `last_error` is set, while `get_col()` still returns an array — which
     * is precisely the behaviour a previous version of this work assumed
     * wrongly. And it fails only on EXECUTION, as WPDB does: `prepare()`
     * always passes through, whatever its template contains.
     */
    public function testAFailedNonOpenLookupLeaksNothing(): void
    {
        global $wpdb;

        $real = $wpdb;
        $GLOBALS['wpdb'] = new class ($real) {
            public string $last_error = '';

            public function __construct(private object $inner)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->inner->$name;
            }

            /** @param mixed ...$args */
            public function __call(string $name, array $args): mixed
            {
                $sql = $args[0] ?? '';

                // The non-open-groups lookup, and only that one, failing where
                // wpdb fails: when the statement RUNS. prepare() never fails,
                // and the lookup's SQL template may carry the meta key itself
                // (bcc-core's shared privacy predicate embeds it), so a
                // prepare() call must pass through to the real handle.
                if ($name !== 'prepare' && is_string($sql) && str_contains($sql, 'peepso_group_privacy')) {
                    $this->last_error = 'WordPress database error: simulated failure';

                    return $name === 'query' ? false : [];
                }

                $out = $this->inner->$name(...$args);
                // Mirror the real handle's error state for everything else.
                $this->last_error = (string) ($this->inner->last_error ?? '');

                return $out;
            }
        };

        try {
            PeepSoGroupRepository::bustNonOpenGroupIdsCache();
            $ids = $this->blogIdsFor(self::NON_MEMBER);
        } finally {
            $GLOBALS['wpdb'] = $real;
            PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        }

        // With the deny list unavailable the caller keeps the stricter
        // global gate, so only a post the author syndicated globally
        // (public_all) or one in no group at all can appear. Nothing from
        // either group may.
        self::assertNotContains($this->pSecretPublic, $ids, 'a failed lookup must not open a secret group');
        self::assertNotContains($this->pSecretMembers, $ids);
        self::assertNotContains($this->pOpenMembers, $ids);
        self::assertNotContains($this->pOpenPublic, $ids, 'degrading closed withholds even the readable one');
        self::assertContains($this->pNoGroup, $ids, 'a blog in no group is still served');
    }

    // ── the article's own page: full text, or the summary only ────────

    /**
     * THE PARITY RULE. Someone in none of the groups gets an article in full
     * exactly when the author's blog tab lists it for them.
     */
    public function testSomeoneOutsideEveryGroupReadsInFullExactlyWhatTheBlogTabLists(): void
    {
        $this->insertGroup(self::CLOSED_GROUP, 'closed-group', '1');
        $closed = [];
        foreach (['public_all', 'public_group', 'members_only', null] as $visibility) {
            $closed[] = $this->insertExtraBlog(self::CLOSED_GROUP, $visibility);
        }
        $openAll = $this->insertExtraBlog(self::OPEN_GROUP, 'public_all');
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        $all = [
            $this->pNoGroup, $this->pOpenMembers, $this->pOpenPublic,
            $this->pSecretPublic, $this->pSecretMembers, $openAll, ...$closed,
        ];
        foreach ([0, self::NON_MEMBER] as $viewer) {
            $listed = $this->blogIdsFor($viewer);
            foreach ($all as $postId) {
                self::assertSame(
                    in_array($postId, $listed, true),
                    $this->readsInFull($viewer, $postId),
                    "viewer {$viewer}, post {$postId}"
                );
            }
        }

        // Both answers occur, so the loop above compared something. A closed
        // group's article is a summary however it is marked.
        self::assertEqualsCanonicalizing([$this->pNoGroup, $this->pOpenPublic, $openAll], $this->blogIdsFor(0));
    }

    public function testMembersOfTheGroupAndTheAuthorReadItInFull(): void
    {
        foreach ([self::MEMBER, self::AUTHOR] as $viewer) {
            foreach ([$this->pOpenMembers, $this->pOpenPublic, $this->pSecretPublic, $this->pSecretMembers] as $postId) {
                self::assertTrue($this->readsInFull($viewer, $postId), "viewer {$viewer}, post {$postId}");
            }
        }
    }

    public function testTheAuthorStillReadsTheirOwnAfterLeavingTheGroup(): void
    {
        $this->setMembership(self::AUTHOR, self::SECRET_GROUP, null);

        self::assertTrue($this->readsInFull(self::AUTHOR, $this->pSecretMembers));
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function membershipStatuses(): iterable
    {
        yield 'left the group' => [null, false];
        yield 'banned' => ['banned', false];
        yield 'asked to join' => ['pending_admin', false];
        yield 'invited' => ['pending_user', false];
        yield 'may read but not write' => ['member_readonly', true];
        yield 'owner' => ['member_owner', true];
    }

    #[DataProvider('membershipStatuses')]
    public function testOnlyAnActiveMemberCounts(?string $status, bool $full): void
    {
        $this->setMembership(self::MEMBER, self::SECRET_GROUP, $status);
        $this->setMembership(self::MEMBER, self::OPEN_GROUP, $status);

        self::assertSame($full, $this->readsInFull(self::MEMBER, $this->pSecretPublic));
        self::assertSame($full, $this->readsInFull(self::MEMBER, $this->pOpenMembers));
    }

    public function testAnArticleAlsoInARestrictedGroupNeedsMembershipOfBoth(): void
    {
        $this->insertGroup(self::CLOSED_GROUP, 'closed-group', '1');
        $both = $this->insertExtraBlog(self::SECRET_GROUP, 'members_only');
        $this->tagWithGroup($both, self::OPEN_GROUP);
        $one = $this->insertExtraBlog(self::SECRET_GROUP, 'members_only');
        $this->tagWithGroup($one, self::CLOSED_GROUP);
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        self::assertTrue($this->readsInFull(self::MEMBER, $both), 'a member of both groups');
        self::assertFalse($this->readsInFull(self::MEMBER, $one), 'a member of the first group only');
    }

    /** An archived Hall is closed to its own members too, as in the tab. */
    public function testAnArticleInAnArchivedHallIsASummaryForItsMembers(): void
    {
        global $wpdb;
        $articles = [];
        foreach ([self::OPEN_HALL, self::OLD_HALL] as $hall) {
            $this->insertGroup($hall, "hall-{$hall}", '0');
            update_post_meta($hall, '_bcc_group_kind', 'hall');
            $this->joinGroup(self::MEMBER, $hall);
            $articles[$hall] = $this->insertExtraBlog($hall, 'public_group');
        }
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_status = 'private' WHERE ID = %d", self::OLD_HALL));
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        $article = $articles[self::OLD_HALL];

        // Control: the same member, the same marking, a Hall still open.
        self::assertTrue($this->readsInFull(self::MEMBER, $articles[self::OPEN_HALL]));
        self::assertFalse($this->readsInFull(self::MEMBER, $article));
        self::assertFalse($this->readsInFull(0, $article));
        self::assertTrue($this->readsInFull(self::AUTHOR, $article), 'the author keeps their own writing');
    }

    /**
     * Blogs switched off on the profile comes before every other rule. Only
     * the author and an exempt admin still get the full text.
     */
    public function testBlogsSwitchedOffLeavesOnlyTheSummary(): void
    {
        $this->switchBlogsOff();

        foreach ([0, self::NON_MEMBER, self::MEMBER] as $viewer) {
            foreach ([$this->pNoGroup, $this->pOpenPublic, $this->pSecretMembers] as $postId) {
                self::assertFalse($this->readsInFull($viewer, $postId), "viewer {$viewer}, post {$postId}");
            }
        }
        foreach ([$this->pNoGroup, $this->pSecretMembers] as $postId) {
            $text = $this->pageText(self::AUTHOR, $postId);
            self::assertSame('body', $text['full_text'] ?? null, 'the author');
            self::assertFalse($text['open_to_everyone'] ?? null);
        }
    }

    /**
     * An admin's exemption is their own: it opens a switched-off article to
     * them, and never becomes the answer for a signed-out reader.
     */
    public function testAnAdminsExemptionIsNotEveryonesAnswer(): void
    {
        $this->switchBlogsOff();
        $GLOBALS['__bcc_test_caps'] = ['manage_options'];

        $text = $this->pageText(self::NON_MEMBER, $this->pNoGroup);
        self::assertSame('body', $text['full_text'] ?? null);
        self::assertFalse($text['open_to_everyone'] ?? null);

        // Not a way into a group: the tab doesn't list it for them either.
        self::assertFalse($this->readsInFull(self::NON_MEMBER, $this->pSecretMembers));
    }

    /** The page follows the author's profile level inside an open group too. */
    public function testAMembersOnlyProfileKeepsItsOpenGroupArticleFromTheSignedOut(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "REPLACE INTO {$wpdb->prefix}peepso_users (usr_id, usr_profile_acc) VALUES (%d, 20)",
            self::AUTHOR
        ));

        try {
            $member = $this->pageText(self::NON_MEMBER, $this->pOpenPublic);
            self::assertSame('body', $member['full_text'] ?? null, 'signed in');
            self::assertFalse($member['open_to_everyone'] ?? null, 'and it says so for everyone else');

            // An admin is exempt; a signed-out reader is still not.
            $GLOBALS['__bcc_test_caps'] = ['manage_options'];
            self::assertFalse($this->pageText(self::NON_MEMBER, $this->pOpenPublic)['open_to_everyone'] ?? null);
            unset($GLOBALS['__bcc_test_caps']);

            self::assertFalse($this->readsInFull(0, $this->pOpenPublic));
        } finally {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id = %d", self::AUTHOR));
        }
    }

    /** What nobody could read must never be the reason someone may. */
    public function testAnUnreadableAnswerNeverGivesTheFullText(): void
    {
        $page = null;
        $ask  = function (int $viewer, int $postId) use (&$page): void {
            PeepSoGroupRepository::bustNonOpenGroupIdsCache();
            $page = $this->pageText($viewer, $postId);
        };

        // The list of groups that aren't open. The closed group's article is
        // the one the tab's fallback gate would let through.
        $this->insertGroup(self::CLOSED_GROUP, 'closed-group', '1');
        $closedAll = $this->insertExtraBlog(self::CLOSED_GROUP, 'public_all');
        update_post_meta($closedAll, '_bcc_post_group_privacy_at_post', '1');
        foreach ([$closedAll, $this->pOpenPublic] as $postId) {
            $this->withQueriesFailing(
                static fn (string $sql): bool => str_contains($sql, "'peepso_group_privacy'") && str_contains($sql, "'peepso-group'"),
                fn () => $ask(0, $postId)
            );
            self::assertSame('', $page['full_text'] ?? null, 'restricted groups unreadable');
        }

        // The reader's own memberships.
        $this->withQueriesFailing(
            static fn (string $sql): bool => str_contains($sql, 'peepso_group_members'),
            fn () => $ask(self::MEMBER, $this->pSecretMembers)
        );
        self::assertSame('', $page['full_text'] ?? null, 'membership unreadable');

        // The article's own group tags: no page at all.
        $this->withQueriesFailing(
            static fn (string $sql): bool => str_contains($sql, "'_bcc_post_visibility'") && str_contains($sql, 'ORDER BY meta_id'),
            fn () => $ask(self::MEMBER, $this->pNoGroup)
        );
        self::assertNull($page, 'group tags unreadable');
    }

    public function testItSaysWhenTheTextLastChangedAndForWhomItIsOpen(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_modified_gmt = '2026-03-04 05:06:07' WHERE ID IN (%d, %d)",
            $this->pNoGroup,
            $this->pSecretMembers
        ));

        self::assertSame(
            ['full_text' => 'body', 'updated_at' => '2026-03-04T05:06:07Z', 'open_to_everyone' => true],
            $this->pageText(0, $this->pNoGroup)
        );
        self::assertSame(
            ['full_text' => '', 'updated_at' => null, 'open_to_everyone' => false],
            $this->pageText(0, $this->pSecretMembers)
        );
        self::assertSame(
            ['full_text' => 'body', 'updated_at' => '2026-03-04T05:06:07Z', 'open_to_everyone' => false],
            $this->pageText(self::MEMBER, $this->pSecretMembers)
        );
        self::assertNull($this->pageText(0, 99999999), 'no such post');
    }

    /** What every feed gets: the length, never the text. */
    public function testAFeedsSummaryHoldsNoText(): void
    {
        $body = (new BlogService(new HiddenActivityRepository()))->hydrateForPostId($this->pNoGroup, false);

        self::assertSame(['excerpt', '', 1], [$body['excerpt'], $body['full_text'], $body['reading_minutes']]);
    }

    // ── M1: a refused publish must UN-publish, not publish ungrouped ──

    /**
     * THE FAIL-OPEN THIS CLOSES, exercised through the HOOK, not REST.
     *
     * `attachParkedBlogGroup` runs on ANY transition to publish — wp-admin,
     * wp-cli, another plugin — and a hook fires AFTER the status has already
     * changed. An earlier version only logged on gate refusal and returned,
     * which left the post PUBLISHED WITH NO GROUP MARKER. A members_only
     * group blog with no group marker is a public wall post: the content was
     * written for a restricted audience, so publishing it to everyone is the
     * leak, not withholding it from the group.
     *
     * Here the author is removed from the secret group between saving the
     * draft and publishing it, which is exactly the real-world case.
     */
    public function testARefusedPublishRevertsToDraftInsteadOfGoingPublic(): void
    {
        global $wpdb;

        $postId = $this->insertParkedDraft(self::SECRET_GROUP, 'members_only');

        // The author loses their membership after saving the draft.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}peepso_group_members WHERE gm_user_id = %d",
            self::AUTHOR
        ));
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        $GLOBALS['__bcc_transitions'] = [];
        $GLOBALS['__bcc_actions'] = [];
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;

        // Publish it the way any non-REST route would.
        wp_update_post(['ID' => $postId, 'post_status' => 'publish']);

        $after = get_post($postId);
        self::assertInstanceOf(\WP_Post::class, $after);
        self::assertSame(
            'draft',
            $after->post_status,
            'a refused publish must go BACK to draft, not stay published ungrouped'
        );

        // Never attached: no group marker, so it cannot read as a group post…
        self::assertSame('', (string) get_post_meta($postId, 'peepso_group_id', true));
        // …and, critically, it is not sitting on the public wall either.
        self::assertNotContains($postId, $this->blogIdsFor(self::NON_MEMBER));
        self::assertNotContains($postId, $this->blogIdsFor(0));

        // The intent survives, so the author can fix their membership and
        // publish again rather than silently losing the target.
        self::assertSame(
            (string) self::SECRET_GROUP,
            (string) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true),
            'the parked target must survive the refusal'
        );

        // ⚠ AND THE GROUP WAS NEVER NOTIFIED. `attachToGroup` is what fires
        // `peepso_groups_new_post`; a refusal that still notified would
        // summon the group to read a post that is no longer published.
        self::assertSame(
            0,
            $this->countAction('peepso_groups_new_post'),
            'a refused publish must not notify the group'
        );

        // ⚠⚠ AND NO PUBLISH EVENT FIRED. `bcc_blog_post_created` is what
        // inserts the activity row, credits rank evidence and starts the
        // Apprentice confirmation clock. For a post the gate just withheld,
        // that row would be an ORPHAN (the nested revert's publish→draft
        // branch already ran and found nothing to remove) and the clock
        // would later be voided as `content_unpublished`, imposing the
        // 7-day cool-off. A refusal that PENALISES the author is worse than
        // the leak it prevents.
        self::assertSame(
            0,
            $this->countAction('bcc_blog_post_created'),
            'a refused publish must not fire the publish event'
        );

        // Bounded recursion: publish→draft and nothing further. The revert
        // fires the same hook that triggered it, so without the re-entrancy
        // guard this would not terminate.
        self::assertCount(
            2,
            $GLOBALS['__bcc_transitions'],
            'expected exactly publish-then-revert; more means the guard failed'
        );
    }

    /**
     * Control for the case above: with the membership INTACT the same hook
     * path publishes and attaches. Without this, the assertions above could
     * pass because the fixture never could have published at all.
     */
    public function testTheSameHookPathAttachesWhenTheGatePasses(): void
    {
        $postId = $this->insertParkedDraft(self::SECRET_GROUP, 'members_only');

        $GLOBALS['__bcc_transitions'] = [];
        $GLOBALS['__bcc_actions'] = [];
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;

        wp_update_post(['ID' => $postId, 'post_status' => 'publish']);

        $after = get_post($postId);
        self::assertSame('publish', $after->post_status, 'a permitted publish must stay published');
        self::assertSame(
            (string) self::SECRET_GROUP,
            (string) get_post_meta($postId, 'peepso_group_id', true),
            'and it must be attached to the group'
        );
        // Sidecar cleared once the attach succeeded, so a re-save cannot
        // notify the group a second time.
        self::assertSame('', (string) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true));
        self::assertCount(1, $GLOBALS['__bcc_transitions']);

        // EXACTLY ONE group notification. This is the property the parked
        // sidecar exists to protect: a draft must not notify, and a publish
        // must notify once — not twice, and not once per later save.
        self::assertSame(
            1,
            $this->countAction('peepso_groups_new_post'),
            'a permitted publish must notify the group exactly once'
        );

        // Control for the zero-case above: a PERMITTED publish still fires
        // the publish event exactly once. Without this, the zero could mean
        // the gate worked OR that the event is broken for everybody.
        self::assertSame(
            1,
            $this->countAction('bcc_blog_post_created'),
            'a permitted publish must still fire the publish event once'
        );
    }

    /**
     * F-520: whether the post is already attached is read through
     * PostGroupFactsRepository. When that read cannot be trusted it can say
     * neither "attached" nor "not attached", so the publish takes the same
     * refusal path as a refused gate: back to draft, sidecar kept, nothing
     * notified. The author is still a member, so only the read refuses.
     */
    public function testAnUnreadableGroupReadAtPublishRevertsToDraft(): void
    {
        global $wpdb;

        $postId = $this->insertParkedDraft(self::SECRET_GROUP, 'members_only');

        $GLOBALS['__bcc_transitions'] = [];
        $GLOBALS['__bcc_actions'] = [];
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;

        $real = $wpdb;
        $GLOBALS['wpdb'] = new class ($real) {
            public string $last_error = '';

            public function __construct(private object $inner)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->inner->$name;
            }

            /** @param mixed ...$args */
            public function __call(string $name, array $args): mixed
            {
                $sql = $args[0] ?? '';

                // The post's group-facts read, and only that one, failing
                // where wpdb fails: when the statement RUNS.
                if ($name !== 'prepare' && is_string($sql)
                    && str_contains($sql, 'SELECT meta_key, meta_value') && str_contains($sql, 'peepso_group_id')
                ) {
                    $this->last_error = 'WordPress database error: simulated failure';

                    return $name === 'query' ? false : [];
                }

                $out = $this->inner->$name(...$args);
                $this->last_error = (string) ($this->inner->last_error ?? '');

                return $out;
            }
        };

        try {
            wp_update_post(['ID' => $postId, 'post_status' => 'publish']);
        } finally {
            $GLOBALS['wpdb'] = $real;
        }

        $after = get_post($postId);
        self::assertInstanceOf(\WP_Post::class, $after);
        self::assertSame('draft', $after->post_status, 'an unreadable group read must not leave the post published');
        self::assertSame('', (string) get_post_meta($postId, 'peepso_group_id', true), 'never attached');
        self::assertSame(
            (string) self::SECRET_GROUP,
            (string) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true),
            'the parked target survives'
        );
        self::assertSame(0, $this->countAction('peepso_groups_new_post'), 'the group was not notified');
        self::assertNotContains($postId, $this->blogIdsFor(self::NON_MEMBER));
    }

    /**
     * F-520: a stale sidecar on a blog that IS attached. The republish reads
     * the attachment from the table, clears the sidecar and notifies nobody
     * a second time.
     */
    public function testAStaleSidecarOnAnAttachedBlogDoesNotNotifyTwice(): void
    {
        $postId = $this->insertParkedDraft(self::SECRET_GROUP, 'members_only');

        $GLOBALS['__bcc_transitions'] = [];
        $GLOBALS['__bcc_actions'] = [];
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;

        wp_update_post(['ID' => $postId, 'post_status' => 'publish']);
        self::assertSame(1, $this->countAction('peepso_groups_new_post'), 'control: the first publish notifies once');

        // Unpublish, and leave a stale sidecar behind.
        wp_update_post(['ID' => $postId, 'post_status' => 'draft']);
        update_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, (string) self::SECRET_GROUP);

        wp_update_post(['ID' => $postId, 'post_status' => 'publish']);

        self::assertSame('publish', get_post($postId)->post_status);
        self::assertSame((string) self::SECRET_GROUP, (string) get_post_meta($postId, 'peepso_group_id', true));
        self::assertSame('', (string) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true), 'the stale sidecar is cleared');
        self::assertSame(1, $this->countAction('peepso_groups_new_post'), 'still exactly one group notification');
    }

    // ── An attach that could not write the group keys ────────────────

    /**
     * bcc-core's attachToGroup() answers false when a group key could not be
     * written, and that key may be `peepso_group_id` itself. A group blog is
     * published only together with its group keys, so the publish takes the
     * refusal path, exactly as a refused gate does: back to draft, sidecar
     * kept, no publish event.
     *
     * The write fails where wpdb fails, when replaceWithOneRow's INSERT runs,
     * against the REAL attachToGroup and the REAL transition handler.
     *
     * ⚠ The notification for the FAILED attempt is not asserted, because it
     * depends on bcc-core. Before bcc-core #203, attachToGroup() fired
     * `peepso_groups_new_post` even after a failed key write; from #203 it
     * does not, and removes the marker it wrote. Only the republish's single
     * notification is asserted, which holds on both.
     */
    public function testAPublishWhoseGroupMarkerCannotBeWrittenRevertsToDraft(): void
    {
        $postId = $this->insertParkedDraft(self::SECRET_GROUP, 'members_only');

        $GLOBALS['__bcc_transitions'] = [];
        $GLOBALS['__bcc_actions'] = [];
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;

        $this->withGroupKeyInsertFailing('peepso_group_id', static function () use ($postId): void {
            wp_update_post(['ID' => $postId, 'post_status' => 'publish']);
        });

        $after = get_post($postId);
        self::assertInstanceOf(\WP_Post::class, $after);
        self::assertSame('draft', $after->post_status, 'a publish that could not be attached must go back to draft');
        self::assertSame('', (string) get_post_meta($postId, 'peepso_group_id', true), 'control: the marker write did fail');
        self::assertSame(
            (string) self::SECRET_GROUP,
            (string) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true),
            'the parked target survives, so the next publish attaches'
        );
        self::assertSame(0, $this->countAction('bcc_blog_post_created'), 'no publish event for a post that is not published');
        self::assertNotContains($postId, $this->blogIdsFor(self::NON_MEMBER));
        self::assertNotContains($postId, $this->blogIdsFor(0));
        self::assertCount(2, $GLOBALS['__bcc_transitions'], 'exactly publish-then-revert');

        // Recovery: the next publish, with the database healthy, attaches,
        // publishes and fires the publish event once. Exactly ONE group
        // notification comes from this publish.
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;
        $notifiedBefore = $this->countAction('peepso_groups_new_post');

        wp_update_post(['ID' => $postId, 'post_status' => 'publish']);

        self::assertSame('publish', get_post($postId)->post_status);
        self::assertSame((string) self::SECRET_GROUP, (string) get_post_meta($postId, 'peepso_group_id', true));
        self::assertSame('', (string) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true), 'the sidecar is cleared');
        self::assertSame(1, $this->countAction('bcc_blog_post_created'), 'the publish event fires once, for the real publish');
        self::assertSame(1, $this->countAction('peepso_groups_new_post') - $notifiedBefore, 'the republish notifies once');
    }

    /**
     * Any group key counts, not only the marker: here the privacy-at-post
     * record fails. The post still goes back to draft, and across the failed
     * attempt and the republish the group is notified exactly once.
     */
    public function testAPublishWhosePrivacyRecordCannotBeWrittenRevertsToDraft(): void
    {
        $postId = $this->insertParkedDraft(self::SECRET_GROUP, 'members_only');

        $GLOBALS['__bcc_transitions'] = [];
        $GLOBALS['__bcc_actions'] = [];
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;

        $this->withGroupKeyInsertFailing(
            \BCC\Core\Feed\GroupSyndicationGate::META_PRIVACY_AT_POST,
            static function () use ($postId): void {
                wp_update_post(['ID' => $postId, 'post_status' => 'publish']);
            }
        );

        self::assertSame('draft', get_post($postId)->post_status, 'any group key that could not be written reverts the publish');
        self::assertSame(
            '',
            (string) get_post_meta($postId, \BCC\Core\Feed\GroupSyndicationGate::META_PRIVACY_AT_POST, true),
            'control: the privacy-at-post write did fail'
        );
        self::assertSame(
            (string) self::SECRET_GROUP,
            (string) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true),
            'the parked target survives'
        );
        self::assertSame(0, $this->countAction('bcc_blog_post_created'));
        self::assertNotContains($postId, $this->blogIdsFor(self::NON_MEMBER));

        $GLOBALS['__bcc_current_user'] = self::AUTHOR;

        wp_update_post(['ID' => $postId, 'post_status' => 'publish']);

        self::assertSame('publish', get_post($postId)->post_status);
        self::assertSame((string) self::SECRET_GROUP, (string) get_post_meta($postId, 'peepso_group_id', true), 'published in its group');
        self::assertSame('', (string) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true));
        self::assertSame(1, $this->countAction('bcc_blog_post_created'));

        // EXACTLY ONCE across both publishes. Today bcc-core notifies on the
        // failed attempt (the marker landed) and the republish takes the
        // "already attached" path. A core that stops notifying after a failed
        // write must also leave the republish to attach, or the group would
        // never be notified at all.
        self::assertSame(1, $this->countAction('peepso_groups_new_post'), 'the group is notified exactly once overall');
    }

    // ── F-615 follow-up: the attach AND the revert both fail ──────────

    /**
     * The marker cannot be written, and the post cannot be put back to
     * draft either, so it is left published outside its group. It is handed
     * to bcc-core's repair (core #205). The repair's own first draft write
     * fails the same way, so it queues a draft-target retry; that retry, once
     * the database answers, puts the post back to draft, with its parked
     * target kept (owner decision 2026-12-02).
     */
    public function testAPublishWhoseAttachAndRevertBothFailIsPutBackToDraftByTheRepair(): void
    {
        $postId = $this->insertParkedDraft(self::SECRET_GROUP, 'members_only');

        $GLOBALS['__bcc_actions']      = [];
        $GLOBALS['bcc_scheduled']      = [];
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;

        $this->withAttachAndDraftWritesFailing($postId, static function () use ($postId): void {
            wp_update_post(['ID' => $postId, 'post_status' => 'publish']);
        });

        self::assertSame('publish', get_post($postId)->post_status, 'precondition: both writes failed, so it is still published');
        self::assertSame('', (string) get_post_meta($postId, 'peepso_group_id', true), 'precondition: with no group marker');

        $job = $this->queuedRepair($postId);
        self::assertSame([$postId, 1, OrphanedPostRepair::TARGET_DRAFT], $job, 'a draft-target repair is queued');

        OrphanedPostRepair::retry(...$job);

        self::assertSame('draft', get_post($postId)->post_status, 'the repair put it back to draft');
        self::assertSame(
            (string) self::SECRET_GROUP,
            (string) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true),
            'its parked target survives, so the next publish attaches'
        );
        self::assertNotContains($postId, $this->blogIdsFor(self::NON_MEMBER));
        self::assertNotContains($postId, $this->blogIdsFor(0));
        self::assertSame(0, $this->countAction('bcc_blog_post_created'), 'no publish event at any point');
    }

    /**
     * ⚠ The hazard the draft target adds: the author's work lands before the
     * queued retry fires, and the post is now published IN its group. The
     * retry reads the real marker through bcc-core's trusted read and leaves
     * it published.
     */
    public function testAQueuedRepairLeavesAPostPublishedIntoItsGroupSince(): void
    {
        $postId = $this->insertParkedDraft(self::SECRET_GROUP, 'members_only');

        $GLOBALS['bcc_scheduled']      = [];
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;

        $this->withAttachAndDraftWritesFailing($postId, static function () use ($postId): void {
            wp_update_post(['ID' => $postId, 'post_status' => 'publish']);
        });
        $job = $this->queuedRepair($postId);

        // With the database healthy: back to draft, then published properly.
        wp_update_post(['ID' => $postId, 'post_status' => 'draft']);
        wp_update_post(['ID' => $postId, 'post_status' => 'publish']);
        self::assertSame('publish', get_post($postId)->post_status);
        self::assertSame((string) self::SECRET_GROUP, (string) get_post_meta($postId, 'peepso_group_id', true), 'control: published in its group');

        OrphanedPostRepair::retry(...$job);

        self::assertSame('publish', get_post($postId)->post_status, 'the repair stands down for a post in its group');
    }

    // ── helpers ──────────────────────────────────────────────────────

    /**
     * Run $publish with the INSERT of one group key failing where wpdb fails,
     * when the statement runs (PostMetaRepository::replaceWithOneRow's
     * INSERT). Every other statement reaches the real database.
     */
    private function withGroupKeyInsertFailing(string $metaKey, callable $publish): void
    {
        $this->withQueriesFailing(
            static fn (string $sql): bool => self::isGroupKeyInsert($sql, $metaKey),
            $publish
        );
    }

    /**
     * Run $publish with the group marker's INSERT failing AND every write of
     * this post back to draft failing. The second is the revert, and the
     * repair's own first draft write, which is the same statement: the
     * failures share a connection.
     */
    private function withAttachAndDraftWritesFailing(int $postId, callable $publish): void
    {
        $this->withQueriesFailing(
            static fn (string $sql): bool => self::isGroupKeyInsert($sql, 'peepso_group_id')
                || (str_starts_with(ltrim($sql), 'UPDATE')
                    && str_contains($sql, "post_status = 'draft'")
                    && str_contains($sql, 'WHERE ID = ' . $postId)),
            $publish
        );
    }

    private static function isGroupKeyInsert(string $sql, string $metaKey): bool
    {
        return str_starts_with(ltrim($sql), 'INSERT INTO') && str_contains($sql, "'" . $metaKey . "'");
    }

    /**
     * Run $publish with every statement that $fails accepts failing where
     * wpdb fails, when the statement runs. Every other statement reaches the
     * real database.
     *
     * @param callable(string): bool $fails
     */
    private function withQueriesFailing(callable $fails, callable $publish): void
    {
        global $wpdb;

        $real = $wpdb;
        $GLOBALS['wpdb'] = new class ($real, $fails) {
            public string $last_error = '';

            /** @var callable(string): bool */
            private $fails;

            public function __construct(private object $inner, callable $fails)
            {
                $this->fails = $fails;
            }

            public function __get(string $name): mixed
            {
                return $this->inner->$name;
            }

            /** @param mixed ...$args */
            public function __call(string $name, array $args): mixed
            {
                $sql = $args[0] ?? '';

                if ($name !== 'prepare' && is_string($sql) && ($this->fails)($sql)) {
                    $this->last_error = 'WordPress database error: simulated failure';

                    return $name === 'query' ? false : [];
                }

                $out = $this->inner->$name(...$args);
                $this->last_error = (string) ($this->inner->last_error ?? '');

                return $out;
            }
        };

        try {
            $publish();
        } finally {
            $GLOBALS['wpdb'] = $real;
        }
    }

    /**
     * The one repair job queued for $postId, as its positional args.
     *
     * @return list<mixed>
     */
    private function queuedRepair(int $postId): array
    {
        $jobs = array_values(array_filter(
            $GLOBALS['bcc_scheduled'] ?? [],
            static fn (array $job): bool => ($job['hook'] ?? '') === OrphanedPostRepair::RETRY_HOOK
                && ($job['args'][0] ?? null) === $postId
        ));
        self::assertCount(1, $jobs, 'exactly one repair job for this post');

        return array_values($jobs[0]['args']);
    }

    /**
     * The wp_post ids the Blog tab returns for a given session viewer.
     *
     * @return list<int>
     */
    /** How many times a given action fired, via the do_action recorder. */
    private function countAction(string $hook): int
    {
        $fired = $GLOBALS['__bcc_actions'] ?? [];

        return count(array_filter($fired, static fn ($a) => ($a[0] ?? '') === $hook));
    }

    private function blogIdsFor(int $sessionUserId): array
    {
        $GLOBALS['__bcc_current_user'] = $sessionUserId;

        $service = new BlogService(new HiddenActivityRepository());
        $page    = $service->getUserBlog(self::AUTHOR, $sessionUserId, null, 20);

        $ids = [];
        foreach ($page['items'] as $item) {
            // `id` is "feed_<act_id>"; map back to the wp_post through the
            // activity row so the assertions name posts, not act ids.
            $actId = (int) substr((string) $item['id'], strlen('feed_'));
            global $wpdb;
            $postId = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT act_external_id FROM {$wpdb->prefix}peepso_activities WHERE act_id = %d",
                $actId
            ));
            if ($postId > 0) {
                $ids[] = $postId;
            }
        }

        return $ids;
    }

    /** @return array{full_text: string, updated_at: ?string, open_to_everyone: bool}|null */
    private function pageText(int $sessionUserId, int $postId): ?array
    {
        global $wpdb;
        $GLOBALS['__bcc_current_user'] = $sessionUserId;
        $actId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT act_id FROM {$wpdb->prefix}peepso_activities WHERE act_external_id = %d",
            $postId
        ));

        return (new BlogService(new HiddenActivityRepository()))
            ->articlePageText($postId, $actId, '2026-02-01T12:00:00Z');
    }

    private function readsInFull(int $sessionUserId, int $postId): bool
    {
        $text = $this->pageText($sessionUserId, $postId);
        self::assertNotNull($text, "post {$postId} was refused");
        self::assertContains($text['full_text'], ['', 'body']);

        return $text['full_text'] === 'body';
    }

    private function insertExtraBlog(int $groupId, ?string $visibility): int
    {
        if (!in_array($groupId, $this->extraPostIds, true)
            && !in_array($groupId, [self::OPEN_GROUP, self::SECRET_GROUP], true)) {
            $this->extraPostIds[] = $groupId;
        }

        return $this->extraPostIds[] = $this->insertBlog('extra-' . count($this->extraPostIds), $groupId, $visibility);
    }

    /**
     * The status write, then what WordPress runs on it: bcc-core's listener.
     * The reads after it are a new request: the plugin's group resolver
     * remembers a group for one request, so it starts empty again.
     */
    private function setGroupStatus(int $groupId, string $status): void
    {
        global $wpdb;
        $post = get_post($groupId);
        self::assertInstanceOf(\WP_Post::class, $post);
        $old = (string) $post->post_status;
        self::assertSame(1, $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_status = %s WHERE ID = %d", $status, $groupId)));
        PeepSoGroupRepository::bustOnGroupStatusChange($status, $old, get_post($groupId));
        (new \ReflectionProperty(Plugin::class, 'instance'))->setValue(null, null);
    }

    /** One more `peepso_group_id` row, beside the first. */
    private function tagWithGroup(int $postId, int $groupId): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, 'peepso_group_id', %s)",
            $postId,
            (string) $groupId
        )), 'tag fixture: ' . $wpdb->last_error);
    }

    /** Null removes the row. */
    private function setMembership(int $userId, int $groupId, ?string $status): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->query($status === null
            ? $wpdb->prepare("DELETE FROM {$wpdb->prefix}peepso_group_members WHERE gm_user_id = %d AND gm_group_id = %d", $userId, $groupId)
            : $wpdb->prepare("UPDATE {$wpdb->prefix}peepso_group_members SET gm_user_status = %s WHERE gm_user_id = %d AND gm_group_id = %d", $status, $userId, $groupId)));
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
    }

    private function switchBlogsOff(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}usermeta (user_id, meta_key, meta_value) VALUES (%d, 'bcc_show_blogs_on_profile', '0')",
            self::AUTHOR
        )), 'switch fixture: ' . $wpdb->last_error);
    }

    /**
     * A DRAFT blog whose group target is PARKED but not attached — exactly
     * what `createBlog` leaves behind for a draft, because attaching would
     * fire the group notification for something nobody can read yet.
     *
     * No activity row: a draft has none until it publishes.
     */
    private function insertParkedDraft(int $groupId, string $visibility): int
    {
        global $wpdb;

        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->posts}
                (post_type, post_status, post_name, post_title, post_author, post_excerpt, post_content, post_date_gmt)
             VALUES ('peepso-post', 'draft', %s, %s, %d, 'excerpt', 'body', '2026-02-02 12:00:00')",
            'parked-draft-' . $groupId,
            'parked-draft',
            self::AUTHOR
        )), 'draft fixture: ' . $wpdb->last_error);

        $postId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $postId);

        update_post_meta($postId, '_bcc_activity_module', 'blog');
        update_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, (string) $groupId);
        update_post_meta($postId, PostsService::BLOG_PENDING_VISIBILITY_META, $visibility);

        $this->parkedDraftIds[] = $postId;

        return $postId;
    }

    private function buildTables(): void
    {
        global $wpdb;

        $wanted = [
            'post_author'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_content'  => 'LONGTEXT NULL',
            'post_excerpt'  => 'TEXT NULL',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
            'post_modified_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ];
        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        $adds = [];
        foreach ($wanted as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }

        $statements = [];
        if ($adds !== []) {
            $statements[] = "ALTER TABLE {$wpdb->posts} " . implode(', ', $adds);
        }
        // Created, or widened to the full column set when another suite built it.
        PeepSoActivitiesTable::ensure();
        // ⚠ Required by §F-02: the per-post visibility gate LEFT JOINs this
        // table to read each author's profile level. The join is LEFT, so an
        // author with no row reads as level 10 (public) and these fixtures
        // behave exactly as before — but a MISSING TABLE is a SQL error, and
        // a failed query returns an empty result set, so every blog-tab
        // assertion would fail in a way that reads like a visibility bug
        // rather than a missing fixture.
        // The tab asks for blocks first; without the table that read fails.
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_blocks (
            blk_user_id BIGINT UNSIGNED NOT NULL,
            blk_blocked_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (blk_user_id, blk_blocked_id)
        ) DEFAULT CHARSET=utf8mb4";
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_users (
            usr_id BIGINT UNSIGNED NOT NULL,
            usr_role VARCHAR(32) NOT NULL DEFAULT 'member',
            usr_profile_acc TINYINT NOT NULL DEFAULT 10,
            PRIMARY KEY (usr_id)
        ) DEFAULT CHARSET=utf8mb4";
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_group_members (
            gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            gm_group_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gm_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
            gm_joined DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00',
            PRIMARY KEY (gm_id)
        ) DEFAULT CHARSET=utf8mb4";

        // ⚠⚠ THE MODERATION-HIDE TABLE IS NOT OPTIONAL ANY MORE.
        //
        // Every Blog-tab read goes through BlogService → the feed →
        // HiddenActivityRepository::getAllHiddenIds(). That read used to
        // degrade quietly to an empty list when the table was missing, so
        // this fixture never created it and nothing noticed.
        //
        // bcc-trust #410 made it FAIL CLOSED: a failed read now serves a
        // last-known-good list, and THROWS `RepositoryException` when none
        // exists. With no table and no stored option, that is every test in
        // this file — nine errors, all of them
        // "Hidden-activity list unreadable and no last-known-good list
        // exists" rather than anything about group blogs.
        //
        // ⭐ CREATING THE TABLE, NOT SEEDING `bcc_hidden_ids_last_good`.
        // Seeding the option would also go green, and would be the wrong
        // fix: it satisfies the FAILURE path, so these tests would quietly
        // run against the degraded branch for ever and still pass with a
        // genuinely broken read. An empty real table makes the read
        // actually succeed, which is what production looks like.
        //
        // Columns mirror includes/database/schema-hidden-activities.php.
        // Built here with plain SQL rather than that file's
        // `bcc_trust_create_hidden_activities_table()`, because that
        // function needs `dbDelta` and `wp-admin/includes/upgrade.php`,
        // which the integration bootstrap does not load.
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}bcc_hidden_activities (
            act_id BIGINT UNSIGNED NOT NULL,
            hidden_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            hidden_by_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            reason_code VARCHAR(40) NOT NULL,
            related_report_id BIGINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (act_id),
            KEY idx_hidden_at (hidden_at),
            KEY idx_reason (reason_code)
        ) DEFAULT CHARSET=utf8mb4";

        foreach ($statements as $sql) {
            self::assertNotFalse($wpdb->query($sql), 'fixture: ' . $wpdb->last_error);
        }

        // ⚠ Loaded for its constants only — this does NOT create the table.
        // It defines `bcc_trust_create_hidden_activities_table()` and never
        // calls it, which is exactly why the table was absent until the
        // statement above was added.
        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
    }

    private function insertGroup(int $groupId, string $slug, string $privacy): void
    {
        global $wpdb;

        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->posts} (ID, post_type, post_status, post_name, post_title, post_author)
             VALUES (%d, 'peepso-group', 'publish', %s, %s, 0)",
            $groupId,
            $slug,
            $slug
        )), 'group fixture: ' . $wpdb->last_error);

        update_post_meta($groupId, 'peepso_group_privacy', $privacy);
    }

    private function joinGroup(int $userId, int $groupId, string $status = 'member'): void
    {
        global $wpdb;

        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}peepso_group_members
                (gm_group_id, gm_user_id, gm_user_status, gm_joined)
             VALUES (%d, %d, %s, '2026-01-01 00:00:00')",
            $groupId,
            $userId,
            $status
        )), 'membership fixture: ' . $wpdb->last_error);
    }

    /**
     * A published blog by AUTHOR, optionally inside a group with a given
     * per-post visibility. Returns the wp_post id.
     */
    private function insertBlog(string $slug, int $groupId, ?string $visibility): int
    {
        global $wpdb;

        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->posts}
                (post_type, post_status, post_name, post_title, post_author, post_excerpt, post_content, post_date_gmt)
             VALUES ('peepso-post', 'publish', %s, %s, %d, 'excerpt', 'body', %s)",
            $slug,
            $slug,
            self::AUTHOR,
            '2026-02-01 12:00:00'
        )), 'blog fixture: ' . $wpdb->last_error);

        $postId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $postId);

        update_post_meta($postId, '_bcc_activity_module', 'blog');
        if ($groupId > 0) {
            update_post_meta($postId, 'peepso_group_id', (string) $groupId);
        }
        if ($visibility !== null) {
            update_post_meta($postId, '_bcc_post_visibility', $visibility);
        }

        // 204 is what PeepSoActivityWriter stamps on a blog. The name 'blog'
        // stored 0 in the SMALLINT column, and the tab only "found" it because
        // it asked for the name too, which MySQL also cast to 0 (F-392).
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}peepso_activities
                (act_owner_id, act_module_id, act_external_id, act_access, act_comment_object_id)
             VALUES (%d, 204, %d, 10, 0)",
            self::AUTHOR,
            $postId
        )), 'activity fixture: ' . $wpdb->last_error);

        return $postId;
    }
}
