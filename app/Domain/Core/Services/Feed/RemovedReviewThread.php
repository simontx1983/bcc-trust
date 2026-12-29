<?php
/**
 * A member who removes their own review starts fresh when they write again.
 *
 * The review's row is used again for the next review (one per member and
 * page), and so was its feed post, with the comments, reactions and the
 * owner's answer that belonged to the removed text. Now the removal ends that
 * post and the answers, through the same steps as a deleted post
 * ({@see \BCC\Trust\Core\Services\PostsService::deletePost()}): WordPress'
 * trash, then `bcc_post_deleted`. Comments and reactions are not touched
 * themselves. They hang off the post and can't be reached without it.
 *
 * An ended post gives up the review's number
 * ({@see ActivityStreamWriter::releaseSidecar()}). A staff decision about it,
 * on a report that is still open, then can't reach the next review.
 *
 * Left exactly as they are:
 *   - a review that staff or a dispute removed (another status on the row);
 *   - a review hidden by moderation, now or possibly: the post is what the
 *     hiding is tied to, so ending it would let a new review undo it. A
 *     hidden post that was deleted keeps its number for the same reason
 *     ({@see ActivityStreamWriter::handleReviewPublished()} brings it back).
 *
 * The member's answer never says that something was left or failed.
 *
 * @package BCC\Trust\Core\Services\Feed
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services\Feed;

use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSoAddPostGuard;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\ReviewReplyRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Support\SiteClock;

if (!defined('ABSPATH')) {
    exit;
}

final class RemovedReviewThread
{
    private const REMOVED_BY_MEMBER = 0;
    private const ACTIVE            = 1;

    /** One review has one post; more only after two saves at one moment. */
    private const MAX_POSTS = 10;

    /** A review counts as just begun this long, in seconds. A later save is an edit and ends nothing. */
    private const JUST_BEGUN = 300;

    public function __construct(
        private readonly VoteRepository $votes,
        private readonly PeepSoActivityWriter $activities,
        private readonly HiddenActivityRepository $hidden,
        private readonly ReviewReplyRepository $replies
    ) {
    }

    /**
     * Never in the member's way: a failure is logged, and what is left is ended
     * when the review is written again.
     *
     * @param \Closure(): self $thread
     */
    public static function registerHooks(\Closure $thread): void
    {
        $guarded = static function (string $step, int $userId, int $pageId, \Closure $run) use ($thread): void {
            try {
                $run($thread());
            } catch (\Throwable $e) {
                Logger::error('[RemovedReviewThread] the thread of a removed review was not ended', [
                    'step'    => $step,
                    'user_id' => $userId,
                    'page_id' => $pageId,
                    'error'   => $e->getMessage(),
                ]);
            }
        };

        add_action('bcc_trust_vote_removed', static function (int $voterId, int $pageId) use ($guarded): void {
            $guarded('removed', $voterId, $pageId, static fn (self $t) => $t->onVoteRemoved($voterId, $pageId));
        }, 10, 2);
        // 9: before the feed post of the new review is made or found again (10).
        add_action('bcc_review_published', static function (int $authorId, int $pageId, int $voteId) use ($guarded): void {
            $guarded('published', $authorId, $pageId, static fn (self $t) => $t->onReviewPublished($authorId, $pageId, $voteId));
        }, 9, 3);
    }

    /** Subscriber for `bcc_trust_vote_removed`, which a dispute fires too. */
    public function onVoteRemoved(int $voterId, int $pageId): void
    {
        $posts = [];
        foreach ($this->votes->findRowsOfMemberOnPage($voterId, $pageId) as $row) {
            $posts[$row['id']] = self::postsOf($voterId, $row['id']);
        }

        // The status counts as it is AFTER the posts were looked up. A member
        // who wrote again in between has an active row, and one of these posts
        // may already be the new review's.
        foreach ($this->votes->findRowsOfMemberOnPage($voterId, $pageId) as $row) {
            if ($row['status'] === self::REMOVED_BY_MEMBER && isset($posts[$row['id']])) {
                $this->end($voterId, $row['id'], $posts[$row['id']], null);
            }
        }
    }

    /**
     * Subscriber for `bcc_review_published`, before the feed post is made or
     * found again ({@see ActivityStreamWriter::handleReviewPublished()}):
     * whatever is older than a review that has just begun belongs to one that
     * was removed. That covers a removal whose own clean-up failed, and
     * reviews removed before there was one.
     */
    public function onReviewPublished(int $authorId, int $pageId, int $voteId): void
    {
        foreach ($this->votes->findRowsOfMemberOnPage($authorId, $pageId) as $row) {
            if ($row['id'] !== $voteId || $row['status'] !== self::ACTIVE || $row['created_at'] < SiteClock::secondsAgo(self::JUST_BEGUN)) {
                continue;
            }
            $this->end($authorId, $voteId, self::postsOf($authorId, $voteId), $row['created_at']);
        }
    }

    /**
     * @param list<int>   $postIds
     * @param string|null $before only what was posted before this moment (site time); null = everything
     */
    private function end(int $authorId, int $voteId, array $postIds, ?string $before): void
    {
        // null (the read failed) can't mean "not hidden".
        if ($this->hidden->hiddenPostsOf($authorId, 'review', $voteId) !== []) {
            Logger::info('[RemovedReviewThread] left as it is', ['vote_id' => $voteId]);
            return;
        }
        $deleted = ActivityStreamWriter::backingPostIds($authorId, 'review', $voteId, self::MAX_POSTS, 'trash');

        $reviews = [];
        foreach ($postIds as $postId) {
            $actId = $this->activities->findActIdForExternal('review', $postId);
            // 0 is also the answer of a failed read, so it can't mean "not hidden".
            if ($actId <= 0 || $this->hidden->exists($actId)) {
                Logger::info('[RemovedReviewThread] left as it is', ['vote_id' => $voteId, 'post_id' => $postId]);
                return;
            }
            $reviews[$postId] = $actId;
        }

        foreach ($deleted as $postId) {
            if (self::isOlder($postId, $before)) {
                self::release($postId, $voteId);
            }
        }
        foreach ($reviews as $postId => $actId) {
            if (self::isOlder($postId, $before) && self::trash($postId, $voteId)) {
                do_action('bcc_post_deleted', $authorId, $actId, 'owner', $postId);
            }
        }

        foreach ($this->replies->findByVoteIds([$voteId])[$voteId] ?? [] as $reply) {
            if (self::isOlder($reply['post_id'], $before)) {
                self::trash($reply['post_id'], $voteId);
            }
        }
    }

    /** @return list<int> the feed posts of this member's review */
    private static function postsOf(int $authorId, int $voteId): array
    {
        return ActivityStreamWriter::backingPostIds($authorId, 'review', $voteId, self::MAX_POSTS);
    }

    private static function isOlder(int $postId, ?string $before): bool
    {
        if ($before === null) {
            return true;
        }
        $post = get_post($postId);

        return $post instanceof \WP_Post && $post->post_date < $before;
    }

    private static function trash(int $postId, int $voteId): bool
    {
        // Pinned like every post write here: a trash updates the post, and
        // other plugins read the member's request when a post is updated.
        if (PeepSoAddPostGuard::pinOnly([], static fn () => wp_trash_post($postId)) instanceof \WP_Post) {
            self::release($postId, $voteId);

            return true;
        }
        if (get_post_status($postId) !== 'trash') {
            Logger::error('[RemovedReviewThread] a post of a removed review could not be ended', [
                'vote_id' => $voteId,
                'post_id' => $postId,
            ]);
        }

        return false;
    }

    private static function release(int $postId, int $voteId): void
    {
        if (!ActivityStreamWriter::releaseSidecar($postId)) {
            Logger::error('[RemovedReviewThread] an ended post still has the number of its review', [
                'vote_id' => $voteId,
                'post_id' => $postId,
            ]);
        }
    }
}
