<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\PostGroupFactsRepository;
use BCC\Trust\Core\Services\Feed\RepostAffordanceResolver;
use BCC\Trust\Tests\Stubs\PublicOnlyFakes;
use BCC\Trust\Tests\Support\PostGroupFactsWpdb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-346 — `can_repost` / `can_quote`: the decision behind them.
 *
 * ⭐ The RULE is the write routes' ("only public posts, and a group post only
 * for a member of its group"), and the routes' rule is tested by
 * {@see RepostPublicOnlyGateTest}. This suite proves the BATCHED decision is
 * that same rule: it runs the REAL `isPublicToEveryMember` implementation
 * (through `isPublicGivenGroupFacts`), the REAL `forPosts()` read and the
 * REAL syndication gate, and doubles only the I/O edges (post meta, the
 * non-open group list, PeepSo's profile reader, the membership answer).
 *
 * ⚠ The EXPECTED column is written from the decision, not derived from the
 * code: a post is repostable when nobody was excluded from it, and a group
 * post only by a member of the group.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(RepostAffordanceResolver::class)]
final class RepostAffordanceResolverTest extends TestCase
{
    private const AUTHOR = 42;
    private const GROUP  = 900;

    private PostGroupFactsWpdb $wpdb;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/public-only-gate-stubs.php';
        if (!\class_exists('BCC\\Core\\Feed\\GroupSyndicationGate', false)) {
            require_once dirname(__DIR__, 2) . '/../bcc-core/src/Feed/GroupSyndicationGate.php';
        }
        PublicOnlyFakes::reset();
        PublicOnlyFakes::$profileAcc[self::AUTHOR] = 10;

        $this->wpdb = new PostGroupFactsWpdb(
            static fn (int $postId, string $key) => PublicOnlyFakes::$postMeta[$postId][$key] ?? ''
        );
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    /** @return array{post_id: int, author_id: int, access: int} */
    private static function fact(int $postId, int $access = 10, int $author = self::AUTHOR): array
    {
        return ['post_id' => $postId, 'author_id' => $author, 'access' => $access];
    }

    /**
     * Decide through the REAL batched facts read.
     *
     * @param array<int, array{post_id: int, author_id: int, access: int}> $facts act id => facts
     * @param list<int> $memberOf group ids the viewer is an active member of
     * @param list<int> $asked the group ids the membership closure was asked about
     * @return array<int, bool>
     */
    private function decide(array $facts, array $memberOf = [], array &$asked = []): array
    {
        $postIds = array_values(array_unique(array_column($facts, 'post_id')));
        $groupFacts = PostGroupFactsRepository::forPosts($postIds);
        self::assertNotNull($groupFacts);

        return RepostAffordanceResolver::decide(
            array_keys($facts),
            $facts,
            $groupFacts,
            static function (int $groupId) use ($memberOf, &$asked): bool {
                $asked[] = $groupId;

                return in_array($groupId, $memberOf, true);
            }
        );
    }

    public function testAPublicPostIsRepostableAndAMembersOnlyPostToo(): void
    {
        $out = $this->decide([
            101 => self::fact(5101, 10), // public
            102 => self::fact(5102, 20), // members only: the DEFAULT audience, every member sees it
            103 => self::fact(5103, 0),  // act_access 0 normalises to public
        ]);

        self::assertSame([101 => true, 102 => true, 103 => true], $out);
    }

    public function testAPostSomeoneWasExcludedFromIsNotRepostableByAnyone(): void
    {
        $out = $this->decide([
            101 => self::fact(5101, 30), // friends only
            102 => self::fact(5102, 40), // only me
        ]);

        self::assertSame([101 => false, 102 => false], $out);
    }

    public function testTheAuthorsOwnProfileLevelNarrowsAPublicPost(): void
    {
        PublicOnlyFakes::$profileAcc[43] = 30; // a friends-only author
        PublicOnlyFakes::$profileAcc[44] = 40; // an only-me author

        $out = $this->decide([
            101 => self::fact(5101, 10, 43),
            102 => self::fact(5102, 10, 44),
            103 => self::fact(5103, 10, self::AUTHOR),
        ]);

        self::assertSame([101 => false, 102 => false, 103 => true], $out);
    }

    public function testAnAuthorLevelThatCannotBeReadRefuses(): void
    {
        PublicOnlyFakes::$profileAcc[self::AUTHOR] = 'not-a-number';

        self::assertSame([101 => false], $this->decide([101 => self::fact(5101, 10)]));
    }

    public function testAPostWithNoFactsIsRefused(): void
    {
        // An act id the facts read did not answer: a comment, or an
        // unpublished post. Nothing to repost.
        $groupFacts = PostGroupFactsRepository::forPosts([]);
        $out = RepostAffordanceResolver::decide([101], [], $groupFacts ?? [], static fn(int $g): bool => true);

        self::assertSame([101 => false], $out);
    }

    public function testAGroupPostNeedsPublicAllAndMembership(): void
    {
        PublicOnlyFakes::$postMeta[5101] = ['peepso_group_id' => [self::GROUP], '_bcc_post_visibility' => 'public_all'];
        PublicOnlyFakes::$postMeta[5102] = ['peepso_group_id' => [self::GROUP], '_bcc_post_visibility' => 'members_only'];
        PublicOnlyFakes::$postMeta[5103] = ['peepso_group_id' => [self::GROUP]];

        $asked = [];
        $out   = $this->decide([101 => self::fact(5101), 102 => self::fact(5102), 103 => self::fact(5103)], [self::GROUP], $asked);

        self::assertSame([101 => true, 102 => false, 103 => false], $out, 'only the public_all post, and the viewer is a member');
        self::assertSame([self::GROUP], $asked, 'membership is only asked for the post that passed, once');
    }

    public function testAPublicAllGroupPostIsRefusedToANonMember(): void
    {
        PublicOnlyFakes::$postMeta[5101] = ['peepso_group_id' => [self::GROUP], '_bcc_post_visibility' => 'public_all'];

        self::assertSame([101 => false], $this->decide([101 => self::fact(5101)], []));
    }

    public function testMembershipIsAskedOncePerDistinctGroup(): void
    {
        foreach ([5101, 5102, 5103] as $post) {
            PublicOnlyFakes::$postMeta[$post] = ['peepso_group_id' => [self::GROUP], '_bcc_post_visibility' => 'public_all'];
        }

        $asked = [];
        $this->decide([101 => self::fact(5101), 102 => self::fact(5102), 103 => self::fact(5103)], [self::GROUP], $asked);

        self::assertSame([self::GROUP], $asked);
    }

    public function testAPublicAllPostMustStillBeSyndicated(): void
    {
        PublicOnlyFakes::$postMeta[5101] = ['peepso_group_id' => [self::GROUP], '_bcc_post_visibility' => 'public_all'];
        PublicOnlyFakes::$nonOpenGroups  = [self::GROUP]; // the group has since closed

        self::assertSame([101 => false], $this->decide([101 => self::fact(5101)], [self::GROUP]));
    }

    public function testAnUnprovableNonOpenListRefuses(): void
    {
        PublicOnlyFakes::$postMeta[5101] = ['peepso_group_id' => [self::GROUP], '_bcc_post_visibility' => 'public_all'];
        PublicOnlyFakes::$nonOpenGroups  = null;

        self::assertSame([101 => false], $this->decide([101 => self::fact(5101)], [self::GROUP]));
    }

    /**
     * ⭐ FAIL CLOSED ON AN UNREADABLE POST. One post's group meta over its
     * row cap reads as null; a null must refuse, never read as "no group",
     * which would let the permissive non-group branch publish it.
     */
    public function testAPostWhoseGroupFactsCannotBeReadIsRefused(): void
    {
        $this->wpdb->dbRows[5101] = array_fill(0, 101, PostGroupFactsWpdb::row('peepso_group_id', (string) self::GROUP));

        $groupFacts = PostGroupFactsRepository::forPosts([5101, 5102]);
        self::assertIsArray($groupFacts);
        self::assertArrayHasKey(5101, $groupFacts);
        self::assertNull($groupFacts[5101]);

        $out = RepostAffordanceResolver::decide(
            [101, 102],
            [101 => self::fact(5101), 102 => self::fact(5102)],
            $groupFacts ?? [],
            static fn(int $g): bool => true
        );

        self::assertSame([101 => false, 102 => true], $out, 'the unreadable post is refused alone');
    }

    public function testTheBatchedDecisionAgreesWithTheRoutesOwnPredicate(): void
    {
        PublicOnlyFakes::$profileAcc[43] = 30;
        PublicOnlyFakes::$postMeta[5104] = ['peepso_group_id' => [self::GROUP], '_bcc_post_visibility' => 'public_all'];
        PublicOnlyFakes::$postMeta[5105] = ['peepso_group_id' => [self::GROUP]];

        $facts = [
            101 => self::fact(5101, 10),
            102 => self::fact(5102, 20),
            103 => self::fact(5103, 30),
            104 => self::fact(5104, 10),
            105 => self::fact(5105, 10),
            106 => self::fact(5106, 10, 43),
        ];
        $batched = $this->decide($facts, [self::GROUP]);

        foreach ($facts as $actId => $f) {
            $row = (object) [
                'act_external_id' => $f['post_id'],
                'act_user_id'     => $f['author_id'],
                'act_access'      => $f['access'],
            ];
            self::assertSame(
                \BCC\Trust\Core\Services\FeedItemReportVisibility::isPublicToEveryMember($row),
                $batched[$actId],
                "act {$actId}: the batch must equal the route's own answer"
            );
        }
    }

    public function testViewerZeroIsRefusedWithoutAnyRead(): void
    {
        $out = RepostAffordanceResolver::allowedFor([101, 102], 0);

        self::assertSame([101 => false, 102 => false], $out);
        self::assertSame(0, $this->wpdb->factsReads);
    }

    public function testNoIdsIsAnEmptyAnswer(): void
    {
        self::assertSame([], RepostAffordanceResolver::allowedFor([], 7));
        self::assertSame([], RepostAffordanceResolver::allowedFor([0, -2], 7));
    }
}
