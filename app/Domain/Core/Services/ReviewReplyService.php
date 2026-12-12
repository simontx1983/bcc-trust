<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\ReviewReplyRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\Feed\ActivityStreamWriter;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\PageCardPrefetcher;
use BCC\Trust\Core\Support\MemberSummaryPrefetcher;
use BCC\Trust\Core\Support\ValidatorContentAttribution as ContentAttribution;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\PagePowerReadRepository;
use BCC\Trust\Onchain\Repositories\ValidatorContentAttributionRepository;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\PagePowerAccess;
use BCC\Trust\Onchain\Services\PagePowerContext;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
use BCC\Core\PeepSo\PeepSoAddPostGuard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * F-345 — review replies: ONE public response to a review, by the reviewed
 * party. User decisions (2026-11-12, hand-over rule 2026-11-17):
 *
 *   - Only the reviewed party may reply: the member, for a review of their
 *     own profile; the verified operator, for a claimed validator page; the
 *     page owner otherwise. Never a third party, never the reviewer.
 *   - One reply per review, no thread, at most BODY_MAX_LENGTH characters.
 *   - The reply's author may edit it (edited_at is shown) and delete it. The
 *     reviewer cannot remove it but can report it; moderators hide it with
 *     the existing act-level hide. A moderation-hidden reply is FROZEN: it
 *     keeps its slot, and its author can neither edit nor delete it (a
 *     delete would free the slot for a fresh, re-belled reply and wipe the
 *     act an open report points at).
 *   - HAND-OVER: the page's response is the reply whose author CURRENTLY
 *     answers for the page (answersFor). When the page changes hands (claim
 *     revoked, operator changed, page reassigned) the old author's reply
 *     stops showing and no longer holds the slot, so the current party can
 *     write their own. The old author may still delete theirs, not edit it,
 *     and still SEES it — as `viewer_stale_reply`, to them alone — so the
 *     delete has a place in the UI (user decision 2026-11-18).
 *   - Shown nested under its review on the Reviews tabs, never as a feed
 *     item, and its feed_id takes no comments or reactions (FeedItemGate).
 *     A reply shows only while its review is visible AND the reply itself is
 *     not hidden.
 *   - The reviewer gets a bell (bcc_review_reply_published → the
 *     notification dispatcher).
 *
 * Storage and moderation: see ReviewReplyRepository and
 * ActivityStreamWriter::publishReviewReply().
 * @phpstan-type PowerProjection array{pages:array<int,int>,published_pages:array<int,int>,contexts:array<string,PagePowerContext|null>}
 * @phpstan-import-type PostedBy from ContentAttribution
 * @phpstan-import-type UserRef from ContentAttribution
 * @phpstan-import-type PageIdentity from CardViewService
 * @phpstan-type ReplyView array{id:int,body:string,author_id:int,posted_at:string,edited_at:string|null,feed_id:string,permissions:array<string,array{allowed:bool,unlock_hint:string|null,reason_code:string|null}>,as_page?:true,page_id?:int,page_identity?:PageIdentity|null,poster_identity?:UserRef|null,posted_by?:PostedBy|null,body_links?:list<array{url:string,interstitial:bool}>}
 * @phpstan-type MemberReplyWire array{id:int,body:string,author_kind:'member',author:array<string,mixed>,posted_at:string,edited_at:string|null,feed_id:string,permissions:array<string,array{allowed:bool,unlock_hint:string|null,reason_code:string|null}>,posted_by:null,body_links:list<array{url:string,interstitial:bool}>}
 * @phpstan-type PageReplyWire array{id:int,body:string,author_kind:'page',page:PageIdentity,posted_at:string,edited_at:string|null,feed_id:string,permissions:array<string,array{allowed:bool,unlock_hint:string|null,reason_code:string|null}>,posted_by:PostedBy|null,body_links:list<array{url:string,interstitial:bool}>}
 * @phpstan-type ReplyWire MemberReplyWire|PageReplyWire
 * @phpstan-type ReplyFailure array{error:string,message:string,data?:array{reason:'result_unavailable',committed:true}}
 * @phpstan-type MutationResult array{reply:ReplyView}|array{deleted:true}|ReplyFailure
 */
final class ReviewReplyService
{
    public const BODY_MAX_LENGTH = 1000;

    /** {@see shownAuthors()}: the reply shows its author. */
    public const SHOWN_AS_AUTHOR = 'author';

    /** {@see shownAuthors()}: the reply stands as the page's response. */
    public const SHOWN_AS_PAGE = 'page';

    /** Seconds a create waits for a concurrent create on the same review. */
    private const CREATE_LOCK_WAIT = 5;

    /** @var array<string, bool> "pageId:viewerId" => answers for the page (per request) */
    private array $answersMemo = [];

    public function __construct(
        private readonly VoteRepository $votes,
        private readonly ReviewReplyRepository $replies,
        private readonly ActivityStreamWriter $writer,
        private readonly PageOwnerResolver $owners,
    ) {
    }

    // ── reads (the Reviews tabs) ─────────────────────────────────────────

    /**
     * The reply and the viewer's can_reply for each review on a page of a
     * Reviews list, keyed by vote id. One batched reply read for the page.
     *
     * The reply shown is the page's response: the one whose author answers
     * for the page now, and only while it is not hidden.
     *
     * `viewer_stale_reply` is the VIEWER's own reply after a hand-over: they
     * no longer answer for the page, so it is not the page's response and
     * nobody else sees it, but its author does, so they can delete it. Null
     * while it is moderation-hidden: that one is frozen (delete answers 404).
     * It can sit beside `reply` when the new party has replied too.
     *
     * A read failure degrades to "no reply shown, can't reply" for the page
     * (logged): a review list must still render, and a can_reply that
     * guessed "no reply yet" could offer a duplicate.
     *
     * The shown reply follows its AUTHOR's profile visibility for this
     * viewer, by {@see shownAuthors()} (one batch for the page: profile
     * level, suspension, blocks either way; not the search opt-out, since
     * this is not a search), and a reply whose author the viewer may not
     * see is not shown, author and text alike. A check that cannot
     * answer shows none. `viewer_stale_reply` is the viewer's own and needs
     * no check. ⚠ filterVisible() reads the CURRENT user, so $viewerId must
     * be the request's viewer, as it is on both Reviews tabs.
     *
     * $pageMayAnswer (the page's own Reviews tab only): a reply whose author
     * is hidden from this viewer ONLY by the level they chose for their
     * profile (ProfileAccess::hiddenOnlyByProfileLevel()) is kept, marked
     * `as_page`, and shown as the PAGE's response with nothing of the
     * person (CardReviewsService::withReply()). A block either way, a
     * suspension, a banned author, or anything unread still hides it. The
     * member's Reviews tab never passes it. The `as_page` marker never
     * reaches the wire: both shapers copy named keys only.
     *
     * @param list<array{id: int, page_id: int, voter_user_id: int}> $reviews
     * @return array<int, array{reply: ReplyView|null, viewer_stale_reply: ReplyView|null, can_reply: array{allowed: bool, unlock_hint: string|null, reason_code: string|null}}>
     */
    public function forReviews(int $viewerId, array $reviews, bool $pageMayAnswer = false): array
    {
        $voteIds = [];
        foreach ($reviews as $r) {
            if ($r['id'] > 0) {
                $voteIds[] = $r['id'];
            }
        }
        if ($voteIds === []) {
            return [];
        }

        try {
            $byVote = $this->replies->findByVoteIds($voteIds);
            $pairs = [];
            foreach ($reviews as $review) {
                $pageId = $review['page_id'];
                if ($viewerId > 0) {
                    $pairs[$pageId . ':' . $viewerId] = ['page_id' => $pageId, 'user_id' => $viewerId];
                }
                foreach ($byVote[$review['id']] ?? [] as $candidate) {
                    self::assertAttributionFor($candidate, $pageId);
                    if ($candidate['author_id'] > 0) {
                        $pairs[$pageId . ':' . $candidate['author_id']] = ['page_id' => $pageId, 'user_id' => $candidate['author_id']];
                    }
                }
            }
            $facts = PagePowerAccess::readForPairs(array_values($pairs));
            $readOk = true;
        } catch (RepositoryReadFailure|RelationshipRefusal $e) {
            $byVote = [];
            $facts = null;
            $readOk = false;
            Logger::error('[ReviewReplyService] reply read failed', ['error' => $e->getMessage()]);
        }

        $out = [];
        foreach ($reviews as $r) {
            $all     = $byVote[$r['id']] ?? [];
            $own     = self::byAuthor($all, $viewerId);
            $trusted = $readOk;
            try {
                $current = $trusted ? $this->currentReply($all, $r['page_id'], $facts) : null;
                $ownStillAnswers = $own !== null && ($facts !== null && isset($facts['pages'][$r['page_id']])
                    ? $current !== null && $current['post_id'] === $own['post_id']
                    : $this->rowAnswersFor($own, $r['page_id'], $facts));
            } catch (RepositoryReadFailure|RelationshipRefusal) {
                $current = null;
                $ownStillAnswers = true;
                $trusted = false;
            }

            $out[$r['id']] = [
                'reply'              => $current !== null && !$current['hidden']
                    ? $this->shapeReply($current, $viewerId, false, $facts['contexts'][$r['page_id'] . ':' . $current['author_id']] ?? null)
                    : null,
                'viewer_stale_reply' => $trusted && $own !== null && !$own['hidden'] && !$ownStillAnswers
                    ? $this->shapeReply($own, $viewerId, true, $facts['contexts'][$r['page_id'] . ':' . $own['author_id']] ?? null)
                    : null,
                'can_reply'          => $trusted
                    ? $this->canReplyFor($viewerId, $r['page_id'], $r['voter_user_id'], $own !== null || $current !== null, $facts)
                    : self::deny('unavailable'),
            ];
        }

        // Each shown reply's author must be shown to this viewer: one
        // decision for the page ({@see shownAuthors()}).
        $authorIds = [];
        foreach ($out as $bundle) {
            if ($bundle['reply'] !== null) {
                $authorIds[] = $bundle['reply']['author_id'];
            }
        }
        if ($authorIds !== []) {
            $shown = self::shownAuthors($authorIds, $pageMayAnswer);

            foreach ($out as $voteId => $bundle) {
                $reply = $bundle['reply'];
                if ($reply === null) {
                    continue;
                }
                $as = $shown[$reply['author_id']] ?? null;
                if ($as === self::SHOWN_AS_PAGE) {
                    $reply['as_page']      = true;
                    $out[$voteId]['reply'] = $reply;
                } elseif ($as === null) {
                    $out[$voteId]['reply'] = null;
                }
            }
        }

        // Team bodies stand under the validator's identity. Reuse the same
        // invocation's confirmed publication facts, even for a stale author
        // who has no current power context. Missing identity never selects a
        // personal byline or frees the page's already-occupied reply slot.
        $teamPages = [];
        foreach ($out as $bundle) {
            foreach ([$bundle['reply'], $bundle['viewer_stale_reply']] as $reply) {
                if ($reply !== null && ($reply['posted_by'] ?? null) !== null && isset($reply['page_id'])) {
                    $teamPages[$reply['page_id']] = true;
                }
            }
        }
        if ($teamPages !== []) {
            $identities = PageCardPrefetcher::identitiesForPublishedPages(
                array_intersect_key($facts['published_pages'] ?? [], $teamPages), $viewerId
            );
            foreach ($out as $voteId => $bundle) {
                foreach (['reply', 'viewer_stale_reply'] as $key) {
                    $reply = $bundle[$key];
                    if ($reply !== null && ($reply['posted_by'] ?? null) !== null) {
                        $identity = $identities[$reply['page_id'] ?? 0] ?? null;
                        $out[$voteId][$key] = $identity === null ? null : $reply + ['page_identity' => $identity];
                    }
                }
            }
        }
        $posterIds = [];
        if ($viewerId > 0) {
            foreach ($out as $bundle) {
                foreach ([$bundle['reply'], $bundle['viewer_stale_reply']] as $reply) {
                    if ($reply !== null && ($reply['posted_by'] ?? null) !== null && !isset($reply['as_page'])) {
                        $posterIds[$reply['author_id']] = true;
                    }
                }
            }
        }
        try {
            $posterRefs = $posterIds !== [] ? MemberSummaryPrefetcher::visibleUserRefs(array_keys($posterIds), $viewerId) : [];
        } catch (RepositoryReadFailure) {
            $posterRefs = []; // optional references cannot blank an otherwise admitted response
        }
        foreach ($out as $voteId => $bundle) {
            foreach (['reply', 'viewer_stale_reply'] as $key) {
                $reply = $bundle[$key];
                if ($reply !== null && ($reply['posted_by'] ?? null) !== null) {
                    $out[$voteId][$key] = $reply + ['poster_identity' => $posterRefs[$reply['author_id']] ?? null];
                }
            }
        }
        return $out;
    }

    /**
     * Of $authorIds (reply authors), how a Reviews tab shows each one's
     * reply to the CURRENT viewer, keyed by author id:
     *   - SHOWN_AS_AUTHOR: the viewer may see the author;
     *   - SHOWN_AS_PAGE ($pageMayAnswer, the page's own tab only): the
     *     author is hidden from the viewer ONLY by the level they chose for
     *     their profile, so the reply stands as the page's response.
     * An author missing from the result is not shown at all: a block either
     * way, a suspension, a banned author, or anything that could not be read.
     *
     * The ONE decision for the Reviews tabs ({@see forReviews()}) and for
     * reporting a reply (FeedItemReportVisibility), so a reply can be
     * reported exactly where it is shown. One ProfileAccess::filterVisible()
     * batch (not the search opt-out: this is not a search), then one
     * ProfileAccess::hiddenOnlyByProfileLevel() batch for the authors it
     * left out.
     *
     * ⚠ CURRENT VIEWER ONLY, as both of those are: a caller asking about
     * another viewer must refuse instead of calling this.
     *
     * @param list<int> $authorIds
     * @return array<int, 'author'|'page'>
     */
    public static function shownAuthors(array $authorIds, bool $pageMayAnswer): array
    {
        if ($authorIds === []) {
            return [];
        }
        $shown = array_fill_keys(ProfileAccess::filterVisible($authorIds, false), self::SHOWN_AS_AUTHOR);

        $hidden = [];
        foreach ($authorIds as $id) {
            if (!isset($shown[$id])) {
                $hidden[$id] = $id;
            }
        }
        if ($pageMayAnswer && $hidden !== []) {
            foreach (ProfileAccess::hiddenOnlyByProfileLevel(array_values($hidden)) as $id) {
                $shown[$id] = self::SHOWN_AS_PAGE;
            }
        }

        return $shown;
    }

    /**
     * The author ids a list path must prefetch for forReviews() output: the
     * shown reply's and the viewer's stale reply's. A summary built without
     * its prefetch rows would show zero followers rather than re-reading.
     * A reply shown as the page's (`as_page`) shows no person, so its
     * author is never prefetched.
     *
     * @param array<int, array{reply: array{author_id: int, as_page?: true}|null, viewer_stale_reply: array{author_id: int}|null}> $bundles
     * @return list<int>
     */
    public static function replyAuthorIds(array $bundles): array
    {
        $ids = [];
        foreach ($bundles as $bundle) {
            foreach ([$bundle['reply'], $bundle['viewer_stale_reply']] as $reply) {
                if ($reply !== null && !isset($reply['as_page']) && ($reply['posted_by'] ?? null) === null) {
                    $ids[$reply['author_id']] = true;
                }
            }
        }
        return array_keys($ids);
    }

    /**
     * May $viewerId answer for reviews of $pageId? The reviewed party only:
     * a member self-page → that member; a validator page → its verified
     * operator (an ambiguous or unclaimed page has no answerer); any other
     * page → its owner.
     *
     * ⚠ "Any other page" covers claimed project/creator pages WITHOUT a new
     * claim check, by reusing the signal the claim flow already writes: a
     * system-minted placeholder page is UNOWNED (`post_author = 0`,
     * ValidatorPageMinter), and a verified claim is what moves `post_author`
     * to the claimer (PeepSoIntegration::onPageClaimed; F-299 / #645 also
     * makes them the PeepSo owner). So an unclaimed placeholder resolves to
     * owner 0 here and has no answerer — the same outcome as
     * ValidatorPageOperatorAuthority's UNCLAIMED deny.
     */
    public function answersFor(int $pageId, int $viewerId): bool
    {
        if ($pageId <= 0 || $viewerId <= 0) {
            return false;
        }
        try {
            if (PagePowerAccess::isValidatorPage($pageId)) {
                return PagePowerAccess::allowed($pageId, $viewerId, PageClaimRolePolicy::POWER_REPLY_REVIEWS);
            }
        } catch (RepositoryReadFailure) {
            return false;
        }
        return $this->answersForNonValidator($pageId, $viewerId);
    }

    private function answersForNonValidator(int $pageId, int $viewerId): bool
    {
        if ($pageId <= 0 || $viewerId <= 0) {
            return false;
        }
        $key = $pageId . ':' . $viewerId;
        if (isset($this->answersMemo[$key])) {
            return $this->answersMemo[$key];
        }

        if (MemberSelfPageService::isSelfPage($pageId)) {
            $answers = MemberSelfPageService::ownerOfSelfPage($pageId) === $viewerId;
        } else {
            $owner   = $this->owners->getPageOwner($pageId);
            $answers = $owner > 0 && $owner === $viewerId;
        }

        return $this->answersMemo[$key] = $answers;
    }

    // ── writes ───────────────────────────────────────────────────────────

    /**
     * @return array{reply: ReplyView}|ReplyFailure
     */
    public function create(int $viewerId, int $voteId, string $body): array
    {
        if ($viewerId <= 0) {
            return self::error('bcc_unauthorized', 'Sign in required.');
        }
        // F-531: the throttle runs FIRST, before anything about the review is
        // looked up, so every attempt counts, refused ones included.
        if (!self::withinRateLimit($viewerId)) {
            return self::error('bcc_rate_limited', 'You are replying too fast. Try again in a few minutes.');
        }
        $restricted = self::restricted($viewerId);
        if ($restricted !== null) {
            return $restricted;
        }
        $clean = self::cleanBody($body);
        if (is_array($clean)) {
            return $clean;
        }

        try {
            $review = $this->votes->findReviewForReply($voteId);
        } catch (RepositoryReadFailure $e) {
            return self::unavailable();
        }
        // F-531: a review that is missing, removed or hidden, and one this
        // viewer may not reply to, get the SAME answer.
        if ($review === null) {
            return self::notFound();
        }
        $pageId  = (int) $review->page_id;
        $voterId = (int) $review->voter_user_id;
        try {
            $validatorPage = PagePowerAccess::isValidatorPage($pageId);
        } catch (RepositoryReadFailure) {
            return self::unavailable();
        }
        if ($voterId === $viewerId || (!$validatorPage && !$this->answersFor($pageId, $viewerId))) {
            return self::notFound();
        }

        try {
            $written = $validatorPage
                ? PagePowerAccess::write($pageId, $viewerId, PageClaimRolePolicy::POWER_REPLY_REVIEWS,
                    fn (PagePowerContext $context): ?array => $this->createInSlot($viewerId, $voteId, $pageId, $clean, $context))
                : $this->createInSlot($viewerId, $voteId, $pageId, $clean, null);
        } catch (RepositoryReadFailure) {
            return self::unavailable();
        } catch (RelationshipRefusal $e) {
            return $e->status === 503 ? self::unavailable() : self::notFound();
        }
        if ($written === null) {
            return self::unavailable();
        }
        if (isset($written['error'])) {
            return $written;
        }

        do_action('bcc_review_reply_published', $viewerId, $voterId, $pageId, $voteId, $written['act_id']);

        try {
            $row = $this->replies->findForVoteByAuthor($voteId, $viewerId);
        } catch (RepositoryReadFailure $e) {
            $row = null;
        }
        if ($row === null && $validatorPage) {
            return self::savedUnavailable();
        }
        try {
            $context = $validatorPage ? PagePowerAccess::read($pageId, $viewerId) : null;
        } catch (RepositoryReadFailure|RelationshipRefusal) {
            return self::savedUnavailable();
        }

        return ['reply' => $this->shapeReply($row ?? [
            'vote_id'   => $voteId,
            'post_id'   => $written['post_id'],
            'act_id'    => $written['act_id'],
            'author_id' => $viewerId,
            'body'      => $clean,
            'posted_at' => gmdate('Y-m-d H:i:s'),
            'edited_at' => null,
            'hidden'    => false,
        ], $viewerId, false, $context)];
    }

    /**
     * The page lock precedes this slot lock on validator writes. A hidden
     * current answer holds the same slot as a visible one, across all actors.
     *
     * @return array{post_id:int,act_id:int}|array{error:string,message:string}|null
     */
    private function createInSlot(int $viewerId, int $voteId, int $pageId, string $clean, ?PagePowerContext $context): ?array
    {
        // One create per review at a time, so two concurrent requests from
        // the party cannot both pass the slot check and write two replies.
        $lockKey = 'bcc_review_reply_' . $voteId;
        if (!\BCC\Core\DB\AdvisoryLock::acquire($lockKey, self::CREATE_LOCK_WAIT)) {
            return self::unavailable();
        }
        $written = null;
        try {
            try {
                $all = $this->replies->findByVoteIds([$voteId])[$voteId] ?? [];
                if (self::byAuthor($all, $viewerId) !== null || $this->currentReply($all, $pageId) !== null) {
                    return self::error('bcc_conflict', 'This review already has a reply.');
                }
            } catch (RepositoryReadFailure $e) {
                return self::unavailable();
            }

            $written = $this->writer->publishReviewReply($viewerId, $voteId, $clean, $context);
        } finally {
            \BCC\Core\DB\AdvisoryLock::release($lockKey);
        }
        return $written;
    }

    /**
     * The author edits their reply — only while they still answer for the
     * page (hand-over rule) and only while it is not moderation-hidden.
     *
     * @return array{reply: ReplyView}|ReplyFailure
     */
    public function update(int $viewerId, int $voteId, string $body): array
    {
        if ($viewerId <= 0) {
            return self::error('bcc_unauthorized', 'Sign in required.');
        }
        // F-531: the throttle runs first, as in create().
        if (!self::withinRateLimit($viewerId)) {
            return self::error('bcc_rate_limited', 'You are replying too fast. Try again in a few minutes.');
        }
        $restricted = self::restricted($viewerId);
        if ($restricted !== null) {
            return $restricted;
        }
        $clean = self::cleanBody($body);
        if (is_array($clean)) {
            return $clean;
        }

        try {
            $review = $this->votes->findReviewForReply($voteId);
            if ($review === null) {
                return self::notFound();
            }
        } catch (RepositoryReadFailure $e) {
            return self::unavailable();
        }
        $pageId = (int) $review->page_id;
        try {
            return PagePowerAccess::isValidatorPage($pageId)
                ? PagePowerAccess::write($pageId, $viewerId, PageClaimRolePolicy::POWER_REPLY_REVIEWS,
                    fn (PagePowerContext $context): array => $this->updateInPage($viewerId, $voteId, $pageId, $clean, $context))
                : $this->updateInPage($viewerId, $voteId, $pageId, $clean);
        } catch (RepositoryReadFailure) {
            return self::unavailable();
        } catch (RelationshipRefusal $e) {
            return $e->status === 503 ? self::unavailable() : self::notFound();
        }
    }

    /** @return array{reply: ReplyView}|ReplyFailure */
    private function updateInPage(int $viewerId, int $voteId, int $pageId, string $clean, ?PagePowerContext $context = null): array
    {
        $reply = $this->replies->findForVoteByAuthor($voteId, $viewerId);
        // F-531: no review, not theirs, frozen by a moderator, or handed
        // over (the author no longer answers for the page): the same answer.
        if ($reply === null || $reply['hidden'] || !$this->rowAnswersFor($reply, $pageId)) {
            return self::notFound();
        }
        if (PagePowerAccess::isValidatorPage($pageId)) {
            $all = $this->replies->findByVoteIds([$voteId])[$voteId] ?? [];
            $current = $this->currentReply($all, $pageId);
            if ($current === null || $current['post_id'] !== $reply['post_id']) {
                return self::notFound();
            }
        }

        // ⚠ F-361 — pinned. #772 pinned the reply PUBLISH (in
        // ActivityStreamWriter); this is the EDIT, a separate write on the
        // same post from the operator's own request.
        $updated = PeepSoAddPostGuard::pinOnly(
            [], // a reply edit drives nothing through the request
            static fn () => wp_update_post(['ID' => $reply['post_id'], 'post_content' => $clean], true)
        );
        if (is_wp_error($updated) || (int) $updated <= 0) {
            return self::unavailable();
        }
        update_post_meta($reply['post_id'], ReviewReplyRepository::META_EDITED_AT, gmdate('Y-m-d H:i:s'));

        if ($context !== null && ($reply['attribution'] ?? null) !== null) {
            try {
                ValidatorContentAttributionRepository::restampBody($reply['post_id'], $context);
            } catch (\RuntimeException) {
                return self::savedUnavailable();
            }
        }

        try {
            $row = $this->replies->findForVoteByAuthor($voteId, $viewerId);
        } catch (RepositoryReadFailure $e) {
            $row = null;
        }
        if ($row === null) {
            return $context !== null ? self::savedUnavailable() : self::unavailable();
        }

        return ['reply' => $this->shapeReply($row, $viewerId, false, $context)];
    }

    /**
     * The author removes their reply — also after the page changed hands (a
     * stale reply), but NOT while it is moderation-hidden: that one is frozen
     * and answers exactly like no reply. Not gated on suspension: removing
     * one's own words is never the abuse a suspension exists to stop.
     *
     * @return array{deleted: true}|ReplyFailure
     */
    public function delete(int $viewerId, int $voteId): array
    {
        if ($viewerId <= 0) {
            return self::error('bcc_unauthorized', 'Sign in required.');
        }
        try {
            $reply = $this->replies->findForVoteByAuthor($voteId, $viewerId);
        } catch (RepositoryReadFailure $e) {
            return self::unavailable();
        }
        if ($reply === null || $reply['hidden']) {
            return self::notFound();
        }
        if (!$this->writer->deleteReviewReply($reply['post_id'], $reply['act_id'])) {
            return self::unavailable();
        }

        return ['deleted' => true];
    }

    /**
     * The wire shape of a reply: legacy `author_id` replaced by `author`, the SAME
     * member-summary shape the review rows carry as their `author` (so a
     * Reviews list renders both with one component). Returns null when the
     * author no longer exists, as a review row whose author vanished is
     * skipped rather than shown faceless. `author_kind` is `member`; see
     * asPage() for validator team content, whose page identity stays primary
     * and whose separately admitted poster is limited to four safe keys.
     *
     * @param ReplyView $reply
     * @param array<string, mixed>|null $prefetched a MemberSummaryPrefetcher bundle on list paths
     * @return ReplyWire|null
     */
    public function withAuthor(array $reply, int $viewerId, ?array $prefetched): ?array
    {
        $postedBy = $reply['posted_by'] ?? null;
        if ($postedBy !== null) {
            $postedBy['user'] = null;
            try {
                $page = array_key_exists('page_identity', $reply)
                    ? $reply['page_identity']
                    : self::directTeamPageIdentity($reply['page_id'] ?? 0, $viewerId);
            } catch (RepositoryReadFailure|RelationshipRefusal) {
                return null;
            }
            if ($page === null) {
                return null;
            }
            // Shared/hidden-by-profile-level output never asks for or copies
            // a member identity. The role is the immutable recorded role.
            if ($viewerId > 0 && !isset($reply['as_page'])) {
                try {
                    $postedBy['user'] = array_key_exists('poster_identity', $reply)
                        ? $reply['poster_identity']
                        : (MemberSummaryPrefetcher::visibleUserRefs([$reply['author_id']], $viewerId)[$reply['author_id']] ?? null);
                } catch (RepositoryReadFailure) {
                    $postedBy['user'] = null; // optional attribution, never a false unsaved result
                }
            } else {
                $postedBy['user'] = null;
                if ($viewerId <= 0) {
                    $reply['body_links'] = array_map(static fn (array $link): array => ['url' => $link['url'], 'interstitial' => true], $reply['body_links'] ?? []);
                }
            }
            $reply['posted_by'] = $postedBy;
            return self::asPage($reply, $page);
        }
        $author = \BCC\Trust\Core\Plugin::instance()->userViewService()->getSummary($reply['author_id'], $viewerId, $prefetched);
        if ($author === null) {
            return null;
        }

        return [
            'id'          => $reply['id'],
            'body'        => $reply['body'],
            'author_kind' => 'member',
            'author'      => $author,
            'posted_at'   => $reply['posted_at'],
            'edited_at'   => $reply['edited_at'],
            'feed_id'     => $reply['feed_id'],
            'permissions' => $reply['permissions'],
            'posted_by'   => null,
            'body_links'  => [],
        ];
    }

    /** The same strict identity producer for one committed mutation result.
     * Current author powers are deliberately not an identity prerequisite:
     * a removed author still needs a truthful view of their saved reply.
     * @return PageIdentity|null
     */
    private static function directTeamPageIdentity(int $pageId, int $viewerId): ?array
    {
        if ($pageId <= 0) {
            return null;
        }
        $fact = PagePowerReadRepository::validatorPageFacts([$pageId])[$pageId] ?? null;
        if ($fact === null || !$fact['published']) {
            return null;
        }
        return PageCardPrefetcher::identitiesForPublishedPages([$pageId => $fact['author_id']], $viewerId)[$pageId] ?? null;
    }

    /**
     * The wire shape of a reply shown as the PAGE's response (forReviews()
     * with $pageMayAnswer): the page in place of the person.
     *
     * Named keys only. No primary personal author is copied. Team content
     * keeps its recorded role and an independently admitted posted_by.user;
     * hidden-as-page output always clears that optional personal reference.
     * Permissions remain the server's decision for the actual viewer.
     *
     * @param ReplyView $reply
     * @param array{id: int, card_kind: string, name: string, handle: string, avatar_url: string} $page the reviewed page, as its Card shows it
     * @return PageReplyWire
     */
    public static function asPage(array $reply, array $page): array
    {
        $postedBy = $reply['posted_by'] ?? null;
        if ($postedBy !== null && isset($reply['as_page'])) {
            $postedBy['user'] = null;
        }
        return [
            'id'          => $reply['id'],
            'body'        => $reply['body'],
            'author_kind' => 'page',
            'page'        => [
                'id'         => $page['id'],
                'card_kind'  => $page['card_kind'],
                'name'       => $page['name'],
                'handle'     => $page['handle'],
                'avatar_url' => $page['avatar_url'],
            ],
            'posted_at'   => $reply['posted_at'],
            'edited_at'   => $reply['edited_at'],
            'feed_id'     => $reply['feed_id'],
            'permissions' => $reply['permissions'],
            'posted_by'   => $postedBy,
            'body_links'  => $reply['body_links'] ?? [],
        ];
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * The page's response among a review's replies: the one whose author
     * answers for the page now. Each author holds at most one reply per
     * review, and only one party answers at a time, so there is at most one.
     *
     * @param list<array{vote_id: int, post_id: int, act_id: int, author_id: int, body: string, posted_at: string, edited_at: string|null, hidden: bool, attribution?: array{actor_user_id:int,page_id:int,owner_user_id:int|null,role:'administrator'|'representative'|null,links_unrestricted:bool,body_hash:string|null}|null}> $replies
     * @param PowerProjection|null $facts
     * @return array{vote_id: int, post_id: int, act_id: int, author_id: int, body: string, posted_at: string, edited_at: string|null, hidden: bool, attribution?: array{actor_user_id:int,page_id:int,owner_user_id:int|null,role:'administrator'|'representative'|null,links_unrestricted:bool,body_hash:string|null}|null}|null
     */
    private function currentReply(array $replies, int $pageId, ?array $facts = null): ?array
    {
        foreach ($replies as $row) {
            self::assertAttributionFor($row, $pageId);
        }
        if ($facts !== null ? isset($facts['pages'][$pageId]) : PagePowerAccess::isValidatorPage($pageId)) {
            // Stable creation order, not edited_at: an earlier actor rejoining
            // cannot displace the later page answer. Hidden rows keep the slot.
            usort($replies, static fn (array $a, array $b): int => $b['post_id'] <=> $a['post_id']);
        }
        foreach ($replies as $row) {
            if ($this->rowAnswersFor($row, $pageId, $facts)) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Legacy owner answers remain owner answers. A new team answer is bound
     * to its recorded owner scope as well as the author's live power.
     *
     * @param array{author_id:int,attribution?:array{actor_user_id:int,page_id:int,owner_user_id:int|null,role:'administrator'|'representative'|null,links_unrestricted:bool,body_hash:string|null}|null} $row
     * @param PowerProjection|null $facts invocation-only read facts; writes pass null
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal
     */
    private function rowAnswersFor(array $row, int $pageId, ?array $facts = null): bool
    {
        $snapshot = $row['attribution'] ?? null;
        self::assertAttributionFor($row, $pageId);
        $validator = $facts !== null ? isset($facts['pages'][$pageId]) : PagePowerAccess::isValidatorPage($pageId);
        if (!$validator) {
            return $snapshot === null && $this->answersForNonValidator($pageId, $row['author_id']);
        }
        $context = $facts !== null ? ($facts['contexts'][$pageId . ':' . $row['author_id']] ?? null) : PagePowerAccess::read($pageId, $row['author_id']);
        if ($context === null || !$context->may(PageClaimRolePolicy::POWER_REPLY_REVIEWS)) {
            return false;
        }
        if ($snapshot === null || $snapshot['role'] === null) {
            return $context->role === PageClaimRolePolicy::ROLE_OPERATOR;
        }
        return $snapshot['owner_user_id'] === $context->ownerUserId;
    }

    /**
     * @param array{author_id:int,attribution?:array{actor_user_id:int,page_id:int}|null} $row
     */
    private static function assertAttributionFor(array $row, int $pageId): void
    {
        $snapshot = $row['attribution'] ?? null;
        if ($snapshot !== null && ($snapshot['actor_user_id'] !== $row['author_id'] || $snapshot['page_id'] !== $pageId)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Reply attribution is unavailable.');
        }
    }

    /**
     * @param list<array{vote_id: int, post_id: int, act_id: int, author_id: int, body: string, posted_at: string, edited_at: string|null, hidden: bool, attribution?: array{actor_user_id:int,page_id:int,owner_user_id:int|null,role:'administrator'|'representative'|null,links_unrestricted:bool,body_hash:string|null}|null}> $replies
     * @return array{vote_id: int, post_id: int, act_id: int, author_id: int, body: string, posted_at: string, edited_at: string|null, hidden: bool, attribution?: array{actor_user_id:int,page_id:int,owner_user_id:int|null,role:'administrator'|'representative'|null,links_unrestricted:bool,body_hash:string|null}|null}|null
     */
    private static function byAuthor(array $replies, int $authorId): ?array
    {
        if ($authorId <= 0) {
            return null;
        }
        foreach ($replies as $row) {
            if ($row['author_id'] === $authorId) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @param PowerProjection|null $facts
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     */
    private function canReplyFor(int $viewerId, int $pageId, int $voterId, bool $viewerHasReply, ?array $facts = null): array
    {
        // Anonymous viewers are never the reviewed party, so this is
        // not_applicable rather than a sign-in prompt shown to everyone.
        $validator = $facts !== null && isset($facts['pages'][$pageId]);
        $answers = $facts === null ? $this->answersFor($pageId, $viewerId)
            : ($validator ? ($facts['contexts'][$pageId . ':' . $viewerId] ?? null)?->may(PageClaimRolePolicy::POWER_REPLY_REVIEWS) === true
                : $this->answersForNonValidator($pageId, $viewerId));
        if ($viewerId <= 0 || $viewerId === $voterId || !$answers) {
            return self::deny('not_applicable');
        }
        if ($viewerHasReply) {
            return self::deny('already_replied');
        }
        if ($validator) {
            return self::allow(); // the batch already verified account/role/suspension
        }
        if (self::restricted($viewerId) !== null) {
            return self::deny('sender_restricted');
        }
        return self::allow();
    }

    /**
     * What THIS viewer may do with a reply, so the client never derives it
     * (§1.4.5). For the page's response its author answers for the page by
     * construction, so editing needs only authorship and good standing. A
     * $stale reply is the viewer's own after a hand-over: deletable, never
     * editable (update() refuses it with the one not-found answer, F-531).
     *
     * @param array{author_id: int} $row
     * @return array{can_edit: array{allowed: bool, unlock_hint: string|null, reason_code: string|null}, can_delete: array{allowed: bool, unlock_hint: string|null, reason_code: string|null}, can_report: array{allowed: bool, unlock_hint: string|null, reason_code: string|null}}
     */
    private static function permissionsFor(array $row, int $viewerId, bool $stale = false): array
    {
        $isAuthor = $viewerId > 0 && $row['author_id'] === $viewerId;
        $isRestricted = $viewerId > 0 && self::restricted($viewerId) !== null;

        if ($viewerId <= 0) {
            $report = ['allowed' => false, 'unlock_hint' => 'Sign in to report.', 'reason_code' => 'sign_in_required'];
        } elseif ($isAuthor) {
            $report = self::deny('own_reply');
        } elseif ($isRestricted) {
            $report = self::deny('sender_restricted');
        } else {
            $report = self::allow();
        }

        return [
            'can_edit'   => !$isAuthor ? self::deny('not_author') : ($stale ? self::deny('page_changed_hands') : ($isRestricted ? self::deny('sender_restricted') : self::allow())),
            'can_delete' => $isAuthor ? self::allow() : self::deny('not_author'),
            'can_report' => $report,
        ];
    }

    /**
     * @param array{vote_id: int, post_id: int, act_id: int, author_id: int, body: string, posted_at: string, edited_at: string|null, hidden: bool, attribution?: array{actor_user_id:int,page_id:int,owner_user_id:int|null,role:'administrator'|'representative'|null,links_unrestricted:bool,body_hash:string|null}|null} $row
     * @return ReplyView
     */
    private function shapeReply(array $row, int $viewerId, bool $stale = false, ?PagePowerContext $context = null): array
    {
        $snapshot = $row['attribution'] ?? null;
        $permissions = self::permissionsFor($row, $viewerId, $stale);
        if ($viewerId > 0 && $row['author_id'] === $viewerId && $snapshot !== null && $snapshot['role'] !== null
            && ($context === null || !$context->may(PageClaimRolePolicy::POWER_REPLY_REVIEWS)
                || $context->ownerUserId !== $snapshot['owner_user_id'])
        ) {
            $permissions['can_edit'] = self::deny('page_changed_hands');
        }
        return [
            'id'          => $row['post_id'],
            'body'        => $row['body'],
            'author_id'   => $row['author_id'],
            'posted_at'   => self::iso($row['posted_at']),
            'edited_at'   => $row['edited_at'] !== null ? self::iso($row['edited_at']) : null,
            // The report target, in the FeedItem.id form the report control
            // already parses (`feed_<act_id>`) → POST /me/reports feed_item.
            // It takes no comments or reactions (FeedItemGate).
            'feed_id'     => 'feed_' . $row['act_id'],
            'permissions' => $permissions,
            'posted_by'   => ContentAttribution::postedBy($snapshot),
            'body_links'  => ContentAttribution::bodyLinks($row['body'], $snapshot, $viewerId > 0 ? $context : null),
        ] + ($snapshot !== null && $snapshot['role'] !== null ? [
            'page_id' => $snapshot['page_id'],
        ] : []);
    }

    /** @return string|array{error: string, message: string} */
    private static function cleanBody(string $body): string|array
    {
        $clean = trim(sanitize_textarea_field($body));
        if ($clean === '') {
            return self::error('bcc_invalid_request', 'Reply cannot be empty.');
        }
        if (mb_strlen($clean) > self::BODY_MAX_LENGTH) {
            return self::error(
                'bcc_invalid_request',
                sprintf('Replies cap at %d characters.', self::BODY_MAX_LENGTH)
            );
        }
        return $clean;
    }

    /** @return array{error: string, message: string}|null */
    private static function restricted(int $viewerId): ?array
    {
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($viewerId, false)) {
            return self::error('bcc_forbidden', 'Your account is currently restricted.');
        }
        if (class_exists('PeepSoUser')) {
            $role = \PeepSoUser::get_instance($viewerId)->get_user_role();
            if ($role === 'ban') {
                return self::error('bcc_forbidden', 'Your account is currently restricted.');
            }
        }
        return null;
    }

    private static function withinRateLimit(int $viewerId): bool
    {
        return \BCC\Core\Security\Throttle::allow(
            'review_reply',
            (int) BCC_TRUST_RATE_LIMIT_REVIEW_REPLY,
            (int) BCC_TRUST_RATE_WINDOW_REVIEW_REPLY,
            'review_reply:' . $viewerId . ':burst'
        );
    }

    private static function iso(string $mysqlUtc): string
    {
        $ts = strtotime($mysqlUtc . ' UTC');
        return gmdate('c', $ts === false ? 0 : $ts);
    }

    /** @return array{allowed: true, unlock_hint: null, reason_code: null} */
    private static function allow(): array
    {
        return ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null];
    }

    /** @return array{allowed: false, unlock_hint: null, reason_code: string} */
    private static function deny(string $reasonCode): array
    {
        return ['allowed' => false, 'unlock_hint' => null, 'reason_code' => $reasonCode];
    }

    /** @return array{error: string, message: string} */
    private static function error(string $code, string $message): array
    {
        return ['error' => $code, 'message' => $message];
    }

    /** @return array{error:string,message:string,data:array{reason:'result_unavailable',committed:true}} */
    public static function savedUnavailable(): array
    {
        return [
            'error' => 'bcc_unavailable',
            'message' => 'The reply was saved, but its current view is unavailable. Refresh before trying again.',
            'data' => ['reason' => 'result_unavailable', 'committed' => true],
        ];
    }

    /**
     * F-531: the ONE refusal for anything about the review or the reply, so
     * no answer tells a caller whether a review exists, is hidden, or is
     * someone else's to answer: a missing, removed or hidden review, one the
     * caller may not reply to, a reply that is not theirs or is frozen, and
     * a reply whose author no longer answers for the page. Refusals about
     * the CALLER (sign-in, suspension, the rate limit, the body) are
     * unchanged; they say nothing about any review. Rationale: F-531
     * (private tracker).
     *
     * @return array{error: string, message: string}
     */
    private static function notFound(): array
    {
        return self::error('bcc_not_found', 'Not found.');
    }

    /** @return array{error: string, message: string} */
    private static function unavailable(): array
    {
        return self::error('bcc_unavailable', 'Replies are temporarily unavailable. Please try again.');
    }
}
