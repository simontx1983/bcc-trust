<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\ReviewReplyRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\Feed\ActivityStreamWriter;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\ReviewReplyService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-345 review replies — the rules (user decisions 2026-11-12, hand-over
 * rule 2026-11-17):
 * only the reviewed party replies (member self-page → the member; validator
 * page → its verified operator; any other page → its owner, so an unowned
 * placeholder has nobody), never the reviewer; ONE reply per review per
 * party (a hidden reply still holds the slot and is frozen); ≤ 1000 chars;
 * the author edits (edited_at, only while they still answer for the page)
 * and deletes; when the page changes hands the old reply stops showing and
 * the slot is free, and only its author still sees it, as
 * `viewer_stale_reply`, to delete it (2026-11-18); reads fail closed.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ReviewReplyService::class)]
final class ReviewReplyServiceTest extends TestCase
{
    private const MEMBER   = 501;   // owns the self-page
    private const REVIEWER = 502;
    private const STRANGER = 503;
    private const OPERATOR = 504;
    private const OWNER    = 505;
    private const NEW_OPERATOR = 506;

    private const VOTE           = 70;
    private const VALIDATOR_PAGE = 800;
    private const PROJECT_PAGE   = 801;
    private const PLACEHOLDER    = 802;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/review-reply-service-stubs.php';
        // F-361 — edit() now wraps its write in PeepSoAddPostGuard::pinOnly().
        // The REAL guard, and the loader throws rather than skipping.
        require_once __DIR__ . '/../Stubs/peepso-add-post-guard-real.php';
        $GLOBALS['__bcc_pin_at_write'] = [];
        // forReviews() checks the shown reply's author with
        // ProfileAccess::filterVisible() (PeepSoUserSearch). Everyone is
        // visible unless a test says otherwise.
        require_once __DIR__ . '/../Stubs/filter-visible-stubs.php';
        $GLOBALS['__bcc_fv'] = [
            'visible'     => array_fill_keys([self::MEMBER, self::REVIEWER, self::STRANGER, self::OPERATOR, self::OWNER, self::NEW_OPERATOR], true),
            'admin'       => false,
            'constructed' => [],
        ];
        \ReplyWorld::reset();
        \ReplyWorld::$reviews[self::VOTE] = ['voter' => self::REVIEWER, 'page' => self::selfPage()];
    }

    private static function selfPage(): int
    {
        return MemberSelfPageService::ID_BASE + self::MEMBER;
    }

    private static function service(): ReviewReplyService
    {
        return new ReviewReplyService(new VoteRepository(), new ReviewReplyRepository(), new ActivityStreamWriter(), new PageOwnerResolver());
    }

    /** @param array<string, mixed> $result */
    private static function code(array $result): ?string
    {
        return isset($result['error']) ? (string) $result['error'] : null;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(int ...$voteIds): array
    {
        $rows = [];
        foreach ($voteIds as $id) {
            $r      = \ReplyWorld::$reviews[$id];
            $rows[] = ['id' => $id, 'page_id' => $r['page'], 'voter_user_id' => $r['voter']];
        }
        return $rows;
    }

    private function onValidatorPage(int $operator): void
    {
        \ReplyWorld::$reviews[self::VOTE]                      = ['voter' => self::REVIEWER, 'page' => self::VALIDATOR_PAGE];
        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = $operator;
    }

    // ── who may reply ───────────────────────────────────────────────────

    public function testTheReviewedMemberRepliesAndTheReviewerIsBelled(): void
    {
        $out = self::service()->create(self::MEMBER, self::VOTE, '  Thanks for the review!  ');

        self::assertNull(self::code($out));
        self::assertSame('Thanks for the review!', $out['reply']['body']);
        self::assertSame(self::MEMBER, $out['reply']['author_id']);
        $actId = \ReplyWorld::$replies[self::VOTE][0]['act_id'];
        self::assertSame('feed_' . $actId, $out['reply']['feed_id'], 'the report target the existing control sends');
        self::assertSame(
            [['bcc_review_reply_published', [self::MEMBER, self::REVIEWER, self::selfPage(), self::VOTE, $actId]]],
            \ReplyWorld::$actions
        );
    }

    public function testTheReviewerCannotReplyToTheirOwnReview(): void
    {
        \ReplyWorld::$reviews[self::VOTE] = ['voter' => self::MEMBER, 'page' => self::selfPage()];

        self::assertSame('bcc_not_found', self::code(self::service()->create(self::MEMBER, self::VOTE, 'me again')), 'F-531: the same answer as a missing review');
    }

    public function testAThirdPartyCannotReply(): void
    {
        self::assertSame('bcc_not_found', self::code(self::service()->create(self::STRANGER, self::VOTE, 'drive-by')), 'F-531: the same answer as a missing review');
        self::assertSame([], \ReplyWorld::$published, 'nothing written');
    }

    public function testOnAValidatorPageOnlyTheVerifiedOperatorReplies(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$owners[self::VALIDATOR_PAGE] = self::OWNER; // the page owner is NOT the answerer here

        self::assertSame('bcc_not_found', self::code(self::service()->create(self::OWNER, self::VOTE, 'not me')));
        self::assertNull(self::code(self::service()->create(self::OPERATOR, self::VOTE, 'operator here')));
    }

    public function testAnAmbiguousOrUnclaimedValidatorPageHasNoAnswerer(): void
    {
        $this->onValidatorPage(0);

        self::assertSame('bcc_not_found', self::code(self::service()->create(self::OPERATOR, self::VOTE, 'x')));
    }

    public function testAnUnreadableValidatorScopeCannotFallBackToThePostOwner(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$owners[self::VALIDATOR_PAGE] = self::OWNER;
        \ReplyWorld::$scopeReadFails = true;
        self::assertFalse(self::service()->answersFor(self::VALIDATOR_PAGE, self::OWNER));
        self::assertSame('bcc_unavailable', self::code(self::service()->create(self::OWNER, self::VOTE, 'owner fallback')));
        self::assertSame([], \ReplyWorld::$published);
    }

    public function testABoundUnpublishedValidatorCannotUseTheNativePageOwnerFallback(): void
    {
        $this->onValidatorPage(0); // a recognized binding, no resolved operator
        \ReplyWorld::$owners[self::VALIDATOR_PAGE] = self::OWNER;
        \ReplyWorld::$unpublishedPages[self::VALIDATOR_PAGE] = true;

        $out = self::service()->create(self::OWNER, self::VOTE, 'native owner response');
        self::assertSame('bcc_not_found', self::code($out));
        self::assertSame([], \ReplyWorld::$published);
        self::assertFalse(self::service()->forReviews(self::OWNER, self::rows(self::VOTE))[self::VOTE]['can_reply']['allowed']);
    }

    public function testAnActiveTeamMemberWithTheReviewPowerCanAnswerAsTheValidator(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';

        $out = self::service()->create(self::STRANGER, self::VOTE, 'Validator team response');

        self::assertNull(self::code($out));
        self::assertSame(self::STRANGER, $out['reply']['author_id']);
        self::assertSame(self::STRANGER, \ReplyWorld::$published[0]['replier'], 'the actual actor is retained');
        self::assertSame('representative', \ReplyWorld::$replies[self::VOTE][0]['attribution']['role']);
        self::assertSame(self::OPERATOR, \ReplyWorld::$replies[self::VOTE][0]['attribution']['owner_user_id']);
    }

    public function testOwnerAndTeamShareOneReplySlotIncludingItsModerationHiddenAnswer(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::assertNull(self::code(self::service()->create(self::STRANGER, self::VOTE, 'team response')));
        self::assertSame('bcc_conflict', self::code(self::service()->create(self::OPERATOR, self::VOTE, 'owner response')));
        \ReplyWorld::hide(self::VOTE, self::STRANGER);
        self::assertSame('bcc_conflict', self::code(self::service()->create(self::OPERATOR, self::VOTE, 'owner response')));
        $bundle = self::service()->forReviews(self::OPERATOR, self::rows(self::VOTE))[self::VOTE];
        self::assertFalse($bundle['can_reply']['allowed']);
        self::assertNull($bundle['reply']);
        self::assertCount(1, \ReplyWorld::$published);
    }

    public function testATeamReplyUsesThePageIdentityAndOnlyAnAdmittedFourFieldByline(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::STRANGER, self::VOTE, 'team response https://example.test/info');
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'administrator';
        $service = self::service();
        $bundle = $service->forReviews(self::OWNER, self::rows(self::VOTE))[self::VOTE];
        $wire = $service->withAuthor($bundle['reply'], self::OWNER, []);
        self::assertSame('page', $wire['author_kind']);
        self::assertSame(self::VALIDATOR_PAGE, $wire['page']['id']);
        self::assertSame('representative', $wire['posted_by']['role'], 'the recorded role survives a later role change');
        self::assertSame(['user_id', 'handle', 'display_name', 'avatar_url'], array_keys($wire['posted_by']['user']));
        self::assertSame(self::STRANGER, $wire['posted_by']['user']['user_id']);
        foreach (['author', 'author_id', 'page_id', 'page_identity', 'poster_identity', 'as_page', 'email', 'wallets'] as $key) {
            self::assertArrayNotHasKey($key, $wire);
        }
        self::assertSame(1, \ReplyWorld::$identityBatchCalls);
        self::assertSame(1, \ReplyWorld::$posterBatchCalls, 'one poster batch is reused by the wire mapper');
        self::assertSame([], ReviewReplyService::replyAuthorIds([self::VOTE => $bundle]), 'team posters are already batched separately, not prefetched again as primary authors');
        self::assertSame(0, \ReplyWorld::$directIdentityReads, 'a list never falls back to the full Card');
    }

    public function testASharedTeamReplyKeepsTheRoleButNeverReadsThePersonalSummaryOrUnsafeLinks(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        \ReplyWorld::$teamSettings = ['representative' => ['links_unrestricted' => true]];
        self::service()->create(self::STRANGER, self::VOTE, 'team https://example.test/info');
        $service = self::service();
        $reply = $service->forReviews(0, self::rows(self::VOTE))[self::VOTE]['reply'];
        $wire = $service->withAuthor($reply, 0, []);
        self::assertSame('page', $wire['author_kind']);
        self::assertNull($wire['posted_by']['user']);
        self::assertSame('representative', $wire['posted_by']['role']);
        self::assertSame([['url' => 'https://example.test/info', 'interstitial' => true]], $wire['body_links']);
        self::assertSame(0, \ReplyWorld::$summaryReads);
    }

    public function testAMissingTeamPageIdentityHidesTheReplyWithoutFreeingItsSlotOrUsingAFullCardFallback(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::STRANGER, self::VOTE, 'team');
        \ReplyWorld::$identityUnavailable = true;
        $bundle = self::service()->forReviews(self::OPERATOR, self::rows(self::VOTE))[self::VOTE];
        self::assertNull($bundle['reply']);
        self::assertSame('already_replied', $bundle['can_reply']['reason_code']);
        self::assertSame(0, \ReplyWorld::$directIdentityReads);
    }

    public function testAStaleTeamReplyRetainsItsPageIdentityWithoutAnyCurrentAuthorGrant(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::STRANGER, self::VOTE, 'stale team');
        unset(\ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER]);
        $service = self::service();
        $bundle = $service->forReviews(self::STRANGER, self::rows(self::VOTE))[self::VOTE];
        self::assertNull($bundle['reply']);
        $wire = $service->withAuthor($bundle['viewer_stale_reply'], self::STRANGER, []);
        self::assertSame('page', $wire['author_kind']);
        self::assertSame(self::VALIDATOR_PAGE, $wire['page']['id']);
        self::assertFalse($wire['permissions']['can_edit']['allowed']);
        self::assertTrue($wire['permissions']['can_delete']['allowed']);
        self::assertSame(0, \ReplyWorld::$directIdentityReads);
    }

    public function testACorruptOlderAttributionCannotBeIgnoredWhenSelectingANewerReply(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::STRANGER, self::VOTE, 'older team');
        unset(\ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER]);
        self::service()->create(self::OPERATOR, self::VOTE, 'new owner');
        \ReplyWorld::$replies[self::VOTE][0]['attribution']['actor_user_id'] = self::OWNER;
        $bundle = self::service()->forReviews(self::OPERATOR, self::rows(self::VOTE))[self::VOTE];
        self::assertNull($bundle['reply']);
        self::assertNull($bundle['viewer_stale_reply']);
        self::assertSame('unavailable', $bundle['can_reply']['reason_code']);
        self::assertSame('bcc_unavailable', self::code(self::service()->update(self::OPERATOR, self::VOTE, 'edit')));
        self::assertSame('new owner', \ReplyWorld::$replies[self::VOTE][1]['body']);
    }

    public function testATeamBodyEditKeepsItsOriginalRoleAndRestampsOnlyTheBodyPolicy(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::STRANGER, self::VOTE, 'original');
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'administrator';
        \ReplyWorld::$teamSettings = ['administrator' => ['links_unrestricted' => true]];
        self::assertNull(self::code(self::service()->update(self::STRANGER, self::VOTE, 'edited https://example.test/info')));
        $snapshot = \ReplyWorld::$replies[self::VOTE][0]['attribution'];
        self::assertSame('representative', $snapshot['role']);
        self::assertSame(hash('sha256', 'edited https://example.test/info'), $snapshot['body_hash']);
        self::assertTrue($snapshot['links_unrestricted']);
    }

    public function testAFailedTeamRestampTruthfullyReportsTheBodyAsSaved(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::STRANGER, self::VOTE, 'original');
        \ReplyWorld::$restampFails = true;
        $out = self::service()->update(self::STRANGER, self::VOTE, 'saved edit');
        self::assertSame('bcc_unavailable', self::code($out));
        self::assertSame(['reason' => 'result_unavailable', 'committed' => true], $out['data']);
        self::assertSame('saved edit', \ReplyWorld::$replies[self::VOTE][0]['body']);
        self::assertSame(hash('sha256', 'original'), \ReplyWorld::$replies[self::VOTE][0]['attribution']['body_hash']);
        self::assertSame([], \ReplyWorld::$deleted);
    }

    public function testAFailedValidatorReadbackReportsCommittedRatherThanAnUnsavedFailure(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$readFailsAfterPublish = true;
        $out = self::service()->create(self::OPERATOR, self::VOTE, 'saved response');
        self::assertSame('bcc_unavailable', self::code($out));
        self::assertSame(['reason' => 'result_unavailable', 'committed' => true], $out['data']);
        self::assertCount(1, \ReplyWorld::$published);
        self::assertCount(1, \ReplyWorld::$actions);
    }

    public function testDistinctTeamActorsShareTheCurrentPagesReplySlot(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE] = [self::STRANGER => 'representative', self::OWNER => 'administrator'];
        self::service()->create(self::STRANGER, self::VOTE, 'first');
        self::assertSame('bcc_conflict', self::code(self::service()->create(self::OWNER, self::VOTE, 'second')));
        self::assertCount(1, \ReplyWorld::$published);
        $bundle = self::service()->forReviews(self::OWNER, self::rows(self::VOTE))[self::VOTE];
        self::assertFalse($bundle['can_reply']['allowed']);
        self::assertSame('first', $bundle['reply']['body']);
    }

    public function testTheTeamReviewWriteUsesPageThenVoteLocks(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::STRANGER, self::VOTE, 'response');
        self::assertSame([
            'acquire:bcc_claim:page:800:operator', 'acquire:bcc_review_reply_70',
            'release:bcc_review_reply_70', 'release:bcc_claim:page:800:operator',
        ], \ReplyWorld::$locks);
    }

    public function testARevokedTeamGrantIsRecheckedInsideTheWriteLock(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        $service = self::service();
        self::assertTrue($service->answersFor(self::VALIDATOR_PAGE, self::STRANGER));
        \ReplyWorld::$onPageLock = static function (): void { \ReplyWorld::$teamRoles = []; };
        self::assertSame('bcc_not_found', self::code($service->create(self::STRANGER, self::VOTE, 'response')));
        self::assertSame([], \ReplyWorld::$published);
    }

    public function testUnreadableTeamSettingsRefuseTheReviewWriteAsUnavailable(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        \ReplyWorld::$teamSettings = null;
        self::assertSame('bcc_unavailable', self::code(self::service()->create(self::STRANGER, self::VOTE, 'response')));
        self::assertSame([], \ReplyWorld::$published);
    }

    public function testAnEarlierOwnerReplyIsNotRevivedByAMereTeamMembership(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        self::service()->create(self::OPERATOR, self::VOTE, 'old owner');
        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = self::NEW_OPERATOR;
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::OPERATOR] = 'representative';
        $bundle = self::service()->forReviews(self::OPERATOR, self::rows(self::VOTE))[self::VOTE];
        self::assertNull($bundle['reply']);
        self::assertSame('old owner', $bundle['viewer_stale_reply']['body']);
        self::assertSame('bcc_not_found', self::code(self::service()->update(self::OPERATOR, self::VOTE, 'edit old owner')));
        self::assertSame(['deleted' => true], self::service()->delete(self::OPERATOR, self::VOTE));
    }

    public function testATeamReplyKeepsItsRecordedOwnerScopeAfterAHandover(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::STRANGER, self::VOTE, 'old team');
        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = self::NEW_OPERATOR;
        // Even when the new owner independently adds the same actor.
        $bundle = self::service()->forReviews(self::STRANGER, self::rows(self::VOTE))[self::VOTE];
        self::assertNull($bundle['reply']);
        self::assertSame('old team', $bundle['viewer_stale_reply']['body']);
        self::assertSame('bcc_not_found', self::code(self::service()->update(self::STRANGER, self::VOTE, 'edit old team')));
        self::assertNull(self::code(self::service()->create(self::NEW_OPERATOR, self::VOTE, 'new owner')));
    }

    public function testRejoiningKeepsTheLaterPageAnswerCurrentAndTheEarlierOwnAnswerStale(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::STRANGER, self::VOTE, 'earlier team response');
        unset(\ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER]);
        self::assertNull(self::code(self::service()->create(self::OPERATOR, self::VOTE, 'later operator response')));
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';

        $bundle = self::service()->forReviews(self::STRANGER, self::rows(self::VOTE))[self::VOTE];
        self::assertSame('later operator response', $bundle['reply']['body']);
        self::assertSame('earlier team response', $bundle['viewer_stale_reply']['body']);
        self::assertFalse($bundle['viewer_stale_reply']['permissions']['can_edit']['allowed']);
        self::assertSame('bcc_not_found', self::code(self::service()->update(self::STRANGER, self::VOTE, 'revive older response')));
        \ReplyWorld::hide(self::VOTE, self::OPERATOR);
        self::assertNull(self::service()->forReviews(self::STRANGER, self::rows(self::VOTE))[self::VOTE]['reply'], 'a hidden latest answer never falls back');
        self::assertSame(['deleted' => true], self::service()->delete(self::STRANGER, self::VOTE));
    }

    public function testValidatorListAuthorityIsBatchedAndNeverSeedsWriteAuthority(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        \ReplyWorld::$reviews[71] = ['voter' => self::REVIEWER, 'page' => self::VALIDATOR_PAGE];
        \ReplyWorld::$reviews[72] = ['voter' => self::REVIEWER, 'page' => self::VALIDATOR_PAGE];
        self::service()->create(self::STRANGER, self::VOTE, 'team');
        self::service()->create(self::OPERATOR, 71, 'owner');
        \ReplyWorld::$powerBatchCalls = [];
        \ReplyWorld::$livePlaceReads = 0;
        $service = self::service();
        $rows = $service->forReviews(self::OPERATOR, self::rows(self::VOTE, 71));
        self::assertSame('team', $rows[self::VOTE]['reply']['body']);
        self::assertSame('owner', $rows[71]['reply']['body']);
        self::assertSame(['pages', 'owners', 'eligible', 'members', 'settings', 'visibility'], \ReplyWorld::$powerBatchCalls);
        self::assertSame(0, \ReplyWorld::$livePlaceReads, 'no single-author authority query on the list');
        unset(\ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER]);
        self::assertSame('bcc_not_found', self::code($service->create(self::STRANGER, 72, 'revoked')));
        self::assertGreaterThan(0, \ReplyWorld::$livePlaceReads, 'the mutation performs a new live read');
    }

    public function testAnUnavailableListPowerReadShowsNoAnswerAndOffersNoReply(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::STRANGER] = 'representative';
        self::service()->create(self::OPERATOR, self::VOTE, 'owner response');
        \ReplyWorld::$teamSettings = null;
        $bundle = self::service()->forReviews(self::STRANGER, self::rows(self::VOTE))[self::VOTE];
        self::assertNull($bundle['reply']);
        self::assertNull($bundle['viewer_stale_reply']);
        self::assertFalse($bundle['can_reply']['allowed']);
        self::assertSame('unavailable', $bundle['can_reply']['reason_code']);
    }

    public function testAClaimedProjectPageIsAnsweredByItsOwnerAndAnUnownedPlaceholderByNobody(): void
    {
        \ReplyWorld::$reviews[self::VOTE] = ['voter' => self::REVIEWER, 'page' => self::PROJECT_PAGE];
        \ReplyWorld::$reviews[71]         = ['voter' => self::REVIEWER, 'page' => self::PLACEHOLDER];
        \ReplyWorld::$owners[self::PROJECT_PAGE] = self::OWNER;
        \ReplyWorld::$owners[self::PLACEHOLDER]  = 0;

        self::assertNull(self::code(self::service()->create(self::OWNER, self::VOTE, 'owner reply')));
        self::assertSame('bcc_not_found', self::code(self::service()->create(self::OWNER, 71, 'x')));
        self::assertFalse(self::service()->answersFor(self::PLACEHOLDER, 0));
    }

    // ── one reply, and the review's state ───────────────────────────────

    public function testASecondReplyIsAConflictEvenWhenTheFirstIsHidden(): void
    {
        self::service()->create(self::MEMBER, self::VOTE, 'first');
        \ReplyWorld::hide(self::VOTE, self::MEMBER);

        self::assertSame('bcc_conflict', self::code(self::service()->create(self::MEMBER, self::VOTE, 'second')));
        self::assertCount(1, \ReplyWorld::$published);
    }

    public function testARemovedOrHiddenReviewIsNotFound(): void
    {
        unset(\ReplyWorld::$reviews[self::VOTE]);

        self::assertSame('bcc_not_found', self::code(self::service()->create(self::MEMBER, self::VOTE, 'x')));
    }

    public function testAFailedReadIsUnavailableNeverAGuess(): void
    {
        \ReplyWorld::$readFails = true;

        self::assertSame('bcc_unavailable', self::code(self::service()->create(self::MEMBER, self::VOTE, 'x')));
        self::assertSame([], \ReplyWorld::$published);
    }

    public function testACreateHoldsAPerReviewLockAndABusyLockWritesNothing(): void
    {
        self::service()->create(self::MEMBER, self::VOTE, 'first');
        self::assertSame(['acquire:bcc_review_reply_' . self::VOTE, 'release:bcc_review_reply_' . self::VOTE], \ReplyWorld::$locks);

        \ReplyWorld::$lockBusy = true;
        \ReplyWorld::$reviews[71] = ['voter' => self::REVIEWER, 'page' => self::selfPage()];
        self::assertSame('bcc_unavailable', self::code(self::service()->create(self::MEMBER, 71, 'concurrent')));
        self::assertCount(1, \ReplyWorld::$published, 'a create that cannot take the lock writes nothing');
    }

    // ── input, standing and rate ────────────────────────────────────────

    public function testBodyLimits(): void
    {
        self::assertSame('bcc_invalid_request', self::code(self::service()->create(self::MEMBER, self::VOTE, '   ')));
        self::assertSame('bcc_invalid_request', self::code(self::service()->create(self::MEMBER, self::VOTE, str_repeat('a', 1001))));
        self::assertNull(self::code(self::service()->create(self::MEMBER, self::VOTE, str_repeat('a', 1000))), '1000 is allowed');
    }

    public function testASuspendedMemberCannotReplyAndTheThrottleApplies(): void
    {
        \ReplyWorld::$suspended[self::MEMBER] = true;
        self::assertSame('bcc_forbidden', self::code(self::service()->create(self::MEMBER, self::VOTE, 'x')));

        \ReplyWorld::$suspended = [];
        \ReplyWorld::$throttled = true;
        self::assertSame('bcc_rate_limited', self::code(self::service()->create(self::MEMBER, self::VOTE, 'x')));
    }

    public function testAnonymousIsUnauthorized(): void
    {
        self::assertSame('bcc_unauthorized', self::code(self::service()->create(0, self::VOTE, 'x')));
    }

    // ── F-531: one answer for every refusal about the review ────────────

    /**
     * A missing review, the reviewer's own, a stranger's, an unanswered
     * placeholder's: byte-identical, so the answer never says which.
     */
    public function testEveryRefusalToReplyIsTheSameAnswer(): void
    {
        \ReplyWorld::$reviews[71] = ['voter' => self::STRANGER, 'page' => self::PLACEHOLDER];
        \ReplyWorld::$owners[self::PLACEHOLDER] = 0;

        $missing = self::service()->create(self::STRANGER, 9999, 'x');
        self::assertSame(['error' => 'bcc_not_found', 'message' => 'Not found.'], $missing);
        foreach ([
            'a stranger on a real review'    => self::service()->create(self::STRANGER, self::VOTE, 'x'),
            'the reviewer on their own'      => self::service()->create(self::REVIEWER, self::VOTE, 'x'),
            'anyone on an unowned page'      => self::service()->create(self::OWNER, 71, 'x'),
        ] as $case => $answer) {
            self::assertSame($missing, $answer, $case);
        }
        self::assertSame([], \ReplyWorld::$published);
    }

    /** No review, no reply of theirs, a frozen one, a handed-over one: one answer. */
    public function testEveryRefusalToEditOrDeleteIsTheSameAnswer(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        self::service()->create(self::OPERATOR, self::VOTE, 'old');
        \ReplyWorld::$reviews[72] = ['voter' => self::STRANGER, 'page' => self::VALIDATOR_PAGE];
        self::service()->create(self::OPERATOR, 72, 'frozen');
        \ReplyWorld::hide(72, self::OPERATOR);

        $missing = self::service()->update(self::STRANGER, 9999, 'x');
        self::assertSame(['error' => 'bcc_not_found', 'message' => 'Not found.'], $missing);
        $answers = [
            'no reply of theirs on a real review' => self::service()->update(self::STRANGER, self::VOTE, 'x'),
            'their reply is frozen'               => self::service()->update(self::OPERATOR, 72, 'x'),
            'delete, no reply of theirs'          => self::service()->delete(self::STRANGER, self::VOTE),
        ];
        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = self::NEW_OPERATOR;
        $answers['the page changed hands'] = self::service()->update(self::OPERATOR, self::VOTE, 'x');

        foreach ($answers as $case => $answer) {
            self::assertSame($missing, $answer, $case);
        }
        self::assertSame('old', \ReplyWorld::$replies[self::VOTE][0]['body']);
    }

    /**
     * The throttle comes FIRST: a throttled caller is refused before any
     * review is read, whatever they ask for, so probes are rate-limited too.
     */
    public function testTheThrottleRunsBeforeAnythingIsLookedUp(): void
    {
        \ReplyWorld::$throttled = true;
        \ReplyWorld::$readFails = true; // any review or reply read would answer 503

        foreach ([
            'create, missing review' => self::service()->create(self::STRANGER, 9999, 'x'),
            'create, not the party'  => self::service()->create(self::STRANGER, self::VOTE, 'x'),
            'create, empty body'     => self::service()->create(self::MEMBER, self::VOTE, ''),
            'update, missing review' => self::service()->update(self::STRANGER, 9999, 'x'),
        ] as $case => $answer) {
            self::assertSame('bcc_rate_limited', self::code($answer), $case);
        }
    }

    // ── edit and delete ─────────────────────────────────────────────────

    public function testOnlyTheAuthorEditsAndTheEditIsStamped(): void
    {
        self::service()->create(self::MEMBER, self::VOTE, 'first draft');

        self::assertSame('bcc_not_found', self::code(self::service()->update(self::REVIEWER, self::VOTE, 'vandalised')), 'the reviewer has no reply here');

        $out = self::service()->update(self::MEMBER, self::VOTE, 'second draft');
        self::assertNull(self::code($out));
        self::assertSame('second draft', $out['reply']['body']);
        self::assertNotNull($out['reply']['edited_at'], 'edited_at is shown after an edit');
    }

    public function testOnlyTheAuthorDeletesAndTheReviewerCannotRemoveIt(): void
    {
        self::service()->create(self::MEMBER, self::VOTE, 'reply');
        $row = \ReplyWorld::$replies[self::VOTE][0];

        self::assertSame('bcc_not_found', self::code(self::service()->delete(self::REVIEWER, self::VOTE)));
        self::assertSame([], \ReplyWorld::$deleted);

        self::assertSame(['deleted' => true], self::service()->delete(self::MEMBER, self::VOTE));
        self::assertSame([[$row['post_id'], $row['act_id']]], \ReplyWorld::$deleted, 'post and activity both removed');
    }

    public function testEditingOrDeletingANonexistentReplyIsNotFound(): void
    {
        self::assertSame('bcc_not_found', self::code(self::service()->update(self::MEMBER, self::VOTE, 'x')));
        self::assertSame('bcc_not_found', self::code(self::service()->delete(self::MEMBER, self::VOTE)));
    }

    public function testAModerationHiddenReplyIsFrozenItsAuthorCanNeitherDeleteNorEditIt(): void
    {
        self::service()->create(self::MEMBER, self::VOTE, 'abusive');
        \ReplyWorld::hide(self::VOTE, self::MEMBER);

        self::assertSame('bcc_not_found', self::code(self::service()->delete(self::MEMBER, self::VOTE)), 'same answer as no reply');
        self::assertSame([], \ReplyWorld::$deleted, 'the hidden act an open report points at survives');
        self::assertSame('bcc_not_found', self::code(self::service()->update(self::MEMBER, self::VOTE, 'cleaned up')));
        self::assertSame('bcc_conflict', self::code(self::service()->create(self::MEMBER, self::VOTE, 'again')), 'and it keeps the slot');
        self::assertCount(1, \ReplyWorld::$published, 'no re-post, so no second bell');
    }

    // ── the hand-over rule ──────────────────────────────────────────────

    public function testWhenThePageChangesHandsTheOldReplyStopsShowingAndTheSlotIsFree(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        self::service()->create(self::OPERATOR, self::VOTE, 'from the old operator');

        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = self::NEW_OPERATOR;

        foreach ([0, self::REVIEWER, self::OPERATOR, self::NEW_OPERATOR] as $viewer) {
            self::assertNull(self::service()->forReviews($viewer, self::rows(self::VOTE))[self::VOTE]['reply'], "viewer {$viewer}: the stale reply is not the page's response");
        }
        self::assertTrue(self::service()->forReviews(self::NEW_OPERATOR, self::rows(self::VOTE))[self::VOTE]['can_reply']['allowed'], 'the slot is free for the current party');

        self::assertNull(self::code(self::service()->create(self::NEW_OPERATOR, self::VOTE, 'from the new operator')));
        self::assertSame('from the new operator', self::service()->forReviews(0, self::rows(self::VOTE))[self::VOTE]['reply']['body'] ?? null);
    }


    /**
     * The shown reply follows its author's profile visibility for the
     * viewer: a reply by an author the viewer may not see (profile level,
     * suspension, a block either way) is not shown, author and text alike.
     * The viewer's own stale reply needs no check.
     */
    public function testAReplyWhoseAuthorTheViewerMayNotSeeIsNotShown(): void
    {
        self::service()->create(self::MEMBER, self::VOTE, 'the member answers');
        self::assertSame('the member answers', self::service()->forReviews(self::STRANGER, self::rows(self::VOTE))[self::VOTE]['reply']['body'] ?? null, 'control: visible');

        unset($GLOBALS['__bcc_fv']['visible'][self::MEMBER]);
        $bundle = self::service()->forReviews(self::STRANGER, self::rows(self::VOTE))[self::VOTE];

        self::assertNull($bundle['reply'], 'not shown to a viewer the author is hidden from');
        self::assertFalse($bundle['can_reply']['allowed'], 'and the stranger still may not reply');
    }

    /**
     * The page's own Reviews tab ($pageMayAnswer). PeepSo's profile ladder
     * (profile-access-stubs.php) and bcc-core's REAL block read over a
     * recording $wpdb, for a stranger reading a validator page whose
     * operator's profile is "only me".
     */
    private function pageAttributionWorld(): void
    {
        require_once __DIR__ . '/../Stubs/profile-access-stubs.php';
        require_once __DIR__ . '/../Stubs/profile-level-block-wpdb.php';
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/ProbesReads.php');
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/PeepSoBlockRepository.php');

        $GLOBALS['__bcc_profile_access'] = [
            'viewer_id' => self::STRANGER,
            'levels'    => [self::OPERATOR => 40],
            'verdicts'  => [10 => true, 20 => true, 40 => false],
        ];
        $GLOBALS['__bcc_fv_viewer'] = self::STRANGER;
        $GLOBALS['wpdb']            = new \BccProfileLevelBlockWpdb();

        $this->onValidatorPage(self::OPERATOR);
        self::service()->create(self::OPERATOR, self::VOTE, 'the operator answers');
        unset($GLOBALS['__bcc_fv']['visible'][self::OPERATOR]);
    }

    public function testOnThePagesTabAReplyHiddenOnlyByItsAuthorsProfileLevelIsKeptAsThePages(): void
    {
        $this->pageAttributionWorld();

        $bundles = self::service()->forReviews(self::STRANGER, self::rows(self::VOTE), true);

        self::assertSame('the operator answers', $bundles[self::VOTE]['reply']['body'] ?? null);
        self::assertTrue($bundles[self::VOTE]['reply']['as_page'] ?? false, 'marked for the page shaper');
        self::assertSame([], ReviewReplyService::replyAuthorIds($bundles), 'its author is never prefetched');
        self::assertSame('not_author', $bundles[self::VOTE]['reply']['permissions']['can_edit']['reason_code']);
        self::assertSame('not_author', $bundles[self::VOTE]['reply']['permissions']['can_delete']['reason_code']);
    }

    public function testAHiddenTeamPosterKeepsTheRecordedRoleWithoutHydratingTheirPersonalIdentity(): void
    {
        $this->pageAttributionWorld();
        self::service()->delete(self::OPERATOR, self::VOTE);
        \ReplyWorld::$teamRoles[self::VALIDATOR_PAGE][self::OWNER] = 'representative';
        self::service()->create(self::OWNER, self::VOTE, 'the team answers');
        $GLOBALS['__bcc_profile_access']['levels'][self::OWNER] = 40;
        unset($GLOBALS['__bcc_fv']['visible'][self::OWNER]);
        $service = self::service();
        $reply = $service->forReviews(self::STRANGER, self::rows(self::VOTE), true)[self::VOTE]['reply'];
        self::assertTrue($reply['as_page']);
        $wire = $service->withAuthor($reply, self::STRANGER, []);
        self::assertSame('page', $wire['author_kind']);
        self::assertSame(self::VALIDATOR_PAGE, $wire['page']['id']);
        self::assertSame(['user' => null, 'role' => 'representative', 'role_label' => 'Representative'], $wire['posted_by']);
        self::assertSame(0, \ReplyWorld::$summaryReads);
        self::assertArrayNotHasKey('author', $wire);
    }

    public function testTheMembersTabNeverKeepsAHiddenAuthorsReply(): void
    {
        $this->pageAttributionWorld();

        self::assertNull(self::service()->forReviews(self::STRANGER, self::rows(self::VOTE))[self::VOTE]['reply']);
        self::assertSame([], $GLOBALS['wpdb']->queries, 'nor reads anything to decide');
    }

    /** @return array<string, array{string}> */
    public static function otherReasons(): array
    {
        return [
            'the viewer blocked the author' => ['blocked'],
            'the author blocked the viewer' => ['blocker'],
            'the block read failed'         => ['block_read_failed'],
            'the author is suspended'       => ['suspended'],
            'the author is banned'          => ['banned'],
            'the profile level admits the viewer (dropped for another reason)' => ['public'],
        ];
    }

    #[DataProvider('otherReasons')]
    public function testOnThePagesTabEveryOtherReasonStillHidesTheReply(string $reason): void
    {
        $this->pageAttributionWorld();
        match ($reason) {
            'blocked'           => $GLOBALS['wpdb']->blocks = [[self::STRANGER, self::OPERATOR]],
            'blocker'           => $GLOBALS['wpdb']->blocks = [[self::OPERATOR, self::STRANGER]],
            'block_read_failed' => $GLOBALS['wpdb']->fail = true,
            'suspended'         => \ReplyWorld::$suspended[self::OPERATOR] = true,
            'banned'            => $GLOBALS['__bcc_profile_access']['roles'] = [self::OPERATOR => 'ban'],
            'public'            => $GLOBALS['__bcc_profile_access']['levels'] = [self::OPERATOR => 10],
        };

        self::assertNull(self::service()->forReviews(self::STRANGER, self::rows(self::VOTE), true)[self::VOTE]['reply']);
    }

    /** One visibility batch per page, constrained to the shown replies' authors, not a search. */
    public function testTheAuthorCheckIsOneBatchForThePage(): void
    {
        \ReplyWorld::$reviews[71] = ['voter' => self::STRANGER, 'page' => self::selfPage()];
        self::service()->create(self::MEMBER, self::VOTE, 'first');
        self::service()->create(self::MEMBER, 71, 'second');
        $GLOBALS['__bcc_fv']['constructed'] = [];

        self::service()->forReviews(self::REVIEWER, self::rows(self::VOTE, 71));

        $calls = $GLOBALS['__bcc_fv']['constructed'];
        self::assertCount(1, $calls);
        self::assertSame([self::MEMBER], array_values(array_unique(array_map('intval', (array) $calls[0]['args']['include']))));
        self::assertTrue((bool) ($calls[0]['args'][\BCC\Trust\Core\Support\PrivacySettings::ARG_IGNORE_SEARCH_OPTOUT] ?? false), 'profile visibility, not the search opt-out');
        self::assertSame('', $calls[0]['search']);
    }

    /**
     * shownAuthors() is the tabs' decision, and the one a reply report asks
     * (FeedItemReportVisibility), so the two cannot drift.
     */
    public function testShownAuthorsIsTheDecisionTheTabsAndReportsShare(): void
    {
        $this->pageAttributionWorld();

        self::assertSame([self::MEMBER => ReviewReplyService::SHOWN_AS_AUTHOR], ReviewReplyService::shownAuthors([self::MEMBER], true), 'an author the viewer may see');
        self::assertSame([self::OPERATOR => ReviewReplyService::SHOWN_AS_PAGE], ReviewReplyService::shownAuthors([self::OPERATOR], true), "hidden only by profile level, on a page's tab");
        self::assertSame([], ReviewReplyService::shownAuthors([self::OPERATOR], false), "never on a member's tab");
        self::assertSame(
            [self::MEMBER => ReviewReplyService::SHOWN_AS_AUTHOR, self::OPERATOR => ReviewReplyService::SHOWN_AS_PAGE],
            ReviewReplyService::shownAuthors([self::MEMBER, self::OPERATOR], true),
            'one batch decides each author'
        );

        $GLOBALS['wpdb']->blocks = [[self::OPERATOR, self::STRANGER]];
        self::assertSame([], ReviewReplyService::shownAuthors([self::OPERATOR], true), 'a block hides the author on every tab');
    }

    /**
     * ⭐ F-361 BEHAVIOURAL PIN TEST — an operator editing their own reply.
     *
     * #772 pinned the reply PUBLISH (inside ActivityStreamWriter); this is
     * the EDIT, a separate `wp_update_post()` on the same post, reached
     * straight from the operator's own request. An update is not a quieter
     * write than an insert: it reaches the same `wp_insert_post` action,
     * where third-party listeners run. Rationale: F-361 (private tracker).
     *
     * ⚠ The snapshot is taken INSIDE the write, because the guard restores
     * the request in a `finally`.
     */
    public function testTheReplyEditWriteIsPinned(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        self::service()->create(self::OPERATOR, self::VOTE, 'original');

        // Only the EDIT is under test — the create's own (already pinned)
        // writes are discarded so a pass cannot come from them.
        $GLOBALS['__bcc_pin_at_write'] = [];

        $_GET = $_POST = $_REQUEST = [
            'mood'     => '7',
            'location' => 'somewhere else',
            'anon_id'  => '41',
            'group_id' => '900',
        ];

        self::assertNull(self::code(self::service()->update(self::OPERATOR, self::VOTE, 'edited')));

        /** @var list<array{fn: string, get: array<string, mixed>, post: array<string, mixed>}> $writes */
        $writes = $GLOBALS['__bcc_pin_at_write'];
        self::assertNotEmpty($writes, 'the write never ran — the fixture is not measuring anything');

        foreach ($writes as $w) {
            self::assertSame([], $w['get'], $w['fn'] . ': $_GET must be empty — the query string is read FIRST');
            // ⚠ PINNED, NOT UNSET. A reader of these keys can fall back to
            // a source that merely UNSETTING them does not cover, so only a
            // present key at a neutral value closes the path. Rationale: F-361 (private tracker).
            self::assertArrayHasKey('mood', $w['post'], $w['fn'] . ': mood must be pinned, not unset');
            self::assertSame(0, $w['post']['mood'], $w['fn'] . ': mood neutral during the write');
            self::assertSame(0, $w['post']['anon_id'], $w['fn'] . ': anon_id neutral during the write');
            self::assertSame('', $w['post']['location'], $w['fn'] . ': location neutral during the write');
            self::assertSame(0, $w['post']['group_id'], $w['fn'] . ': group_id neutral during the write');
        }
    }

    public function testTheOldAuthorCanDeleteButNotEditAStaleReply(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        self::service()->create(self::OPERATOR, self::VOTE, 'old');
        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = self::NEW_OPERATOR;

        self::assertSame('bcc_not_found', self::code(self::service()->update(self::OPERATOR, self::VOTE, 'edited after losing the page')), 'F-531: the same answer as no reply');
        self::assertSame('old', \ReplyWorld::$replies[self::VOTE][0]['body']);
        self::assertSame(['deleted' => true], self::service()->delete(self::OPERATOR, self::VOTE));
    }

    public function testTheOldAuthorStillSeesTheirStaleReplyAndNobodyElseDoes(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        self::service()->create(self::OPERATOR, self::VOTE, 'from the old operator');
        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = self::NEW_OPERATOR;

        $asOld = self::service()->forReviews(self::OPERATOR, self::rows(self::VOTE))[self::VOTE];
        self::assertNull($asOld['reply'], 'it is not the page\'s response');
        self::assertSame('from the old operator', $asOld['viewer_stale_reply']['body'] ?? null, 'but its author still sees it');
        $perms = $asOld['viewer_stale_reply']['permissions'];
        self::assertFalse($perms['can_edit']['allowed']);
        self::assertSame('page_changed_hands', $perms['can_edit']['reason_code']);
        self::assertTrue($perms['can_delete']['allowed']);
        self::assertSame('own_reply', $perms['can_report']['reason_code']);

        foreach ([0, self::REVIEWER, self::STRANGER, self::NEW_OPERATOR] as $viewer) {
            self::assertNull(self::service()->forReviews($viewer, self::rows(self::VOTE))[self::VOTE]['viewer_stale_reply'], "viewer {$viewer} never sees someone else's stale reply");
        }

        self::service()->create(self::NEW_OPERATOR, self::VOTE, 'from the new operator');
        $asOld = self::service()->forReviews(self::OPERATOR, self::rows(self::VOTE))[self::VOTE];
        self::assertSame('from the new operator', $asOld['reply']['body'] ?? null, 'the page\'s response');
        self::assertSame('from the old operator', $asOld['viewer_stale_reply']['body'] ?? null, 'beside their own stale one');

        self::service()->delete(self::OPERATOR, self::VOTE);
        self::assertNull(self::service()->forReviews(self::OPERATOR, self::rows(self::VOTE))[self::VOTE]['viewer_stale_reply'], 'gone once deleted');
    }

    public function testAReplyThatStillAnswersOrIsModerationHiddenIsNeverAStaleReply(): void
    {
        self::service()->create(self::MEMBER, self::VOTE, 'current');
        $asMember = self::service()->forReviews(self::MEMBER, self::rows(self::VOTE))[self::VOTE];
        self::assertSame('current', $asMember['reply']['body'] ?? null);
        self::assertNull($asMember['viewer_stale_reply'], 'the current party\'s reply shows once, as the reply');

        \ReplyWorld::$reviews[71]                              = ['voter' => self::REVIEWER, 'page' => self::VALIDATOR_PAGE];
        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = self::OPERATOR;
        self::service()->create(self::OPERATOR, 71, 'hidden, then handed over');
        \ReplyWorld::hide(71, self::OPERATOR);
        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = self::NEW_OPERATOR;

        self::assertNull(
            self::service()->forReviews(self::OPERATOR, self::rows(71))[71]['viewer_stale_reply'],
            'a moderation-hidden reply stays frozen and unshown, even to its author'
        );
    }

    public function testListPathsPrefetchTheStaleReplysAuthorToo(): void
    {
        $this->onValidatorPage(self::OPERATOR);
        self::service()->create(self::OPERATOR, self::VOTE, 'old');
        \ReplyWorld::$validatorOperators[self::VALIDATOR_PAGE] = self::NEW_OPERATOR;
        self::service()->create(self::NEW_OPERATOR, self::VOTE, 'new');

        $ids = ReviewReplyService::replyAuthorIds(self::service()->forReviews(self::OPERATOR, self::rows(self::VOTE)));
        sort($ids);

        self::assertSame([self::OPERATOR, self::NEW_OPERATOR], $ids);
        self::assertSame([self::NEW_OPERATOR], ReviewReplyService::replyAuthorIds(self::service()->forReviews(0, self::rows(self::VOTE))));
    }

    // ── the Reviews-tab bundle ──────────────────────────────────────────

    public function testTheListBundleShowsVisibleRepliesAndTheViewersCanReply(): void
    {
        \ReplyWorld::$reviews[71] = ['voter' => self::REVIEWER, 'page' => self::selfPage()];
        \ReplyWorld::$reviews[72] = ['voter' => self::REVIEWER, 'page' => self::selfPage()];
        self::service()->create(self::MEMBER, self::VOTE, 'visible');
        self::service()->create(self::MEMBER, 71, 'hidden one');
        \ReplyWorld::hide(71, self::MEMBER);

        $rows = self::rows(self::VOTE, 71, 72);

        $asMember = self::service()->forReviews(self::MEMBER, $rows);
        self::assertSame('visible', $asMember[self::VOTE]['reply']['body'] ?? null);
        self::assertSame('already_replied', $asMember[self::VOTE]['can_reply']['reason_code']);
        self::assertNull($asMember[71]['reply'], 'a hidden reply renders as no reply');
        self::assertSame('already_replied', $asMember[71]['can_reply']['reason_code'], 'but still holds the slot');
        self::assertTrue($asMember[72]['can_reply']['allowed'], 'the reviewed party may reply where there is none');

        $asAnon = self::service()->forReviews(0, $rows);
        self::assertSame('not_applicable', $asAnon[72]['can_reply']['reason_code']);
        $asReviewer = self::service()->forReviews(self::REVIEWER, $rows);
        self::assertSame('not_applicable', $asReviewer[72]['can_reply']['reason_code'], 'the reviewer cannot respond');
    }

    public function testAFailedListReadShowsNoReplyAndOffersNoReply(): void
    {
        \ReplyWorld::$readFails = true;

        $out = self::service()->forReviews(self::MEMBER, self::rows(self::VOTE));

        self::assertNull($out[self::VOTE]['reply']);
        self::assertSame('unavailable', $out[self::VOTE]['can_reply']['reason_code']);
    }

    // ── reply.permissions (server-computed, §1.4.5) ─────────────────────

    public function testTheReplyCarriesWhatThisViewerMayDoWithIt(): void
    {
        self::service()->create(self::MEMBER, self::VOTE, 'thanks');
        $perms = static fn(int $viewer): array => self::service()->forReviews($viewer, self::rows(self::VOTE))[self::VOTE]['reply']['permissions'];

        $author = $perms(self::MEMBER);
        self::assertTrue($author['can_edit']['allowed']);
        self::assertTrue($author['can_delete']['allowed']);
        self::assertSame('own_reply', $author['can_report']['reason_code']);

        $reviewer = $perms(self::REVIEWER);
        self::assertSame('not_author', $reviewer['can_edit']['reason_code']);
        self::assertSame('not_author', $reviewer['can_delete']['reason_code']);
        self::assertTrue($reviewer['can_report']['allowed'], 'the reviewer can report it');

        $anon = $perms(0);
        self::assertSame('sign_in_required', $anon['can_report']['reason_code']);
        self::assertSame('Sign in to report.', $anon['can_report']['unlock_hint']);

        \ReplyWorld::$suspended[self::STRANGER] = true;
        self::assertSame('sender_restricted', $perms(self::STRANGER)['can_report']['reason_code']);

        \ReplyWorld::$suspended[self::MEMBER] = true;
        $restrictedAuthor = $perms(self::MEMBER);
        self::assertSame('sender_restricted', $restrictedAuthor['can_edit']['reason_code']);
        self::assertTrue($restrictedAuthor['can_delete']['allowed'], 'removing one\'s own words is never gated on suspension');
    }

    public function testTheCreateResponseCarriesTheAuthorsPermissions(): void
    {
        $out = self::service()->create(self::MEMBER, self::VOTE, 'hi');

        self::assertTrue($out['reply']['permissions']['can_edit']['allowed']);
        self::assertSame('own_reply', $out['reply']['permissions']['can_report']['reason_code']);
    }
}
