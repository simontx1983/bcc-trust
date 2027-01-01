<?php
/**
 * Feed Hydration Pipeline — the §F3 post-query enrichment chain.
 *
 * Extracted from FeedRankingService (Phase 11 architecture split #1).
 * Behavior-preserving: this class owns the IDENTICAL 8-step hydration
 * chain every feed surface (hot, tag, for-you, author wall, group) ran
 * inline after its source query. FeedRankingService keeps the source
 * query + visibility-exclusion logic and now delegates enrichment here
 * via the single `hydrate()` entrypoint.
 *
 * The chain order is load-bearing — `hydrateGroupContexts` must run
 * before `hydrateCommentCounts` (the latter reads the `group` block the
 * former attaches to gate comment-count visibility). Do not reorder.
 *
 * Body-hydration responsibility: this pipeline owns the post-process
 * step that fills `body` for BCC-owned modules (watch_batch, page_claim,
 * review, photo, gif, blog_excerpt). The per-kind loaders live in the
 * sibling *BodyHydrator classes; this pipeline keeps the
 * bucket-and-dispatch pass plus the mention overlay.
 *
 * @package BCC\Trust\Core\Services\Feed
 * @since V1 (2026-04)
 */

namespace BCC\Trust\Core\Services\Feed;

use BCC\Core\Feed\ReactionGrammarMap;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Announcements\AnnouncementPageAccess;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Core\Announcements\AnnouncementVisibility;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\GifRepository;
use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
use BCC\Trust\Core\Repositories\PeepSoReactionRepository;
use BCC\Trust\Core\Repositories\PostReachRepository;
use BCC\Trust\Core\Repositories\PostShortcodeRepository;
use BCC\Trust\Core\Repositories\StokeRepository;
use BCC\Trust\Core\Services\AnnouncementViewService;
use BCC\Trust\Core\Services\AttestationService;
use BCC\Trust\Core\Services\AuthorBadgeResolver;
use BCC\Trust\Core\Services\BlogService;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\Mentions\MentionOverlayService;
use BCC\Trust\Core\Services\PostAnalyticsService;
use BCC\Trust\Core\Services\PostViewRecorder;
use BCC\Trust\Core\Services\UserViewService;
use BCC\Trust\Core\Support\AuthoredPostKinds;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\GroupAttribution;
use BCC\Trust\Core\Support\GroupInteractionGate;
use BCC\Trust\Core\Support\NoReactionsGate;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\PageClaimVisibility;
use BCC\Trust\Core\Support\PostReachDisclosure;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use BCC\Trust\Core\Support\ReactionGrammarRegistry;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Support\ValidatorDisplayName;

if (!defined('ABSPATH')) {
    exit;
}

final class FeedHydrationPipeline
{
    public function __construct(
        private readonly PeepSoReactionRepository $reactionRepo,
        private readonly StokeRepository $stokeRepo,
        private readonly GroupContextResolver $groupContextResolver,
        private readonly CommentRepository $commentRepo,
        private readonly GifRepository $gifRepo,
        private readonly MentionOverlayService $mentionOverlay,
        private readonly AuthorBadgeResolver $authorBadgeResolver,
        private readonly AttestationService $attestationService,
        private readonly BlogService $blogService,
        private readonly WatchBatchBodyHydrator $watchBatchBodyHydrator,
        private readonly ReviewBodyHydrator $reviewBodyHydrator,
        private readonly PhotoBodyHydrator $photoBodyHydrator,
        private readonly GifBodyHydrator $gifBodyHydrator,
        private readonly PageClaimBodyHydrator $pageClaimBodyHydrator,
        private readonly PostShortcodeRepository $postShortcodeRepo
    ) {
    }

    /**
     * The first two stages of {@see hydrate()}, the only ones that drop a
     * post: what is left is what a list shows, without the stages that only
     * decorate it. For a caller that needs to know which posts are shown,
     * not how ({@see FeedRankingService::newestVisibleModules()}).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public function shown(array $items, int $viewerId): array
    {
        // ⭐ VISIBILITY FIRST, BEFORE ANY HYDRATION STAGE.
        //
        // A `page_claim` post is a DATED record of a page being claimed —
        // the activity row is written when `bcc_page_claimed` fires, so its
        // own timestamp IS the claim time — and the 2026-11-24 rule keeps
        // claim dates off every surface but the claimant's own.
        // {@see PageClaimVisibility} for the rule, and for why the predicate
        // is SHARED with the permalink's gate rather than copied.
        //
        // ⚠ HERE AND NOT IN hydrateBodies(), where F-89's and F-88's drops
        // live. Two reasons, and the first is decisive: hydrateBodies() has
        // no `$viewerId` — it takes only `$items` — so the rule simply
        // cannot be expressed there. And it should not be: those two drops
        // are BODY outcomes ("the row behind this post is no longer active"),
        // while this one is a question about the READER. Keeping it at the
        // top also means a withheld post costs none of the ten stages below.
        //
        // ⚠ The SHARED /feed/hot payload is hydrated at viewer 0, so no
        // claim post enters it — and a signed-in claimant does not see their
        // own there either. That is the cache's already-documented cost
        // ({@see \BCC\Trust\Core\Services\Feed\FeedRankingService}'s
        // buildHotFeed(): "a signed-in reader's own non-public posts are
        // ABSENT from /feed/hot, because the shared payload knows no
        // viewer"), not a new rule. Their own /feed and their own activity
        // tab are read for them and still show it.
        $items = self::withholdClaimPosts($items, $viewerId);

        return $this->hydrateBodies($items);
    }

    /**
     * Run the canonical 8-step hydration chain over a feed page.
     *
     * The order is load-bearing — bodies first (so mention overlay and
     * comment-count lookups have the final text/external_id in hand),
     * group contexts before comment counts (the comment-count gate reads
     * the `group` block group contexts attach). This is the exact chain
     * every feed surface ran inline before the Phase-11 extraction.
     *
     * ── THE ITEM SHAPE, AND WHAT IT DOES AND DOES NOT BUY ───────────────
     * The three keys below are the ones this chain reads with a type
     * expectation: `external_id` as a post id, `author.id` as a user id, and
     * `post_kind` as a module name. Declaring them gives PHPStan something
     * to check and tells the next reader what an item is required to carry.
     *
     * ⚠⚠ IT DOES NOT YET CONSTRAIN THE REAL PRODUCERS, and the annotation
     * should not be read as a guarantee that it does. Every item reaching
     * here comes from bcc-core's `ActivityFeedService`, whose three feed
     * methods declare `@return array{items: list<array<string, mixed>>, …}`
     * (and `getActivityById(): array<string, mixed>|null`).
     * `array<string, mixed>` IS assignable to an unsealed shape with
     * optional keys, so PHPStan accepts those call sites without checking
     * them. What this catches today is an item built INLINE with the wrong
     * type — measured: a literal `'external_id' => 'abc'` is reported as
     * "Offset 'external_id' (int) does not accept type string."
     *
     * ⚠ The keys are OPTIONAL and the shape UNSEALED on purpose. Requiring
     * them (`external_id: int`) makes PHPStan reject all seven `hydrate()`
     * call sites in `FeedRankingService` — not because the data is wrong,
     * but because the producer's declared type is too loose to prove it
     * right. Measured before writing this: 7 errors, every one at a call
     * site, none on the `is_int()` guards below.
     *
     * ⭐ Full enforcement therefore has to start in bcc-core: tighten those
     * four return docblocks to declare the item shape, THEN require it
     * here. That is a two-repo change in the forced order core → trust,
     * because bcc-trust CI checks out bcc-core's default branch at run time.
     * Deliberately not bundled in.
     *
     * ⚠ The `is_int()` reads below are NOT redundant and are left alone.
     * They are never reported as always-true (the optional keys make
     * `$item['external_id'] ?? null` an `int|null`), and they are the only
     * thing standing between a non-conforming producer and a silent 0.
     *
     * @param list<array{
     *     external_id?: int,
     *     post_kind?: string,
     *     author?: array{id?: int},
     *     ...<string, mixed>
     * }> $items
     * @return list<array<string, mixed>>
     */
    public function hydrate(array $items, int $viewerId): array
    {
        $items = $this->shown($items, $viewerId);
        $items = $this->hydrateReactions($items, $viewerId);
        $items = $this->hydrateAuthorBadges($items);
        $items = $this->hydrateAuthorRanks($items);
        $items = $this->hydrateAuthorVouch($items, $viewerId);
        $items = $this->hydrateSocialProofReactors($items, $viewerId);
        $items = self::hydrateViewerPermissions($items, $viewerId);
        $items = self::hydrateOwnReviewDisputes($items, $viewerId);
        $items = $this->hydrateGroupContexts($items, $viewerId);
        // F-90: after group contexts (it reads the `group` block), same rule
        // as the comment-count gate below.
        $items = $this->gateReactionSignals($items, $viewerId);
        $items = self::hydratePageContexts($items, $viewerId);
        $items = $this->hydrateCommentCounts($items, $viewerId);
        // After the group contexts and the comment counts, because it
        // reuses the same membership gate they do.
        $items = $this->hydrateViewCounts($items, $viewerId);
        // Links stage runs LAST — after hydrateAuthorBadges/Ranks, so
        // author.handle is final when the permalink is composed.
        $items = $this->hydrateLinks($items);
        return $items;
    }

    /**
     * Drop every `page_claim` post this viewer may not see, re-indexed.
     *
     * One decision, taken by {@see PageClaimVisibility::hiddenFrom()}, which
     * the permalink's gate asks the same question of
     * ({@see \BCC\Trust\Core\Services\Feed\FeedRankingService}::visibleActivity())
     * — so a list and a permalink can never disagree about one post.
     *
     * @param  list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function withholdClaimPosts(array $items, int $viewerId): array
    {
        $kept = [];
        foreach ($items as $item) {
            if (!PageClaimVisibility::hiddenFrom($item, $viewerId)) {
                $kept[] = $item;
            }
        }

        return $kept;
    }

    // ──────────────────────────────────────────────────────────────────
    // Links hydration — canonical post permalink (/u/{handle}/post/{code})
    // ──────────────────────────────────────────────────────────────────

    /**
     * Rewrite each item's `links.self` from the numeric `/post/{act_id}`
     * fallback (stamped by bcc-core's FeedItemNormalizer) to the
     * canonical shortcode permalink `/u/{handle}/post/{code}`.
     *
     * One batched `ensureForActIds` call per page (§4) — codes mint
     * lazily on first emission and are permanent thereafter. Items
     * whose code could not be resolved (pre-migration table, retry
     * exhaustion) or whose author has no handle keep the numeric
     * fallback — a degraded-but-working link beats a broken one.
     *
     * `links.author` is untouched by design.
     *
     * URL composition goes through CardUrlMap::postUrl — the single
     * composer every permalink emitter shares (see the LOCKED
     * centralization rule in CardUrlMap).
     *
     * An announcement's card links to the announcement's own page instead
     * (§4.32.8), where its text and discussion are. Only when that page can't
     * be named does it get a post link like the others.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateLinks(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $actByItem = self::actIdsByItemIndex($items);
        foreach (self::announcementLinks($items) as $idx => $link) {
            $links                = is_array($items[$idx]['links'] ?? null) ? $items[$idx]['links'] : [];
            $links['self']        = $link;
            $items[$idx]['links'] = $links;
            unset($actByItem[$idx]);
        }
        $actIds = array_values($actByItem);
        if ($actIds === []) {
            return $items;
        }

        $codesByAct = $this->postShortcodeRepo->ensureForActIds($actIds);
        if ($codesByAct === []) {
            return $items;
        }

        foreach ($actByItem as $idx => $actId) {
            $code = $codesByAct[$actId] ?? null;
            if ($code === null) {
                continue;
            }
            $author = is_array($items[$idx]['author'] ?? null) ? $items[$idx]['author'] : [];
            $handle = is_string($author['handle'] ?? null) ? $author['handle'] : '';
            if ($handle === '') {
                continue;
            }
            $links         = is_array($items[$idx]['links'] ?? null) ? $items[$idx]['links'] : [];
            $links['self'] = CardUrlMap::postUrl($handle, $code);
            $items[$idx]['links'] = $links;
        }
        return $items;
    }

    /**
     * The own page of each announcement on a feed page, by item index. One
     * read, for all their validator pages, and none without announcements.
     *
     * @param list<array<string, mixed>> $items
     * @return array<int, string>
     */
    private static function announcementLinks(array $items): array
    {
        $noticeByItem = [];
        $pageByItem   = [];
        foreach ($items as $idx => $item) {
            $post = self::announcementPost($item);
            if ($post !== null && (int) $post->post_parent > 0) {
                $noticeByItem[$idx] = (int) $post->ID;
                $pageByItem[$idx]   = (int) $post->post_parent;
            }
        }
        if ($pageByItem === []) {
            return [];
        }
        _prime_post_caches(array_values(array_unique($pageByItem)), false, false);

        $links = [];
        foreach ($pageByItem as $idx => $pageId) {
            $page = get_post($pageId);
            if ($page instanceof \WP_Post && $page->post_status === 'publish' && $page->post_name !== '') {
                $links[$idx] = AnnouncementViewService::permalinkFor($page->post_name, $noticeByItem[$idx]);
            }
        }

        return $links;
    }

    /**
     * The announcement behind a feed item: null for every other kind. Read
     * from the post cache hydrateBodies() filled.
     *
     * @param array<string, mixed> $item
     */
    private static function announcementPost(array $item): ?\WP_Post
    {
        $id = $item['external_id'] ?? null;
        if (($item['post_kind'] ?? null) !== AnnouncementPageAccess::POST_KIND || !is_int($id) || $id <= 0) {
            return null;
        }
        $post = get_post($id);

        return $post instanceof \WP_Post && $post->post_type === AnnouncementPostType::POST_TYPE ? $post : null;
    }

    // ──────────────────────────────────────────────────────────────────
    // Page context hydration
    // ──────────────────────────────────────────────────────────────────

    /**
     * Attach `page_context` to every item: the validator page the post was
     * written for, or null when it carries no marker or the page no longer
     * resolves to a published page.
     *
     *   page_context: { id, name, handle, url, label } | null
     *
     * The key is always present, unlike `group`. The label says who the author
     * is, so it is there only while that is true: the author is the page's one
     * verified operator today, and shows the pages they run (the mark that
     * hydrateAuthorBadges() set). Otherwise null, also when that can't be
     * read; the post itself stays.
     *
     * `name` follows the card's rule: the live moniker over the frozen post
     * title, so the label reads the same as the page it links to.
     *
     * ⚠ A SECRET page the viewer may not see (PageAccess) reads as null, like
     * a page that is no longer published: the context is the page's name,
     * handle and link, all of which give it away. The post itself stays; it
     * is its author's post, and its own visibility is decided upstream.
     *
     * Batched: one meta prime for the items, then one page read, one
     * page-privacy read, one operator read and one moniker read for the
     * distinct pages. A page of unmarked posts, or of authors without the
     * mark, stops after the meta prime.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function hydratePageContexts(array $items, int $viewerId): array
    {
        if ($items === []) {
            return [];
        }

        $postIdsByItem = [];
        foreach ($items as $i => $item) {
            $items[$i]['page_context'] = null;

            // external_id, not the act_id — see hydrateGroupContexts.
            $extId = is_int($item['external_id'] ?? null) ? $item['external_id'] : 0;
            if ($extId > 0) {
                $postIdsByItem[$i] = $extId;
            }
        }
        if ($postIdsByItem === []) {
            return $items;
        }

        update_meta_cache('post', array_values($postIdsByItem));

        $pageIdsByItem = [];
        foreach ($postIdsByItem as $i => $postId) {
            // An announcement belongs to its page (post_parent); it has no mark.
            $notice = self::announcementPost($items[$i]);
            $pageId = $notice !== null
                ? (int) $notice->post_parent
                : (int) get_post_meta($postId, PeepSoActivityRepository::PAGE_TARGET_META, true);
            if ($pageId > 0 && ($items[$i]['author']['is_operator'] ?? false) === true) {
                $pageIdsByItem[$i] = $pageId;
            }
        }
        if ($pageIdsByItem === []) {
            return $items;
        }

        $distinctPageIds = array_values(array_unique($pageIdsByItem));
        $pages           = PageDiscoveryRepository::findPublishedByIds($distinctPageIds);
        if ($pages !== []) {
            $pages = array_intersect_key(
                $pages,
                array_flip(PageAccess::visibleAmong(array_keys($pages), $viewerId))
            );
        }
        if ($pages === []) {
            return $items;
        }
        $operators     = self::operatorOfEachPage(array_keys($pages));
        $validatorRows = ValidatorRepository::findCardRowsByPageIds(array_keys($pages));

        foreach ($pageIdsByItem as $i => $pageId) {
            $page = $pages[$pageId] ?? null;
            if ($page === null || ($operators[$pageId] ?? 0) !== ($items[$i]['author']['id'] ?? null)) {
                continue;
            }
            $firstRow = $validatorRows[$pageId][0] ?? null;

            $items[$i]['page_context'] = self::pageContext(
                $pageId,
                ValidatorDisplayName::shown($firstRow?->moniker, (string) $firstRow?->operator_address, (string) $page->post_title),
                (string) $page->post_name
            );
        }

        return $items;
    }

    /**
     * The one verified operator of each page. A page without one, or with
     * more than one, is not in the answer; nor is any page when the claims
     * can't be read.
     *
     * @param list<int> $pageIds
     * @return array<int, int> page id => user id
     */
    private static function operatorOfEachPage(array $pageIds): array
    {
        try {
            $claims = ClaimRepository::ownerClaimsForPagesStrict($pageIds);
        } catch (RepositoryReadFailure) {
            return [];
        }

        $operators = [];
        foreach ($claims as $pageId => $rows) {
            $userIds = array_unique(array_column($rows, 'user_id'));
            if (count($userIds) === 1) {
                $operators[$pageId] = $userIds[0];
            }
        }

        return $operators;
    }

    /**
     * The wire shape of `page_context`.
     *
     * @return array{id: int, name: string, handle: string, url: string, label: string}
     */
    private static function pageContext(int $pageId, string $name, string $handle): array
    {
        return [
            'id'     => $pageId,
            'name'   => $name,
            'handle' => $handle,
            'url'    => CardUrlMap::frontendUrl('validator', $handle),
            'label'  => 'Operator of ' . $name,
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Group context hydration (Path A: emit verification metadata,
    // no server-side ranking change)
    // ──────────────────────────────────────────────────────────────────

    /**
     * For each feed item whose backing wp_post is associated with a
     * PeepSo group (via the `peepso_group_id` post-meta key PeepSo
     * writes when a status post is created inside a group), attach a
     * `group` block to the item:
     *
     *   group: {
     *     id: int,
     *     type: 'nft' | 'validator' | 'hall' | 'system' | 'user',
     *     verification: { kind: 'on_chain', label: 'On-Chain Verified' } | null,
     *     name?: string,   // group display name (post_title)
     *     link?: string    // /halls/{slug} (hall) or /communities/{slug} (else)
     *   }
     *
     * Items with no group association get no `group` field — absence is
     * the signal "this is not a group post." The frontend can render a
     * verified badge per item or sort/filter client-side.
     *
     * Attribution privacy gate (SECRET groups): `name` + `link` reveal
     * the group's IDENTITY, so they are emitted only when the viewer is
     * allowed to know the group exists — i.e. the group is not SECRET, OR
     * the viewer is an active member of it. A secret group a non-member
     * (or anonymous viewer) sees a syndicated post from still ships the
     * pre-existing `{id, type, verification}` (all opaque — id is a bare
     * int, type is a category), but never the name/link. `id`/`type` were
     * already on the wire, so this is byte-compatible for that case.
     *
     * Batched (§4): one `findManyByIds` for every group's name+slug, and,
     * for a signed-in viewer, one read of their status in all the page's
     * groups ({@see rememberGroupStatuses()}), which the engagement gates
     * below use too. No per-item queries; anon viewers issue neither the
     * membership read nor any secret name/link.
     *
     * Also attaches `permissions.can_interact` for a signed-in viewer:
     * {@see canInteract()}.
     *
     * Server-side ranking by verified status is intentionally not
     * applied here — the current ranking layer is recency-only and
     * adding a multiplier without telemetry is premature. See
     * docs/api-contract-v1.md changelog v1.5 (Path A note).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateGroupContexts(array $items, int $viewerId): array
    {
        if ($items === []) {
            return [];
        }

        // Read `peepso_group_id` from each item's backing wp_post — that is
        // the `external_id`, NOT the act_id parsed from the `feed_<act_id>` id
        // field. For a PeepSo activity, act_id (the activity-stream row) is not
        // wp_posts.ID; the post PeepSo writes the group meta onto is the one
        // `external_id` points at. Keying on act_id read meta off unrelated
        // low-numbered posts (almost always empty), so the group /
        // verification block was never attached on any feed surface — and the
        // comment-count gate that depends on that block silently showed gated
        // group posts' comment counts to non-members. Every other hydrator in
        // this file already keys on external_id. [audit H-B1]
        $postIdsByItem = [];
        foreach ($items as $i => $item) {
            $extId = is_int($item['external_id'] ?? null) ? $item['external_id'] : 0;
            if ($extId > 0) {
                $postIdsByItem[$i] = $extId;
            }
        }
        if ($postIdsByItem === []) {
            return $items;
        }

        update_meta_cache('post', array_values($postIdsByItem));

        $groupIdsByItem = [];
        $allGroupIds   = [];
        foreach ($postIdsByItem as $i => $postId) {
            $gid = (int) get_post_meta($postId, 'peepso_group_id', true);
            if ($gid > 0) {
                $groupIdsByItem[$i]    = $gid;
                $allGroupIds[$gid]     = true;
            }
        }

        // ⭐ RECORDED HERE, BEFORE THE LOOKUP AND BEFORE THE EARLY RETURNS.
        // Every later stage's leak gate reads this rather than the `group`
        // block, because the block is absent in precisely the cases that
        // need gating most — an unresolvable context, or a context read
        // that answered nothing at all.
        // {@see $groupIdsByItemIndex}, {@see unreadableGroupExternalIds()}.
        $this->groupIdsByItemIndex = $groupIdsByItem;

        if ($allGroupIds === []) {
            return $items;
        }

        $contexts = $this->groupContextResolver->forManyGroups(array_keys($allGroupIds));
        $this->rememberGroupStatuses($viewerId, array_keys($allGroupIds));

        // Before the early return: a page whose groups all lost their context
        // still tells the reader that they can't take part there.
        foreach ($groupIdsByItem as $i => $gid) {
            $entry = $viewerId > 0
                ? self::canInteract($contexts[$gid] ?? null, $this->groupStatus($viewerId, $gid))
                : null;
            if ($entry !== null) {
                $perms = is_array($items[$i]['permissions'] ?? null) ? $items[$i]['permissions'] : [];
                $perms['can_interact']    = $entry;
                $items[$i]['permissions'] = $perms;
            }
        }

        if ($contexts === []) {
            return $items;
        }

        // Name + slug for every group on the page — ONE batched read
        // (mirrors the findManyByIds pairing HolderGroupsEndpoint uses).
        $displays = PeepSoGroupRepository::findManyByIds(array_keys($allGroupIds));

        foreach ($groupIdsByItem as $i => $gid) {
            $ctx = $contexts[$gid] ?? null;
            if (!($ctx instanceof GroupContext)) {
                continue;
            }
            $display = $displays[$gid] ?? null;
            $name    = $display !== null ? (string) $display->post_title : '';
            $slug    = $display !== null ? (string) $display->post_name : '';
            // Only groupAttribution's SECRET branch asks this. Signed out,
            // no row and an unreadable status are all "not a member".
            $isMember = self::isReader($viewerId > 0 ? $this->groupStatus($viewerId, $gid) : null);

            $items[$i]['group'] = self::groupAttribution($ctx, $name, $slug, $isMember);
        }

        return $items;
    }

    /**
     * `permissions.can_interact` on a community's post: may this signed-in
     * reader react to it and comment on it?
     *
     * Allowed is the reaction routes' membership rule
     * ({@see GroupInteractionGate::checkPost()}): the community has a context
     * (it is published) and the reader is an active member. ⚠ A read-only
     * member is allowed here although the comment route refuses them; the
     * entry says who is outside, not who is muted. Suspension is not asked
     * either, that answer is the routes' own.
     *
     * `unlock_hint` is filled only when joining would change the answer: no
     * row, an invitation, or a row that only blocks invitations. It is null
     * for a waiting request, a ban, a status we don't know, a secret
     * community and one without a context.
     *
     * Null (no entry at all) when the status could not be read: "not
     * allowed" would tell a member to join. ⚠ A signed-out viewer gets no
     * entry either, so the shared hot page never carries one.
     *
     * @param string|null|false $status {@see groupStatus()}
     * @return array{allowed: bool, unlock_hint: string|null}|null
     */
    private static function canInteract(?GroupContext $ctx, string|null|false $status): ?array
    {
        if ($ctx === null) {
            return ['allowed' => false, 'unlock_hint' => null];
        }
        if ($status === false) {
            return null;
        }
        if (self::isReader($status)) {
            return ['allowed' => true, 'unlock_hint' => null];
        }

        $joiningHelps = $ctx->privacy !== PeepSoPrivacy::Secret
            && in_array($status, [null, PeepSoGroupRepository::PENDING_INVITE, 'block_invites'], true);

        return ['allowed' => false, 'unlock_hint' => $joiningHelps ? 'Join to comment and react.' : null];
    }

    /** May someone with this status read the community's posts? */
    private static function isReader(string|null|false $status): bool
    {
        return is_string($status) && in_array($status, CommentService::READ_ALLOWED_STATUSES, true);
    }

    /**
     * Compose one item's `group` attribution block — the PURE gate +
     * shape decision, extracted so the SECRET-group privacy rule is
     * unit-pinnable without a live PeepSo/WP (the surrounding batched
     * wiring in hydrateGroupContexts needs post-meta + membership reads).
     *
     * `{id, type, verification}` ship ALWAYS — those already shipped and
     * are opaque (bare int / category / public badge). `name` + `link`
     * are added ONLY when the viewer is allowed to know the group exists
     * AND a display row resolved:
     *
     *   allowed  ⇔  privacy !== Secret  OR  viewer is an active member
     *
     *   - secret + non-member (incl. anonymous, passed $viewerIsMember
     *     false) → NO name/link: the group's identity never leaks.
     *   - resolved-but-empty name/slug (deleted-group edge — the display
     *     row dropped out of findManyByIds) → NO name/link, defensively;
     *     never a broken `/communities/` link.
     *
     * Link composition routes through the single CardUrlMap::groupUrl
     * composer — hall → /halls/{slug}, else → /communities/{slug}.
     *
     * @return array<string, mixed>
     */
    private static function groupAttribution(
        GroupContext $ctx,
        string $name,
        string $slug,
        bool $viewerIsMember
    ): array {
        // Extracted to Support\GroupAttribution so the profile Blog tab can
        // compose the same block (§11 — a PRIVACY gate must have exactly one
        // definition, because two copies drift and only one of them gets
        // fixed). This method keeps the feed's call-site name and signature,
        // so the eight cases in FeedGroupAttributionTest pin the extracted
        // body through this seam, unchanged.
        return GroupAttribution::compose($ctx, $name, $slug, $viewerIsMember);
    }

    // ──────────────────────────────────────────────────────────────────
    // Body hydration for BCC-owned modules
    // ──────────────────────────────────────────────────────────────────

    /**
     * Post-process feed items: for BCC-owned post_kinds, replace the
     * empty `body` left by ActivityFeedService with kind-specific data
     * read from sidecar tables.
     *
     * Bulk-loads everything in one round-trip per kind — feed pages
     * cap at 50 items, so even worst-case the hydration adds ~3 small
     * queries (bcc_watch_batches, bcc_watch_meta, bcc_onchain_claims).
     *
     * ┌─── post_kind precedence rules (v1.5) ─────────────────────────┐
     * │                                                                │
     * │ The post_kind a FeedItem ships with is resolved in two layers:│
     * │                                                                │
     * │   1. **Module-default mapping.** FeedItemNormalizer looks up   │
     * │      `MODULE_TO_KIND[act_module_id]` to assign the base kind   │
     * │      from PeepSo's stored module ID (status=1, photo=4, etc.).│
     * │                                                                │
     * │   2. **Metadata semantic override.** This pass reads post_meta │
     * │      on the wp_post and may *promote* a base kind to a more   │
     * │      specific semantic kind when discriminating metadata is   │
     * │      present. Example: a status post (kind=1, base='status')  │
     * │      with `peepso_giphy` post_meta is promoted to 'gif'.      │
     * │                                                                │
     * │ **Metadata overrides take precedence over module defaults.**  │
     * │ This is the canonical rule — when future kinds (poll, mood,   │
     * │ celebration, scheduled-state overlays, etc.) need similar     │
     * │ semantic discrimination, they extend this layer rather than   │
     * │ inventing parallel pipelines or polluting MODULE_TO_KIND with │
     * │ meta-aware entries.                                            │
     * │                                                                │
     * │ The override happens BEFORE the bucket-and-bulk-load pass so  │
     * │ promoted items get their body hydrated under the correct kind.│
     * │                                                                │
     * └────────────────────────────────────────────────────────────────┘
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateBodies(array $items): array
    {
        if ($items === []) {
            return [];
        }

        // ActivityStreamWriter parks the BCC sidecar id on the backing
        // wp_post via post_meta — `act_external_id` itself points at
        // the wp_post for the actor/timestamp/JOIN. Resolve those back
        // to sidecar ids before bulk-loading bodies. One meta-cache
        // prime, then per-id reads hit the cache for free.
        $extIdsAll = [];
        foreach ($items as $item) {
            $extId = is_int($item['external_id'] ?? null) ? $item['external_id'] : 0;
            if ($extId > 0) {
                $extIdsAll[$extId] = true;
            }
        }
        if ($extIdsAll !== []) {
            // One batched wp_posts read primes the post object cache
            // for every get_post() the per-kind loaders below make
            // (PhotoBodyHydrator::resolvePhotoCaption for photo + gif
            // captions, BlogService::hydrateForPostId for blog bodies)
            // — on a cold page those were one SELECT per row. Term
            // cache stays cold (no term reads here); meta priming is
            // the separate call below.
            _prime_post_caches(array_keys($extIdsAll), false, false);
            update_meta_cache('post', array_keys($extIdsAll));
        }

        // ─── Layer-2: metadata semantic override ─────────────────────
        // GIF posts arrive here with kind='status' (PeepSo's giphy
        // plugin doesn't stamp a distinct module_id; status and GIF
        // share act_module_id=1). Promote them to kind='gif' when
        // the wp_post carries a `peepso_giphy` post_meta. The
        // GifRepository batch-reads via the now-warm meta cache.
        $statusExtIds = [];
        foreach ($items as $item) {
            $kind  = is_string($item['post_kind'] ?? null) ? $item['post_kind'] : '';
            $extId = is_int($item['external_id'] ?? null) ? $item['external_id'] : 0;
            if ($kind === 'status' && $extId > 0) {
                $statusExtIds[] = $extId;
            }
        }
        $gifUrlByExtId = $this->gifRepo->findByPostIds($statusExtIds);
        if ($gifUrlByExtId !== []) {
            foreach ($items as $i => $item) {
                $extId = is_int($item['external_id'] ?? null) ? $item['external_id'] : 0;
                if (isset($gifUrlByExtId[$extId])) {
                    $items[$i]['post_kind'] = 'gif';
                }
            }
        }

        // Bucket sidecar ids by kind for bulk-loading. Keep the
        // ext→sidecar map so we can stitch bodies back into items.
        $watchBatchExtToSid = [];
        $pageClaimExtToSid = [];
        $reviewExtToSid    = [];
        // Photo posts use the wp_post.ID directly as the lookup key
        // (no sidecar — the photo lives in peepso_photos keyed by
        // pho_post_id = wp_post.ID). Collect external_ids only.
        $photoExtIds = [];
        // GIF posts (post-promotion above) — body comes from the
        // gifUrlByExtId map already in hand; we don't need a second
        // bucket pass, just track the ext_ids that need a body shape.
        $gifExtIds = [];
        // §D6 blog excerpts — like photos, the wp_post IS the body
        // source-of-truth (post_title/post_excerpt/post_content plus
        // sidecar post_meta). No separate sidecar table. Collect
        // external_ids and delegate to BlogService.
        $blogExtIds = [];
        foreach ($items as $item) {
            $kind  = is_string($item['post_kind'] ?? null) ? $item['post_kind'] : '';
            $extId = is_int($item['external_id'] ?? null) ? $item['external_id'] : 0;
            if ($extId <= 0) {
                continue;
            }
            if ($kind === 'photo') {
                $photoExtIds[$extId] = true;
                continue;
            }
            if ($kind === 'gif') {
                $gifExtIds[$extId] = true;
                continue;
            }
            if ($kind === 'blog_excerpt') {
                $blogExtIds[$extId] = true;
                continue;
            }
            $sid = (int) get_post_meta($extId, '_bcc_activity_sidecar_id', true);
            if ($sid <= 0) {
                continue;
            }
            if ($kind === 'watch_batch') {
                $watchBatchExtToSid[$extId] = $sid;
            } elseif ($kind === 'page_claim') {
                $pageClaimExtToSid[$extId] = $sid;
            } elseif ($kind === 'review') {
                $reviewExtToSid[$extId] = $sid;
            }
        }

        $watchBatchBodies = $this->watchBatchBodyHydrator->loadWatchBatchBodies(array_values(array_unique($watchBatchExtToSid)));
        $pageClaimBodies = $this->pageClaimBodyHydrator->loadPageClaimBodies(array_values(array_unique($pageClaimExtToSid)));
        $reviewBodies    = $this->reviewBodyHydrator->loadReviewBodies(array_values(array_unique($reviewExtToSid)));
        $photoBodies     = $this->photoBodyHydrator->loadPhotoBodies(array_keys($photoExtIds));
        $gifBodies       = $this->gifBodyHydrator->loadGifBodies(array_keys($gifExtIds), $gifUrlByExtId);
        $blogBodies      = $this->loadBlogBodies(array_keys($blogExtIds));

        $hydrated = [];
        foreach ($items as $item) {
            $kind  = is_string($item['post_kind'] ?? null) ? $item['post_kind'] : '';
            $extId = is_int($item['external_id'] ?? null) ? $item['external_id'] : 0;

            if ($kind === 'watch_batch' && isset($watchBatchExtToSid[$extId], $watchBatchBodies[$watchBatchExtToSid[$extId]])) {
                $item['body'] = $watchBatchBodies[$watchBatchExtToSid[$extId]];
            } elseif ($kind === 'page_claim' && isset($pageClaimExtToSid[$extId], $pageClaimBodies[$pageClaimExtToSid[$extId]])) {
                $item['body'] = $pageClaimBodies[$pageClaimExtToSid[$extId]];
            } elseif ($kind === 'page_claim' && isset($pageClaimExtToSid[$extId])) {
                // F-89: the claim resolved but is no longer verified (revoked,
                // or gone — findManyByIds returns verified rows only). Drop the
                // item rather than keep announcing "Claimed this page". Read
                // time, like F-88's reviews, so a re-claim brings it back.
                continue;
            } elseif ($kind === 'review' && isset($reviewExtToSid[$extId], $reviewBodies[$reviewExtToSid[$extId]])) {
                $item['body'] = $reviewBodies[$reviewExtToSid[$extId]];
            } elseif ($kind === 'review' && isset($reviewExtToSid[$extId])) {
                // F-88: the review's vote resolved but is no longer active —
                // retracted, removed by dispute or removed by moderation
                // (findManyActiveByIds returns active rows only). Drop the
                // item rather than render a removed review with an empty
                // body. Read-time, so it covers every removal path and
                // reverses itself if the vote is restored or re-cast.
                continue;
            } elseif ($kind === 'photo' && isset($photoBodies[$extId])) {
                $item['body'] = $photoBodies[$extId];
            } elseif ($kind === 'gif' && isset($gifBodies[$extId])) {
                $item['body'] = $gifBodies[$extId];
            } elseif ($kind === 'blog_excerpt' && isset($blogBodies[$extId])) {
                $item['body'] = $blogBodies[$extId];
            } elseif ($kind === AnnouncementPageAccess::POST_KIND) {
                $notice = self::announcementPost($item);
                if ($notice === null || !self::noticeIsPublic($notice)) {
                    // Archived, or hidden by a moderator: that takes the card
                    // away. Where it couldn't, the card doesn't show the text
                    // either. Dropped at read time, like F-88 and F-89.
                    continue;
                }
                // The wp_post is the source, so an edit shows on the card
                // without moving it. Post and meta are in the cache already.
                $item['body'] = AnnouncementViewService::feedBody($notice);
            }
            $hydrated[] = $item;
        }

        // §3.3.12 — Layer-3: mentions[] overlay.
        //
        // Apply AFTER body stitching so we have the final raw text in
        // hand (status bodies arrive pre-hydrated with `text`; photo /
        // gif bodies just got their `caption` filled). One batched
        // overlay across the whole page primes the user-meta cache
        // once; per-row resolution is then in-memory.
        //
        // Range offsets reference the text as sent (§3.3.12 invariant).
        // It is the stored text, except that a mention of a member whose
        // account is gone reads "Deleted member".
        return $this->applyMentionOverlay($hydrated);
    }

    /** Published, not archived and not hidden by a moderator. */
    private static function noticeIsPublic(\WP_Post $notice): bool
    {
        return $notice->post_status === 'publish'
            && (string) get_post_meta($notice->ID, AnnouncementVisibility::META_ARCHIVED_AT, true) === ''
            && (string) get_post_meta($notice->ID, AnnouncementVisibility::META_MODERATION_HIDDEN_AT, true) === '';
    }

    /**
     * Append `mentions: Mention[]` to every status / photo / gif body,
     * keyed off the raw text/caption field. Bodies that have no
     * mention tokens get `mentions: []` for shape stability — clients
     * can blindly read `body.mentions` without checking `kind`.
     *
     * Other post_kinds (review, watch_batch, page_claim, signal,
     * project_drop, nft_drop, blog_excerpt, dispute_signed) do NOT
     * carry mentions in V1d. Their bodies are unchanged.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function applyMentionOverlay(array $items): array
    {
        if ($items === []) {
            return [];
        }

        // Bucket text by pseudo-key (the index in $items) — we don't
        // need post-id-keyed batching here because each item's body
        // text is independent. The overlay's batched user-resolution
        // is what saves work; per-content extraction is cheap.
        $contentByKey = [];
        foreach ($items as $i => $item) {
            $kind = is_string($item['post_kind'] ?? null) ? $item['post_kind'] : '';
            if ($kind !== 'status' && $kind !== 'photo' && $kind !== 'gif') {
                continue;
            }
            $body = is_array($item['body'] ?? null) ? $item['body'] : [];
            $text = self::resolveMentionableText($kind, $body);
            if ($text !== '') {
                $contentByKey[$i] = $text;
            }
        }

        $shownByKey = $this->mentionOverlay->forTexts($contentByKey);

        $out = [];
        foreach ($items as $i => $item) {
            $kind = is_string($item['post_kind'] ?? null) ? $item['post_kind'] : '';
            if ($kind === 'status' || $kind === 'photo' || $kind === 'gif') {
                $body = is_array($item['body'] ?? null) ? $item['body'] : [];
                if (isset($shownByKey[$i])) {
                    $body[$kind === 'status' ? 'text' : 'caption'] = $shownByKey[$i]['text'];
                }
                $body['mentions'] = $shownByKey[$i]['mentions'] ?? [];
                $item['body'] = $body;
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * Pull the mentionable raw text out of a body for overlay
     * extraction. Status posts use `text`; photo + gif use `caption`
     * (which can be null on photo-only / GIF-only posts — coerce to
     * '' so the overlay extractor short-circuits).
     *
     * @param array<string, mixed> $body
     */
    private static function resolveMentionableText(string $kind, array $body): string
    {
        if ($kind === 'status') {
            return is_string($body['text'] ?? null) ? $body['text'] : '';
        }
        // photo + gif both use `caption`, which is `string|null`.
        $caption = $body['caption'] ?? null;
        return is_string($caption) ? $caption : '';
    }

    /**
     * §D6 blog body hydration for the Floor context.
     *
     * The wp_post is the source-of-truth (post_title, post_excerpt,
     * post_content) plus the post-meta + chain-tag sidecars
     * (`_bcc_blog_category`, `_bcc_blog_tags`, `_bcc_blog_disclosure`,
     * `_thumbnail_id`, and the `bcc_blog_chain_tags` join).
     *
     * `BlogService::hydrateForPostId` carries the full body shape;
     * here we pass `$includeFullText = false` so the Floor payload
     * stays small (Floor renders excerpt + chips + title only; the
     * full body lives on the blog tab). The chain-tag join is batched:
     * one BlogChainTagRepository::findByPostIds read (via the prefetch
     * memo) covers the whole page, so the per-row hydrateForPostId
     * calls resolve tags in memory; wp_post reads hit the object cache
     * primed in hydrateBodies. ChainRepository::getById inside is
     * already cache-backed.
     *
     * @param list<int> $postIds
     * @return array<int, array<string, mixed>>
     */
    private function loadBlogBodies(array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }
        // Warm the chain-tag memo for the whole page up front — kills
        // the per-row bcc_blog_chain_tags SELECTs on a cold page.
        $this->blogService->prefetchChainTags($postIds);
        // Covers: BlogService resolves each cover via
        // get_the_post_thumbnail_url(), which loads the attachment
        // post AND its _wp_attachment_metadata per row. The blog
        // posts' own meta is already warm (hydrateBodies primed it),
        // so collecting _thumbnail_id here is free; one batched prime
        // (with meta — the size lookup needs it) turns the per-cover
        // attachment reads into cache hits.
        $thumbIds = [];
        foreach ($postIds as $postId) {
            $thumbId = (int) get_post_thumbnail_id($postId);
            if ($thumbId > 0) {
                $thumbIds[] = $thumbId;
            }
        }
        if ($thumbIds !== []) {
            _prime_post_caches(array_values(array_unique($thumbIds)), false, true);
        }
        /** @var array<int, array<string, mixed>> $out */
        $out = [];
        foreach ($postIds as $postId) {
            $out[$postId] = $this->blogService->hydrateForPostId($postId, false);
        }
        return $out;
    }

    // ──────────────────────────────────────────────────────────────────
    // Author badge hydration (§N8 — post-claim OPERATOR chip)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Post-process feed items to flip `author.is_operator = true` on
     * any author who holds a verified operator/creator claim. Single
     * GROUP BY query across all distinct author ids on the page —
     * scales linearly with authors-per-page (capped at 50), not events.
     *
     * The badge is identity-level (not per-post): once you're an
     * operator anywhere, every post you author surfaces with the
     * OPERATOR chip. This matches the §N8 narrative ("operator badge
     * on every post you write here") for the simplest V1 ship — a
     * per-post variant ("posted as the entity, not as the human")
     * needs the §D3 identity-toggle work first.
     *
     * An author who switched "Pages you run" off gets no mark, and so no
     * page label either (hydratePageContexts()). The same for every reader,
     * the author included, because the hot list is stored once for all. A
     * switch that can't be read counts as off. One more read, only when
     * somebody on the page is an operator.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateAuthorBadges(array $items): array
    {
        if ($items === []) {
            return [];
        }

        // Collect distinct author ids.
        $authorIds = [];
        foreach ($items as $item) {
            $author = is_array($item['author'] ?? null) ? $item['author'] : [];
            $uid    = is_int($author['id'] ?? null) ? $author['id'] : 0;
            if ($uid > 0) {
                $authorIds[$uid] = true;
            }
        }
        if ($authorIds === []) {
            return $items;
        }

        $operatorSet = ClaimRepository::getOperatorUserIdSet(array_keys($authorIds));
        if ($operatorSet === []) {
            return $items;
        }
        $off = ProfileSectionVisibility::switchedOffAmongOrUnknown(
            ProfileSectionVisibility::SECTION_OPERATOR,
            array_keys($operatorSet)
        );
        if ($off === null) {
            return $items;
        }
        $operatorSet = array_diff_key($operatorSet, array_flip($off));

        $hydrated = [];
        foreach ($items as $item) {
            $author = is_array($item['author'] ?? null) ? $item['author'] : [];
            $uid    = is_int($author['id'] ?? null) ? $author['id'] : 0;
            if ($uid > 0 && isset($operatorSet[$uid])) {
                $author['is_operator'] = true;
                $item['author'] = $author;
            }
            $hydrated[] = $item;
        }
        return $hydrated;
    }

    // ──────────────────────────────────────────────────────────────────
    // Author rank-chip hydration (Sprint 1 Identity Grammar cohesion)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Overlay rank-chip fields on every author block: reputation_tier,
     * reputation_tier_label, rank_label, and the
     * honest tier-derived is_in_good_standing. The rank_label comes from
     * the batched member-state map (nullable — New Members carry no rank
     * chip); reputation_tier_label is the honest member trust chip.
     * Server-resolved per §A2 so the frontend's AuthorBadge never
     * derives a tier label client-side.
     *
     * This bcc-trust layer is where the chip fields appear — bcc-core's
     * ActivityFeedService::hydrateAuthors emits reputation_tier:null /
     * rank_label:null / is_in_good_standing:true SENTINELS (it can't see
     * the trust read model) and this hydrator overwrites them with real
     * values. The is_in_good_standing sentinel is a shape-stable `true`;
     * left unoverwritten it falsely stamps "good standing" on sub-neutral
     * authors that slip past the reputation shadow-limit (e.g. a low-trust
     * holder inside an NFT group feed, where getGroupFeed drops the
     * caution/risky exclusion). Same pattern as `hydrateAuthorBadges`
     * (operator chip) — bcc-trust is the only place that knows trust state.
     *
     * Bounded: one batched query inside AuthorBadgeResolver
     * (ReputationRepository::getTiersForUsers) regardless of items
     * count; feed page cap is 50, comment drawer cap is 50.
     *
     * NOTE: ActivityFeedService emits `author.id` (the user id) — this
     * hydrator reads from `id` to match what's actually on the wire.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateAuthorRanks(array $items): array
    {
        if ($items === []) {
            return [];
        }

        // Collect distinct positive author ids from the payload's
        // emitted `author.id` field.
        $authorIds = [];
        foreach ($items as $item) {
            $author = is_array($item['author'] ?? null) ? $item['author'] : [];
            $uid    = is_int($author['id'] ?? null) ? $author['id'] : 0;
            if ($uid > 0) {
                $authorIds[$uid] = true;
            }
        }
        if ($authorIds === []) {
            return $items;
        }

        $badgeMap = $this->authorBadgeResolver->resolveForUsers(array_keys($authorIds));

        $hydrated = [];
        foreach ($items as $item) {
            $author = is_array($item['author'] ?? null) ? $item['author'] : [];
            $uid    = is_int($author['id'] ?? null) ? $author['id'] : 0;
            if ($uid > 0 && isset($badgeMap[$uid])) {
                $item['author'] = self::applyAuthorRankBadge($author, $badgeMap[$uid]);
            }
            $hydrated[] = $item;
        }
        return $hydrated;
    }

    /**
     * Apply resolved rank-chip fields onto an author block — including the
     * honest, tier-derived `is_in_good_standing`. Pure (no DB) so the
     * badge→author mapping is unit-pinnable.
     *
     * The good-standing value overwrites bcc-core's shape-stable `true`
     * sentinel with the real §E1 value. Reuses the canonical predicate
     * (UserViewService::isInGoodStanding — tier-alone, single source of
     * truth); do NOT inline the good-standing tier list here.
     *
     * @param array<string, mixed> $author
     * @param array{reputation_tier: string, reputation_tier_label: string, rank_label: string|null, member_state: string} $badge
     * @return array<string, mixed>
     */
    private static function applyAuthorRankBadge(array $author, array $badge): array
    {
        $author['reputation_tier']       = $badge['reputation_tier'];
        $author['reputation_tier_label'] = $badge['reputation_tier_label'];
        // The profile hero's 0–100 score, e.g. "TRUSTED 72" (v1.NEXT).
        if (isset($badge['trust_score'])) {
            $author['trust_score'] = (int) $badge['trust_score'];
        }

        $author['rank_label']            = $badge['rank_label'];
        $author['member_state']          = $badge['member_state'];
        $author['is_in_good_standing']   = UserViewService::isInGoodStanding($badge['reputation_tier']);
        return $author;
    }

    /**
     * Overlay the viewer's per-author vouch state + can-vouch permission onto
     * each item's `author` block — the data behind the feed-byline Vouch
     * toggle (vouch is author credibility, not a post reaction).
     *
     * Batched in one bounded IN-list read across the page's distinct authors
     * (§4 no-N+1), via AttestationService::getViewerVouchStateForAuthors.
     * Anon viewers get an empty state map → the fields are simply not emitted,
     * keeping the anon payload byte-identical to the pre-vouch shape.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateAuthorVouch(array $items, int $viewerId): array
    {
        if ($items === [] || $viewerId <= 0) {
            return $items;
        }

        $authorIds = [];
        foreach ($items as $item) {
            $author = is_array($item['author'] ?? null) ? $item['author'] : [];
            $uid    = is_int($author['id'] ?? null) ? $author['id'] : 0;
            if ($uid > 0) {
                $authorIds[$uid] = true;
            }
        }
        if ($authorIds === []) {
            return $items;
        }

        $vouchState = $this->attestationService->getViewerVouchStateForAuthors(
            $viewerId,
            array_keys($authorIds)
        );
        if ($vouchState === []) {
            return $items;
        }

        $hydrated = [];
        foreach ($items as $item) {
            $author = is_array($item['author'] ?? null) ? $item['author'] : [];
            $uid    = is_int($author['id'] ?? null) ? $author['id'] : 0;
            if ($uid > 0 && isset($vouchState[$uid])) {
                $author['viewer_attestation'] = $vouchState[$uid]['viewer_attestation'];
                $author['can_vouch']          = $vouchState[$uid]['can_vouch'];
                $item['author'] = $author;
            }
            $hydrated[] = $item;
        }
        return $hydrated;
    }

    // ──────────────────────────────────────────────────────────────────
    // Social-proof reactor hydration (Sprint 1 — stacked-avatar rail)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Attach up to 3 most-recent unique reactors to each item's
     * `social_proof` block as `recent_reactors[]`. Drives the stacked
     * <Avatar size="xs" /> faces on ReactionRail (replaces the
     * text-only "X and 3 others reacted" headline as primary signal).
     *
     * One batched query (PeepSoReactionRepository::
     * recentReactorIdsByActIds) using ROW_NUMBER() OVER PARTITION
     * to bound the row count at `count(actIds) × 3` — capped at
     * 50 × 3 = 150 rows per feed page. Per §4 (bounded queries) the
     * LIMIT is implicit in the partitioning function.
     *
     * Hydrates identity (handle/display_name/avatar_url) via
     * get_users batched call + get_user_meta for the bcc_handle.
     *
     * Defensive posture: an act with no reactions stays without a
     * `recent_reactors` field — absence signals "no reactors yet" to
     * the frontend, which gracefully falls back to the headline (or
     * to nothing when headline is also absent). Items that already
     * carry a `social_proof.headline` get `recent_reactors` merged in.
     * Items with no social_proof at all get `social_proof: {
     * headline: null, recent_reactors: [...] }` constructed.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateSocialProofReactors(array $items, int $viewerId): array
    {
        if ($items === []) {
            return [];
        }

        // Extract act_ids the same way hydrateReactions does — from
        // the normalized 'feed_<actId>' id field.
        $actByItem = self::actIdsByItemIndex($items);
        $actIds    = array_values($actByItem);
        if ($actIds === []) {
            return $items;
        }

        $reactorsByAct = $this->reactionRepo->recentReactorIdsByActIds($actIds, 3);
        if ($reactorsByAct === []) {
            return $items;
        }

        // Collect all distinct reactor user_ids across the page so we
        // can batch the identity lookup. Cap is 50 acts × 3 = 150
        // reactors max — well under any get_users practical limit.
        $userIdSet = [];
        foreach ($reactorsByAct as $uids) {
            foreach ($uids as $uid) {
                if ($uid > 0) {
                    $userIdSet[$uid] = true;
                }
            }
        }
        if ($userIdSet === []) {
            return $items;
        }
        $reactorUserIds = array_keys($userIdSet);

        // ⚠ F-90: faces never show a SUSPENDED member, or one the viewer has
        // blocked or is blocked by (both directions, as the feed's author
        // filter does). Either read failing drops EVERY face on the page:
        // faces are decoration, so showing none is the safe answer, and the
        // headline count is unaffected.
        $excluded = self::excludedReactorIds($reactorUserIds, $viewerId);
        if ($excluded === null) {
            return $items;
        }
        if ($excluded !== []) {
            $reactorUserIds = array_values(array_diff($reactorUserIds, array_keys($excluded)));
            foreach ($reactorsByAct as $actId => $uids) {
                $reactorsByAct[$actId] = array_values(array_filter(
                    $uids,
                    static fn (int $uid): bool => !isset($excluded[$uid])
                ));
            }
            if ($reactorUserIds === []) {
                return $items;
            }
        }

        $identityByUser = self::hydrateReactorIdentities($reactorUserIds);

        $hydrated = [];
        foreach ($items as $idx => $item) {
            $actId = $actByItem[$idx] ?? 0;
            $uids  = $actId > 0 ? ($reactorsByAct[$actId] ?? []) : [];
            if ($uids === []) {
                $hydrated[] = $item;
                continue;
            }

            $reactors = [];
            foreach ($uids as $uid) {
                $row = $identityByUser[$uid] ?? null;
                if ($row === null) {
                    continue;
                }
                $reactors[] = $row;
            }
            if ($reactors === []) {
                $hydrated[] = $item;
                continue;
            }

            $existing = is_array($item['social_proof'] ?? null) ? $item['social_proof'] : null;
            if ($existing === null) {
                $item['social_proof'] = [
                    'headline'        => null,
                    'recent_reactors' => $reactors,
                ];
            } else {
                $existing['recent_reactors'] = $reactors;
                $item['social_proof'] = $existing;
            }

            $hydrated[] = $item;
        }
        return $hydrated;
    }

    /** Same probe size as FeedRankingService's author block filter. */
    private const REACTOR_BLOCK_PROBE_CHUNK = 100;

    /**
     * Reactors to leave off the faces (F-90): suspended members, and for a
     * signed-in viewer anyone they have blocked or who blocked them. NULL
     * means a read FAILED and nothing can be trusted, so the caller drops
     * every face. A failed block read is never cached (PeepSoBlockRepository
     * reports null instead, the F-99 rule).
     *
     * @param list<int> $reactorIds
     * @return array<int, true>|null
     */
    private static function excludedReactorIds(array $reactorIds, int $viewerId): ?array
    {
        $excluded = [];

        $suspended = \BCC\Trust\Core\Plugin::instance()->userInfoRepository()->suspendedAmongOrUnknown($reactorIds);
        if ($suspended === null) {
            return null;
        }
        foreach ($suspended as $id) {
            $excluded[$id] = true;
        }

        if ($viewerId > 0) {
            foreach (array_chunk($reactorIds, self::REACTOR_BLOCK_PROBE_CHUNK) as $chunk) {
                $blocked = \BCC\Core\Repositories\PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($viewerId, $chunk);
                if ($blocked === null) {
                    return null;
                }
                foreach ($blocked as $id => $_) {
                    $excluded[(int) $id] = true;
                }
            }
        }

        return $excluded;
    }

    /**
     * Batch-hydrate reactor identity (handle/display_name/avatar_url)
     * from a list of user_ids. Single get_users() roundtrip + one
     * meta-cache prime; per-user get_user_meta reads hit memory after
     * the prime fires.
     *
     * Each returned row matches the §2.2 SocialProof reactor shape
     * the frontend's FeedSocialProofReactor type encodes.
     *
     * @param list<int> $userIds
     * @return array<int, array{handle: string, display_name: string, avatar_url: string}>
     */
    private static function hydrateReactorIdentities(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $users = get_users([
            'include' => $userIds,
            'fields'  => ['ID', 'display_name', 'user_login'],
            'number'  => count($userIds),
        ]);

        // Prime the user_meta cache for bcc_handle reads — one query
        // instead of one per user. visibleName()'s real_name_hidden reads
        // its own guarded copy (bcc-core UserMetaRepository), primed the same way.
        $reactorIds = array_values(array_map(static fn ($u) => (int) $u->ID, $users));
        update_meta_cache('user', $reactorIds);
        \BCC\Trust\Core\Support\PrivacySettings::prime($reactorIds);

        $out = [];
        foreach ($users as $u) {
            $id = (int) $u->ID;
            if ($id <= 0) {
                continue;
            }
            $handle      = \BCC\Trust\Core\Support\PublicIdentity::handle($id, get_user_meta($id, 'bcc_handle', true));
            $displayName = \BCC\Trust\Core\Support\PublicIdentity::visibleName($id, $u->display_name, $u->user_login, $handle);

            // Cached, shared seam (§11). get_avatar_url() here runs through
            // PeepSo's get_avatar_url filter, which constructs a PeepSoUser
            // and calls get_avatar() — the same per-user peepso_users SELECT
            // + usr_avatar_custom write the member-card path already routes
            // through bcc-core PeepSoMediaCache. filter_avatar resolves
            // get_avatar() ('full'), identical to what avatarUrl() returns,
            // so this is a behavior-preserving swap that also aligns the feed
            // with the "resolve PeepSo directly" convention CardViewService
            // documents.
            $avatarUrl = \BCC\Core\PeepSo\PeepSoMediaCache::avatarUrl($id);

            $out[$id] = [
                'handle'       => $handle,
                'display_name' => $displayName,
                'avatar_url'   => $avatarUrl,
            ];
        }
        return $out;
    }

    // ──────────────────────────────────────────────────────────────────
    // Reaction hydration (§D5)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Post-process feed items to attach the §2.11 `reactions` block.
     * Grammar-aware (v1.5): every item's reactions block carries a
     * `kind_grammar` discriminator and a counts dict zero-filled for
     * the kinds that grammar exposes. The grammar comes from the
     * item's post_kind via ReactionGrammarMap.
     *
     * One batched count query + (when viewerId>0) one batched
     * viewer-state query covers the entire page, regardless of how
     * many distinct grammars are present — peepso_reactions stores
     * every kind in one table, so we read all reaction-type IDs at
     * once and group by grammar in PHP.
     *
     * Output shape per item (api-contract-v1.md §2.11):
     *   reactions: {
     *     kind_grammar: 'trust' | 'social' | 'tribal',
     *     counts: { <kind>: int, ... }      // keys depend on grammar
     *     viewer_reaction: <kind> | null,   // belongs to grammar
     *     heat_stage: int,                  // 1-5, Stoke aggregate — additive, not grammar-gated
     *     viewer_has_stoked: bool,          // Stoke personal axis — additive
     *     stoke_count: int                  // Stoke public total — additive
     *   }
     * heat_stage/viewer_has_stoked/stoke_count are Stoke's fields —
     * purely additive on top of the legacy trio above (the rail stopped
     * rendering kind_grammar/counts/viewer_reaction, it didn't remove
     * them from the wire contract).
     *
     * Beside `reactions`, on the item itself: `helpful_count` and
     * `viewer_has_marked` (the "Mark helpful" pair, one more grouped read for
     * the page). Left out when that read failed and on a kind that takes no
     * reactions.
     *
     * Defensive posture matches LivingService: when reaction kinds
     * can't be resolved (fresh install before ReactionSeeder runs;
     * PeepSo defaults missing on a non-English locale), the id→kind
     * map is partial or empty and items end up with the grammar's
     * zero-filled counts + null viewer_reaction. Reactions are
     * supplementary chrome — they MUST NOT block the page from
     * rendering.
     *
     * Cross-grammar viewer_reaction guard: if a viewer reacted with
     * a kind that doesn't belong to the post's grammar (only possible
     * via a stale cached reaction or a direct DB write), that reaction
     * is ignored — viewer_reaction comes back null. The rail then
     * shows them as "not yet reacted" rather than rendering a kind
     * that has no rail entry. The endpoint enforces grammar-correct
     * writes going forward.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateReactions(array $items, int $viewerId): array
    {
        if ($items === []) {
            return [];
        }

        // Build the type_id → kind map once across BCC-seeded + PeepSo
        // defaults. Empty (or partial) when not all kinds are
        // resolvable; the loop below leaves missing-kind counts at 0.
        $idToKind = ReactionGrammarRegistry::idToKindMap();

        // Extract act_ids from each item's normalized 'feed_<actId>' id.
        // (act_id, not external_id — external_id is module-specific.)
        $actById = self::actIdsByItemIndex($items);
        $actIds  = array_values($actById);

        if ($actIds === []) {
            return $items;
        }

        // Even when $idToKind is empty (unseeded install), we still
        // overwrite each item's reactions with the grammar-correct
        // zero shape — leaving the contract-correct kind_grammar
        // discriminator on every item is more important than skipping
        // a no-op count loop.
        $countsByAct = $idToKind === []
            ? []
            : $this->reactionRepo->countsByActIds($actIds);
        $viewerByAct = ($viewerId > 0 && $idToKind !== [])
            ? $this->reactionRepo->viewerReactionsByActIds($viewerId, $actIds)
            : [];

        // Stoke (additive — see schema-stokes.php for why this is its
        // own table rather than a peepso_reactions kind). heat_stage and
        // stoke_count are public; viewer_has_stoked only needs a query
        // for authed viewers.
        $heatByAct  = $this->stokeRepo->heatByActIds($actIds);
        $countByAct = $this->stokeRepo->countsByActIds($actIds);
        $viewerStokedAct = $viewerId > 0
            ? $this->stokeRepo->viewerStokedActIds($viewerId, $actIds)
            : [];

        $helpfulByAct = \BCC\Trust\Core\Plugin::instance()->helpfulMarkRepository()->statesByActIds($actIds, $viewerId) ?? [];

        $hydrated = [];
        foreach ($items as $idx => $item) {
            $actId = $actById[$idx] ?? 0;
            if ($actId <= 0) {
                $hydrated[] = $item;
                continue;
            }

            $postKind = is_string($item['post_kind'] ?? null) ? $item['post_kind'] : 'status';
            $grammar  = ReactionGrammarMap::grammarFor($postKind);
            $counts   = ReactionGrammarMap::emptyCountsFor($grammar);

            foreach ($countsByAct[$actId] ?? [] as $typeId => $count) {
                $kind = $idToKind[$typeId] ?? null;
                if ($kind !== null && array_key_exists($kind, $counts)) {
                    $counts[$kind] = $count;
                }
            }

            $viewerKind = null;
            $viewerType = $viewerByAct[$actId] ?? 0;
            if ($viewerType > 0) {
                $candidate = $idToKind[$viewerType] ?? null;
                if ($candidate !== null
                    && ReactionGrammarMap::kindBelongsToGrammar($candidate, $grammar)
                ) {
                    $viewerKind = $candidate;
                }
            }

            $reactions = [
                'kind_grammar'       => $grammar,
                // ⚠ Through the boundary: an EMPTY dict must serialize as
                // `{}`, not `[]`. PHP encodes an empty array as a JSON
                // ARRAY, which would make the no-reactions kind ship a
                // different TYPE for `counts` than every other grammar.
                'counts'             => ReactionGrammarMap::countsForWire($counts),
                'viewer_reaction'    => $viewerKind,
            ];

            // A kind that takes no reactions gets NO Stoke fields at all
            // (contract §4.32.15). Omitted, not zeroed: `heat_stage => 1`
            // is a REAL (if cold) heat signal and a consumer renders a lit
            // affordance from it, while `stoke_count => 0` still says a
            // stoke surface exists. The grammar already empties `counts`;
            // these three are the fields the grammar does not reach.
            //
            // ⚠ Omission alone does NOT remove the rendered control — the
            // consuming client falls back to an ash flame when they are
            // absent, by design. Suppression there is a separate change;
            // this is the half that stops the server CLAIMING a stoke
            // surface exists, and is what makes a client that honours the
            // contract correct rather than merely lucky.
            if (!NoReactionsGate::kindTakesNoReactions($postKind)) {
                $reactions['heat_stage']        = $heatByAct[$actId] ?? 1;
                $reactions['viewer_has_stoked'] = $viewerStokedAct[$actId] ?? false;
                $reactions['stoke_count']       = $countByAct[$actId] ?? 0;

                // No entry = the read failed: left out, never "0".
                if (isset($helpfulByAct[$actId])) {
                    $item['helpful_count']     = $helpfulByAct[$actId]['helpful_count'];
                    $item['viewer_has_marked'] = $helpfulByAct[$actId]['viewer_has_marked'];
                }
            }

            $item['reactions'] = $reactions;
            $hydrated[] = $item;
        }
        return $hydrated;
    }

    // ──────────────────────────────────────────────────────────────────
    // Viewer-permission hydration (§K1 Phase B — Report affordance)
    // ──────────────────────────────────────────────────────────────────

    /**
     * §K1 Phase B — set `permissions.can_report.allowed` per item based
     * on viewer identity. Reporting is allowed for any authed viewer
     * who isn't the post's author. Anonymous + self-authored posts
     * stay at `allowed: false` (the default).
     *
     * Also sets `permissions.can_delete.allowed` — true for the post's
     * own author, or any site admin (`manage_options`). This is UX
     * sugar only, same posture as can_report: it drives whether the
     * frontend shows the Delete menu item, never the actual gate —
     * PostsService::deletePost re-checks ownership/admin server-side on
     * the call itself regardless of what this says.
     *
     * Also sets `permissions.can_view_analytics.allowed` (F-324) — true
     * for the post's own author ONLY, by the same predicate
     * `GET /me/posts/:id/analytics` enforces
     * ({@see PostAnalyticsService::isOwner()}). No administrator bypass,
     * and no unlock hint. The client shows the stats panel on it, and must
     * never learn the answer by firing the request and reading a 404.
     * ⚠ On the shared, anonymously hydrated /feed/hot payload this is
     * `false` for every reader, exactly as can_report and can_delete are
     * there; the panel lives on the post's own page, which is per viewer.
     *
     * Every entry keeps the post-local 2-key shape `{allowed, unlock_hint}`
     * (contract §3.3, decided 2026-11-24): no `reason_code`, so the map
     * stays homogeneous.
     *
     * Server-side validation in ContentReportService/PostsService is
     * the source of truth — this just drives frontend affordance
     * visibility per §A2.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function hydrateViewerPermissions(array $items, int $viewerId): array
    {
        if ($items === []) {
            return [];
        }
        $isAdmin = current_user_can('manage_options');
        $hydrated = [];
        foreach ($items as $item) {
            $author     = is_array($item['author'] ?? null) ? $item['author'] : [];
            $authorId   = is_int($author['id'] ?? null) ? $author['id'] : 0;
            $canReport  = $viewerId > 0 && $authorId > 0 && $authorId !== $viewerId;
            $canDelete  = $viewerId > 0 && $authorId > 0 && ($authorId === $viewerId || $isAdmin);
            // F-324: the analytics route's own owner rule, not a copy of it.
            $canViewAnalytics = PostAnalyticsService::isOwner($authorId, $viewerId);

            $perms = is_array($item['permissions'] ?? null) ? $item['permissions'] : [];
            $perms['can_report'] = [
                'allowed'     => $canReport,
                'unlock_hint' => $canReport ? null : ($viewerId > 0 ? null : 'Sign in to report.'),
            ];
            $perms['can_delete'] = [
                'allowed'     => $canDelete,
                'unlock_hint' => null,
            ];
            // No hint for anyone, anonymous included: signing in would not
            // unlock another member's stats.
            $perms['can_view_analytics'] = [
                'allowed'     => $canViewAnalytics,
                'unlock_hint' => null,
            ];
            $item['permissions'] = $perms;
            $hydrated[] = $item;
        }
        return $hydrated;
    }

    /**
     * `viewer_review_disputed` on the viewer's OWN review cards, and on no
     * other item: nobody else may learn it here. One read for the whole
     * page, and none without such a card. Absent when it could not be read.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function hydrateOwnReviewDisputes(array $items, int $viewerId): array
    {
        $pageByItem = [];
        foreach ($viewerId > 0 ? $items : [] as $i => $item) {
            $pageId = $item['body']['page_id'] ?? 0;
            if (($item['post_kind'] ?? '') === 'review' && ($item['author']['id'] ?? 0) === $viewerId && is_int($pageId) && $pageId > 0) {
                $pageByItem[$i] = $pageId;
            }
        }
        if ($pageByItem === []) {
            return $items;
        }
        try {
            $disputed = DisputeRepository::pagesWithOpenDisputeAbout($viewerId, array_values(array_unique($pageByItem)));
        } catch (RepositoryReadFailure) {
            return $items; // Logged by the read.
        }

        return array_map(
            static fn (int $i, array $item): array => isset($pageByItem[$i])
                ? $item + ['viewer_review_disputed' => in_array($pageByItem[$i], $disputed, true)]
                : $item,
            array_keys($items),
            $items
        );
    }

    // ──────────────────────────────────────────────────────────────────
    // Comment-count hydration (v1.5)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Attach `view_count: int` to every authored post that has reached the
     * public floor, via ONE batched read for the whole page.
     *
     * ⭐ ABSENT, NEVER ZERO. The key is omitted — not set to 0 or null —
     * whenever the figure may not be shown, and four different situations
     * produce that one answer: the post is below
     * {@see \BCC\Trust\Core\Support\PostReachDisclosure::MIN_PUBLIC_VIEWS},
     * the reach read did not run, the viewer may not see engagement signal
     * on that post, or the post is not an authored kind. The conflation is
     * deliberate and that class's docblock explains why: telling those
     * cases apart would publish the very number the floor withholds.
     *
     * ⚠ THE GROUP GATE IS THE COMMENT-COUNT GATE, not a copy of it. A view
     * count is engagement signal, so a non-member of a holder or delegator
     * group must not read it off a post in that group — the same leak
     * {@see hydrateCommentCounts()} guards, through the same
     * {@see unreadableGroupExternalIds()} predicate, so the two cannot
     * drift apart.
     *
     * ⚠ One difference from comment counts, and it is intentional: a gated
     * comment count is set to 0, a safe figure that keeps the count chip
     * rendered. A gated VIEW count is REMOVED, because "0 views" on a post
     * someone is reading is visibly false, and because the owner's rule is
     * that a count below the floor is never shown as a number.
     *
     * ⚠ AUTHORED KINDS ONLY, reusing {@see AuthoredPostKinds} — the same
     * allowlist the landing peek filters on. A `watch_batch` or a
     * `page_claim` carrying "12 views" would read as a metric about a
     * system event rather than about something a person wrote.
     *
     * ⚠ Only while view counting is switched on
     * ({@see PostViewRecorder::enabled()}): off, no item carries the key and
     * nothing is asked for it.
     *
     * ## N+1 and cache
     *
     * ⚠ ONE query per page, never per item: the act_ids come from
     * {@see actIdsByItemIndex()} and go to the repository in a single
     * `GROUP BY` read. A page whose items are all gated or unauthored makes
     * NO query at all.
     *
     * ⚠ On the shared `/feed/hot` payload this figure is baked into a
     * build cached for 300s, behind a CDN `s-maxage=300` and the frontend's
     * own 300s revalidate — so a hot-feed count can lag by up to about
     * fifteen minutes. Accepted (owner, 2026-12-03) rather than overlooked:
     * the alternative is a second per-request read on the hottest path for
     * a number the contract already calls indicative, and the figure
     * converges on its own.
     *
     * @param  list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateViewCounts(array $items, int $viewerId): array
    {
        if ($items === [] || !PostViewRecorder::enabled()) {
            return $items;
        }

        $gatedSkip = $this->unreadableGroupExternalIds($items, $viewerId);
        $actByItem = self::actIdsByItemIndex($items);

        $wanted = [];
        foreach ($actByItem as $idx => $actId) {
            $item     = $items[$idx];
            $postKind = is_string($item['post_kind'] ?? null) ? $item['post_kind'] : '';
            if (!AuthoredPostKinds::isAuthored($postKind)) {
                continue;
            }
            $eid = (int) ($item['external_id'] ?? 0);
            if ($eid > 0 && isset($gatedSkip[$eid])) {
                continue;
            }
            $wanted[$idx] = $actId;
        }

        if ($wanted === []) {
            return $items;
        }

        $views = PostReachRepository::viewsForPosts(array_values(array_unique($wanted)));
        if ($views === null) {
            // The read did not run. Publish no counts at all rather than a
            // page where some posts look unread.
            return $items;
        }

        // Rebuilt in order rather than written by index: these items are a
        // LIST all the way through the pipeline, and every other stage
        // returns a freshly appended one for the same reason.
        $hydrated = [];
        foreach ($items as $idx => $item) {
            $actId = $wanted[$idx] ?? 0;
            if ($actId > 0) {
                $public = PostReachDisclosure::publicCount($views[$actId] ?? null);
                if ($public !== null) {
                    $item['view_count'] = $public;
                }
            }
            $hydrated[] = $item;
        }

        return $hydrated;
    }

    /**
     * `item index => act_id`, parsed from each item's normalized
     * `feed_<act_id>` id. Items without a usable id are simply absent.
     *
     * ⭐ ONE PARSE, because there were FOUR. This exact loop stood in
     * hydrateLinks, hydrateReactions and hydrateSocialProofReactors, each
     * carrying a comment pointing at the others as "the same parse", and
     * the view-count stage would have made a fourth copy of a rule that is
     * really about the wire format of one field. The maps differed only in
     * their variable name.
     *
     * ⚠ The `feed_` prefix is REQUIRED, not optional: a bare numeric id is
     * rejected rather than coerced, so a future id shape cannot be read as
     * an act_id by accident. And a non-positive id is dropped rather than
     * returned as 0, so no caller can send 0 to a repository.
     *
     * ⚠ Keys are ITEM INDEXES, so a caller can write back to `$items[$idx]`;
     * values may repeat if two items ever carry one act_id (they do not
     * today). `array_values()` on the result is what the batched readers
     * want as their id list, which is how each call site uses it.
     *
     * @param  list<array<string, mixed>> $items
     * @return array<int, int>
     */
    private static function actIdsByItemIndex(array $items): array
    {
        $out = [];
        foreach ($items as $idx => $item) {
            $rawId = is_string($item['id'] ?? null) ? $item['id'] : '';
            if ($rawId === '' || strncmp($rawId, 'feed_', 5) !== 0) {
                continue;
            }
            $actId = (int) substr($rawId, 5);
            if ($actId > 0) {
                $out[$idx] = $actId;
            }
        }

        return $out;
    }

    /**
     * external_ids of the page's GROUP items whose group the viewer cannot
     * read: anonymous, no membership row, or a status outside
     * CommentService::READ_ALLOWED_STATUSES. It reads the `group` block that
     * hydrateGroupContexts attaches, so it is only meaningful after that step.
     * The single rule behind both the comment-count gate and the reaction
     * gate (F-90).
     *
     * The status comes from {@see groupStatus()}: read once for the whole page
     * by the group stage, never per item.
     *
     * Rejected alternatives (leak-gate correctness): the bulk
     * findUserMemberships matches gm_user_status LIKE 'member%', which would
     * silently admit any future member_* status the exact
     * READ_ALLOWED_STATUSES whitelist rejects — wrong tool for a leak gate.
     * FeedRankingService's restricted-group set is a different predicate
     * (non-open minus active memberships, anon posture on the hot path), not
     * READ_ALLOWED semantics.
     *
     * @param list<array<string, mixed>> $items
     * @return array<int, true> external_id => true
     */
    private function unreadableGroupExternalIds(array $items, int $viewerId): array
    {
        $gated = [];
        foreach ($items as $idx => $item) {
            // The recorded meta first; the block only when no group stage
            // has run for these items. {@see $groupIdsByItemIndex}.
            $groupId = (int) ($this->groupIdsByItemIndex[$idx] ?? 0);
            if ($groupId <= 0 && $this->groupIdsByItemIndex === []) {
                $groupId = isset($item['group']) && is_array($item['group'])
                    ? (int) ($item['group']['id'] ?? 0)
                    : 0;
            }
            if ($groupId <= 0) {
                continue;
            }
            $eid = (int) ($item['external_id'] ?? 0);
            if ($eid <= 0) {
                continue;
            }
            if ($viewerId <= 0) {
                $gated[$eid] = true;
                continue;
            }
            if (!self::isReader($this->groupStatus($viewerId, $groupId))) {
                $gated[$eid] = true;
            }
        }

        return $gated;
    }

    /** @var array<string, string|null|false> "viewerId:groupId" => gm_user_status (null = no row, false = could not be read) */
    private array $groupStatusMemo = [];

    /**
     * Read the viewer's status in every group of the page with one query.
     * Groups already known on this instance are not asked again.
     *
     * @param list<int> $groupIds
     */
    private function rememberGroupStatuses(int $viewerId, array $groupIds): void
    {
        if ($viewerId <= 0) {
            return;
        }
        $ask = array_values(array_filter(
            $groupIds,
            fn (int $groupId): bool => !array_key_exists($viewerId . ':' . $groupId, $this->groupStatusMemo)
        ));
        if ($ask === []) {
            return;
        }

        $statuses = PeepSoGroupRepository::findUserMembershipStatuses($viewerId, $ask);
        foreach ($ask as $groupId) {
            $this->groupStatusMemo[$viewerId . ':' . $groupId] = $statuses === null ? false : ($statuses[$groupId] ?? null);
        }
    }

    /**
     * The viewer's status in one group; read here only when no group stage
     * ran for it.
     */
    private function groupStatus(int $viewerId, int $groupId): string|null|false
    {
        $key = $viewerId . ':' . $groupId;
        // array_key_exists, not ??: null ("no row") is a remembered answer.
        if (!array_key_exists($key, $this->groupStatusMemo)) {
            $this->groupStatusMemo[$key] = PeepSoGroupRepository::getMembershipStatus($viewerId, $groupId);
        }

        return $this->groupStatusMemo[$key];
    }

    /**
     * `item index => peepso_group_id`, recorded by
     * {@see hydrateGroupContexts()} from the post meta it reads anyway.
     *
     * ⭐ WHY THE GATE CANNOT READ THE `group` BLOCK INSTEAD. That block is
     * only attached once a group CONTEXT resolves, and
     * `hydrateGroupContexts()` skips an item whose context is missing and
     * returns early when the whole context read answers nothing. A post in
     * a group would then carry no block, and a predicate keyed on the
     * block's presence would read it as "not in a group" and show its
     * engagement signal — comment count, reaction signals and now the view
     * count — to a non-member. Keyed here, on the meta, the membership
     * check still runs and its unknown answer gates the row. Fail closed.
     *
     * ⚠ Filled BEFORE the context lookup and before every early return in
     * that method, which is the whole point: the cases this protects are
     * exactly the ones where the lookup produced nothing.
     *
     * ⚠ Empty when a caller invokes a later stage DIRECTLY without running
     * the group stage (three unit suites do). The gate then falls back to
     * the block, which is the behaviour those suites assert. In production
     * the stage order guarantees this map is populated first.
     *
     * @var array<int, int>
     */
    private array $groupIdsByItemIndex = [];

    /**
     * ⚠ F-90: reaction signals on a group item the viewer cannot read are
     * NEUTRALISED, exactly like comment_count. The reaction counts, the
     * Stoke heat and count, the helpful count, the "X and 3 others reacted"
     * headline and the reactor faces are all engagement signal on content the
     * viewer is not a member of. A teaser lets a non-member know the post
     * exists, but not how it is being received, or by whom.
     *
     * Neutral = what an unreacted post shows: every grammar count 0,
     * `heat_stage` 1, `stoke_count` 0, `helpful_count` 0, no headline, no
     * faces. The viewer's OWN `viewer_reaction` / `viewer_has_stoked` /
     * `viewer_has_marked` are left alone (it is their own act). The keys and
     * shapes are kept, so the wire contract is unchanged; a kind with no Stoke
     * fields keeps having none.
     *
     * Must run AFTER hydrateGroupContexts (it reads the `group` block).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function gateReactionSignals(array $items, int $viewerId): array
    {
        $gated = $this->unreadableGroupExternalIds($items, $viewerId);
        if ($gated === []) {
            return $items;
        }

        $out = [];
        foreach ($items as $item) {
            $eid = (int) ($item['external_id'] ?? 0);
            if ($eid <= 0 || !isset($gated[$eid])) {
                $out[] = $item;
                continue;
            }

            if (is_array($item['reactions'] ?? null)) {
                $reactions = $item['reactions'];
                $counts    = $reactions['counts'] ?? [];
                if (is_array($counts)) {
                    $reactions['counts'] = ReactionGrammarMap::countsForWire(array_fill_keys(array_keys($counts), 0));
                }
                if (array_key_exists('heat_stage', $reactions)) {
                    $reactions['heat_stage'] = 1;
                }
                if (array_key_exists('stoke_count', $reactions)) {
                    $reactions['stoke_count'] = 0;
                }
                $item['reactions'] = $reactions;
            }

            if (array_key_exists('helpful_count', $item)) {
                $item['helpful_count'] = 0;
            }

            if (is_array($item['social_proof'] ?? null)) {
                $item['social_proof']['headline'] = null;
                unset($item['social_proof']['recent_reactors']);
            }

            $out[] = $item;
        }

        return $out;
    }

    /**
     * Attach `comment_count: int` to every feed item via one batched
     * COUNT(*) GROUP BY across all parent posts on the page.
     *
     * The lookup key is `external_id` — for status posts this is the
     * parent's wp_posts.ID directly; for BCC-owned modules
     * (review/watch_batch/page_claim/blog) this is the sidecar
     * `peepso-activity-status` wp_posts.ID created by
     * ActivityStreamWriter. Comments on either kind store the same
     * `act_comment_object_id`, so the same join works.
     *
     * Holder-Groups defense-in-depth: items with a `group` block
     * (set immediately upstream by hydrateGroupContexts) have their
     * comment_count zeroed when the viewer isn't a member of that
     * group. The upstream feed query (PeepSoActivityRepository::
     * getActivities) doesn't filter by group membership, so without
     * this gate a non-member could see comment-count signal on a
     * gated post they shouldn't even be aware exists. The leak
     * surface is only this slice (counts), but the same membership
     * check is the right shape if/when other gated fields surface.
     * Reuses CommentService::READ_ALLOWED_STATUSES as the single
     * source of truth for "can this viewer read this group's
     * content."
     *
     * A signed-in reader's count leaves out the comments their thread leaves
     * out (blocks, GroupInteractionGate::hideBlockedFor()). ⚠ The shared hot
     * page is hydrated for viewer 0, so no reader's count can enter it.
     *
     * Other defensive posture: if the repo returns no counts
     * (peepso deactivated, or genuinely zero comments page-wide),
     * every item just gets `comment_count: 0`. The frontend's count
     * chip is still rendered — just with no badge — so the
     * discoverability of the drawer is preserved.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateCommentCounts(array $items, int $viewerId): array
    {
        if ($items === []) {
            return [];
        }

        $gatedSkip = $this->unreadableGroupExternalIds($items, $viewerId);

        $extIds = [];
        foreach ($items as $item) {
            $eid = (int) ($item['external_id'] ?? 0);
            if ($eid > 0 && !isset($gatedSkip[$eid])) {
                $extIds[] = $eid;
            }
        }
        $countsByParent = $extIds === []
            ? []
            : $this->commentRepo->countsByParentPostIds($extIds, GroupInteractionGate::hideBlockedFor($viewerId));

        $hydrated = [];
        foreach ($items as $item) {
            $eid      = (int) ($item['external_id'] ?? 0);
            $postKind = is_string($item['post_kind'] ?? null) ? $item['post_kind'] : '';

            // ⚠ AN ANNOUNCEMENT GETS NO COUNT, NOT A ZERO. Its discussion
            // lives in its own comment type, and `peepso_disable_comments`
            // is set on the backing post — so the ACTIVITY comment count
            // this method reads is structurally zero and KNOWN TO BE WRONG.
            // Emitting it would put "0 comments" on a notice with a live
            // discussion, which reads as "nobody replied" rather than as a
            // missing integration. Contract §4.32.15: source the real count
            // or emit none, never substitute this one.
            //
            // The comment CONTROL is unaffected — it navigates to the
            // permalink, where the discussion is. Only the figure is
            // withheld, and only until A5 can supply the real one.
            if (NoReactionsGate::kindTakesNoReactions($postKind)) {
                unset($item['comment_count']);
                $hydrated[] = $item;
                continue;
            }

            $item['comment_count'] = isset($gatedSkip[$eid])
                ? 0
                : ($countsByParent[$eid] ?? 0);
            $hydrated[] = $item;
        }
        return $hydrated;
    }
}
