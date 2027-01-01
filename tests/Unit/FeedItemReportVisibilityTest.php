<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\GroupsService;
use BCC\Trust\Core\Support\WatchPostVisibility;
use BCC\Trust\Tests\Support\CoreSibling;
use BCC\Trust\Tests\Support\PostGroupFactsWpdb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-73 — "you can report what you can actually see", the full matrix.
 *
 * Runs the REAL GroupsService::gateGroupFeed() (with the real
 * GroupContextResolver and PeepSoPrivacy) — the exact gate the group feed
 * endpoint uses. Only the I/O edges are doubled: WordPress post/meta reads
 * via the existing halls-gate fixture stubs, and `$wpdb` for the PeepSo
 * membership and hidden-activity lookups.
 *
 * The EXPECTED column is an independent oracle written from what each feed
 * shows (global feed: non-group or public_all; group feed: members see
 * everything, non-members of a non-secret group see the public_group /
 * public_all teaser, secret + non-member sees nothing) — NOT computed from
 * the code under test.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedItemReportVisibilityTest extends TestCase
{
    private const VIEWER = 77;
    private const GROUP  = 5001;
    private const POST   = 6001;
    private const ACT    = 7001;

    private const PRIVACY = ['open' => 0, 'closed' => 1, 'secret' => 2];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/halls-gate-stubs.php';
        // F-94: the sibling reads below go through CoreSibling, which FAILS in
        // CI when the checkout is missing (a skip would be invisible in a
        // green run) and SKIPS in a bare local worktree. A raw require_once
        // did neither: it raised Error "Failed opening required" on every test
        // in the file, which reads as a crash rather than as a missing
        // checkout.
        //
        // ⚠ That guarantee belongs to the FIRST read only, and the comment
        // used to claim it for all three. The other two sit behind
        // `class_exists(..., false)`, so they reach CoreSibling only when the
        // class is not already loaded — if an earlier test in the same process
        // has loaded them, a missing checkout would pass those two unnoticed.
        //
        // It is not a hole in practice: the unguarded read below runs FIRST,
        // so a missing checkout fails the file before either guard is reached.
        // And the guards are themselves correct and must keep their `false`
        // second argument — a bare `class_exists()` would ask the autoloader,
        // which loads the real class and makes the guard always true, exactly
        // the trap this file is guarding against.
        // ⚠⚠ THE TRAIT BEFORE THE CLASS THAT USES IT, and this line is
        // FORWARD-LOOKING: it is a no-op today. These reads load core files
        // BY PATH, so bcc-core's autoloader is not in play and every
        // transitive dependency must be required explicitly, in order. The
        // moment a core class loaded here gains a `use` of a core trait,
        // requiring the class alone fatals with `Trait "..." not found` —
        // a bcc-core change turning THIS repo's CI red, for a reason
        // invisible from inside bcc-core.
        //
        // Required now, while it costs nothing, so that the core change can
        // land without a window in which every open bcc-trust PR fails.
        // bcc-search learned this the other way round: the equivalent line
        // was missing there, and a core trait addition produced 9 fatals in
        // its group-privacy suite with search `main` latently red. Seven
        // other suites in this repo already require this trait.
        require_once CoreSibling::require('src/Repositories/ProbesReads.php');
        require_once CoreSibling::require('src/Repositories/PeepSoGroupRepository.php');
        // The REAL public-feed module allowlist, not a copy, so this suite
        // fails if the two ever disagree.
        if (!\class_exists('BCC\\Core\\Feed\\FeedItemNormalizer', false)) {
            require_once CoreSibling::require('src/Feed/FeedItemNormalizer.php');
        }
        // The syndication gate the group rule now consults DIRECTLY, because
        // bcc-core #111 defers it to this layer. REAL class, like the two
        // above, so this suite fails if the gate's own logic ever changes.
        if (!\class_exists('BCC\\Core\\Feed\\GroupSyndicationGate', false)) {
            require_once CoreSibling::require('src/Feed/GroupSyndicationGate.php');
        }
        require_once __DIR__ . '/../Stubs/nonopen-groups-seed.php';
        // §F-02: canSee() now also asks the post's own AUDIENCE, which
        // re-reads the act with enforcement on. Without this double the
        // suite dies with "Class PeepSoActivityRepository not found" — a
        // FATAL, not a failed assertion.
        require_once __DIR__ . '/../Stubs/activity-audience-stubs.php';
        // A SECRET page's announcement: the page rule is
        // AnnouncementPageAccessTest's; here only its wiring into canSee().
        require_once __DIR__ . '/../Stubs/announcement-page-access-stub.php';
        $GLOBALS['__bcc_apa'] = ['hidden' => [], 'calls' => []];
        $GLOBALS['__bcc_aud'] = ['hidden' => [], 'calls' => [], 'batches' => []];
        // Default: NO group is non-open, the pre-F-23 shape bcc-core's own
        // tests pin. So the matrix below exercises the GROUP gate, and the
        // syndication question is seeded explicitly by the tests that are
        // about it. ⚠ Without this the real code would fall through to a
        // $wpdb double that cannot answer its JOIN.
        \bcc_test_seed_nonopen_groups([]);
        $GLOBALS['__bcc_halls_gate_fixture'] = [];

        global $wpdb;
        $wpdb = new class {
            public string $prefix = 'wp_';
            /** CommentRepository::getCommentMeta() joins it. */
            public string $posts = 'wp_posts';
            /** @var array<string, string> "user:group" => status */
            public array $members = [];
            /** @var list<int> */
            public array $hidden = [];
            public string $last_error = '';
            /** @var list<array<int, string>> wpdb::$last_result */
            private array $lastResult = [];
            /** @var array<int, mixed> */
            private array $args = [];
            /** @var list<int> act ids CommentRepository::getCommentMeta() finds as comments */
            public array $commentActs = [];

            /**
             * F-461: PostGroupFactsRepository reads the post's group facts
             * through query() + the public last_result. By default they
             * come from the same halls fixture get_post_meta() reads, so
             * every test keeps its meaning; $dbRows is what the DATABASE
             * holds when a test makes get_post_meta() disagree with it.
             *
             * @var mixed
             */
            public $last_result = [];
            public string $postmeta = 'wp_postmeta';
            /** @var array<int, list<object>> */
            public array $dbRows = [];
            public bool $failFacts = false;
            public bool $bailFacts = false;
            public int $factsReads = 0;
            /** @var list<int> every group whose status was read, one entry per read */
            public array $statusReads = [];
            public bool $failStatus = false;
            public bool $failHidden = false;
            public bool $failMembers = false;

            public function prepare(string $sql, mixed ...$args): string
            {
                $this->args = $args;
                return $sql;
            }

            /**
             * Real wpdb shape: query() runs the SELECT, returns its row count
             * (or false), and fills last_result for get_var(null)/get_col(null).
             * HiddenActivityRepository reads through query() + get_var(null)
             * since #410 (runRead), and PeepSoGroupRepository through
             * get_var($sql), which calls query() itself, as wpdb does.
             */
            public function query(string $sql): int|false
            {
                if (PostGroupFactsWpdb::isBatchRead($sql)) {
                    return $this->factsReadForPosts();
                }
                if (PostGroupFactsWpdb::isFactsRead($sql)) {
                    return $this->factsRead((int) ($this->args[0] ?? 0));
                }
                if (str_contains($sql, 'SELECT gm_group_id, gm_user_status')) {
                    return $this->membershipsRead();
                }
                if (str_contains($sql, 'SELECT act_id FROM') && str_contains($sql, 'hidden_activities')) {
                    $this->last_error = $this->failHidden ? 'MySQL server has gone away' : '';
                    $this->lastResult = $this->failHidden ? [] : array_map(
                        static fn (int $id): array => [(string) $id],
                        array_values(array_intersect($this->hidden, array_slice($this->args, 0, -1)))
                    );
                    return $this->failHidden ? false : count($this->lastResult);
                }
                if (str_contains($sql, 'p.post_status = %s AND p.ID IN')) {
                    return $this->publishedGroupsRead();
                }
                $this->last_error = '';
                $value = $this->resolve($sql);
                $this->lastResult = $value === null ? [] : [[$value]];
                return count($this->lastResult);
            }

            public function get_var(?string $sql = null): ?string
            {
                if ($sql !== null) {
                    $this->query($sql);
                }
                return $this->lastResult[0][0] ?? null;
            }

            /** CommentRepository::getCommentMeta(): a row only for a comment act. */
            public function get_row(?string $sql = null): ?object
            {
                if ($sql !== null && str_contains($sql, 'act_comment_object_id > 0')) {
                    $actId = (int) ($this->args[0] ?? 0);

                    return in_array($actId, $this->commentActs, true)
                        ? (object) ['act_id' => (string) $actId, 'parent_post_id' => '1', 'parent_act_id' => '1']
                        : null;
                }

                return null;
            }

            /** @return list<string> */
            public function get_col(?string $sql = null): array
            {
                if ($sql !== null) {
                    $this->query($sql);
                }
                return array_map(static fn (array $r): string => $r[0], $this->lastResult);
            }

            /** Real wpdb shapes: see PostGroupFactsWpdb. A pre-flush bail leaves last_result alone. */
            private function factsRead(int $postId): int|false
            {
                $this->factsReads++;
                if ($this->bailFacts) {
                    return false;
                }
                if ($this->failFacts) {
                    $this->last_error  = 'MySQL server has gone away';
                    $this->last_result = [];
                    return false;
                }
                $this->last_error  = '';
                $this->last_result = $this->dbRows[$postId] ?? PostGroupFactsWpdb::rowsFromMeta(
                    $postId,
                    static fn (int $id, string $key): mixed => $GLOBALS['__bcc_halls_gate_fixture'][$id]['meta'][$key] ?? ''
                );
                return count($this->last_result);
            }

            /** PostGroupFactsRepository::forPosts(): the same rows, each with its post id. */
            private function factsReadForPosts(): int|false
            {
                $rows = [];
                $reads = $this->factsReads + 1;
                foreach (array_filter($this->args, 'is_int') as $i => $postId) {
                    if ($i === array_key_last($this->args)) {
                        break; // the row bound
                    }
                    if ($this->factsRead($postId) === false) {
                        $this->factsReads = $reads;
                        return false;
                    }
                    foreach ($this->last_result as $row) {
                        $rows[] = (object) (['post_id' => (string) $postId] + (array) $row);
                    }
                }
                $this->factsReads  = $reads;
                $this->last_result = $rows;
                return count($rows);
            }

            /** bcc-core's findUserMembershipStatuses(): one member, several groups. */
            private function membershipsRead(): int|false
            {
                $this->last_result = [];
                $this->last_error  = $this->failMembers ? 'MySQL server has gone away' : '';
                if ($this->failMembers) {
                    return false;
                }
                foreach (array_slice($this->args, 1, -1) as $groupId) {
                    $status = $this->members[$this->args[0] . ':' . $groupId] ?? null;
                    if ($status !== null) {
                        $this->last_result[] = (object) ['gm_group_id' => (string) $groupId, 'gm_user_status' => $status];
                    }
                }
                return count($this->last_result);
            }

            /** bcc-core's read of which of these groups are published, from the halls fixture. */
            private function publishedGroupsRead(): int|false
            {
                [$type, $status] = $this->args;
                $ids = array_map(intval(...), array_slice($this->args, 2));
                array_push($this->statusReads, ...$ids);
                $this->last_result = [];
                if ($this->failStatus) {
                    $this->last_error = 'MySQL server has gone away';
                    return false;
                }
                $this->last_error = '';
                foreach ($ids as $id) {
                    $group = $GLOBALS['__bcc_halls_gate_fixture'][$id] ?? null;
                    if ($group !== null && $group['post_type'] === $type && $group['post_status'] === $status) {
                        $this->last_result[] = (object) [
                            'id' => (string) $id, 'post_name' => 'g', 'post_title' => 'G',
                            'post_type' => $type, 'post_status' => $status,
                        ];
                    }
                }
                return count($this->last_result);
            }

            private function resolve(string $sql): ?string
            {
                if (str_contains($sql, 'peepso_group_members')) {
                    return $this->members[$this->args[0] . ':' . $this->args[1]] ?? null;
                }
                if (str_contains($sql, 'hidden_activities')) {
                    return in_array((int) $this->args[0], $this->hidden, true) ? '1' : '0';
                }
                return null;
            }
        };
    }

    /** @return array<string, array{0: string, 1: bool, 2: string, 3: bool}> */
    public static function matrix(): array
    {
        $cells = [];
        foreach (['open', 'closed', 'secret'] as $privacy) {
            foreach ([true, false] as $member) {
                foreach (['public_all', 'public_group', 'members_only'] as $vis) {
                    $expected = match (true) {
                        $vis === 'public_all'  => true,  // syndicated into the global feed
                        $member                => true,  // members read the whole group feed
                        $privacy === 'secret'  => false, // secret + non-member: group 404s
                        $vis === 'public_group' => true, // non-member teaser (open AND closed)
                        default                => false, // members_only never reaches a non-member
                    };
                    $key = sprintf('%s/%s/%s', $privacy, $member ? 'member' : 'non-member', $vis);
                    $cells[$key] = [$privacy, $member, $vis, $expected];
                }
            }
        }
        return $cells;
    }

    #[DataProvider('matrix')]
    public function testReportableEqualsVisible(string $privacy, bool $member, string $vis, bool $expected): void
    {
        $this->group(self::PRIVACY[$privacy]);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => $vis]);
        if ($member) {
            $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';
        }

        self::assertSame($expected, $this->gate()->canSee(self::VIEWER, $this->activity()));
    }

    /**
     * ⚠ NARROWED by §F-02's audience rule, and the old name over-claimed.
     * A post outside any group is not refused BY THE GROUP RULE — that is
     * what this asserts, and it is still true. What changed is that
     * canSee() no longer stops there: the post's own audience is asked
     * too, which is the next two tests.
     */
    /**
     * A SECRET page's announcement (module 205) is not visible to a viewer
     * the page does not admit, so the delete and comment refusals and a
     * `feed_item` report answer it as a missing post. The SAME row, with the
     * page admitting the viewer, is visible: the refusal is the page's.
     */
    public function testAHiddenNoticeIsNotVisibleAndTheSameNoticeOnAVisiblePageIs(): void
    {
        $this->post([]);
        $notice = $this->activity(module: '205');

        $GLOBALS['__bcc_apa']['hidden'] = [self::ACT];
        self::assertFalse($this->gate()->canSee(self::VIEWER, $notice), 'hidden');
        self::assertSame([self::ACT . ':' . self::VIEWER], $GLOBALS['__bcc_apa']['calls']);

        $GLOBALS['__bcc_apa']['hidden'] = [];
        self::assertTrue($this->gate()->canSee(self::VIEWER, $notice), 'its page admits the viewer');
    }

    /**
     * An automatic watch post while its author hides their watchlist is not
     * visible to another member or signed out, by either entry point. Its
     * author keeps it, every other post of theirs stays visible, and the post
     * is back once they show their watchlist again.
     */
    public function testAWatchPostFollowsItsAuthorsWatchlistSwitch(): void
    {
        $this->post([]);
        $author = (int) $this->activity()->act_user_id;
        $watch  = $this->activity(module: WatchPostVisibility::MODULE_ID);

        $GLOBALS['__bcc_aud']['post']   = self::POST;
        $GLOBALS['__bcc_aud']['author'] = $author;
        $GLOBALS['__bcc_aud']['module'] = WatchPostVisibility::MODULE_ID;
        UserMetaRepository::$rows       = [$author => ['bcc_privacy_watching_hidden' => ['1']]];

        foreach ([self::VIEWER, 0] as $viewer) {
            self::assertFalse($this->gate()->canSee($viewer, $watch), 'viewer ' . $viewer);
            self::assertSame([], $this->seen($viewer, self::ACT), 'viewer ' . $viewer);
        }
        self::assertTrue($this->gate()->canSee($author, $watch), 'its author');
        $GLOBALS['__bcc_aud']['admins'] = [self::VIEWER];
        self::assertTrue($this->gate()->canSee(self::VIEWER, $watch), 'a site admin, who moderates it');
        $GLOBALS['__bcc_aud']['admins'] = [];
        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()), 'another post of theirs');

        UserMetaRepository::$rows = [];
        self::assertTrue($this->gate()->canSee(self::VIEWER, $watch), 'shown again');
        self::assertSame([self::ACT], $this->seen(self::VIEWER, self::ACT), 'shown again');
    }

    public function testAWatchPostWhoseSwitchCannotBeReadIsNotVisible(): void
    {
        $this->post([]);
        $watch = $this->activity(module: WatchPostVisibility::MODULE_ID);

        UserMetaRepository::$unreadable = [(int) $watch->act_user_id => true];

        self::assertFalse($this->gate()->canSee(self::VIEWER, $watch));
        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()), 'an ordinary post does not ask');
    }

    public function testANonGroupPostIsNotRefusedByTheGroupRule(): void
    {
        $this->post([]);
        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()));
        self::assertTrue($this->gate()->canSee(0, $this->activity()), 'even a signed-out viewer sees the global feed');
    }

    /**
     * ⭐ The §F-02 hole this closed. A post outside any group used to be
     * visible to anyone who could name it, because the group rule answers
     * TRUE for a non-group post and nothing else was asked. Its own
     * audience is now consulted.
     */
    public function testANonGroupPostIsRefusedWhenItsAudienceExcludesTheViewer(): void
    {
        $this->post([]);
        $GLOBALS['__bcc_aud']['hidden'] = [(int) $this->activity()->act_id];

        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity()));
    }

    /**
     * ⭐⭐ THE CARVE-OUT, as a control. Inside a group, posts follow the
     * GROUP's rules — members see them — so the audience question must not
     * be asked at all there. Asserted on the RECORDED READS rather than on
     * the answer: a group post could come out visible for unrelated
     * reasons, and what must hold is that §F-02 was never consulted.
     *
     * Without this, applying the audience rule everywhere would look
     * correct while hiding a members_only group post's thread from a
     * fellow member whose author keeps a private profile.
     */
    public function testAGroupPostIsDecidedByTheGroupRuleAloneNotTheAudience(): void
    {
        $this->group(self::PRIVACY['open']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'public_group']);
        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';
        $GLOBALS['__bcc_aud']['hidden'] = [(int) $this->activity()->act_id];

        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()));

        $enforced = array_filter(
            \bcc_aud_fixture()['calls'],
            static fn(array $c): bool => $c['enforce'] === true
        );
        self::assertSame([], array_values($enforced), 'the group room must not consult §F-02');
    }

    /** visibleRows() is canSee() for a caller that holds only the act ids: the same answer in every cell. */
    #[DataProvider('matrix')]
    public function testVisibleRowsAnswersAsCanSeeInACommunity(string $privacy, bool $member, string $vis, bool $expected): void
    {
        $this->group(self::PRIVACY[$privacy]);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => $vis]);
        if ($member) {
            $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';
        }
        $GLOBALS['__bcc_aud']['post'] = self::POST;

        self::assertSame($expected, $this->seen(self::VIEWER, self::ACT) !== []);

        // The author's profile level leaves the viewer out: the community still decides.
        $GLOBALS['__bcc_aud']['hidden'] = [self::ACT];
        self::assertSame($expected, $this->seen(self::VIEWER, self::ACT) !== [], 'author with a private profile');
    }

    /** A community that is offline or gone shows its post to nobody, members included. */
    public function testVisibleRowsLeavesOutAPostOfACommunityThatIsNotPublished(): void
    {
        $GLOBALS['__bcc_aud']['post'] = self::POST;
        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'members_only']);

        $this->group(self::PRIVACY['open'], 'unpublish');
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'offline');

        unset($GLOBALS['__bcc_halls_gate_fixture'][self::GROUP]);
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'gone');
    }

    /**
     * An ordinary post is read ONCE, with its audience asked for this viewer
     * in that read; the comment question is not asked in a read of its own.
     */
    public function testVisibleRowsReadsAnOrdinaryPostOnce(): void
    {
        $this->post([]);
        $GLOBALS['__bcc_aud']['post'] = self::POST;
        $this->wpdb()->commentActs = [self::ACT]; // a comment read, were it made, would refuse

        $rows = $this->gate()->visibleRows(self::VIEWER, [self::ACT]);

        self::assertSame(self::ACT, $rows[self::ACT]->act_id);
        self::assertSame(
            [['act_ids' => [self::ACT], 'enforce' => true, 'viewer' => self::VIEWER, 'friends' => null, 'modules' => null]],
            $GLOBALS['__bcc_aud']['batches']
        );
        self::assertSame([], \bcc_aud_fixture()['calls'], 'and not once more by itself');
        self::assertSame(1, $this->wpdb()->factsReads);
    }

    public function testVisibleRowsLeavesOutWhatTheViewerMayNotSee(): void
    {
        $this->post([]);
        $GLOBALS['__bcc_aud']['post'] = self::POST;
        self::assertSame([self::ACT], $this->seen(self::VIEWER, self::ACT), 'the control');

        $GLOBALS['__bcc_aud']['hidden'] = [self::ACT];
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'its audience leaves them out');
        $GLOBALS['__bcc_aud']['hidden'] = [];

        $GLOBALS['__bcc_aud']['missing'] = [self::ACT];
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'no such post');
        $GLOBALS['__bcc_aud']['missing'] = [];

        $GLOBALS['__bcc_aud']['comments'] = [self::ACT];
        $this->wpdb()->commentActs        = [self::ACT];
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'a comment');
        $GLOBALS['__bcc_aud']['comments'] = [];
        $this->wpdb()->commentActs        = [];

        $this->wpdb()->hidden = [self::ACT];
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'hidden by moderation');
        $this->wpdb()->hidden = [];

        $GLOBALS['__bcc_apa']['hidden'] = [self::ACT];
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'its page does not admit them');
        $GLOBALS['__bcc_apa']['hidden'] = [];

        $this->wpdb()->failFacts = true;
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'a check that could not run');
        $this->wpdb()->failFacts = false;

        self::assertSame([], $this->seen(self::VIEWER, 0));
        self::assertSame([self::ACT], $this->seen(self::VIEWER, self::ACT), 'the control again');
    }

    /**
     * Ten posts of every kind in one call, in every order of who is asking:
     * each answers as canSee() answers for it alone, whatever the others are,
     * and the number of statements is the same as for one post of each kind.
     */
    public function testSeveralPostsAtOnceEachAnswerAsAlone(): void
    {
        $this->group(self::PRIVACY['closed']);
        $secret = self::GROUP + 1;
        $this->group(self::PRIVACY['secret'], id: $secret);
        $in = static fn (int $group, string $visibility): array => ['peepso_group_id' => (string) $group, '_bcc_post_visibility' => $visibility];
        $posts = [
            7101 => [],                                // public
            7102 => [],                                // its audience leaves the viewer out
            7103 => [],                                // hidden by moderation
            7104 => [],                                // a page's announcement the viewer may not see
            7105 => [],                                // the author's watchlist is hidden
            7106 => $in(self::GROUP, 'members_only'),
            7107 => $in(self::GROUP, 'public_group'),
            7108 => $in($secret, 'members_only'),
            7109 => $in($secret, 'public_all'),
            7110 => $in(self::GROUP, 'members_only'),  // and its author's profile is private
        ];
        foreach ($posts as $actId => $meta) {
            $GLOBALS['__bcc_halls_gate_fixture'][$actId + 1000] = ['meta' => $meta];
            $GLOBALS['__bcc_aud']['posts'][$actId] = $actId + 1000;
        }
        $author = (int) $this->activity()->act_user_id;
        $GLOBALS['__bcc_aud']['author']  = $author;
        $GLOBALS['__bcc_aud']['hidden']  = [7102, 7110];
        $GLOBALS['__bcc_aud']['modules'] = [7104 => '205', 7105 => WatchPostVisibility::MODULE_ID];
        $GLOBALS['__bcc_apa']['hidden']  = [7104];
        $this->wpdb()->hidden            = [7103];
        UserMetaRepository::$rows        = [$author => ['bcc_privacy_watching_hidden' => ['1']]];

        $expected = [
            'not a member'     => [[], [7101, 7107, 7109]],
            'of the closed'    => [[self::GROUP], [7101, 7106, 7107, 7109, 7110]],
            'of the secret'    => [[$secret], [7101, 7107, 7108, 7109]],
            'of both'          => [[self::GROUP, $secret], [7101, 7106, 7107, 7108, 7109, 7110]],
        ];
        foreach ($expected as $who => [$memberOf, $visible]) {
            $this->wpdb()->members = [];
            foreach ($memberOf as $group) {
                $this->wpdb()->members[self::VIEWER . ':' . $group] = 'member';
            }
            $alone = array_values(array_filter(array_keys($posts), fn (int $actId): bool => $this->gate()->canSee(
                self::VIEWER,
                (object) [
                    'act_id'          => $actId,
                    'act_module_id'   => $GLOBALS['__bcc_aud']['modules'][$actId] ?? '1',
                    'act_status'      => 'publish',
                    'act_external_id' => $actId + 1000,
                    'act_user_id'     => $author,
                ]
            )));
            self::assertSame($visible, $alone, $who . ', one by one');

            foreach ([array_keys($posts), array_reverse(array_keys($posts))] as $order) {
                $this->wpdb()->factsReads = 0;
                $GLOBALS['__bcc_aud']['batches'] = [];
                $together = array_keys($this->gate()->visibleRows(self::VIEWER, $order));
                sort($together);
                self::assertSame($visible, $together, $who . ', together');
                self::assertSame(1, $this->wpdb()->factsReads);
                self::assertCount(2, $GLOBALS['__bcc_aud']['batches'], 'the rows, and once more those an audience withheld');
            }
        }
    }

    /** One read that did not run leaves out every post it was for, and is no error. */
    public function testVisibleRowsFailsClosedOnEachOfItsReads(): void
    {
        require_once __DIR__ . '/../Stubs/hidden-activity-stubs.php'; // the metrics and the log a failed read writes to
        $this->post([]);
        $GLOBALS['__bcc_aud']['post'] = self::POST;

        $GLOBALS['__bcc_aud']['unreadable'] = true;
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'the rows');
        $GLOBALS['__bcc_aud']['unreadable'] = false;

        $this->wpdb()->failHidden = true;
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'the hidden list');
        $this->wpdb()->failHidden = false;

        // A members-only post of a community the viewer does belong to.
        $this->group(self::PRIVACY['closed']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'members_only']);
        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';
        $this->wpdb()->failMembers = true;
        self::assertSame([], $this->seen(self::VIEWER, self::ACT), 'the membership');
        $this->wpdb()->failMembers = false;

        self::assertSame([self::ACT], $this->seen(self::VIEWER, self::ACT), 'the control');
    }

    public function testAMissingVisibilityMarkerIsMembersOnly(): void
    {
        // Absent meta ⇒ members_only, the group feed's security invariant.
        $this->group(self::PRIVACY['open']);
        $this->post(['peepso_group_id' => (string) self::GROUP]);
        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity()));
    }

    public function testAReadOnlyMemberStillSees(): void
    {
        $this->group(self::PRIVACY['secret']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'members_only']);
        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member_readonly';
        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()));
    }

    public function testABannedOrPendingMemberIsANonMember(): void
    {
        $this->group(self::PRIVACY['closed']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'members_only']);
        foreach (['banned', 'pending_user', 'pending_admin'] as $status) {
            $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = $status;
            self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity()), $status);
        }
    }

    /**
     * A COMMENT act id is not a feed item. Its row carries the status post's
     * module, and its own wp_post no group, so every rule below would read it
     * as an ordinary public post: a `feed_item` report on a comment under a
     * secret group's post was filed. Now it is never visible, whoever asks.
     * The SAME act id, not a comment, is visible: the refusal is the comment
     * check's alone.
     */
    public function testACommentActIsNeverVisibleAndTheSameActNotACommentIs(): void
    {
        $this->post([]);
        $this->wpdb()->commentActs = [self::ACT];

        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity()), 'a comment act');
        self::assertFalse($this->gate()->canSee(0, $this->activity()), 'signed out too');

        $this->wpdb()->commentActs = [];
        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()), 'the same act, not a comment');
    }

    public function testUnpublishedHiddenAndPrivateMessageActivitiesAreNeverVisible(): void
    {
        $this->post([]);
        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity(status: 'trash')), 'unpublished');
        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity(module: '6')), 'a private message');

        $this->wpdb()->hidden = [self::ACT];
        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity()), 'moderation-hidden');
    }

    // ── canSeeHydratedItem(): the group-permalink entry point ───────
    //
    // ⚠⚠ WHY THESE EXIST. FeedRankingService's wiring suite STUBS this
    // class, so it proves the permalink CONSULTS the rule and nothing
    // more. A mutation that made this method `return true` unconditionally
    // survived that suite — it is the real implementation, exercised
    // through the real GroupsService, that these assertions pin.
    //
    // The permalink calls this after asking bcc-core with
    // `deferGroupVisibilityToCaller: true`, i.e. after bcc-core has
    // STOPPED applying the group gate. So a wrong answer here is a public
    // permalink for a closed-group post, not a cosmetic bug.

    /**
     * ⭐ THE CASE THE WHOLE CHANGE EXISTS FOR. A `members_only` post —
     * the default for a group post — is readable by a fellow member.
     * bcc-core's permalink alone admits only `public_all`, so before the
     * alignment this 404'd for the very members reading it in the room.
     */
    public function testHydratedMembersOnlyPostIsVisibleToAFellowMember(): void
    {
        $this->group(self::PRIVACY['closed']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'members_only']);
        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';

        self::assertTrue($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]));
    }

    /** ⚠ And a NON-member of that same group still cannot. */
    public function testHydratedMembersOnlyPostIsHiddenFromANonMember(): void
    {
        $this->group(self::PRIVACY['closed']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'members_only']);

        self::assertFalse($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]));
        self::assertFalse($this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]));
    }

    /** A secret group's post stays invisible to a non-member. */
    public function testHydratedSecretGroupPostIsHiddenFromANonMember(): void
    {
        $this->group(self::PRIVACY['secret']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'members_only']);

        self::assertFalse($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]));
    }

    /**
     * The non-member teaser filter applies here too: `public_group` is
     * readable by someone who can see the group, `members_only` is not.
     */
    public function testHydratedPublicGroupPostIsVisibleToANonMember(): void
    {
        $this->group(self::PRIVACY['open']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'public_group']);

        self::assertTrue($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]));
    }

    /**
     * A `public_all` post syndicates to anyone WHILE ITS GROUP IS STILL
     * OPEN — the default seed says no group is non-open, which is that
     * state.
     *
     * ⚠ The name is deliberately specific. An earlier version of this test
     * was called "...IsVisibleToAnyone" and asserted exactly this with a
     * SECRET group fixture, which made it read as "public_all is a free
     * pass". It is not, and the pair below is the proof.
     */
    public function testHydratedPublicAllPostSyndicatesWhileTheGroupIsOpen(): void
    {
        $this->group(self::PRIVACY['open']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'public_all']);

        self::assertTrue($this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]));
    }

    // ── the syndication gate (MED-HIGH review finding) ──────────────
    //
    // ⚠⚠ WHY THIS GROUP OF TESTS EXISTS. `groupRuleAllows()` used to
    // short-circuit on `public_all`, which was safe ONLY because bcc-core's
    // `isVisibleGlobally()` had already applied the GroupSyndicationGate
    // upstream. Passing `deferGroupVisibilityToCaller: true` skips that
    // whole branch, so the shortcut would have left the gate running
    // NOWHERE — a post made `public_all` while its group was OPEN would
    // stay permalink-reachable by anonymous visitors after the group went
    // SECRET.
    //
    // These seed the non-open set, which is what "the group has since
    // closed" means to the gate.

    /**
     * ⭐⭐ THE LEAK, pinned. Made `public_all` while open, group now
     * non-open: an anonymous visitor and a signed-in non-member both get
     * nothing.
     */
    public function testOpenThenSecretPublicAllIsRefusedToOutsiders(): void
    {
        $this->group(self::PRIVACY['secret']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'public_all']);
        \bcc_test_seed_nonopen_groups([self::GROUP]);

        self::assertFalse(
            $this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]),
            'anonymous must not reach a post whose group has gone secret'
        );
        self::assertFalse(
            $this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]),
            'a signed-in non-member must not either'
        );
    }

    /**
     * ⭐ And the other half: a MEMBER still reads their own group's post.
     * The syndication refusal falls through to the group's gate rather
     * than ending the question, which is why this is not a regression for
     * the people the room is for.
     */
    public function testOpenThenSecretPublicAllIsStillVisibleToAMember(): void
    {
        $this->group(self::PRIVACY['secret']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'public_all']);
        \bcc_test_seed_nonopen_groups([self::GROUP]);
        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';

        self::assertTrue($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]));
    }

    /**
     * A post DELIBERATELY made `public_all` while the group was already
     * non-open keeps syndicating whatever the group does later — the
     * `madeWhileNonOpen` branch. Mirrors bcc-core; without it this change
     * would silently retract deliberate syndications.
     */
    public function testADeliberateNonOpenSyndicationKeepsWorking(): void
    {
        $this->group(self::PRIVACY['secret']);
        $this->post([
            'peepso_group_id'                  => (string) self::GROUP,
            '_bcc_post_visibility'             => 'public_all',
            '_bcc_post_group_privacy_at_post'  => '2',
        ]);
        \bcc_test_seed_nonopen_groups([self::GROUP]);

        self::assertTrue($this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]));
    }

    /**
     * ⚠ THE SAME FIX LANDS ON `canSee()`, the report/reaction path, because
     * both entry points share `groupRuleAllows()`. Before this, a
     * non-member could report a post in a group that had gone secret just
     * because it carried `public_all`.
     */
    public function testTheReportPathAlsoHonoursTheSyndicationGate(): void
    {
        $this->group(self::PRIVACY['secret']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'public_all']);
        \bcc_test_seed_nonopen_groups([self::GROUP]);

        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity()));

        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';
        self::assertTrue(
            $this->gate()->canSee(self::VIEWER, $this->activity()),
            'a member can still report their own group\'s post'
        );
    }

    // ── a community that is not published ───────────────────────────

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function notPublished(): iterable
    {
        // `unpublish` is the status PeepSo's bulk action writes.
        foreach (['unpublish', 'trash', 'private', 'draft'] as $status) {
            foreach (array_keys(self::PRIVACY) as $privacy) {
                yield "{$privacy}/{$status}" => [$privacy, $status];
            }
        }
    }

    /**
     * ⭐ While a community is not published nobody reads its posts: not its
     * members (the post's author is one of them), not another signed-in
     * viewer, not a signed-out one. The post's direct link, its comments and
     * a report all ask this rule; the community's own feed and every write
     * in it ask the two gates asserted at the end. Published again, each
     * viewer gets what they had.
     */
    #[DataProvider('notPublished')]
    public function testACommunityThatIsNotPublishedShowsItsPostsToNobody(string $privacy, string $status): void
    {
        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';
        $viewers = ['a member' => self::VIEWER, 'not a member' => 78, 'signed out' => 0];

        foreach (['public_all', 'public_group', 'members_only'] as $visibility) {
            $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => $visibility]);

            $this->group(self::PRIVACY[$privacy], $status);
            \bcc_test_seed_nonopen_groups([self::GROUP]); // bcc-core lists every group that is not published
            foreach ($viewers as $who => $viewer) {
                self::assertFalse($this->gate()->canSee($viewer, $this->activity()), "{$who}, {$visibility}");
                self::assertFalse($this->gate()->canSeeHydratedItem($viewer, ['external_id' => self::POST]), "{$who}, {$visibility}, direct link");
            }

            $this->group(self::PRIVACY[$privacy]);
            \bcc_test_seed_nonopen_groups($privacy === 'open' ? [] : [self::GROUP]);
            foreach ($viewers as $who => $viewer) {
                $expected = $viewer === self::VIEWER
                    || ($privacy !== 'secret' && $visibility === 'public_group')
                    || ($privacy === 'open' && $visibility === 'public_all')
                    || ($privacy === 'closed' && $visibility === 'public_all'); // the group's own teaser
                self::assertSame($expected, $this->gate()->canSee($viewer, $this->activity()), "{$who}, {$visibility}, published again");
            }
        }

        $this->group(self::PRIVACY[$privacy], $status);
        $groups = new GroupsService(new ReputationRepository(), new GroupContextResolver());
        self::assertSame('not_found', $groups->gateGroupFeed(self::VIEWER, self::GROUP)['kind'], 'its own feed');
        self::assertNull($groups->resolveGroupAccess(self::VIEWER, self::GROUP), 'joining, posting, commenting, reacting');
    }

    /**
     * A post shared with everyone while its community was closed or secret
     * stays shared whatever privacy the community has later, and is hidden
     * with every other post of it while the community is not published.
     */
    #[DataProvider('notPublished')]
    public function testAPostSharedWithEveryoneWhileClosedIsHiddenUntilTheCommunityIsPublished(string $privacy, string $status): void
    {
        $this->sharedWithEveryoneWhileClosed();
        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';
        $nonOpen = $privacy === 'open' ? [] : [self::GROUP];

        foreach ([['publish', $nonOpen, true], [$status, [self::GROUP], false], ['publish', $nonOpen, true]] as [$now, $list, $visible]) {
            $this->group(self::PRIVACY[$privacy], $now);
            \bcc_test_seed_nonopen_groups($list);
            self::forgetPublishedGroups();
            foreach (['a member' => self::VIEWER, 'not a member' => 78, 'signed out' => 0] as $who => $viewer) {
                self::assertSame($visible, $this->gate()->canSeeHydratedItem($viewer, ['external_id' => self::POST]), "{$who}, {$now}, direct link");
                self::assertSame($visible, $this->gate()->canSee($viewer, $this->activity()), "{$who}, {$now}");
            }
        }
    }

    /** A community that no longer exists is not published. */
    public function testAPostSharedWithEveryoneWhileClosedIsHiddenOnceTheCommunityIsGone(): void
    {
        $this->sharedWithEveryoneWhileClosed();

        self::assertFalse($this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]));
    }

    /** A status that cannot be read is never taken for "published". */
    public function testAnUnreadableCommunityStatusHidesThePost(): void
    {
        $this->sharedWithEveryoneWhileClosed();
        $this->group(self::PRIVACY['secret']); // a closed one's own teaser would show it
        \bcc_test_seed_nonopen_groups([self::GROUP]);
        $this->wpdb()->failStatus = true;

        self::assertFalse($this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]));

        $this->wpdb()->failStatus = false;
        self::assertTrue($this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]), 'control: a failed read is not remembered');
    }

    /** Many posts of one community cost one read of its status. */
    public function testTheCommunitysStatusIsReadOncePerRequest(): void
    {
        $this->sharedWithEveryoneWhileClosed();
        $this->group(self::PRIVACY['closed']);
        \bcc_test_seed_nonopen_groups([self::GROUP]);
        $gate = $this->gate();

        for ($i = 0; $i < 3; $i++) {
            self::assertTrue($gate->canSeeHydratedItem(0, ['external_id' => self::POST]));
        }
        self::assertSame([self::GROUP], $this->wpdb()->statusReads);
    }

    /** A post with no group marker is a global-feed post: visible. */
    public function testHydratedNonGroupPostIsVisible(): void
    {
        $this->post([]);

        self::assertTrue($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]));
    }

    /**
     * ⚠ FAIL-CLOSED on a malformed item. `external_id` must be a real
     * int: a string, a missing key or a non-positive id cannot be
     * privacy-classified, and answering "visible" would hand back a row
     * bcc-core deferred.
     */
    public function testHydratedItemWithoutAUsableBackingPostIsRefused(): void
    {
        $this->post([]);

        self::assertFalse($this->gate()->canSeeHydratedItem(self::VIEWER, []));
        self::assertFalse($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => 0]));
        self::assertFalse($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => -1]));
        self::assertFalse(
            $this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => (string) self::POST]),
            'a numeric STRING is not an int; bcc-core hands back ints'
        );
    }

    /**
     * ⭐ SCOPE CONTROL, and deliberately asserting the OPPOSITE of what
     * `canSee()` does. This entry point does NOT re-check the
     * hidden-activity list or the module allowlist, because the same
     * bcc-core call that produced the item already applied them — only
     * the group branch is deferred. Re-checking would cost an extra
     * HiddenActivityRepository read per permalink.
     *
     * So a moderation-hidden activity still answers TRUE here while
     * `canSee()` answers false for it. That asymmetry is intentional and
     * documented on the method; this test is what stops someone
     * "fixing" it and silently adding a query to every permalink.
     */
    public function testHydratedEntryPointDoesNotRecheckTheHiddenList(): void
    {
        $this->post([]);
        $this->wpdb()->hidden = [self::ACT];

        self::assertFalse(
            $this->gate()->canSee(self::VIEWER, $this->activity()),
            'canSee() DOES consult the hidden list'
        );
        self::assertTrue(
            $this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]),
            'the hydrated entry point deliberately does not — bcc-core already did'
        );
    }

    /** @return array<string, array{0: string}> */
    public static function nonFeedModules(): array
    {
        return [
            'private messages'     => ['6'],
            'group-join notice'    => ['8'],
            'page wall'            => ['9'],
            'polls'                => ['30'],
            'post backgrounds'     => ['111'],
            'post on a profile'    => ['209'],
            'raw peepso-blog post' => ['6661'],
            'an unknown module'    => ['99999'],
        ];
    }

    /**
     * #416 review M1: content NO feed or permalink shows is not reportable,
     * even when it is published, non-group and not hidden. Before, only
     * module 6 was refused (a denylist).
     */
    #[DataProvider('nonFeedModules')]
    public function testAModuleNoFeedShowsIsNotReportable(string $module): void
    {
        $this->post([]); // not a group post: everything else says "visible"
        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity(module: $module)));
    }

    public function testFeedModulesStayReportable(): void
    {
        $this->post([]);
        foreach (['1', '4', '202', '204'] as $module) { // status, photo, review, blog_excerpt
            self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity(module: $module)), "module {$module}");
        }
    }

    // ── F-461: the group facts come from the database, never get_post_meta() ──
    //
    // In each test below get_post_meta() says the post has no meta at all,
    // while the DATABASE says what the post is. The gate follows the database.

    /** @return list<object> what the database holds for POST */
    private static function groupRows(string $visibility, ?string $privacyAtPost = null): array
    {
        $rows = [
            PostGroupFactsWpdb::row('peepso_group_id', (string) self::GROUP),
            PostGroupFactsWpdb::row('_bcc_post_visibility', $visibility),
        ];
        if ($privacyAtPost !== null) {
            $rows[] = PostGroupFactsWpdb::row('_bcc_post_group_privacy_at_post', $privacyAtPost);
        }
        return $rows;
    }

    public function testAClosedGroupPostByTheDatabaseIsNotReportable(): void
    {
        $this->group(self::PRIVACY['closed']);
        $this->post([]); // get_post_meta(): "not a group post"
        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()), 'control: what the cache alone describes is visible');

        $this->wpdb()->dbRows[self::POST] = self::groupRows('members_only');

        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity()));
    }

    public function testThePermalinkFollowsTheDatabasesGroupFacts(): void
    {
        $this->group(self::PRIVACY['secret']);
        $this->post([]);
        $this->wpdb()->dbRows[self::POST] = self::groupRows('public_group');

        self::assertFalse($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]));
        self::assertFalse($this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]));
    }

    /**
     * The syndication check reads the same facts. Made public_all while the
     * group was open, the group now secret: refused to outsiders.
     */
    public function testTheSyndicationCheckReadsTheDatabasesGroupIds(): void
    {
        $this->group(self::PRIVACY['secret']);
        $this->post([]);
        $this->wpdb()->dbRows[self::POST] = self::groupRows('public_all', '0');
        \bcc_test_seed_nonopen_groups([self::GROUP]);

        self::assertFalse($this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]));
        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity()));
    }

    /** ...and a deliberate non-open syndication still syndicates: privacy-at-post comes from the database too. */
    public function testADeliberateNonOpenSyndicationReadsItsPrivacyFromTheDatabase(): void
    {
        $this->group(self::PRIVACY['secret']);
        $this->post([]);
        $this->wpdb()->dbRows[self::POST] = self::groupRows('public_all', '2');
        \bcc_test_seed_nonopen_groups([self::GROUP]);

        self::assertTrue($this->gate()->canSeeHydratedItem(0, ['external_id' => self::POST]));
    }

    /**
     * The audience carve-out reads them too: a post the DATABASE puts in a
     * group is the group's to decide, so a member sees it whatever its
     * author's profile audience says (ratified 2026-11-12).
     */
    public function testTheAudienceCarveOutFollowsTheDatabasesGroupFacts(): void
    {
        $this->group(self::PRIVACY['open']);
        $this->post([]);
        $this->wpdb()->dbRows[self::POST] = self::groupRows('public_group');
        $this->wpdb()->members[self::VIEWER . ':' . self::GROUP] = 'member';
        $GLOBALS['__bcc_aud']['hidden'] = [(int) $this->activity()->act_id];

        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()));
        self::assertTrue(FeedItemReportVisibility::audienceAllows(self::VIEWER, self::ACT, self::POST));
    }

    /** Unreadable group facts are "not visible", even for an ordinary post that otherwise is. */
    public function testUnreadableGroupFactsAreNotVisible(): void
    {
        $this->post([]);
        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()), 'control');
        self::assertTrue($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]), 'control');
        self::assertTrue(FeedItemReportVisibility::audienceAllows(self::VIEWER, self::ACT, self::POST), 'control');

        $this->wpdb()->failFacts = true;

        self::assertFalse($this->gate()->canSee(self::VIEWER, $this->activity()));
        self::assertFalse($this->gate()->canSeeHydratedItem(self::VIEWER, ['external_id' => self::POST]));
        self::assertFalse(FeedItemReportVisibility::audienceAllows(self::VIEWER, self::ACT, self::POST));
    }

    /** One decision, one read: the group rule and the audience rule share it. */
    public function testOneDecisionRestsOnOneFactsRead(): void
    {
        $this->group(self::PRIVACY['open']);
        $this->post(['peepso_group_id' => (string) self::GROUP, '_bcc_post_visibility' => 'public_group']);

        self::assertTrue($this->gate()->canSee(self::VIEWER, $this->activity()));
        self::assertSame(1, $this->wpdb()->factsReads);
    }

    private function gate(): FeedItemReportVisibility
    {
        return new FeedItemReportVisibility(
            new GroupsService(new ReputationRepository(), new GroupContextResolver()),
            new HiddenActivityRepository(),
            null,
            new CommentRepository()
        );
    }

    /** @return list<int> the one id, when visibleRows() shows it to the viewer */
    private function seen(int $viewerId, int $actId): array
    {
        return array_keys($this->gate()->visibleRows($viewerId, [$actId]));
    }

    private function group(int $privacy, string $status = 'publish', int $id = self::GROUP): void
    {
        $GLOBALS['__bcc_halls_gate_fixture'][$id] = [
            'post_type'   => 'peepso-group',
            'post_status' => $status,
            'meta'        => ['_bcc_group_kind' => '', 'peepso_group_privacy' => (string) $privacy],
        ];
    }

    /** @param array<string, string> $meta */
    private function post(array $meta): void
    {
        $GLOBALS['__bcc_halls_gate_fixture'][self::POST] = ['post_type' => 'peepso-post', 'meta' => $meta];
    }

    private function sharedWithEveryoneWhileClosed(): void
    {
        $this->post([
            'peepso_group_id'                 => (string) self::GROUP,
            '_bcc_post_visibility'            => 'public_all',
            '_bcc_post_group_privacy_at_post' => '1',
        ]);
    }

    /** What the next request starts from: bcc-core remembers a group's status for one request. */
    private static function forgetPublishedGroups(): void
    {
        (new \ReflectionProperty(\BCC\Core\Repositories\PeepSoGroupRepository::class, 'publishedMemo'))->setValue(null, []);
    }

    private function activity(string $status = 'publish', string $module = '1'): object
    {
        return (object) [
            'act_id'          => (string) self::ACT,
            'act_module_id'   => $module,
            'act_external_id' => (string) self::POST,
            'act_status'      => $status,
            'act_user_id'     => '900',
        ];
    }

    private function wpdb(): object
    {
        global $wpdb;
        return $wpdb;
    }
}
