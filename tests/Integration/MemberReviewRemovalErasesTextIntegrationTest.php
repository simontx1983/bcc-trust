<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Exceptions\VoteEligibilityException;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\TrustScoreService;
use BCC\Trust\Core\Services\Vote\VoteWriter;
use BCC\Trust\Core\Services\VoteService;
use BCC\Trust\Core\ValueObjects\VoteWeight;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * A member who removes their own review erases what they wrote.
 *
 * The removal used to soft-delete the vote row and leave the review text in
 * the `explanation` column, although the service docblock said the text went
 * with the row. Every reader skips a row that is not active, so the text was
 * hidden, never gone. Now the same UPDATE that sets the status also sets the
 * text to NULL, inside the removal transaction.
 *
 * What does NOT change, and is asserted here: the row itself stays, with its
 * type and weight, and the score reversal still runs.
 *
 * These tests read the table with SQL, never through a repository reader,
 * because every reader filters on status: a reader would report "no text"
 * for a hidden row too, which is exactly the case under test.
 */
#[Group('integration')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(VoteRepository::class)]
#[CoversClass(VoteService::class)]
final class MemberReviewRemovalErasesTextIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const AUTHOR    = 9841;
    private const OWNER     = 9842;
    private const OTHER     = 9843;
    private const BYSTANDER = 2.0;

    private const TEXT       = 'The first review text, written by the member.';
    private const TEXT_AGAIN = 'A second review, written after the first was removed.';
    private const TEXT_OTHER = 'Somebody else wrote this on the same page.';
    private const TEXT_ELSE  = 'The same member wrote this about another page.';

    private int $page;
    private int $otherPage;

    protected function setUp(): void
    {
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void {}');
        }
        if (!function_exists('wp_next_scheduled')) {
            eval('function wp_next_scheduled(string $hook, array $args = []) { return 1; }');
        }
        foreach (['BCC\\Trust\\Core\\Security', 'BCC\\Trust\\Core\\Services'] as $ns) {
            if (!function_exists($ns . '\\get_current_user_id')) {
                eval('namespace ' . $ns . '; function get_current_user_id(): int { return (int) ($GLOBALS[\'bcc_itest_current_user\'] ?? 0); }');
            }
        }
        $GLOBALS['bcc_itest_current_user'] = self::AUTHOR;
        $GLOBALS['wpdb']->clearFaultInjection();

        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $GLOBALS['wpdb']->get_var('SELECT DATABASE()'));
        }
        DisputeRepository::install(); // A downvote asks for accepted disputes first.

        $this->page      = MemberSelfPageService::ID_BASE + self::OWNER;
        $this->otherPage = MemberSelfPageService::ID_BASE + self::OWNER + 1;

        $wpdb = $GLOBALS['wpdb'];
        foreach (['bcc_trust_votes', 'bcc_trust_page_scores', 'bcc_trust_user_info', 'bcc_trust_page_scores_velocity'] as $t) {
            $wpdb->query('TRUNCATE TABLE `' . $wpdb->prefix . $t . '`');
        }
        $GLOBALS['__bcc_test_object_cache'] = [];

        foreach ([$this->page, $this->otherPage] as $pageId) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_page_scores', [
                'page_id'        => $pageId,
                'category_id'    => 0,
                'page_owner_id'  => self::OWNER,
                'positive_score' => self::BYSTANDER,
                'vote_count'     => 1,
                'unique_voters'  => 1,
            ]), $wpdb->last_error);
            self::assertNotFalse($wpdb->query($wpdb->prepare(
                'UPDATE `' . $wpdb->prefix . 'bcc_trust_page_scores` SET total_score = ' . TrustScoreService::formulaSql() . ' WHERE page_id = %d',
                $pageId
            )), $wpdb->last_error);
        }
        foreach ([self::AUTHOR => 'author', self::OTHER => 'other'] as $userId => $login) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_user_info', [
                'user_id'      => $userId,
                'user_login'   => $login,
                'user_email'   => $login . '@example.test',
                'display_name' => ucfirst($login),
            ]), $wpdb->last_error);
        }
    }

    protected function tearDown(): void
    {
        $this->removePeepSoBlocksTable();
        unset($GLOBALS['bcc_itest_current_user']);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function writer(): VoteWriter
    {
        return new VoteWriter(new VoteRepository(), new ScoreRepository(), new UserInfoRepository());
    }

    /**
     * What createReview does: cast the vote, then attach the text.
     * Returns the vote row id.
     */
    private function writeReview(int $voterId, int $pageId, string $text, int $voteType = 1): int
    {
        $w = new VoteWeight(0.2, 1.0, [], 0.2, 0.2, 'neutral');
        $this->writer()->write($voterId, $pageId, 0, self::OWNER, $voteType, $w, false, null);

        $id = $this->rowId($voterId, $pageId);
        self::assertGreaterThan(0, $id, 'precondition: the vote row exists');
        self::assertSame(1, (new VoteRepository())->setExplanation($id, $text), 'precondition: the text was stored');

        return $id;
    }

    private function rowId(int $voterId, int $pageId): int
    {
        $wpdb = $GLOBALS['wpdb'];
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM `' . $wpdb->prefix . 'bcc_trust_votes` WHERE voter_user_id = %d AND page_id = %d',
            $voterId,
            $pageId
        ));
    }

    /** The raw row, straight from SQL (no status filter, no cache). */
    private function row(int $voterId, int $pageId): object
    {
        $wpdb = $GLOBALS['wpdb'];
        $row  = $wpdb->get_row($wpdb->prepare(
            'SELECT id, vote_type, weight, vested_weight, status, reason, explanation
               FROM `' . $wpdb->prefix . 'bcc_trust_votes` WHERE voter_user_id = %d AND page_id = %d',
            $voterId,
            $pageId
        ));
        self::assertNotNull($row, 'the vote row is gone: ' . (string) $wpdb->last_error);
        return $row;
    }

    private function positiveScore(): float
    {
        $wpdb = $GLOBALS['wpdb'];
        return (float) $wpdb->get_var($wpdb->prepare(
            'SELECT positive_score FROM `' . $wpdb->prefix . 'bcc_trust_page_scores` WHERE page_id = %d AND category_id = 0',
            $this->page
        ));
    }

    /** removePageVote, as PostsService::removeReview calls it. */
    private function remove(int $pageId): void
    {
        $this->voteService()->removePageVote($pageId);
    }

    private function voteService(): VoteService
    {
        $ref = new \ReflectionClass(VoteService::class);
        $svc = $ref->newInstanceWithoutConstructor();
        foreach ([
            'voteRepo'        => new VoteRepository(),
            'scoreRepo'       => new ScoreRepository(),
            'attestationRepo' => new AttestationRepository(),
        ] as $prop => $value) {
            $p = $ref->getProperty($prop);
            $p->setValue($svc, $value);
        }
        return $svc;
    }

    // ── the ruling ──────────────────────────────────────────────────────

    public function testRemovingYourReviewErasesTheWrittenText(): void
    {
        $id = $this->writeReview(self::AUTHOR, $this->page, self::TEXT);
        // Prime the per-vote object cache, so the cache bust is exercised too.
        self::assertSame(self::TEXT, (new VoteRepository())->getById($id)->explanation, 'precondition: the text is readable');

        $this->remove($this->page);

        $row = $this->row(self::AUTHOR, $this->page);
        self::assertNull($row->explanation, 'the written text is still in the database');
        self::assertSame(0, (int) $row->status, 'the row is removed');
        self::assertNull(
            (new VoteRepository())->getById($id)->explanation,
            'a cached copy of the row still carries the text'
        );
    }

    /** A block closes a member for a new review (MemberTargetAccess), never for taking one back. */
    public function testABlockInEitherDirectionDoesNotStopYouTakingYourReviewBack(): void
    {
        $this->ensurePeepSoBlocksTable();
        $this->writeReview(self::AUTHOR, $this->page, self::TEXT);
        $this->seedBlock(self::OWNER, self::AUTHOR);
        $this->seedBlock(self::AUTHOR, self::OWNER);

        $this->remove($this->page);

        $row = $this->row(self::AUTHOR, $this->page);
        self::assertSame(0, (int) $row->status);
        self::assertNull($row->explanation);
        self::assertEqualsWithDelta(self::BYSTANDER, $this->positiveScore(), 0.0001);
    }

    public function testTheRowAndItsScoreReversalStayAsTheyWere(): void
    {
        $id = $this->writeReview(self::AUTHOR, $this->page, self::TEXT);
        self::assertEqualsWithDelta(self::BYSTANDER + 0.2, $this->positiveScore(), 0.0001, 'precondition: +0.2 applied');

        $this->remove($this->page);

        $row = $this->row(self::AUTHOR, $this->page);
        self::assertSame($id, (int) $row->id, 'the row is kept under the same id');
        self::assertSame(1, (int) $row->vote_type, 'the grade is kept');
        self::assertEqualsWithDelta(0.2, (float) $row->weight, 0.0001, 'the weight is kept');
        self::assertEqualsWithDelta(self::BYSTANDER, $this->positiveScore(), 0.0001, 'the score reversal still ran');
    }

    public function testOnlyTheRemovedReviewLosesItsText(): void
    {
        $this->writeReview(self::AUTHOR, $this->page, self::TEXT);
        $this->writeReview(self::OTHER, $this->page, self::TEXT_OTHER);
        $this->writeReview(self::AUTHOR, $this->otherPage, self::TEXT_ELSE);

        $this->remove($this->page);

        self::assertNull($this->row(self::AUTHOR, $this->page)->explanation);
        self::assertSame(
            self::TEXT_OTHER,
            $this->row(self::OTHER, $this->page)->explanation,
            'another member\'s review on the same page lost its text'
        );
        self::assertSame(
            self::TEXT_ELSE,
            $this->row(self::AUTHOR, $this->otherPage)->explanation,
            'the same member\'s review of another page lost its text'
        );
    }

    public function testTheSystemCodeInReasonIsNotTouched(): void
    {
        $id = $this->writeReview(self::AUTHOR, $this->page, self::TEXT);
        (new VoteRepository())->markForReview($id);
        self::assertSame('flagged_pending_review', $this->row(self::AUTHOR, $this->page)->reason, 'precondition');

        $this->remove($this->page);

        self::assertSame('flagged_pending_review', $this->row(self::AUTHOR, $this->page)->reason);
    }

    public function testARemovalThatFailsKeepsTheTextAndTheVote(): void
    {
        $this->writeReview(self::AUTHOR, $this->page, self::TEXT);

        // The score flag is the last write inside the removal transaction. If
        // it fails, the whole removal rolls back, and the text must go back
        // with the status: erasing in a separate step would lose the text of
        // a review that is still live.
        $GLOBALS['wpdb']->failQueriesMatching = '/UPDATE\s+\S*bcc_trust_page_scores\S*\s+SET\s+recalculate_required\s*=\s*1/';
        $threw = false;
        try {
            $this->remove($this->page);
        } catch (\Throwable) {
            $threw = true;
        }
        $broken = $GLOBALS['wpdb']->injectedFailures;
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertGreaterThan(0, $broken, 'precondition: the fault was injected');
        self::assertTrue($threw, 'precondition: the removal reported the failure');
        $row = $this->row(self::AUTHOR, $this->page);
        self::assertSame(1, (int) $row->status, 'the vote was removed although the removal failed');
        self::assertSame(self::TEXT, $row->explanation, 'the text was erased although the removal failed');
    }

    public function testRemovingAReviewThatIsAlreadyRemovedIsRefusedAndStaysErased(): void
    {
        $this->writeReview(self::AUTHOR, $this->page, self::TEXT);
        $this->remove($this->page);

        try {
            $this->remove($this->page);
            self::fail('a second removal should find no active vote');
        } catch (VoteEligibilityException) {
            // expected: there is nothing left to remove
        }

        self::assertNull($this->row(self::AUTHOR, $this->page)->explanation);
    }

    // ── writing a review afterwards ─────────────────────────────────────

    public function testAReviewWrittenAfterRemovalStartsEmptyAndCarriesOnlyTheNewText(): void
    {
        $id = $this->writeReview(self::AUTHOR, $this->page, self::TEXT);
        $this->remove($this->page);

        // Re-casting the grade restores the removed row as a fresh vote. Until
        // the new text is attached the row must hold NO text, not the old one.
        $w = new VoteWeight(0.2, 1.0, [], 0.2, 0.2, 'neutral');
        $this->writer()->write(self::AUTHOR, $this->page, 0, self::OWNER, -1, $w, false, null);
        $restored = $this->row(self::AUTHOR, $this->page);
        self::assertSame($id, (int) $restored->id, 'the removed row is reused');
        self::assertSame(1, (int) $restored->status, 'the review is live again');
        self::assertNull($restored->explanation, 'the old text came back with the restored row');

        self::assertSame(1, (new VoteRepository())->setExplanation($id, self::TEXT_AGAIN));

        $row = $this->row(self::AUTHOR, $this->page);
        self::assertSame(self::TEXT_AGAIN, $row->explanation, 'the new text was not stored');
        self::assertSame(-1, (int) $row->vote_type, 'the new grade was not stored');
        self::assertSame(
            self::TEXT_AGAIN,
            (new VoteRepository())->getById($id)->explanation,
            'a cached read of the row does not show the new text'
        );
    }

    public function testAReviewRemovedAgainAfterBeingRewrittenIsErasedAgain(): void
    {
        $id = $this->writeReview(self::AUTHOR, $this->page, self::TEXT);
        $this->remove($this->page);
        $this->writeReview(self::AUTHOR, $this->page, self::TEXT_AGAIN);
        self::assertSame($id, $this->rowId(self::AUTHOR, $this->page), 'precondition: same row reused');

        $this->remove($this->page);

        self::assertNull($this->row(self::AUTHOR, $this->page)->explanation);
    }
}
