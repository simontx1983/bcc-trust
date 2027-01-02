<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Integration\PeepSoIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

// F-361: the post write this suite drives is wrapped in bcc-core's
// `PeepSoAddPostGuard::pinOnly()`, so the REAL class has to be present or
// the service's own `catch (\Throwable)` turns a missing-class Error into an
// ordinary "provisioning failed" — a red suite whose message names neither
// the class nor this plugin. Loaded at FILE scope rather than in one setUp()
// because several of these suites boot through more than one path.
//
// ⛔ The loader THROWS when the bcc-core sibling is absent; see its header
// for why neither a stub nor a skip is safe here.
require_once __DIR__ . '/../Stubs/peepso-add-post-guard-real.php';

/**
 * F-299 — a verified claim makes the claimer the page's PeepSo OWNER.
 *
 * onPageClaimed() moved `post_author` and nothing else, and no code in
 * bcc-trust or bcc-core wrote a `peepso_page_members` `member_owner` row. But
 * every directory and card owner signal reads that row (the /members
 * VALIDATORS filter and its chip count, owned-page counts on member cards), so
 * a verified operator never appeared as the owner of the page they claimed.
 *
 * The real PeepSoIntegration runs against tests/Stubs/page-follow-drain-stubs.php,
 * whose PeepSoPageUser models PeepSo's own join/modify semantics in memory.
 */
#[Group('unit')]
#[RunTestsInSeparateProcesses]
final class PageClaimOwnerMembershipTest extends TestCase
{
    private const PAGE = 7;
    private const USER = 500;

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('ABSPATH')) {
            define('ABSPATH', '/tmp/wp/');
        }

        $GLOBALS['__bcc_drain'] = [
            'ended'        => [],
            'errors'       => [],
            'warnings'     => [],
            'post_author'  => [],
            'author_reads' => 0,
            'page_members' => [],
            'page_writes'  => [],
            'page_counts'  => [],
        ];

        require_once __DIR__ . '/../Stubs/page-follow-drain-stubs.php';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_drain']);
        parent::tearDown();
    }

    private function integration(): PeepSoIntegration
    {
        $instance = (new ReflectionClass(PeepSoIntegration::class))->newInstanceWithoutConstructor();
        $prop = new ReflectionProperty(PeepSoIntegration::class, 'userInfoRepo');
        $prop->setAccessible(true);
        $prop->setValue($instance, new \BCC\Trust\Core\Repositories\UserInfoRepository());
        $score = new ReflectionProperty(PeepSoIntegration::class, 'scoreRepo');
        $score->setAccessible(true);
        $score->setValue($instance, new \BCC\Trust\Core\Repositories\ScoreRepository());

        return $instance;
    }

    /** @return string|list<string>|false a list when the pair holds several rows */
    private function ownerStatus(): string|array|false
    {
        return $GLOBALS['__bcc_drain']['page_members'][self::PAGE][self::USER] ?? false;
    }

    // ── a fresh claim ───────────────────────────────────────────────────

    public function testAClaimOfAnUnownedPageWritesTheOwnerRow(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = 0;

        $this->integration()->onPageClaimed(self::USER, self::PAGE);

        self::assertSame(self::USER, $GLOBALS['__bcc_drain']['post_author'][self::PAGE], 'authorship still transfers');
        self::assertSame('member_owner', $this->ownerStatus(), 'and the claimer is now the PeepSo owner');
        self::assertSame(
            [['join', self::PAGE, self::USER], ['modify', self::PAGE, self::USER, 'member_owner']],
            $GLOBALS['__bcc_drain']['page_writes'],
            "PeepSo's own join + promote, exactly as PeepSoPage::create() does for a creator"
        );
        self::assertSame([[self::USER, self::PAGE]], $GLOBALS['__bcc_drain']['page_counts']);
        self::assertSame([], $GLOBALS['__bcc_drain']['errors']);
        self::assertArrayNotHasKey('bonus_cleared', $GLOBALS['__bcc_drain'], 'the bonus of a claim that stands stays');
    }

    public function testAClaimerWhoAlreadyAuthorsThePageGetsAMissingOwnerRowHealed(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = self::USER;

        $this->integration()->onPageClaimed(self::USER, self::PAGE);

        self::assertSame('member_owner', $this->ownerStatus());
        self::assertSame([], $GLOBALS['__bcc_drain']['page_counts'], 'no second page-count bump');
    }

    /**
     * The claim is committed before the hand-over, and the wallet behind it
     * can be removed in between. Then nothing changes hands: no author, no
     * owner row, no page count, no score row, no follower.
     *
     * @return iterable<string, array{string, int, string}>
     */
    public static function claimsThatNoLongerStand(): iterable
    {
        foreach (['an unowned page' => 0, 'a page they already author' => self::USER] as $page => $author) {
            yield "the claim is gone, {$page}" => ['claim_gone', $author, 'warnings'];
            yield "the claim can't be read, {$page}" => ['claim_read_fails', $author, 'errors'];
        }
    }

    #[DataProvider('claimsThatNoLongerStand')]
    public function testWithoutAStandingClaimNothingChangesHands(string $knob, int $author, string $logged): void
    {
        $GLOBALS['__bcc_drain'][$knob] = true;
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = $author;
        $GLOBALS['__bcc_drain']['score_owner'][self::PAGE] = 777;

        $this->integration()->onPageClaimed(self::USER, self::PAGE);

        self::assertSame($author, $GLOBALS['__bcc_drain']['post_author'][self::PAGE]);
        self::assertFalse($this->ownerStatus());
        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes']);
        self::assertSame([], $GLOBALS['__bcc_drain']['page_counts']);
        self::assertSame(777, $GLOBALS['__bcc_drain']['score_owner'][self::PAGE]);
        self::assertSame([], $GLOBALS['__bcc_drain']['ended'], 'no watch is ended');
        self::assertCount(1, $GLOBALS['__bcc_drain'][$logged]);
        $cleared = $knob === 'claim_gone' && $author === 0 ? [self::PAGE] : [];
        self::assertSame($cleared, $GLOBALS['__bcc_drain']['bonus_cleared'] ?? [], 'only a page nobody owns, and only when the claim is really gone');
    }

    /** WordPress answers '' for a page it can't read. That is not "nobody". */
    public function testAPageWhoseAuthorCannotBeReadKeepsItsBonus(): void
    {
        $GLOBALS['__bcc_drain']['claim_gone'] = true;
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = '';

        $this->integration()->onPageClaimed(self::USER, self::PAGE);

        self::assertGreaterThan(0, $GLOBALS['__bcc_drain']['author_reads'], 'control: it was asked');
        self::assertArrayNotHasKey('bonus_cleared', $GLOBALS['__bcc_drain']);
    }

    /** @return iterable<string, array{int}> */
    public static function pagesAClaimTakesOrConfirms(): iterable
    {
        yield 'an unowned page' => [0];
        yield 'a page they already author' => [self::USER];
    }

    /**
     * A removal that finishes between the look and the writes finds a page
     * that isn't theirs yet and releases nothing. The look after the writes
     * finds the claim gone and frees the page the way the removal would have.
     */
    #[DataProvider('pagesAClaimTakesOrConfirms')]
    public function testAClaimRemovedDuringTheHandOverFreesThePageAgain(int $author): void
    {
        $GLOBALS['__bcc_drain']['claim_gone'] = 2;
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = $author;

        $this->integration()->onPageClaimed(self::USER, self::PAGE);

        self::assertSame(0, $GLOBALS['__bcc_drain']['post_author'][self::PAGE]);
        self::assertSame('member', $this->ownerStatus(), 'no owner row stays behind');
        self::assertSame([[self::USER, self::PAGE]], $GLOBALS['__bcc_drain']['page_count_drops']);
        self::assertSame('page_owner_released', $GLOBALS['__bcc_drain']['audits'][0]['action'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_drain']['ended'], 'no watch is ended for them');
        self::assertSame([self::PAGE], $GLOBALS['__bcc_drain']['bonus_cleared'] ?? [], 'nor the bonus');
    }

    /** "I couldn't look" is not "it is gone": the claim stood a moment ago. */
    #[DataProvider('pagesAClaimTakesOrConfirms')]
    public function testASecondLookThatFailsTakesNothingAway(int $author): void
    {
        $GLOBALS['__bcc_drain']['claim_read_fails'] = 2;
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = $author;

        $this->integration()->onPageClaimed(self::USER, self::PAGE);

        self::assertSame(self::USER, $GLOBALS['__bcc_drain']['post_author'][self::PAGE]);
        self::assertSame('member_owner', $this->ownerStatus());
        self::assertCount(1, $GLOBALS['__bcc_drain']['errors'], 'and it is logged');
        self::assertArrayNotHasKey('bonus_cleared', $GLOBALS['__bcc_drain']);
    }

    /** Another member's claim holds the page by now: it is not freed under them. */
    public function testAPageHeldByAnotherClaimIsNotFreed(): void
    {
        $GLOBALS['__bcc_drain']['claim_gone'] = 2;
        $GLOBALS['__bcc_drain']['page_held'][self::PAGE] = true;
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = 0;

        $this->integration()->onPageClaimed(self::USER, self::PAGE);

        self::assertSame(self::USER, $GLOBALS['__bcc_drain']['post_author'][self::PAGE]);
        self::assertSame([], $GLOBALS['__bcc_drain']['ended'], 'but no watch is ended');
        self::assertArrayNotHasKey('bonus_cleared', $GLOBALS['__bcc_drain'], 'and it keeps the bonus');
    }

    /** No automatic transfer, by design — and no owner row for a non-author either. */
    public function testANonAuthorClaimerIsNotMadeOwner(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = 999;

        $this->integration()->onPageClaimed(self::USER, self::PAGE);

        self::assertFalse($this->ownerStatus());
        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes']);
        self::assertCount(1, $GLOBALS['__bcc_drain']['warnings'], 'the mismatch is reported, as before');
    }

    // ── the resubmitted-claim path heals pre-F-299 claims ──────────────

    public function testTheDrainRetryHealsAMissingOwnerRowAndStillDrains(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = self::USER;

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertSame('member_owner', $this->ownerStatus());
        self::assertSame([[self::PAGE, self::USER]], $GLOBALS['__bcc_drain']['ended'], 'the last step still runs');
    }

    public function testAnExistingOwnerIsLeftAlone(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE]                = self::USER;
        $GLOBALS['__bcc_drain']['page_members'][self::PAGE][self::USER] = 'member_owner';

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes'], 'idempotent: no write at all');
        self::assertSame('member_owner', $this->ownerStatus());
    }

    /** A join on an existing row would rewrite it to plain `member` first; promote it directly. */
    public function testAnExistingRowIsPromotedWithoutAJoin(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE]                = self::USER;
        $GLOBALS['__bcc_drain']['page_members'][self::PAGE][self::USER] = 'member';

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertSame([['modify', self::PAGE, self::USER, 'member_owner']], $GLOBALS['__bcc_drain']['page_writes']);
        self::assertSame('member_owner', $this->ownerStatus());
    }

    // ── failure is logged, never thrown ─────────────────────────────────

    public function testAFailedPromotionIsLoggedAndTheLastStepStillRuns(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = self::USER;
        $GLOBALS['__bcc_drain']['fail_modify']            = true;

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertNotSame('member_owner', $this->ownerStatus());
        self::assertCount(1, $GLOBALS['__bcc_drain']['errors']);
        self::assertStringContainsString('member_owner', $GLOBALS['__bcc_drain']['errors'][0]['message']);
        self::assertSame([[self::PAGE, self::USER]], $GLOBALS['__bcc_drain']['ended'], 'a failed owner write never blocks the last step');
    }

    public function testAFailedJoinIsLoggedAndNothingIsPromoted(): void
    {
        $GLOBALS['__bcc_drain']['fail_join'] = true;

        self::assertFalse(PeepSoIntegration::ensurePageOwnerMembership(self::PAGE, self::USER));
        self::assertSame([['join', self::PAGE, self::USER]], $GLOBALS['__bcc_drain']['page_writes']);
        self::assertCount(1, $GLOBALS['__bcc_drain']['errors']);
    }

    public function testNonPositiveIdsWriteNothing(): void
    {
        self::assertFalse(PeepSoIntegration::ensurePageOwnerMembership(0, self::USER));
        self::assertFalse(PeepSoIntegration::ensurePageOwnerMembership(self::PAGE, 0));
        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes']);
    }
// ── F-299 live guard: the backfill's decision, on the claim path ──────

    public function testABannedClaimerStaysBannedAndIsFlaggedForReview(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE]                = self::USER;
        $GLOBALS['__bcc_drain']['page_members'][self::PAGE][self::USER] = 'banned';

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertSame('banned', $this->ownerStatus(), 'a claim never lifts a ban');
        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes'] ?? [], 'no join, no promote');
        self::assertSame(
            [['action' => 'page_owner_membership_skipped', 'target' => self::PAGE, 'meta' => ['user_id' => self::USER, 'reason' => 'skip_banned', 'other_owner' => 0]]],
            $GLOBALS['__bcc_drain']['audits'] ?? [],
            'recorded in the admin audit log for manual review'
        );
        self::assertNotSame([], $GLOBALS['__bcc_drain']['warnings'] ?? [], 'and logged');
    }

    public function testAPageWithADifferentOwnerNeverGetsASecondOne(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE]           = self::USER;
        $GLOBALS['__bcc_drain']['page_members'][self::PAGE][900]     = 'member_owner';

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertFalse($this->ownerStatus(), 'the claimer gets no row at all');
        self::assertSame('member_owner', $GLOBALS['__bcc_drain']['page_members'][self::PAGE][900], 'the existing owner is untouched');
        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes'] ?? []);
        self::assertSame('skip_other_owner', $GLOBALS['__bcc_drain']['audits'][0]['meta']['reason'] ?? null);
        self::assertSame(900, $GLOBALS['__bcc_drain']['audits'][0]['meta']['other_owner'] ?? null);
    }

    public function testAnUnreadableOwnerCheckWritesNothing(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = self::USER;
        $GLOBALS['__bcc_drain']['owner_read_fails']        = true;

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertFalse($this->ownerStatus(), 'never risk a second owner on a failed read');
        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes'] ?? []);
        self::assertSame(
            ['[bcc-trust] page owner membership not written - owner check failed'],
            array_column($GLOBALS['__bcc_drain']['errors'] ?? [], 'message'),
            'refused by the owner-check guard itself, not by a later error'
        );
    }

    // ── F-360: several rows for one pair (no unique (page, user) key) ───
    //
    // PeepSo's model reads ONE arbitrary row of the pair, and member_modify()
    // rewrites EVERY row of it. Deciding on the model's flags promoted
    // [member, banned], and rewriting the banned row lifted the ban.

    public function testABanBehindAnOlderMemberRowIsNeverLifted(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE]                = self::USER;
        $GLOBALS['__bcc_drain']['page_members'][self::PAGE][self::USER] = ['member', 'banned'];

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertSame(['member', 'banned'], $this->ownerStatus(), 'the banned row is never rewritten');
        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes'], 'no join, no promote');
        self::assertSame('skip_banned', $GLOBALS['__bcc_drain']['audits'][0]['meta']['reason'] ?? null, 'flagged for manual review');
    }

    public function testABanAheadOfAMemberRowIsNeverLifted(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE]                = self::USER;
        $GLOBALS['__bcc_drain']['page_members'][self::PAGE][self::USER] = ['banned', 'member'];

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertSame(['banned', 'member'], $this->ownerStatus());
        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes']);
        self::assertSame('skip_banned', $GLOBALS['__bcc_drain']['audits'][0]['meta']['reason'] ?? null);
    }

    public function testAnUnreadableClaimerStatusWritesNothing(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = self::USER;
        $GLOBALS['__bcc_drain']['status_read_fails']       = true;

        $this->integration()->onClaimFollowersDrain(self::USER, self::PAGE);

        self::assertFalse($this->ownerStatus());
        self::assertSame([], $GLOBALS['__bcc_drain']['page_writes']);
        self::assertSame(
            ['[bcc-trust] page owner membership not written - claimer status read failed'],
            array_column($GLOBALS['__bcc_drain']['errors'], 'message')
        );
    }

    /** The one decision both paths use (the backfill's plan() reads it too). */
    public function testTheSharedDecision(): void
    {
        $d = \BCC\Trust\Core\Support\PageOwnerDecision::class;

        self::assertSame($d::JOIN, $d::decide(null, 0));
        self::assertSame($d::PROMOTE, $d::decide('member', 0));
        self::assertSame($d::SKIP_BANNED, $d::decide('banned', 0));
        self::assertSame($d::SKIP_OTHER_OWNER, $d::decide('member', 900));
        self::assertSame($d::SKIP_OTHER_OWNER, $d::decide('banned', 900), 'another owner wins over a ban, as plan() always did');
        self::assertSame($d::ALREADY_OWNER, $d::decide('member_owner', 0));
        self::assertTrue($d::isSkip($d::SKIP_BANNED) && $d::isSkip($d::SKIP_OTHER_OWNER));
        self::assertFalse($d::isSkip($d::JOIN) || $d::isSkip($d::PROMOTE));
    }

    public function testTheBackfillPlanUsesTheSharedDecision(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/CLI/BackfillPageOwnersCommand.php');

        self::assertStringContainsString('PageOwnerDecision::decide($row[\'current_role\'], $row[\'other_owner\'])', $src);
    }
}
