<?php
/**
 * Review body hydration for the §F3 feed brain.
 *
 * Extracted verbatim from FeedRankingService (Phase 3.2 split): the
 * per-kind `review` body loader. FeedRankingService remains the
 * orchestrator — it buckets feed items by post_kind and delegates the
 * sidecar reads here.
 *
 * @package BCC\Trust\Core\Services\Feed
 */

namespace BCC\Trust\Core\Services\Feed;

use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Support\PageTypeMap;

if (!defined('ABSPATH')) {
    exit;
}

final class ReviewBodyHydrator
{
    public function __construct(
        private readonly VoteRepository $voteRepo,
        private readonly UserMiniRepository $userMiniRepo
    ) {
    }

    /**
     * Bulk-load review bodies. Returns map keyed by bcc_trust_votes.id.
     *
     * Body shape (per FeedItemNormalizer's review contract):
     *   {
     *     grade:        'trust' | 'neutral' | 'caution',  // symbolic, not vote_type int
     *     text:         string,                           // the explanation column
     *     page_id:      int,                              // target peepso-page id (or member self-page id)
     *     page_handle:  string,                           // target page slug (members: bcc_handle, '' when unset)
     *     page_name:    string,                           // target page display name
     *     page_kind:    'validator'|'project'|'creator'|'member'|'', // drives /v|/p|/c|/u link prefix
     *   }
     *
     * Two queries: votes by id (bulk) + posts by id (WP's get_posts
     * batch). The page lookup is fast — WP's per-process post cache
     * makes repeats free, and the feed page caps at 50 items.
     *
     * @param list<int> $voteIds
     * @return array<int, array<string, mixed>>
     */
    public function loadReviewBodies(array $voteIds): array
    {
        if ($voteIds === []) {
            return [];
        }

        $votes = $this->voteRepo->findManyActiveByIds($voteIds);
        if ($votes === []) {
            return [];
        }

        // Bulk-resolve target page handles. WP's get_posts caches
        // per-process, so per-id lookups are fine after this prime.
        // Member self-page ids (≥ MemberSelfPageService::ID_BASE) have
        // no backing wp_post — those resolve to the owning member's
        // display name + bcc_handle via one batched UserMiniRepository
        // read instead.
        $pageIds   = [];
        $memberIds = [];
        foreach ($votes as $vote) {
            $pid = (int) ($vote->page_id ?? 0);
            if ($pid <= 0) {
                continue;
            }
            if (MemberSelfPageService::isSelfPage($pid)) {
                $memberIds[MemberSelfPageService::ownerOfSelfPage($pid)] = true;
            } else {
                $pageIds[$pid] = true;
            }
        }
        $members = $memberIds === []
            ? []
            : $this->userMiniRepo->getRowsByIds(array_keys($memberIds));
        $pages = [];
        if ($pageIds !== []) {
            // ⚠ PUBLISHED PAGES ONLY (F-90). This used to resolve any post
            // type in any status, so a review of a draft, private or trashed
            // page rendered that page's title and slug to every reader. The
            // rule is the one the page routes and the page read model use
            // (PagesEndpoint, PageReadModelRepository::syncPageInternal): a
            // `peepso-page` in `publish`. An unpublished target is simply not found here and
            // renders like a missing one: empty name and handle, and the
            // frontend suppresses the link.
            /** @var list<\WP_Post> $rows */
            $rows = get_posts([
                'post_type'      => 'peepso-page',
                'post__in'       => array_keys($pageIds),
                'posts_per_page' => count($pageIds),
                'post_status'    => 'publish',
                // Suppress WP's default ordering so unstable orderings
                // don't shuffle the FK lookup; we re-key by id below.
                'orderby'        => 'post__in',
            ]);
            foreach ($rows as $post) {
                $pages[$post->ID] = $post;
            }
        }

        $bodies = [];
        foreach ($votes as $voteId => $vote) {
            $voteType   = (int) ($vote->vote_type ?? 0);
            $explanation = (string) ($vote->explanation ?? '');
            $pageId     = (int) ($vote->page_id ?? 0);

            if (MemberSelfPageService::isSelfPage($pageId)) {
                $ownerId = MemberSelfPageService::ownerOfSelfPage($pageId);
                $member  = $members[$ownerId] ?? null;
                // Only bcc_handle is safe to project publicly — when the
                // member has none, emit '' and the frontend suppresses
                // the link (never fall back to user_login).
                $bodies[$voteId] = [
                    'grade'       => self::voteTypeToGrade($voteType),
                    'text'        => $explanation,
                    'page_id'     => $pageId,
                    'page_handle' => $member !== null && $member['handle'] !== null ? $member['handle'] : '',
                    // F-28: honours "Hide my real name" (never the login).
                    'page_name'   => $member !== null
                        ? \BCC\Trust\Core\Support\PublicIdentity::visibleName(
                            (int) $ownerId,
                            $member['display_name'],
                            $member['user_login'],
                            $member['handle'] ?? ''
                        )
                        : '',
                    'page_kind'   => 'member',
                ];
                continue;
            }

            $page = $pages[$pageId] ?? null;

            $pageKind = '';
            if ($page !== null) {
                $rawType = (string) get_post_meta($page->ID, '_bcc_page_type', true);
                if ($rawType !== '') {
                    $pageKind = PageTypeMap::kindForPageType($rawType) ?? '';
                }
            }

            $bodies[$voteId] = [
                'grade'       => self::voteTypeToGrade($voteType),
                'text'        => $explanation,
                'page_id'     => $pageId,
                'page_handle' => $page !== null ? (string) $page->post_name  : '',
                'page_name'   => $page !== null ? (string) $page->post_title : '',
                'page_kind'   => $pageKind,
            ];
        }
        return $bodies;
    }

    /**
     * Convert the integer vote_type stored in bcc_trust_votes back to
     * the symbolic grade key the frontend speaks. Mirror of
     * PostsService::REVIEW_GRADE_TO_VOTE_TYPE.
     *
     * ⚠ PUBLIC, and deliberately: the floor ledger (A2, 2026-12-02) emits
     * the same three grade keys from the same `vote_type` column, and a
     * second copy of this mapping is how the feed and the landing page
     * would come to disagree about what a 0 means. §11 — extend the
     * converter's reach, never clone it.
     *
     * It is a pure int → key map with no reads and no state, which is why
     * sharing it costs nothing and binds no caller to this hydrator's
     * constructor.
     */
    public static function voteTypeToGrade(int $voteType): string
    {
        if ($voteType > 0) return 'trust';
        if ($voteType < 0) return 'caution';
        return 'neutral';
    }
}
