<?php
/**
 * Feed Ranking Service — the §F3 single brain.
 *
 * Per §F3: ALL feed surfaces route through ONE ranking service. Endpoints
 * differ only in their input scope and viewer context. The trust-aware
 * de-prioritization rules (§O4.1: caution/risky excluded everywhere a
 * viewer sees the system) live here exactly once.
 *
 * V1 contract: this service is the entrypoint for /feed/hot and /feed.
 * It wraps bcc-core's ActivityFeedService (the read-side feed orchestrator)
 * and applies the bcc-trust-owned shadow-limit list before the underlying
 * SQL runs.
 *
 * V1 ranking is recency + author tier exclusion. F1's full priority chain
 * (followed-content boost, engagement, trending) is deferred to the
 * post-launch ranking ramp — adding them is a function-body change here,
 * not a new endpoint or a new service.
 *
 * Post-query enrichment responsibility (Phase 11 extraction): the
 * IDENTICAL 8-step hydration chain every feed surface ran inline —
 * bodies, reactions, author badges/ranks, social-proof reactors, viewer
 * permissions, group contexts, comment counts — now lives in the sibling
 * FeedHydrationPipeline. This service keeps the source query + the
 * trust-aware visibility-exclusion logic (§O4.1 caution/risky, §K1
 * blocks, moderation hide, §4.7.x group-leak gate) and delegates all
 * enrichment via the single `FeedHydrationPipeline::hydrate()` call.
 *
 * @package BCC\Trust\Core\Services\Feed
 * @since V1 (2026-04)
 */

namespace BCC\Trust\Core\Services\Feed;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Feed\ActivityFeedService;
use BCC\Core\Log\Logger;
use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Announcements\AnnouncementPageAccess;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PageFollowRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Support\AuthoredPostKinds;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\PageClaimVisibility;
use BCC\Trust\Core\Support\PeepSoFriendGate;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use BCC\Trust\Core\Support\WatchPostVisibility;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class FeedRankingService
{
    /**
     * Anon hot-feed payload cache (first page only). The key folds in
     * the HiddenActivityRepository generation counter (§5), so a §K1-C
     * moderation hide/unhide invalidates instantly; everything else —
     * including RANKING ORDER shifting as votes/scores change — is
     * intentionally bounded by the TTL + the minutely
     * `bcc_trust_feed_hot_warm` cron refresh, matching the endpoint's
     * `Cache-Control: max-age=60`. This is deliberate (audit-confirmed
     * 2026-07-10): a trending feed is windowed, not real-time; folding a
     * score/vote generation into the key would bust this cache on every
     * vote and defeat the warm cron. TTL 300s is the upper bound if the
     * warm cron stalls.
     */
    private const HOT_CACHE_GROUP = 'bcc_trust:feed';
    private const HOT_CACHE_TTL   = 300; // 5 min

    /**
     * The one hot-feed page size the warm cron primes. The cache key folds in
     * the limit, so every reader that wants the warmed entry MUST request this
     * exact size (and slice down if it needs fewer). Cold-start previously
     * asked for 2, missing the warmed `:20` entry and rebuilding inline every
     * request. Keep the cron, getHotFeed default, warmHotFeed default, and
     * cold-start all pinned to this constant. [audit L-B6]
     */
    public const HOT_WARM_LIMIT = 20;

    /**
     * Largest first-page size whose anon hot-feed payload is CACHED. The
     * cache key folds in the limit, so a first page is cached once per size
     * asked for; F-277's {@see forgetDeletedPost()} has to reach every one
     * of them, and it can only do that over a known range. A larger page
     * (not reachable today: FeedEndpoint caps `limit` at 50) is built
     * uncached rather than cached somewhere a delete cannot find it.
     */
    public const HOT_CACHE_MAX_LIMIT = 50;

    /**
     * How many candidate rows the AUTHORED variant reads per item it may
     * return ({@see buildHotFeed()}).
     *
     * The authored filter runs on the hydrated page, not in the candidate
     * query, so a page of `$limit` rows would come back mostly empty
     * whenever the hottest rows are automatic items — which is exactly the
     * situation the variant exists for. Reading `$limit * this` and keeping
     * the authored ones gives the filter something to work with.
     *
     * ⚠ 10 is a judgement, not a measurement: the landing peek asks for 3,
     * so it reads 30 — the largest page the candidate query will serve
     * (bcc-core clamps `getFeed()` to 50, and HOT_CACHE_MAX_LIMIT is 50).
     * Raising it cannot widen what the feed may show (every visibility gate
     * runs on the candidate query, untouched); it only pays more hydration
     * for a fuller page.
     *
     * ⚠ If the 30 hottest rows hold fewer than the asked-for number of
     * authored posts, the page comes back SHORT. That is deliberate and is
     * not refilled — see buildHotFeed()'s note, and the same no-refill
     * choice `dropFilteredItems()` already makes.
     */
    public const HOT_AUTHORED_OVERFETCH = 10;

    /**
     * Candidate-batch size for the exact mutual-block probe.
     *
     * Well under `getMutuallyBlockedSetOrUnknown()`'s own candidate cap, so
     * that cap can never silently truncate this check — see
     * {@see keepUnblockedOrNull()}.
     */
    private const BLOCK_PROBE_CHUNK = 100;

    /**
     * F-297: how many FURTHER pages a multi-author feed reads when the exact
     * block filter empties the page it fetched — see
     * {@see fetchPastBlockedPages()}. Bounded, so a viewer who blocks a
     * prolific author costs at most this many extra reads per request.
     */
    private const BLOCK_REFILL_PAGES = 3;

    /** How many of a member's last posts {@see newestVisibleModules()} looks at. */
    private const NEWEST_VISIBLE_AMONG = 5;

    public function __construct(
        private readonly ActivityFeedService $activityFeed,
        private readonly ReputationRepository $reputationRepo,
        private readonly HiddenActivityRepository $hiddenRepo,
        private readonly GroupContextResolver $groupContextResolver,
        private readonly FeedHydrationPipeline $hydrationPipeline,
        private ?FeedItemReportVisibility $reportVisibility = null,
        private ?RepostEngagementSource $repostSource = null,
        private ?PageFollowRepository $pageFollows = null
    ) {
    }

    /**
     * The hydration pipeline, then the repost read side (F-346).
     *
     * ⚠ EVERY surface goes through here, so a repost reads the same on the
     * feed, the hot feed, a profile, a page, a group and the permalink. A
     * second path that called the pipeline directly would show an empty
     * card for a plain repost, which is the bug this stage exists to end.
     *
     * The one exception is the loader for a repost's ROOT, which uses the
     * pipeline alone ({@see RepostReadSide}): a root is never itself a
     * repost, and the second pass would only be a wasted statement.
     *
     * @param list<array<string, mixed>> $items
     * @param list<int> $excludedRootAuthorIds authors whose post may not be nested as a repost's root on THIS surface (the hot feed's staff list); empty elsewhere
     * @param bool $forSharedCache the shared hot page: it is stored WITHOUT the suspension rule, which getHotFeed() applies per request
     * @return list<array<string, mixed>>
     * @throws ActivityReadFailedException only for viewer 0, see {@see RepostReadSide}
     */
    private function hydrateFeedItems(array $items, int $viewerId, array $excludedRootAuthorIds = [], bool $forSharedCache = false): array
    {
        $page = $this->repostReadSide($this->hydrationPipeline->hydrate(...), $excludedRootAuthorIds)
            ->apply($this->hydrationPipeline->hydrate($items, $viewerId), $viewerId);

        return $forSharedCache ? $page : self::keepUnsuspendedRoots($page, $viewerId);
    }

    /**
     * Which of these posts {@see hydrateFeedItems()} would still show, by the
     * same steps, without the reads that only decorate a post.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function shownItems(array $items, int $viewerId, ViewerExclusions $exclusions): array
    {
        $page = $this->repostReadSide($this->hydrationPipeline->shown(...), exclusions: $exclusions)
            ->withoutUnreadable($this->hydrationPipeline->shown($items, $viewerId), $viewerId);

        return self::keepUnsuspendedRoots($page, $viewerId);
    }

    /**
     * @param \Closure(list<array<string, mixed>>, int): list<array<string, mixed>> $hydrate for the roots
     * @param list<int> $excludedRootAuthorIds
     * @param ViewerExclusions|null $exclusions the viewer's lists, when they have been read already
     */
    private function repostReadSide(\Closure $hydrate, array $excludedRootAuthorIds = [], ?ViewerExclusions $exclusions = null): RepostReadSide
    {
        // One memoised exclusions probe per page: the root loader below
        // runs the permalink ladder once per distinct root, and each run
        // would otherwise re-read the viewer's block, hide and caution lists.
        return new RepostReadSide(
            function (int $rootActId, int $forViewer) use (&$exclusions, $excludedRootAuthorIds): ?array {
                $exclusions ??= $this->viewerExclusions($forViewer);

                $root = $this->visibleActivity($rootActId, $forViewer, null, $exclusions, true);
                if ($root !== null && $excludedRootAuthorIds !== [] && in_array(self::authorIdOf($root), $excludedRootAuthorIds, true)) {
                    return null; // unreadable on this surface: a plain repost drops, a quote goes neutral
                }

                return $root;
            },
            $hydrate,
            $this->repostSource ?? new PostEngagementRepostSource()
        );
    }

    /**
     * @param list<array<string, mixed>> $page
     * @return list<array<string, mixed>>
     */
    private static function keepUnsuspendedRoots(array $page, int $viewerId): array
    {
        // The loader left the roots' suspension question to this line, which
        // asks it once for the whole page instead of once per root. The
        // items' own authors were judged before hydration, so a page without
        // reposts has nothing left to ask.
        $hasRoot = array_filter($page, static fn (array $item): bool => is_array($item['repost_of'] ?? null)) !== [];

        return $hasRoot ? self::keepUnsuspended($page, $viewerId) : $page;
    }

    /**
     * The GROUP's own visibility rule, for the permalink's second look.
     *
     * Injected by tests; built lazily in production so no Plugin.php
     * wiring changes — exactly as CommentService, ContentReportService
     * and PostsService already obtain it.
     */
    private function reportVisibility(): FeedItemReportVisibility
    {
        return $this->reportVisibility ??= new FeedItemReportVisibility(
            Plugin::instance()->groupsService(),
            Plugin::instance()->hiddenActivityRepository()
        );
    }

    /**
     * Hot feed (§F2) — global trending, anonymous-OK, zero-follow fallback.
     *
     * Payload cache (first page only): the hot feed is ALWAYS built with
     * the anonymous posture (viewer 0), so the fully hydrated
     * `{items, pagination}` payload is viewer-independent and safe to
     * share. `$cursor === null` hits are served from the object cache;
     * cursor pages stay live (rare + cheap once per-item caches are warm).
     *
     * Freshness: a NEW post appears on the cached anon first page within
     * TTL/cron bounds (≤~60s once the minutely `bcc_trust_feed_hot_warm`
     * cron ticks; 300s worst case if it stalls) — the endpoint already
     * declares equivalent staleness via `Cache-Control: public,
     * max-age=60, stale-while-revalidate=120`. Moderation hides are
     * INSTANT: the cache key folds in the HiddenActivityRepository
     * generation counter, so a §K1-C hide/unhide changes the key.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    public function getHotFeed(
        ?string $cursor = null,
        int $limit = self::HOT_WARM_LIMIT,
        int $viewerId = 0,
        bool $authoredOnly = false
    ): array {
        // F-455: a signed-in reader's block lists are read FIRST, so an
        // unreadable block table answers 503 whatever the page holds. The
        // exact filter below keeps its fail-closed empty page for the moment
        // the same table fails after answering this (row-dependent: it
        // answers as if the page were empty). The anonymous reader (0)
        // reads no blocks.
        self::blockedEitherWayOrThrow($viewerId);

        $payload = $this->hotFeedPayload($cursor, $limit, $authoredOnly);

        // ⚠⚠ PER-VIEWER FILTERS, APPLIED AFTER THE SHARED CACHE AND NEVER
        // WRITTEN BACK INTO IT. The payload above is built with the
        // ANONYMOUS posture (viewer 0) and cached for everyone, which is
        // what makes /feed/hot cheap and publicly cacheable. §K1 mutual
        // invisibility still has to hold for a signed-in reader, and a
        // SECRET page's announcement for everyone the page does not admit,
        // so every page filter ({@see pageFilters()}) runs here, on this
        // request's own copy.
        //
        // ⚠ The cache write lives inside hotFeedPayload(), so it is
        // STRUCTURALLY impossible for a filtered, viewer-specific payload to
        // reach the shared cache — rather than merely being careful about
        // the order of two statements. One viewer's filtered feed being
        // served to everyone else would be a far worse bug than the one
        // this fixes, and it is the reason the split exists.
        //
        // ⚠ The cached page still HOLDS a secret page's announcements (it is
        // built with no viewer, and the cron warm path never filters). That
        // is deliberate: filtering here, per request, hides a page made
        // secret on the next request instead of after HOT_CACHE_TTL, and
        // lets the page's members see its notices. `$viewerId` 0 skips the
        // block filter but NOT this one: anonymous is the viewer a secret
        // page admits least. No refill here: a short hot page is returned
        // as it is, as before.
        $payload['items'] = self::dropFilteredItems($payload['items'], $viewerId);

        return $payload;
    }

    /**
     * The shared, anonymous hot-feed payload — exactly the former
     * getHotFeed body, cache and all.
     *
     * ⚠ VIEWER-INDEPENDENT BY CONSTRUCTION, and it must stay that way: its
     * result is stored in a cache shared by every reader, including
     * logged-out ones, and is warmed by cron under
     * {@see warmHotFeed()}. Nothing viewer-specific may enter here.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    private function hotFeedPayload(?string $cursor, int $limit, bool $authoredOnly = false): array
    {
        if ($cursor !== null || $limit < 1 || $limit > self::HOT_CACHE_MAX_LIMIT) {
            return $this->buildHotFeed($cursor, $limit, $authoredOnly);
        }

        $key    = self::hotFeedCacheKey($limit, $authoredOnly);
        $cached = wp_cache_get($key, self::HOT_CACHE_GROUP);
        if (is_array($cached) && isset($cached['items'], $cached['pagination'])) {
            /** @var array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}} $cached */
            return $cached;
        }

        // ⚠ F-275: the build THROWS on a feed read that did not run, so it
        // never reaches this write. Keep the write after the build: caching
        // a failed build would serve an empty hot feed to every reader for
        // HOT_CACHE_TTL after the database recovered.
        [$payload, $cacheable] = $this->buildHotFeedForSharedCache($limit, $authoredOnly);
        if ($cacheable) {
            wp_cache_set($key, $payload, self::HOT_CACHE_GROUP, self::HOT_CACHE_TTL);
        }

        return $payload;
    }

    /**
     * Build the shared hot page and say whether it may be CACHED for
     * everyone: not when bcc-core had to mask author names during the build
     * because their name inputs could not be read
     * ({@see ActivityFeedService::authorReadFailures()}, a per-request count
     * snapshotted around the build, so a build that reads several pages is
     * covered), and not when bcc-trust masked a name the same way during the
     * build ({@see PrivacySettings::unreadReads()}: the reactor faces read
     * through PublicIdentity::visibleName()). Such a page is served to this
     * request only, and the next
     * request builds again. Needs bcc-core #158 (deployed first).
     * Rationale: M3 (private tracker).
     *
     * @return array{0: array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}, 1: bool}
     */
    private function buildHotFeedForSharedCache(int $limit, bool $authoredOnly = false): array
    {
        $before  = [ActivityFeedService::authorReadFailures(), PrivacySettings::unreadReads()];
        $payload = $this->buildHotFeed(null, $limit, $authoredOnly);

        return [$payload, [ActivityFeedService::authorReadFailures(), PrivacySettings::unreadReads()] === $before];
    }

    /**
     * Cron-side warm of the anon hot-feed first page — rebuilds the
     * payload and stores it UNCONDITIONALLY (refresh-on-hit), so the
     * request path above stays a pure cache read between cron ticks.
     * Owned by CronService::warmHotFeed() on `bcc_trust_feed_hot_warm`.
     *
     * ⚠ F-275: a feed read that did not run throws out of the build, BEFORE
     * the write, so a failed tick leaves the last good page in place rather
     * than overwriting it with an empty one. CronService catches and logs.
     *
     * A build with masked author names is not stored either
     * ({@see buildHotFeedForSharedCache()}): the last good page stays.
     */
    public function warmHotFeed(int $limit = self::HOT_WARM_LIMIT): void
    {
        [$payload, $cacheable] = $this->buildHotFeedForSharedCache($limit);
        if ($cacheable) {
            wp_cache_set(self::hotFeedCacheKey($limit), $payload, self::HOT_CACHE_GROUP, self::HOT_CACHE_TTL);
        }
    }

    /**
     * F-277: a post its author (or an admin) just deleted must not stay on
     * the cached anon hot-feed first page until the next warm tick or the
     * TTL. Moderation hides are already instant (the key folds in the
     * hidden-list generation); a delete changes no generation, so it is
     * handled here, on `bcc_post_deleted`.
     *
     * Removes the deleted item from the warmed page and writes it back,
     * ONLY when the page actually holds it, so ordinary deletes (almost
     * never on page one) cost one cache read. Nothing is rebuilt inside the
     * delete request: the page is one item short until the next warm tick
     * refills it. What is written back is the shared anonymous page minus
     * a post nobody may see any more, so it stays viewer-independent.
     * Without a persistent object cache the entry never outlives a request,
     * the read misses, and this is a no-op.
     *
     * ⚠ What this cannot reach: the HTTP cache. /feed/hot answers
     * `Cache-Control: public, max-age=60, stale-while-revalidate=120`, so a
     * browser or proxy that already holds the page may show the post for
     * that long. Shortening it is a product/perf call, not made here.
     */
    public function forgetDeletedPost(int $actId): void
    {
        if ($actId <= 0) {
            return;
        }
        // Every first-page size that can be cached (the key folds in the
        // limit; see HOT_CACHE_MAX_LIMIT), not only the warmed one.
        $deletedId = 'feed_' . $actId;
        // ⚠⚠ BOTH VARIANTS. The authored page (`authored_only=1`) is its own
        // cache entry, and a deleted post sitting on the landing page for
        // HOT_CACHE_TTL is exactly what this method exists to prevent. A
        // sweep that only cleared the default variant would leave the
        // highest-traffic anonymous surface holding the deleted post.
        foreach (self::hotFeedCacheKeys() as $key) {
            $cached = wp_cache_get($key, self::HOT_CACHE_GROUP);
            if (!is_array($cached) || !isset($cached['items'], $cached['pagination']) || !is_array($cached['items'])) {
                continue;
            }
            // F-346: the deleted post may also be the ROOT nested inside a
            // cached repost. A plain repost of it goes with it; a quote
            // stays, neutral, with none of the root's numbers.
            $kept    = [];
            $touched = false;
            foreach ($cached['items'] as $item) {
                if (is_array($item) && ($item['id'] ?? null) === $deletedId) {
                    $touched = true;
                    continue;
                }
                $root = is_array($item) ? ($item['repost_of'] ?? null) : null;
                if (is_array($item) && is_array($root) && ($root['id'] ?? null) === $deletedId) {
                    $touched = true;
                    $item    = self::withoutRepostRoot($item);
                    if ($item === null) {
                        continue;
                    }
                }
                $kept[] = $item;
            }
            if (!$touched) {
                continue; // not on this cached page
            }
            $cached['items'] = $kept;
            wp_cache_set($key, $cached, self::HOT_CACHE_GROUP, self::HOT_CACHE_TTL);
        }
    }

    /**
     * F-294 (item 13): drop every cached anon hot-feed first page, so the
     * next read (or the minutely warm tick) rebuilds it.
     *
     * For IDENTITY and PRIVACY changes, not freshness: an account deletion,
     * a handle change, "Hide my real name" switched on/off, a profile
     * visibility change (F-02: a profile just made private must not keep
     * its posts on a shared anon page), or a suspension change (F-182: a
     * suspended member's profile is hidden). The audit-
     * confirmed choice above (a trending feed tolerates up to HOT_CACHE_TTL
     * of stale SCORES and order, so votes never bust this cache) says
     * nothing about a deleted account, an old handle or a real name the
     * member just hid lingering for five minutes in a shared, publicly
     * cacheable payload. Those events are rare, so the cost is one rebuild
     * each; votes and scores still never call this.
     *
     * A member can appear in a cached page beyond the author block (names
     * inside item content), so the whole page goes rather than items being
     * patched. Per-viewer block filtering is untouched: it runs after this
     * cache and never writes to it.
     *
     * ⚠ As with forgetDeletedPost(): the HTTP cache (`max-age=60`) is out of
     * reach here.
     */
    public function forgetHotFeed(): void
    {
        // ⚠ BOTH variants, for the same reason forgetDeletedPost() sweeps
        // both: an identity or privacy change must not linger on the
        // authored landing page any more than on the default one.
        foreach (self::hotFeedCacheKeys() as $key) {
            wp_cache_delete($key, self::HOT_CACHE_GROUP);
        }
    }

    /**
     * Every cache key an anon hot-feed first page can occupy: each cacheable
     * size, in each variant.
     *
     * ⭐ THE ONE PLACE THAT KNOWS THE KEY SPACE. Both sweeps above walk this,
     * so a new variant or a new size cannot be added to the key without the
     * sweeps picking it up — which is the failure the F-277 note on
     * HOT_CACHE_MAX_LIMIT warns about, now structural instead of a comment.
     *
     * @return list<string>
     */
    private static function hotFeedCacheKeys(): array
    {
        $keys = [];
        for ($limit = 1; $limit <= self::HOT_CACHE_MAX_LIMIT; $limit++) {
            foreach ([false, true] as $authoredOnly) {
                $keys[] = self::hotFeedCacheKey($limit, $authoredOnly);
            }
        }

        return $keys;
    }

    /**
     * The events that call forgetHotFeed() (through $forget, which the
     * caller wraps in its own error handling): an account deleted, a handle
     * changed, a display name changed (wherever it is saved), a profile
     * picture removed, a privacy write that touched `real_name_hidden`, a profile
     * visibility that changed (MyProfilePrefsEndpoint), and a suspension or
     * unsuspension (UserInfoRepository::notifySuspensionChanged, after the
     * commit), an account kept off public surfaces, and a community that
     * enters or leaves `publish` or is deleted while published ($userId is
     * 0: no one member's change).
     * Here, not inline in Plugin, so a test can register them and fire them.
     *
     * @param callable(string $why, int $userId): void $forget
     */
    public static function registerIdentityHooks(callable $forget): void
    {
        add_action('deleted_user', static function ($userId) use ($forget): void {
            $forget('account_deleted', (int) $userId);
        }, 30, 1);
        add_action('bcc_handle_changed', static function ($userId) use ($forget): void {
            $forget('handle_changed', (int) $userId);
        }, 30, 1);
        // WordPress fires this for every save of a member, so compare.
        add_action('profile_update', static function ($userId, $before) use ($forget): void {
            $now = get_userdata((int) $userId);
            if ($before instanceof \WP_User && $now !== false && $now->display_name !== $before->display_name) {
                $forget('display_name_changed', (int) $userId);
            }
        }, 30, 2);
        add_action('bcc_avatar_removed', static function ($userId) use ($forget): void {
            $forget('avatar_removed', (int) $userId);
        }, 30, 1);
        add_action('bcc_privacy_settings_changed', static function ($userId, $keys) use ($forget): void {
            if (is_array($keys) && in_array('real_name_hidden', $keys, true)) {
                $forget('real_name_hidden', (int) $userId);
            }
        }, 30, 2);
        add_action('bcc_profile_visibility_changed', static function ($userId) use ($forget): void {
            $forget('profile_visibility_changed', (int) $userId);
        }, 30, 1);
        add_action('bcc_user_suspension_changed', static function ($userId) use ($forget): void {
            $forget('suspension_changed', (int) $userId);
        }, 30, 1);
        // An account marked (or un-marked) as not-for-public-surfaces. Same
        // class of event as the five above: a visibility decision that must
        // not wait out HOT_CACHE_TTL on a shared, publicly cached page —
        // and worse than the others if it did, because the warm cron would
        // keep writing the flagged account's posts back.
        add_action('bcc_public_exclusion_changed', static function ($userId) use ($forget): void {
            $forget('public_exclusion_changed', (int) $userId);
        }, 30, 1);
        // After bcc-core's own listener (priority 10) has dropped the list
        // of communities a rebuild asks. An edit that keeps the status does
        // not drop the page.
        add_action('transition_post_status', static function ($new, $old, $post) use ($forget): void {
            if ($post instanceof \WP_Post && $post->post_type === 'peepso-group' && ($new === 'publish') !== ($old === 'publish')) {
                $forget('community_status_changed', 0);
            }
        }, 30, 3);
        // A published community deleted outright has no status change. On
        // `after_delete_post` the row and its meta are gone, so a rebuild
        // finds the community missing, which counts as not published.
        add_action('after_delete_post', static function ($postId, $post) use ($forget): void {
            if ($post instanceof \WP_Post && $post->post_type === 'peepso-group' && $post->post_status === 'publish') {
                $forget('community_deleted', 0);
            }
        }, 30, 2);
    }

    /**
     * The pre-cache hot-feed build — exactly the former getHotFeed body.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    private function buildHotFeed(?string $cursor, int $limit, bool $authoredOnly = false): array
    {
        // F-438 / F-454: a caution or hidden list that could not be read
        // throws (503), and nothing is cached: hotFeedPayload() writes only
        // what this returns. A page built from the caution list's last-good
        // copy is a real list, and may be cached.
        $excluded = $this->cautionListOrThrow();
        $hidden   = $this->hiddenIdsOrThrow();

        // Accounts staff marked as not-for-public-surfaces (test and demo
        // accounts) join the SAME exclusion list the caution list uses, so
        // they are excluded in the candidate QUERY rather than filtered off
        // the page afterwards. Nothing is deleted, and nothing about any
        // other surface changes.
        //
        // ⚠ On the SHARED payload, so it applies to every reader of
        // /feed/hot and not only the anonymous ones. That is the owner's
        // call (2026-12-02): one payload and one cache entry, rather than a
        // second cached variant for the two postures to drift apart in.
        $staffExcluded = $this->excludedAuthorsOrThrow();
        $excluded      = self::mergeAuthorIds($excluded, $staffExcluded);

        // The authored variant reads more candidates than it will return,
        // because its filter runs on the hydrated page.
        // {@see HOT_AUTHORED_OVERFETCH} for why, and for what a short page
        // means.
        $fetchLimit = $authoredOnly
            ? min(self::HOT_CACHE_MAX_LIMIT, $limit * self::HOT_AUTHORED_OVERFETCH)
            : $limit;

        // ⚠ NO RESTRICTED-GROUP LIST IS COMPUTED HERE, DELIBERATELY.
        //
        // This used to compute a restricted-group list and pass it as
        // `$excludedGroupIds`. That parameter is a DOCUMENTED
        // NO-OP in bcc-core — an exclusion passed there filters NOTHING
        // (see the `@param $excludedGroupIds` entry on
        // PeepSoActivityRepository::getActivities, and the "live
        // counterpart" note on `$restrictedGroupIds`). So the call was
        // dead work on every hot-feed rebuild, and worse, it read as
        // though a group gate were being applied right here.
        //
        // The gate that ACTUALLY protects this read is the per-post
        // `_bcc_post_visibility = 'public_all'` requirement, which
        // getActivities applies on every global path where no
        // `$groupGateMode` is passed — this one. A group-tagged post
        // reaches the anonymous hot feed only when explicitly marked for
        // global syndication, which is STRICTER than the
        // "(non-open groups) - (viewer memberships)" subtraction the
        // removed comment described: a post in an OPEN group is withheld
        // too unless it carries `public_all`.
        //
        // Passing null makes that the single visible story. Nothing about
        // what this feed returns changes.
        // §F-02 per-post visibility, in its ANONYMOUS posture, and
        // UNCONDITIONALLY — no viewer id, no friend list, no admin
        // exemption.
        //
        // ⚠⚠ THIS IS THE ONE CALL SITE WHERE THE EXEMPTION MUST NOT BE
        // CONSULTED. This payload is written to a cache shared by every
        // reader (see hotFeedPayload()'s docblock) and warmed by cron. An
        // admin request that reached the exemption here would store an
        // UNGATED hot feed and serve it to everyone — strictly worse than
        // the hole F-02 closes, and invisible in testing unless an admin
        // happens to be the one to miss the cache. Hard-coded `true` is
        // what makes that impossible rather than merely unlikely.
        //
        // The cost is honest and accepted: a signed-in reader's own
        // non-public posts are ABSENT from /feed/hot, because the shared
        // payload knows no viewer. That is a property of the cache, not
        // of the gate — the same reason §K1 block filtering had to move
        // out of here and run per request.
        $payload = $this->activityFeed->getFeed(
            0,
            ActivityFeedService::SCOPE_FOR_YOU,
            $cursor,
            $fetchLimit,
            $excluded === [] ? null : $excluded,
            $hidden === []   ? null : $hidden,
            null,
            null,
            viewerFriendIds: null,
            enforcePostVisibility: true
        );

        // viewerId=0 — anonymous; reaction hydration fills counts but
        // skips viewer_reaction (always null for anon).
        // F-346: the staff list also governs a repost's nested ROOT here. The
        // root loader's ladder (blocks, caution, hide list) does not know it,
        // so without this a repost by an ordinary member would carry an
        // excluded account's post into the shared payload.
        $payload['items'] = $this->hydrateFeedItems($payload['items'], 0, $staffExcluded, true);

        if ($authoredOnly) {
            $payload = self::keepAuthoredPage($payload, $limit);
        }

        return $payload;
    }

    /**
     * Keep only the posts a person wrote, and cut the page back to the size
     * the caller asked for.
     *
     * ⚠⚠ THE CURSOR IS DELIBERATELY DROPPED. `has_more` and `next_cursor`
     * describe the CANDIDATE page, and this filter removed rows from inside
     * it — so following that cursor would resume after the last candidate
     * read, silently skipping every authored post the filter did not have
     * room for. An honest "there is no next page" is the only answer this
     * method can give without a second read, and the variant's only caller
     * (the landing peek) has no load-more. A cursor was already refused for
     * this variant upstream: {@see hotFeedPayload()} only caches a page with
     * `$cursor === null`, and {@see FeedEndpoint} does not accept the two
     * together.
     *
     * ⚠ NO REFILL. A short page is returned short, exactly as
     * {@see dropFilteredItems()} already does for its own filters. Refilling
     * would mean a second candidate read per page, and the client's rule for
     * this section is to hide itself below three items — so a short page is
     * already a designed outcome rather than a gap to paper over.
     *
     * @param  array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}} $payload
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    private static function keepAuthoredPage(array $payload, int $limit): array
    {
        $kept = AuthoredPostKinds::keepAuthored($payload['items']);

        return [
            'items'      => array_slice($kept, 0, max(1, $limit)),
            'pagination' => ['next_cursor' => null, 'has_more' => false],
        ];
    }

    /**
     * Cache key for the anon first page: limit-scoped + §5 generation-
     * keyed on the moderation hidden-list (instant invalidation on
     * hide/unhide — stale generations age out via TTL).
     */
    private static function hotFeedCacheKey(int $limit, bool $authoredOnly = false): string
    {
        // ⚠ The variant is in the key because the authored page and the
        // default page are different payloads at the SAME SIZE; one key
        // would serve whichever was built first to both callers, and which
        // one that is depends only on who missed the cache first.
        //
        // ⚠⚠ AND NOTHING ELSE IS. Flagging an account also changes the
        // payload, and folding a second generation counter in here was the
        // obvious way to invalidate it — but this method is called on the
        // hot path by every hot-feed test, several of which stub
        // HiddenActivityRepository rather than the object cache underneath
        // it. A second REAL collaborator here broke 13 of them. The flag
        // change goes through {@see forgetHotFeed()} instead, which exists
        // for exactly this class of event (an account deleted, a handle
        // changed, a real name hidden, a profile made private) and is
        // already wired, already tested, and costs one sweep on a rare
        // admin action rather than a dependency on every key build.
        return 'hot:v1:' . $limit
            . ($authoredOnly ? ':authored' : '')
            . ':g' . HiddenActivityRepository::getGeneration();
    }

    /**
     * Tag feed (`GET /bcc/v1/feed/tag`) — the global hot feed, narrowed to
     * posts carrying a single hashtag.
     *
     * SECURITY INVARIANT (load-bearing): the tag feed must NEVER surface a
     * post the public hot feed would not, except the posts §F-02 admits for
     * THIS viewer (the three listed under the §F-02 bullet below). This
     * method is therefore a literal mirror of `getHotFeed()` for everything
     * that governs VISIBILITY:
     *
     *   - same `$excluded` set: $this->cautionListOrThrow()
     *     (§O4.1 caution/risky shadow-limit) — IDENTICAL call, PLUS the
     *     viewer's mutual blocks (F-297). Extra exclusions only NARROW, so
     *     the subset relation holds; the hot feed has no viewer to block for.
     *     MINUS the viewer themself (F-269: an author always sees their own
     *     posts) — the same own-posts widening noted for §F-02 below.
     *   - same `$hidden` set: $this->hiddenIdsOrThrow() (§K1-C moderation
     *     hide, getAllHiddenIds()) — IDENTICAL call; the tag feed reaches it
     *     through viewerExclusions().
     *   - same restricted-group posture: NEITHER method computes one, because
     *     `$excludedGroupIds` is a documented NO-OP in bcc-core. Both used to
     *     pass a restricted-group list; neither does now. ⚠ The parity still holds and still matters — what
     *     holds it is the `public_all` gate on the next bullet, NOT an
     *     exclusion list. Neither method may start passing a REAL
     *     `$restrictedGroupIds`/`$groupGateMode` without the other, or the
     *     invariant breaks.
     *   - neither passes the real viewer's memberships, which would WIDEN the
     *     candidate set to the viewer's own gated-group posts — something the
     *     public hot feed never shows.
     *   - same §F-02 per-post visibility posture: BOTH enforce, and both
     *     enforce UNCONDITIONALLY — neither consults the admin exemption.
     *     The hot feed cannot (its payload is shared by every reader, so
     *     an exempt read would be cached for all), so the tag feed does
     *     not either; see both call sites.
     *     ⚠ This is the one place the subset relation is no longer
     *     literal. The tag feed passes the REAL `$viewerId` — the same
     *     argument the query already needed — so §F-02 is read as this
     *     viewer, not anonymously, and admits THREE kinds of post that
     *     the anonymous hot feed withholds:
     *       1. the VIEWER'S OWN restricted posts (the own-post branch,
     *          F-269);
     *       2. level-20 (members-only) posts by ANY author: level 20
     *          admits every signed-in viewer, and `profile_visibility:
     *          members` writes it;
     *       3. level-30 (friends-only) posts by the viewer's friends
     *          (none in production: peepso-friends is not installed, so
     *          viewerFriendIdList() returns [] — see PeepSoFriendGate).
     *     Each is a post the gate admits for THIS viewer, and level 40
     *     by anyone else never appears. What the invariant protects is
     *     unchanged: no post this viewer may not see can appear here.
     *   - same global-feed visibility gate: `onlyForGroupId = null` →
     *     PeepSoActivityRepository applies the `public_all` LEFT JOIN gate
     *     (group posts surface only when `_bcc_post_visibility = 'public_all'`;
     *     non-group posts pass through).
     *
     * Beyond the §F-02 viewer id noted above, the only difference from
     * getHotFeed is the trailing `$hashtag` argument
     * forwarded to `activityFeed->getFeed(...)`, which is a pure NARROWING
     * predicate (PeepSo's whole-word `#tag` match, shared with the trending
     * recount since bcc-core F-268). A narrowing predicate can only
     * remove rows from the already-gated candidate set — it can never add one
     * — so the visibility parity with the hot feed holds by construction.
     *
     * Hydration is IDENTICAL to getHotFeed (bodies, reactions, author badges,
     * author ranks, social-proof reactors, viewer permissions, group
     * contexts, comment counts). The real `$viewerId` is passed ONLY to the
     * hydration steps that personalize NON-visibility chrome (viewer_reaction,
     * can_report, gated comment-count zeroing). Personalization tightens or
     * annotates per-viewer state; it never reveals a post the gate dropped.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    public function getTagFeed(int $viewerId, string $hashtag, ?string $cursor = null, int $limit = 20): array
    {
        $hashtag = ltrim(trim($hashtag), '#');
        if ($hashtag === '') {
            return ['items' => [], 'pagination' => ['next_cursor' => null, 'has_more' => false]];
        }

        return $this->personalizedHotFeed($viewerId, $hashtag, $cursor, $limit);
    }

    /**
     * F-276: the hot feed for ONE signed-in viewer, uncached and hydrated
     * for them. It backs the cold-start panel's "What's been happening"
     * posts, which render as full feed cards.
     *
     * The shared hot page ({@see getHotFeed()}) is hydrated ANONYMOUSLY,
     * because it is cached for every reader. Read through it, a signed-in
     * viewer got viewer_reaction null, no vouch state, can_report and
     * can_delete false, is_followed_by_viewer false, and group-gated
     * counts zeroed even inside their own groups.
     *
     * ⭐ This is the tag feed without the hashtag: the same visibility
     * gates and the same hydration, so the invariants in
     * {@see getTagFeed()}'s docblock hold here word for word, including
     * its three deliberate widenings over /feed/hot, all from §F-02 being
     * read as this viewer: the VIEWER'S OWN restricted posts (F-269),
     * level-20 (members-only) posts by any author, and level-30 posts by
     * the viewer's friends (none in production). No post this viewer may
     * not see can appear here.
     *
     * ⚠ It never reads or writes the shared anonymous cache. Anonymous
     * (`$viewerId <= 0`) is sent to the cached getHotFeed() instead,
     * which answers it with identical visibility for the price of a
     * cache read.
     *
     * ⚠ Uncached on purpose: the payload is one viewer's. Callers ask for
     * the few items they show (cold start asks for two), so the cost is
     * one small candidate read plus hydration of those items.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    public function getHotFeedForViewer(int $viewerId, int $limit = self::HOT_WARM_LIMIT): array
    {
        if ($viewerId <= 0) {
            return $this->getHotFeed(null, $limit, 0);
        }

        return $this->personalizedHotFeed($viewerId, null, null, $limit);
    }

    /**
     * The hot feed's visibility, read and hydrated for one viewer: the
     * body shared by {@see getTagFeed()} (a hashtag) and
     * {@see getHotFeedForViewer()} (no hashtag). `$hashtag` is forwarded
     * to bcc-core as a pure NARROWING predicate, and null means no
     * narrowing. Every invariant is stated on getTagFeed().
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    private function personalizedHotFeed(int $viewerId, ?string $hashtag, ?string $cursor, int $limit): array
    {
        // Visibility gates — computed IDENTICALLY to getHotFeed (see docblock),
        // which now includes NOT computing a restricted-group list: the
        // `$excludedGroupIds` parameter below is a no-op in bcc-core, so the
        // `public_all` gate is what holds the hot-feed parity. Changing one of
        // the two methods here without the other breaks the stated invariant.
        //
        // F-297: the viewer's mutual blocks are merged into the SQL exclusion
        // too, as getFeed() does. Excluding more authors can only NARROW the
        // gated set, so the hot-feed parity invariant still holds; what it
        // buys is that a tag dominated by an author the viewer blocked no
        // longer reads back as an empty page (the exact filter below used to
        // be the only block filter on this surface).
        // F-438 / F-455: a list that could not be read throws (503), never
        // an unfiltered or silently emptied page; see viewerExclusions().
        $exclusions = $this->viewerExclusions($viewerId);
        $excluded   = $exclusions->excludedAuthorIds();
        $hidden     = $exclusions->hiddenActivityIds();

        // §F-02 per-post visibility, enforced UNCONDITIONALLY here too —
        // deliberately NOT through postVisibilityArgs(), so no admin exemption
        // applies on this surface.
        //
        // The reason is the hot-feed parity invariant in the docblock: an
        // exempt reader seeing a restricted post here that /feed/hot
        // withholds would break it, and the hot feed cannot grant the
        // same exemption (its payload is shared — see buildHotFeed()).
        // Of the two ways to make the surfaces agree, this is the one
        // that cannot leak.
        //
        // ⚠ The real `$viewerId` still reaches the gate, because it is
        // the same argument the query already takes. So this feed widens
        // by exactly THREE things relative to the anonymous hot feed: the
        // viewer's OWN posts, level-20 (members-only) posts by any author
        // (level 20 admits every signed-in viewer), and level-30 posts by
        // the viewer's friends (none in production — see ProfileAccess).
        // Each is a post the gate admits for THIS viewer, which is what
        // the invariant protects; getTagFeed()'s docblock lists them
        // rather than leaving the literal wording to carry it.
        $friendIds = $viewerId > 0
            ? (PeepSoFriendGate::viewerFriendIdList($viewerId) ?: null)
            : null;
        $payload = self::fetchPastBlockedPages(
            fn (?string $pageCursor): array => $this->activityFeed->getFeed(
                $viewerId,
                ActivityFeedService::SCOPE_FOR_YOU,
                $pageCursor,
                $limit,
                $excluded === [] ? null : $excluded,
                $hidden === []   ? null : $hidden,
                null,
                null,
                null,
                $hashtag,
                viewerFriendIds: $friendIds,
                enforcePostVisibility: true
            ),
            $cursor,
            $viewerId
        );

        // ⚠⚠ F-54: THIS SURFACE HAD NO BLOCK FILTERING AT ALL, which is a
        // §K1 gap rather than a cap problem. The docblock above says the
        // gates are "computed IDENTICALLY to getHotFeed" — and that is how
        // it happened: the hot feed is ANONYMOUS (`viewerId` 0, globally
        // cached), so it has no block list to apply, and the tag feed was
        // modelled on it while taking a real `$viewerId`.
        //
        // ⇒ That parity is deliberately broken here, because the two
        // methods do not have the same inputs. The reputation and hidden
        // gates stay identical; the viewer-specific one cannot, and could
        // never have been shared with a globally cached anonymous feed.
        // The exact filter runs inside fetchPastBlockedPages() above.

        $payload['items'] = $this->hydrateFeedItems($payload['items'], $viewerId);
        return $payload;
    }

    /**
     * Personalized feed (§N6) — auth-required, four scopes. 'groups' ("My
     * Groups", F-416) reads under each room's rules, see getMyGroupsFeed().
     *
     * @param 'for_you'|'following'|'signals'|'groups' $scope
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     * @throws ActivityReadFailedException when an exclusion list, the activity or the membership read did not run
     */
    public function getFeed(int $viewerId, string $scope, ?string $cursor = null, int $limit = 20): array
    {
        // ⚠ The LITERAL, not ActivityFeedService::SCOPE_GROUPS: this line
        // runs on EVERY scope, and against a bcc-core that predates F-416 the
        // constant does not exist, so naming it here would turn every feed
        // read into a fatal error instead of failing only the new scope.
        if ($scope === 'groups') {
            return $this->getMyGroupsFeed($viewerId, $cursor, $limit);
        }

        // The §O4.1 caution list, plus §K1 mutual-invisibility: hide both
        // directions of any block this viewer is part of. Users this viewer
        // blocks disappear from the feed; users who blocked this viewer also
        // disappear (so they can't quietly haunt the For You tab via
        // shared-follow paths).
        //
        // §K1 Phase C — moderation hide. Cached + bounded; merged at the
        // act_id level (not author level) so a single bad post is hidden
        // without suppressing the author's other content.
        //
        // F-438 / F-455: a list that could not be read throws (503), never
        // an unfiltered or silently emptied page; see viewerExclusions().
        $exclusions = $this->viewerExclusions($viewerId);
        $excluded   = $exclusions->excludedAuthorIds();
        $hidden     = $exclusions->hiddenActivityIds();

        // Group posts: no exclusion list is computed here. The gate is in
        // bcc-core's getActivities(): a group-tagged post reaches this
        // non-group read only with `_bcc_post_visibility = 'public_all'`,
        // and the F-23 syndication gate (on the STRICT non-open set) drops
        // one made while its group was open once the group closes. The
        // `$excludedGroupIds` parameter there is inert; see its @param.

        // §F-02 per-post visibility — a post is readable only at the
        // STRICTER of its own act_access and its author's profile level,
        // so turning a profile to "friends" or "only me" narrows posts
        // already written under it. Admins read unenforced; see
        // ProfileAccess::postVisibilityArgs().
        [$friendIds, $enforceF02] = ProfileAccess::postVisibilityArgs($viewerId);

        $watched = $scope === 'following' ? $this->watchedPages($viewerId) : [];

        // ⚠ F-54: EXACT mutual-block filter over each page's authors. The
        // `$excluded` list above is a cheap pre-filter and is NOT sufficient
        // — see keepUnblockedOrNull(). F-297: a page it empties is
        // read past, see fetchPastBlockedPages().
        $payload = self::fetchPastBlockedPages(
            fn (?string $pageCursor): array => $this->activityFeed->getFeed(
                $viewerId,
                $scope,
                $pageCursor,
                $limit,
                $excluded === [] ? null : $excluded,
                $hidden === []   ? null : $hidden,
                ...$watched,
                viewerFriendIds: $friendIds,
                enforcePostVisibility: $enforceF02
            ),
            $cursor,
            $viewerId
        );

        $payload['items'] = $this->hydrateFeedItems($payload['items'], $viewerId);
        return $payload;
    }

    /**
     * The pages whose own posts belong in the viewer's "Following", as the
     * argument bcc-core's getFeed() takes: the pages they watch and may
     * open, whoever runs them. A page's own posts are its announcements and
     * the posts written for it. What the person who runs it writes elsewhere
     * takes a follow of that person.
     *
     * Empty when the viewer watches no such page, and when this bcc-core
     * does not read watched pages yet: an unknown named argument would end
     * every feed read in a fatal.
     *
     * @return array{watchedPageIds?: list<int>}
     * @throws ActivityReadFailedException when the watched pages could not be read
     */
    private function watchedPages(int $viewerId): array
    {
        $max = ActivityFeedService::class . '::WATCHED_PAGES_MAX';
        if ($viewerId <= 0 || !defined($max)) {
            return [];
        }

        try {
            $pageIds = ($this->pageFollows ??= new PageFollowRepository())
                ->findPageIdsForUser($viewerId, (int) constant($max));
        } catch (RepositoryReadFailure) {
            throw new ActivityReadFailedException('[bcc-trust] FeedRankingService: the watched pages could not be read.');
        }
        $pageIds = PageAccess::openableAmong($pageIds, $viewerId);

        return $pageIds === [] ? [] : ['watchedPageIds' => $pageIds];
    }

    /**
     * Every member's articles, newest first. Backs `GET /articles`.
     *
     * The For You read, narrowed to the blog module in the query, so every
     * rule of a feed holds here: moderation-hidden, caution-tier, blocked and
     * suspended authors are out, and an article in a group shows only when it
     * was marked public to everyone. On top of that:
     *
     *   - accounts staff keep off public surfaces are out, as on /feed/hot;
     *   - members who switched Blogs off on their profile are out, for
     *     everyone, themselves included (owner's decision, 2026-12-22);
     *   - an author's profile level always applies, to an admin too: this is a
     *     public page, not a moderation view.
     *
     * Members who asked to stay out of search engines ARE listed (owner's
     * decision, 2026-12-22): that choice is about search engines, and their
     * article pages stay `indexable: false`.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     * @throws ActivityReadFailedException when an exclusion list, the Blogs switches or the articles could not be read
     */
    public function getArticles(int $viewerId, ?string $cursor = null, int $limit = 20): array
    {
        $blogModule = PeepSoActivityWriter::getNumericId('blog');
        if ($blogModule === null || !self::coreFiltersByModule()) {
            throw new ActivityReadFailedException('[bcc-trust] FeedRankingService: this bcc-core cannot list one kind of post.');
        }

        $exclusions  = $this->viewerExclusions($viewerId);
        $excluded    = self::mergeAuthorIds($exclusions->excludedAuthorIds(), $this->excludedAuthorsOrThrow());
        $hidden      = $exclusions->hiddenActivityIds();
        [$friendIds] = ProfileAccess::postVisibilityArgs($viewerId);

        $payload = self::fetchPastFilteredPages(
            fn (?string $pageCursor): array => $this->activityFeed->getFeed(
                $viewerId,
                ActivityFeedService::SCOPE_FOR_YOU,
                $pageCursor,
                $limit,
                $excluded === [] ? null : $excluded,
                $hidden === []   ? null : $hidden,
                viewerFriendIds: $friendIds,
                enforcePostVisibility: true,
                onlyModuleIds: [$blogModule]
            ),
            $cursor,
            $viewerId,
            [...self::pageFilters(), self::keepBlogsShownOrThrow(...)]
        );

        $payload['items'] = $this->hydrateFeedItems($payload['items'], $viewerId);

        return $payload;
    }

    /**
     * Drop the articles of members who switched Blogs off. One read per page.
     *
     * ⚠ Throws where the other page filters answer an empty page: this list is
     * public and its signed-out copy is shared, so an outage must not be
     * served as "no articles here yet".
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     * @throws ActivityReadFailedException when the switches could not be read
     */
    private static function keepBlogsShownOrThrow(array $items, int $viewerId): array
    {
        unset($viewerId); // The same answer for everyone.

        $off = ProfileSectionVisibility::switchedOffAmongOrUnknown(
            ProfileSectionVisibility::SECTION_BLOGS,
            self::authorIdsOf($items)
        );
        if ($off === null) {
            throw new ActivityReadFailedException('[bcc-trust] FeedRankingService: the Blogs switches could not be read.');
        }

        return array_values(array_filter(
            $items,
            static fn (array $item): bool => !in_array(self::authorIdOf($item), $off, true)
        ));
    }

    /**
     * Does the bcc-core on this server take the module list? An older one
     * would end in a fatal "unknown named parameter".
     */
    private static function coreFiltersByModule(): bool
    {
        foreach ((new \ReflectionMethod(ActivityFeedService::class, 'getFeed'))->getParameters() as $parameter) {
            if ($parameter->getName() === 'onlyModuleIds') {
                return true;
            }
        }

        return false;
    }

    /**
     * "My Groups" (F-416, user decision 2026-11-18): the posts of every group
     * and Hall the viewer is an ACTIVE member of. Backs `GET /feed?scope=groups`.
     *
     * ⭐ ONE PRINCIPLE: the union of the viewer's own rooms, each post under
     * its ROOM's rules. It must never show more or less than the member
     * would see by opening the room ({@see getGroupFeed()}). So:
     *
     *   - membership: published groups, ranked so a ban beside a stale member
     *     row wins (F-354), at most the 200 most recently joined
     *     ({@see PeepSoGroupRepository::getActiveMemberGroupIdsOrFail()});
     *   - a MEMBER read: members_only posts included, no public_all gate,
     *     both Hall channels (main and ranked — the room only splits them
     *     into two tabs);
     *   - §F-02 is NOT enforced, exactly as in the room. Ratified 2026-11-18
     *     as within the 2026-11-12 decision's intent: its "/feed keeps F-02"
     *     line is about the mixed feed surfacing group posts to NON-members,
     *     while this scope only ever returns posts from rooms the viewer is a
     *     member of;
     *   - the §O4.1 shadow-limit applies except in the rooms that lift it,
     *     decided per room by the same {@see roomLiftsShadowLimit()} the room
     *     itself uses (NFT holder rooms today);
     *   - blocks in both directions and the moderation-hidden list apply
     *     everywhere, as in every feed. The module gate is the repository's
     *     default public-feed allow-list.
     *
     * No groups → an empty page (has_more false), not an error. A membership
     * read that did not run THROWS, so the endpoint answers a retryable 503
     * instead of telling a member they are in no group.
     *
     * ⚠ Needs bcc-core with F-416 (deploy order: core first). An older core
     * has none of this scope's API, so the scope answers the same retryable
     * 503 until core deploys, never an uncaught Error (a 500 plus WordPress's
     * recovery-mode email). Every other scope is unaffected.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     * @throws ActivityReadFailedException
     */
    private function getMyGroupsFeed(int $viewerId, ?string $cursor, int $limit): array
    {
        if (!self::coreServesMyGroups()) {
            throw new ActivityReadFailedException(
                '[bcc-trust] FeedRankingService: "My Groups" needs bcc-core with F-416 (ActivityFeedService::SCOPE_GROUPS); this core predates it.'
            );
        }

        $empty = ['items' => [], 'pagination' => ['next_cursor' => null, 'has_more' => false]];
        if ($viewerId <= 0) {
            return $empty;
        }

        $groupIds = PeepSoGroupRepository::getActiveMemberGroupIdsOrFail($viewerId, ActivityFeedService::MEMBER_GROUPS_CAP);
        if ($groupIds === null) {
            throw new ActivityReadFailedException(
                '[bcc-trust] FeedRankingService: the "My Groups" membership read failed. An empty result here is NOT "a member of nothing".'
            );
        }
        if ($groupIds === []) {
            return $empty;
        }

        // The room's own shadow-limit decision, asked per room.
        $liftsShadowLimit = [];
        foreach ($this->groupContextResolver->forManyGroups($groupIds) as $groupId => $ctx) {
            if (self::roomLiftsShadowLimit($ctx)) {
                $liftsShadowLimit[] = $groupId;
            }
        }

        // F-438 / F-455: a list that could not be read throws (503), never
        // an unfiltered or silently emptied page; see viewerExclusions().
        // The caution list stays apart here: it is the SOFT exclusion, lifted
        // in the rooms that lift it.
        $exclusions      = $this->viewerExclusions($viewerId);
        $blockExclusions = $exclusions->blockedAuthorIds();
        $caution         = $exclusions->cautionedAuthorIds();
        $hidden          = $exclusions->hiddenActivityIds();

        // ⚠ F-54: EXACT mutual-block filter over each page's authors; the
        // block list above is only the cheap pre-filter. F-297: a page it
        // empties is read past, see fetchPastBlockedPages().
        $payload = self::fetchPastBlockedPages(
            fn (?string $pageCursor): array => $this->activityFeed->getFeed(
                $viewerId,
                ActivityFeedService::SCOPE_GROUPS,
                $pageCursor,
                $limit,
                $blockExclusions === [] ? null : $blockExclusions,
                $hidden === []          ? null : $hidden,
                onlyForGroupIds: $groupIds,
                softExcludedAuthorIds: $caution === [] ? null : $caution,
                softExclusionExemptGroupIds: $liftsShadowLimit === [] ? null : $liftsShadowLimit
            ),
            $cursor,
            $viewerId
        );

        $payload['items'] = $this->hydrateFeedItems($payload['items'], $viewerId);
        return $payload;
    }

    /**
     * Does this ROOM lift the §O4.1 reputation shadow-limit for its own
     * posts? The ONE decision {@see getGroupFeed()},
     * {@see getMyGroupsFeed()} and the permalink ({@see visibleActivity()},
     * F-451) share. So a room's ACTIVE MEMBER never sees a post in the room
     * that "My Groups" hides or that 404s by link. The permalink lifts the
     * limit for active members only: a non-member who can read a
     * non-secret room's feed sees the post there but still gets a 404 by
     * link. That split is intended, the fail-safe direction.
     *
     * Today: NFT holder rooms. There the on-chain gate plus membership IS the
     * moderation boundary, so a verified low-trust holder is not hidden from
     * the fellow holders of the room they qualified for. See getGroupFeed()
     * for the full reasoning.
     */
    private static function roomLiftsShadowLimit(?GroupContext $ctx): bool
    {
        return $ctx !== null && $ctx->isHolderGroup();
    }

    /**
     * Does the installed bcc-core serve "My Groups" (F-416)? SCOPE_GROUPS
     * ships in the same core change as getActiveMemberGroupIdsOrFail(),
     * MEMBER_GROUPS_CAP and getFeed()'s three new parameters, so it stands
     * for all of them. The same probe as AccountCredentialCheck::coreHasPurposes().
     */
    private static function coreServesMyGroups(): bool
    {
        return defined(ActivityFeedService::class . '::SCOPE_GROUPS');
    }

    /**
     * What $viewerId's reads exclude before any post is read: the §O4.1
     * caution list (without the viewer), §K1 blocks both ways, and the §K1-C
     * moderation-hidden list. Every per-viewer surface here starts with it.
     *
     * ⚠ F-438 / F-455: A LIST THAT COULD NOT BE READ THROWS, so the route
     * answers 503 instead of reading without that filter. Both block reads
     * used to answer [] on a failed query ("blocks nobody"), so the SQL
     * pre-filter silently dropped every block. The exact per-page check
     * (F-54) then emptied the page: a list feed answered 200 with no items
     * and the permalink 404'd, telling the reader the post or the feed was
     * empty. A hidden list with no last-good copy threw RepositoryException,
     * which no route caught: a 500.
     *
     * ⚠ THE SAME ANSWER FOR EVERY ID. Nothing here depends on which post or page is
     * asked for, so the 503 is the same for an id that exists and one that
     * doesn't. Checks that run AFTER a row is read keep answering as if the
     * row were not there (404, or an empty page), never 503 (security's rule
     * for /feed/:id; see visibleActivity() and fetchPastBlockedPages()).
     *
     * PUBLIC so a caller that must answer "unavailable" before its own
     * lookup can probe first and pass the result on to getActivityById():
     * the shortcode permalink (so every code gets the same answer) and a
     * repost's root check.
     *
     * @throws ActivityReadFailedException when a block list or the moderation-hidden list could not be read
     */
    public function viewerExclusions(int $viewerId): ViewerExclusions
    {
        return new ViewerExclusions(
            $viewerId,
            $this->cautionListExceptViewer($viewerId),
            self::blockedEitherWayOrThrow($viewerId),
            $this->hiddenIdsOrThrow()
        );
    }

    /**
     * Single-activity permalink (post-detail). Same visibility gates as
     * `getFeed()` for the act-level/author-level channels (§O4.1
     * shadow-limit, §K1 mutual block, §K1 Phase C moderation hide) —
     * computed identically and passed into
     * `ActivityFeedService::getActivityById()` as a post-fetch check,
     * since a single-row-by-id lookup has no SQL `NOT IN` list to narrow.
     *
     * No group exclusion list is computed here either: on the non-group
     * path such a list is inert in
     * `PeepSoActivityRepository::getActivities()` (the per-post
     * `_bcc_post_visibility` gate supersedes it — see that method's
     * docblock), and bcc-core's `getActivityById()` enforces that same
     * gate directly. Mirroring it here would just reproduce dead weight.
     *
     * ⚠ §F-02 IS NOT THE DECIDER FOR A GROUP-TAGGED POST (user decision,
     * 2026-11-12). Inside a group a post follows the GROUP's rules, and
     * profile privacy hides posts on the main feed, the profile and the
     * blog only. So a post the room shows must not 404 by link merely
     * because its author's profile is restricted — see
     * {@see groupTaggedDespiteProfileLevel()} for the second look that
     * implements it, and `getGroupFeed()` for the matching room-side
     * carve-out. The two are deliberately consistent now; change both.
     *
     * @param ViewerExclusions|null $exclusions this viewer's lists, when the
     *        caller already probed them ({@see viewerExclusions()}); null reads
     *        them here. One built for another viewer is ignored and re-read.
     *        APPENDED, so an older bcc-trust caller is unaffected.
     * @return array<string, mixed>|null
     * @throws ActivityReadFailedException when an exclusion list or the post read did not run
     */
    public function getActivityById(int $actId, int $viewerId, ?ViewerExclusions $exclusions = null): ?array
    {
        // The permalink's viewer IS the request's user: the exemption is theirs.
        $item = $this->visibleActivity($actId, $viewerId, null, $exclusions);
        if ($item === null) {
            return null;
        }

        $hydrated = $this->hydrateFeedItems([$item], $viewerId);
        return $hydrated[0] ?? null;
    }

    /**
     * May $viewerId open $actId's permalink? Exactly what `getActivityById()`
     * answers when $viewerId makes the request, without paying for the
     * hydration: every gate is in visibleActivity(), which both methods
     * share.
     *
     * ⚠ This used to say "hydration only decorates and never drops an
     * item". That was already untrue — F-89 drops a `page_claim` whose
     * claim is no longer verified, and F-88 a removed review, both inside
     * hydration — so for those two cases canView() answers yes for a post
     * getActivityById() then refuses. That divergence is PRE-EXISTING and is
     * left as it is rather than quietly changed here.
     *
     * ⚠⚠ It is also why the claim-date rule is applied in
     * visibleActivity() and NOT in hydration: a mention bell is owed only to
     * a member the permalink would show the post to, so a drop that only
     * hydration knew about would bell a member toward a 404.
     * {@see PageClaimVisibility}.
     *
     * For a caller that needs only the yes/no: a mention bell is owed only
     * to a member the post's own permalink would show it to
     * (NotificationDispatcher::dispatchMentionsFor()).
     *
     * ⚠ $viewerId is usually NOT the request's user: a mentionee, asked
     * about during the author's request. So the admin exemption is the
     * VIEWER's own, never the current user's. Taken from an admin author,
     * it would read a member's audience unenforced (a followers-only post
     * would bell a non-friend) and skip the group second look (a room post
     * would bell no member at all).
     *
     * Throws ActivityReadFailedException, as getActivityById() does, when
     * the read did not run: "unknown" is not "no", and each caller decides
     * which way to fail.
     */
    public function canView(int $actId, int $viewerId): bool
    {
        return $this->visibleActivity(
            $actId,
            $viewerId,
            ProfileAccess::userIsExemptFromVisibility($viewerId)
        ) !== null;
    }

    /**
     * The permalink's visibility gates, before hydration: the shared core of
     * getActivityById() and canView(), so the two cannot disagree. See
     * getActivityById() for what each gate is.
     *
     * F-438: the lists are read first, through viewerExclusions(), and one
     * that could not be read throws (503) before the post is looked up, so
     * the answer cannot depend on the id. Every check after the read answers
     * null (the same 404 as a missing id) when it cannot run: the F-54 exact
     * block check, the §F-02 and group second look, and the F-451 room
     * membership.
     *
     * @param bool|null $viewerIsExempt the viewer's admin exemption; null =
     *        the current user's (only when the viewer is the request's user)
     * @param bool $callerChecksSuspension true ONLY for a caller that runs
     *        {@see keepUnsuspended()} over its whole page afterwards
     *        (hydrateFeedItems(), for the roots of a page's reposts)
     * @return array<string, mixed>|null
     * @throws ActivityReadFailedException when an exclusion list or the post read did not run
     */
    private function visibleActivity(
        int $actId,
        int $viewerId,
        ?bool $viewerIsExempt,
        ?ViewerExclusions $exclusions = null,
        bool $callerChecksSuspension = false
    ): ?array {
        // A caller's probe is reused only when it was read for THIS viewer:
        // another viewer's lists would apply their blocks and miss this one's.
        if ($exclusions === null || $exclusions->viewerId() !== $viewerId) {
            $exclusions = $this->viewerExclusions($viewerId);
        }
        $caution = $exclusions->cautionedAuthorIds();
        $hidden  = $exclusions->hiddenActivityIds();

        // §F-02 — load-bearing HERE above all. A permalink that served
        // what the feed withholds is the whole reason bcc-core puts this
        // predicate in both readers; enforcing on the feed alone would
        // move the leak rather than close it.
        [$friendIds, $enforceF02] = ProfileAccess::postVisibilityArgs($viewerId, $viewerIsExempt);

        $item = $this->permalinkRead(
            $actId,
            $viewerId,
            $exclusions->excludedAuthorIds(),
            $hidden,
            $friendIds,
            $enforceF02
        );

        // F-451 (main agent's decision, 2026-11-19): the room's own
        // shadow-limit rule. A room that lifts the §O4.1 shadow-limit for
        // its posts (roomLiftsShadowLimit(): NFT holder rooms) shows a
        // caution-tier member's post in the room and in My Groups, so it must
        // not 404 by link for a fellow member, and the mention gate
        // (canView()) follows. The THIRD look re-reads without the caution
        // list (blocks and the moderation-hidden list still apply, and so
        // does every other gate), and keeps the post only when it is in such
        // a room AND $viewerId is an active member there. Everywhere else the
        // caution list's refusal stands.
        //
        // Taken by an exempt (admin) viewer too: it is the ROOM's rule, not
        // the §F-02 profile rule, and it still needs the viewer's own
        // membership. Only reachable when a caution list exists to lift.
        if ($item === null && $caution !== []) {
            $lifted = $this->permalinkRead(
                $actId,
                $viewerId,
                $exclusions->blockedAuthorIds(),
                $hidden,
                $friendIds,
                $enforceF02
            );
            if ($lifted !== null && $this->viewerIsMemberOfARoomThatLiftsTheShadowLimit($lifted, $viewerId)) {
                $item = $lifted;
            }
        }

        if ($item === null) {
            return null;
        }

        // ⚠ F-54: the same exact checks, on a single row: every page filter
        // ({@see pageFilters()}). This method's contract is already "404
        // rather than leak", so a blocked author, and a SECRET page's
        // announcement for a viewer the page does not admit, become a 404
        // exactly as a missing post does. That covers both permalink routes
        // (`/feed/{id}` and the shortcode alias share this call).
        //
        // ⚠ It runs on whichever look produced $item, the F-451 third look
        // included, so no look can serve what a page filter drops.
        //
        // ⚠ A filter whose OWN read fails also lands here as a 404, not the
        // F-275 503: the block read and the announcement page read fail
        // closed by dropping. Only the reads BEFORE the post throw: the
        // exclusion lists (F-438, viewerExclusions()) and the activity read.
        // A check here is reached only for a post that exists and passed
        // every gate above, so it answers exactly as a missing id does
        // (security, F-438).
        $filters = $callerChecksSuspension ? self::pageFiltersBeforeSuspension() : self::pageFilters();
        if ((self::filterPage([$item], $viewerId, $filters) ?? []) === []) {
            return null;
        }

        // The claim-date rule, applied at the GATE so getActivityById() and
        // canView() cannot disagree about it — see this method's own
        // docblock and {@see PageClaimVisibility}. A withheld claim post
        // answers exactly as a missing id does, which is the same posture
        // every check above takes (security, F-438): the answer must not
        // tell the caller that the post exists.
        //
        // ⚠ So a shared link to someone else's claim post now 404s. That is
        // the owner's decision (2026-12-03) and the honest one: a date one
        // URL away is not hidden, and these are automatic posts rather than
        // a member's writing. The claimant's own link still works.
        if (PageClaimVisibility::hiddenFrom($item, $viewerId)) {
            return null;
        }

        return $item;
    }

    /**
     * One permalink read under the author exclusion list $excluded:
     * bcc-core's gated read, then the §F-02 group second look when the gate
     * ran. A refusal there may have been the author's PROFILE level
     * withholding a post whose room shows it. Only reachable when the gate
     * actually ran ($enforceF02), so an exempt reader costs no second query,
     * and only a GROUP-tagged post can be recovered.
     *
     * @param list<int>      $excluded
     * @param list<int>      $hidden
     * @param list<int>|null $friendIds
     * @return array<string, mixed>|null
     */
    private function permalinkRead(
        int $actId,
        int $viewerId,
        array $excluded,
        array $hidden,
        ?array $friendIds,
        bool $enforceF02
    ): ?array {
        $item = $this->activityFeed->getActivityById(
            $actId,
            $viewerId,
            $excluded === [] ? null : $excluded,
            $hidden === []   ? null : $hidden,
            viewerFriendIds: $friendIds,
            enforcePostVisibility: $enforceF02
        );

        if ($item === null && $enforceF02) {
            $item = $this->groupTaggedDespiteProfileLevel($actId, $viewerId, $excluded, $hidden);
        }

        return $item;
    }

    /**
     * F-451: is $item in a room that lifts the §O4.1 shadow-limit
     * ({@see roomLiftsShadowLimit()}, the room's own decision) of which
     * $viewerId is an ACTIVE member? Any of the post's rooms qualifies, as a
     * double-tagged post is in each of them.
     *
     * ⚠ $viewerId, never the request's user: canView() asks on a mentionee's
     * behalf during the author's request. The membership read is the F-354
     * ranked one, so a ban beside a stale member row wins.
     *
     * ⚠ A membership read that FAILS is "not lifted" (logged), never a 503.
     * This read is reached only for an EXISTING post in a room that lifts the
     * limit, so a 503 here would answer differently from a missing id and
     * tell the caller both facts (security's rule for /feed/:id, raised in
     * F-438's design). The post answers the same 404 as a missing id, and
     * canView() gives no bell. The fail-closed direction holds: a lift is
     * never granted on a read that did not run.
     *
     * @param array<string, mixed> $item
     */
    private function viewerIsMemberOfARoomThatLiftsTheShadowLimit(array $item, int $viewerId): bool
    {
        // The room marker lives on the BACKING wp_post (external_id), never
        // the act_id (audit H-B1).
        $postId = is_int($item['external_id'] ?? null) ? $item['external_id'] : 0;
        if ($postId <= 0 || $viewerId <= 0) {
            return false;
        }

        $groupIds = [];
        foreach ((array) get_post_meta($postId, 'peepso_group_id', false) as $raw) {
            $groupId = is_numeric($raw) ? (int) $raw : 0;
            if ($groupId > 0) {
                $groupIds[$groupId] = true;
            }
        }

        foreach (array_keys($groupIds) as $groupId) {
            if (!self::roomLiftsShadowLimit($this->groupContextResolver->forGroup($groupId))) {
                continue;
            }
            $status = PeepSoGroupRepository::getMembershipStatusOrFail($viewerId, $groupId);
            if ($status === false) {
                Logger::warning('[FeedRankingService] room membership unreadable; shadow-limit not lifted (F-451)', [
                    'viewer_id' => $viewerId,
                    'group_id'  => $groupId,
                ]);
                continue;
            }
            if (is_string($status) && str_starts_with($status, 'member')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Re-ask for a permalink that the §F-02 profile gate refused, and
     * return it ONLY when it is a GROUP-tagged post.
     *
     * Per the 2026-11-12 user decision, a group post's audience is
     * decided by the group, not by its author's profile level. The room
     * (`getGroupFeed()`) does not apply §F-02, so the permalink must not
     * either — otherwise a post a fellow member is reading in the room
     * 404s the moment they share the link to it.
     *
     * ⚠⚠ THIS IS NOT AN UNGATED READ, and the fail-closed property is
     * the whole of it, so state it precisely. The re-ask drops TWO
     * bcc-core predicates and replaces the second with this layer's own:
     *
     *   1. §F-02 (`enforcePostVisibility: false`) — dropped, and NOT
     *      replaced. That is the point of the method. It is contained by
     *      the `peepso_group_id` check below: a non-group post is
     *      refused, so §F-02's answer stands on every other surface.
     *   2. the group-tagged branch of
     *      `ActivityFeedService::isVisibleGlobally()`
     *      (`deferGroupVisibilityToCaller: true`) — dropped, and
     *      REPLACED by `canSeeHydratedItem()`, which applies the group's
     *      own rule: membership for a closed group, a refusal for a
     *      secret non-member, and the `public_group`/`public_all` teaser
     *      filter for a non-member who can see the group at all. That is
     *      the same rule the room applies, which is the entire objective.
     *
     * ⚠ Passing (2) WITHOUT that replacement would turn every
     * closed-group post into a public permalink. The two belong together
     * and neither is safe alone.
     *
     * Everything else bcc-core applies is untouched and still runs inside
     * the same call: the module allowlist, `act_status = publish`, and
     * the excluded-author and hidden-activity lists.
     *
     * ⭐ WHAT THIS FIXED, for the record: before it, a `members_only`
     * post — the DEFAULT for a group post — 404'd by link for everyone
     * including the members reading it in the room, because bcc-core's
     * permalink admitted only `public_all`. Members can now open their
     * own group's posts by link; a non-member still cannot.
     *
     * @param list<int> $excluded
     * @param list<int> $hidden
     * @return array<string, mixed>|null
     */
    private function groupTaggedDespiteProfileLevel(
        int $actId,
        int $viewerId,
        array $excluded,
        array $hidden
    ): ?array {
        $candidate = $this->activityFeed->getActivityById(
            $actId,
            $viewerId,
            $excluded === [] ? null : $excluded,
            $hidden === []   ? null : $hidden,
            // Explicitly inert: bcc-core reads the friend list only when
            // the gate below is true.
            viewerFriendIds: null,
            enforcePostVisibility: false,
            // ⚠⚠ THE DEBT THIS TAKES ON. bcc-core now stops deciding the
            // group-tagged case and hands the row over, which means the
            // group's OWN rule is owed below. Passing this without the
            // `canSeeHydratedItem()` check would turn every closed-group
            // post into a public permalink.
            deferGroupVisibilityToCaller: true
        );
        if ($candidate === null) {
            return null;
        }

        // The group marker lives on the BACKING wp_post, which is
        // `external_id` — never the act_id. Keying on act_id reads meta
        // off an unrelated low-numbered post (audit H-B1, the same trap
        // FeedHydrationPipeline::hydrateGroupContexts() documents).
        $postId = is_int($candidate['external_id'] ?? null) ? $candidate['external_id'] : 0;
        if ($postId <= 0) {
            return null;
        }

        // Not group-tagged ⇒ §F-02's refusal stands. This check cannot be
        // folded into the group rule below, because that rule answers TRUE
        // for a non-group post — it is a group question and says nothing
        // about profile visibility.
        if ((int) get_post_meta($postId, 'peepso_group_id', true) <= 0) {
            return null;
        }

        // The group's full rule, the same one the room applies: membership
        // for closed groups, 404 for a secret non-member, and the
        // `public_group`/`public_all` teaser filter for a non-member who
        // can see the group at all.
        return $this->reportVisibility()->canSeeHydratedItem($viewerId, $candidate)
            ? $candidate
            : null;
    }

    /**
     * Per-author wall (§3.1 Activity tab on /u/:handle).
     *
     * Same hydration chain as `getFeed()` so the per-user wall and the
     * global feed render identically — wall is just a one-author slice
     * of the same stream.
     *
     * Exclusions: §O4.1 caution/risky still applies even on a wall (a
     * caution-tier author's wall reads as empty for everyone). §K1
     * mutual-block invisibility also applies — the viewer's block list
     * suppresses the wall when the wall owner is on it. §K1-C per-row
     * moderation hide is honored too.
     *
     * F-341: the profile SECTION switches reach this tab as well. With
     * Blogs switched off, the member's blog posts leave their Activity tab
     * and not merely their Blogs tab — the Activity tab is the DEFAULT tab
     * a visitor lands on, so leaving it unfiltered would have made the
     * switch cosmetic. Reviews behaves the same way, for the reviews the
     * member WROTE. Both stay visible in ordinary feeds and at their own
     * permalink: the switch is a statement about the member's PROFILE.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    public function getActivityForAuthor(int $authorId, int $viewerId, ?string $cursor = null, int $limit = 20): array
    {
        // ⚠ F-54: EXACT mutual-block filter over each page's authors (the
        // exclusion list in the read is a cheap pre-filter and is NOT
        // sufficient — see keepUnblockedOrNull()), and every other page
        // filter: a SECRET page's announcements leave its operator's wall
        // for a viewer the page does not admit. A page they empty is read
        // past (F-297), which a wall now needs too: an operator's recent
        // activity can be a run of notices on a secret page.
        $payload = self::fetchPastBlockedPages(
            $this->authorPages($authorId, $viewerId, $this->viewerExclusions($viewerId), $limit),
            $cursor,
            $viewerId
        );

        $payload['items'] = $this->hydrateFeedItems($payload['items'], $viewerId);
        return $payload;
    }

    /**
     * For each of these members, the module of the newest post $viewerId may
     * see on that member's Activity tab: the same read and page filters as
     * {@see getActivityForAuthor()}, and the steps of hydration that still
     * drop a post ({@see shownItems()}: a removed review, a plain repost of
     * something the viewer may not see). Null when none of the member's last
     * NEWEST_VISIBLE_AMONG listed posts may be seen.
     *
     * One activity read per member and no further pages, and the settings and
     * filters once for all of them: for a handful of members at a time.
     *
     * The caller has already checked that the viewer may see these members;
     * that check of the activity route is not repeated here.
     *
     * @param list<int> $authorIds
     * @return array<int, int|null> member id => module id
     * @throws ActivityReadFailedException when a list, the posts or a filter's own read could not be read: never "nothing visible"
     */
    public function newestVisibleModules(array $authorIds, int $viewerId): array
    {
        if ($authorIds === []) {
            return [];
        }

        // One read each for all of them, instead of one per member below.
        PrivacySettings::prime($authorIds);
        ProfileSectionVisibility::prime($authorIds);
        UserMetaRepository::valuesOrUnknown($authorIds, [HandleService::META_HANDLE]);
        cache_users($authorIds);

        $exclusions = $this->viewerExclusions($viewerId);
        $items      = [];
        $from       = [];
        foreach ($authorIds as $authorId) {
            foreach ($this->authorPages($authorId, $viewerId, $exclusions, self::NEWEST_VISIBLE_AMONG)(null)['items'] as $item) {
                // The module now: the last step may rename a post's kind.
                $kind                       = $item['post_kind'] ?? null;
                $module                     = is_string($kind) ? (self::moduleIdsForKinds([$kind])[0] ?? null) : null;
                $items[]                    = $item;
                $from[(string) $item['id']] = [$authorId, $module];
            }
        }

        // Every filter once, over all these members' posts.
        $kept = self::filterPage($items, $viewerId, self::pageFilters());
        if ($kept === null) {
            throw new ActivityReadFailedException(
                '[bcc-trust] FeedRankingService: a page filter could not be read for a newest-post check. That is NOT "nothing visible".'
            );
        }

        $waiting = [];
        foreach ($kept as $item) {
            $waiting[$from[(string) $item['id']][0]][] = $item;
        }

        // Newest first: a member's next post is looked at only when the last
        // step drops the one before it. The post that stays decides, also
        // when it has no module of its own.
        $out = array_fill_keys($authorIds, null);
        while ($waiting !== []) {
            foreach ($this->shownItems(array_column($waiting, 0), $viewerId, $exclusions) as $item) {
                [$authorId, $module] = $from[(string) $item['id']];
                $out[$authorId]      = $module;
                unset($waiting[$authorId]);
            }
            $waiting = array_filter(array_map(static fn (array $posts): array => array_slice($posts, 1), $waiting));
        }

        return $out;
    }

    /**
     * Reads one member's Activity tab page by page, as $viewerId may see it,
     * before the page filters.
     *
     * F-438 / F-455: $exclusions comes from {@see viewerExclusions()}, where
     * a list that could not be read throws (503), never an unfiltered or
     * silently emptied page.
     *
     * @return callable(?string): array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    private function authorPages(int $authorId, int $viewerId, ViewerExclusions $exclusions, int $limit): callable
    {
        $excluded = $exclusions->excludedAuthorIds();
        $hidden   = $exclusions->hiddenActivityIds();

        // Group posts: as on the main feed, no exclusion list. A wall is a
        // one-author slice of the same stream, gated in bcc-core's
        // getActivities() by `public_all` and the F-23 syndication gate.

        // §F-02 per-post visibility. The wall is where the setting is
        // most likely to be TESTED by its owner — and note that this gate
        // and the profile gate are independent: a level-20 profile stays
        // openable by any signed-in viewer while its level-40 posts do
        // not appear on it.
        [$friendIds, $enforceF02] = ProfileAccess::postVisibilityArgs($viewerId);

        // F-341 — which KINDS this viewer may see on this member's wall.
        // null = every public module, the unchanged query.
        $moduleIds = self::wallModuleIds($authorId, $viewerId);

        return fn (?string $pageCursor): array => $this->activityFeed->getActivityForAuthor(
            $authorId,
            $viewerId,
            $pageCursor,
            $limit,
            $excluded === [] ? null : $excluded,
            $hidden === []   ? null : $hidden,
            viewerFriendIds: $friendIds,
            enforcePostVisibility: $enforceF02,
            moduleIds: $moduleIds
        );
    }

    /**
     * F-341 — the activity modules this viewer may see on this member's
     * Activity tab, or `null` for "every public module" (the unchanged
     * query, and the answer for almost every request).
     *
     * ⚠ FILTERED AS CANDIDATES, NOT AS A PAGE. The list goes into the
     * WHERE through bcc-core's module allowlist. Dropping the rows after
     * the page came back would return SHORT pages and make
     * `has_more`/`next_cursor` describe a page the caller never got, which
     * can end a cursor early and silently lose posts the viewer was
     * entitled to see.
     *
     * ⚠ REUSES {@see ProfileSectionVisibility::hides()} — the single owner
     * of the section switches — rather than reading the meta again. That
     * is what keeps this tab agreeing with the profile payload, the Blogs
     * tab route and the §K2 `*_hidden` flags about who may see what: the
     * owner and §F-02-exempt admins are unaffected because `hides()`
     * already says so, and a member who never touched a switch is
     * unaffected because absent meta means SHOWN.
     *
     * The automatic watch posts leave the same way while the member hides
     * their watchlist ({@see WatchPostVisibility}).
     *
     * ⚠ Only these two sections have a module of their own. About,
     * Verifications, Halls and Operator are profile CONTENT, not activity
     * kinds, so no wall row corresponds to them; Disputes posts
     * (`dispute_signed`) are deliberately left alone, matching the
     * decision that the Reviews switch covers only reviews the member
     * WROTE.
     *
     * @return list<int>|null
     */
    private static function wallModuleIds(int $authorId, int $viewerId): ?array
    {
        $hiddenKinds = [];
        if (ProfileSectionVisibility::hides(ProfileSectionVisibility::SECTION_BLOGS, $authorId, $viewerId)) {
            $hiddenKinds[] = 'blog_excerpt';
        }
        if (ProfileSectionVisibility::hides(ProfileSectionVisibility::SECTION_REVIEWS, $authorId, $viewerId)) {
            $hiddenKinds[] = 'review';
        }
        if (WatchPostVisibility::hides($authorId, $viewerId)) {
            $hiddenKinds[] = WatchPostVisibility::KIND;
        }
        if ($hiddenKinds === []) {
            return null;
        }

        return array_values(array_diff(
            FeedItemNormalizer::publicFeedModuleIds(),
            self::moduleIdsForKinds($hiddenKinds)
        ));
    }

    /**
     * The module ids that render as the given post KINDS.
     *
     * ⚠ Derived from `FeedItemNormalizer::MODULE_TO_KIND` rather than
     * hard-coding 202/204, so this cannot drift from core: a second blog
     * or review module added to that map is dropped by the switch
     * automatically. Hard-coded ids would keep passing their tests while
     * quietly leaking the new module onto a hidden section.
     *
     * ⚠ `is_int()` separates the real SMALLINT module ids from the legacy
     * STRING keys in the same map ('review', 'status', …), which are a
     * read-side shim for callers passing module NAMES and never appear as
     * an `act_module_id`. It is the same test `publicFeedModuleIds()` uses.
     *
     * ⚠ Dropping that test is EQUIVALENT today, and no test can hold it in
     * place — so this is defence, not a covered behaviour, and claiming
     * otherwise would be the sort of false assurance a reviewer rightly
     * distrusts. The reason it is equivalent: this list is the SUBTRAHEND
     * of an `array_diff` over integer module ids, and `array_diff`
     * compares as strings, so a stray 'review' simply matches nothing.
     * It is kept because the day this list is used as an allowlist rather
     * than a subtrahend, a non-numeric entry stops being harmless.
     *
     * @param  list<string> $kinds
     * @return list<int>
     */
    private static function moduleIdsForKinds(array $kinds): array
    {
        $ids = [];
        foreach (FeedItemNormalizer::MODULE_TO_KIND as $moduleId => $kind) {
            if (is_int($moduleId) && in_array($kind, $kinds, true)) {
                $ids[] = $moduleId;
            }
        }

        return $ids;
    }

    /**
     * Page stream — the posts written for one validator page. Backs
     * `GET /bcc/v1/pages/{id}/feed`.
     *
     * Shares the author wall's hydration chain and its two user-level
     * exclusion lists. Neither passes a group exclusion list (on these
     * reads it would be inert; see getActivityForAuthor()).
     *
     * ⚠ That is safe by construction, not by oversight, and the construction
     * is what carries it: `PostsService::createStatus()` refuses a
     * `target_page_id` together with a `group_id` (asserted by
     * `PagePostsIntegrationTest::testPageAndGroupTogetherAreRefusedEvenForTheOperator`),
     * and `stampPageTarget()` is the only writer of `PAGE_TARGET_META`. So a
     * page-marked post always has `group_id = 0` and can never sit inside a
     * closed, secret or NFT-gated group. If anything ever stamps that marker
     * on a group post, this route — `permission_callback => '__return_true'` —
     * has no second line of defence, so add the group exclusion before
     * widening who may write the marker.
     *
     * The candidate set is keyed on the post marker alone, so a post keeps its
     * place after its author stops being the page's operator. Confirming the id
     * is a published validator page is the endpoint's job, before this runs.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    public function getActivityForPage(int $pageId, int $viewerId, ?string $cursor = null, int $limit = 20): array
    {
        // F-438 / F-455: a list that could not be read throws (503), never
        // an unfiltered or silently emptied page; see viewerExclusions().
        $exclusions = $this->viewerExclusions($viewerId);
        $excluded   = $exclusions->excludedAuthorIds();
        $hidden     = $exclusions->hiddenActivityIds();

        // §F-02 per-post visibility. A page stream is keyed on the post
        // marker, not on who owns the page, so it carries posts by
        // whoever was operator at the time — each one still answers to
        // its own author's profile level.
        [$friendIds, $enforceF02] = ProfileAccess::postVisibilityArgs($viewerId);

        $read = fn (?string $pageCursor): array => $this->activityFeed->getActivityForPage(
            $pageId,
            $viewerId,
            $pageCursor,
            $limit,
            $excluded === [] ? null : $excluded,
            $hidden === []   ? null : $hidden,
            viewerFriendIds: $friendIds,
            enforcePostVisibility: $enforceF02
        );

        // ⚠ F-54: EXACT mutual-block filter over THIS PAGE's authors (the
        // `$excluded` list above is a cheap pre-filter and is NOT
        // sufficient — see keepUnblockedOrNull()), through the same page
        // filters as every other feed. A page-marked post is never an
        // announcement, so the secret-page filter has nothing to do here;
        // the endpoint already 404s a hidden page before this runs.
        //
        // A page they empty is read past (F-297): most of a page's posts are
        // one operator's, so a suspended one can fill a whole page of it.
        $payload = self::fetchPastBlockedPages($read, $cursor, $viewerId);

        $payload['items'] = $this->hydrateFeedItems($payload['items'], $viewerId);
        return $payload;
    }

    /**
     * Group-scoped feed — chronological stream of activity inside a
     * single PeepSo group. Backs `GET /bcc/v1/groups/{id}/feed`.
     *
     * Same single-brain composition as `getFeed()`: shadow-limit
     * exclusions (§O4.1), mutual-block invisibility (§K1), per-row
     * moderation hide (§K1 Phase C), then the standard hydration
     * chain (bodies, reactions, author badges, viewer permissions,
     * group context, comment counts).
     *
     * Authorization is the caller's job. The endpoint
     * (GroupsDetailEndpoint::feed) enforces:
     *   - secret + non-member → 404
     *   - everyone else (member OR non-member of nft/closed/open) → allowed
     * before this is invoked. The SQL filter then restricts the
     * candidate set to posts carrying `peepso_group_id` post-meta.
     *
     * Phase 2 (per-post visibility teaser): `$publicOnly` is TRUE for
     * non-members (set from the gate's `public_only` flag). When true we
     * restrict the candidate set to `public_group` / `public_all` posts
     * via the visibility INNER JOIN in
     * PeepSoActivityRepository::getActivities — `members_only` and
     * absent-meta posts are EXCLUDED for non-members (the security
     * invariant). When false (a member is reading) no visibility filter
     * is applied, so the member sees every post including members_only.
     *
     * Rank Phase 7 (§21.3): `$hallFeed` selects the Hall feed channel.
     * 'ranked' narrows to posts stamped `_bcc_ranked_feed` (everyone
     * may read; POSTING into the channel is what's gated, at write
     * time); 'main' (default) EXCLUDES ranked posts so the two
     * channels never double-serve. Applied on every group-scoped read
     * — outside Halls no post carries the marker, so 'main' is a
     * no-op there and 'ranked' is honestly empty.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    public function getGroupFeed(int $viewerId, int $groupId, ?string $cursor = null, int $limit = 20, bool $publicOnly = false, string $hallFeed = 'main'): array
    {
        if ($groupId <= 0) {
            return ['items' => [], 'pagination' => ['next_cursor' => null, 'has_more' => false]];
        }

        // Block + blocker exclusions apply in EVERY feed surface — a
        // personal block relationship must hold even inside a shared group.
        // F-438 / F-455: a list that could not be read throws (503), never
        // an unfiltered or silently emptied page; see viewerExclusions().
        $exclusions      = $this->viewerExclusions($viewerId);
        $blockExclusions = $exclusions->blockedAuthorIds();

        // §O4.1 reputation shadow-limit (caution/risky authors) is a
        // PUBLIC-FLOOR mechanism. Inside an NFT holder group the on-chain
        // gate + membership IS the moderation boundary: a verified holder
        // who was admitted must not be filtered out of the room they
        // qualified for, nor hidden from fellow holders (a low-trust holder
        // would otherwise see their own posts vanish into "empty room").
        // So we drop the reputation exclusion for nft-type groups only —
        // Local / plain groups keep it (their entry bar is lower). Block +
        // the moderation-hidden list still apply everywhere. forGroup() is
        // request-cached (the feed gate already resolved this group), so the
        // lookup is free.
        $ctx        = $this->groupContextResolver->forGroup($groupId);
        $isNftGroup = self::roomLiftsShadowLimit($ctx);

        $excluded = $isNftGroup
            ? $blockExclusions
            : $exclusions->excludedAuthorIds();

        $hidden = $exclusions->hiddenActivityIds();

        // Per-post visibility scope. Non-members ($publicOnly === true) may
        // only read posts marked `public_group` / `public_all`; null means
        // "no visibility filter" (member read → all posts incl members_only).
        // The downstream INNER JOIN excludes absent-meta posts for the
        // non-member case, which is the security invariant (absent ⇒
        // members_only ⇒ hidden).
        $visibilityIn = $publicOnly ? ['public_group', 'public_all'] : null;

        // ⚠⚠ §F-02 IS DELIBERATELY NOT ENFORCED ON THIS SURFACE. This was
        // the one judgment call in the F-02 posts wiring rather than a
        // mechanical application of it, and it is now a RATIFIED USER
        // DECISION (2026-11-12): inside a group, posts follow the GROUP's
        // own visibility rules, and profile privacy hides posts on the
        // main feed, the profile and the blog only.
        //
        // Inside a group the AUDIENCE IS THE ROOM, and the room already
        // has its own gate: membership (resolved by the endpoint — secret
        // + non-member is a 404) plus the per-post `public_group` /
        // `public_all` filter above for non-members. A profile level is a
        // statement about a PROFILE and its stream, not about a room its
        // owner deliberately joined and posted into.
        //
        // Enforcing here would also be loud rather than subtle, because
        // BCC's own writer stores `act_access = 0`: the effective level
        // of a BCC-written post is its author's PROFILE level alone. A
        // member whose profile reads "only me" would have every post they
        // ever made vanish from the room for everyone else — the "empty
        // room" failure the NFT-group reputation carve-out above already
        // argues against, arriving by a different door.
        //
        // ⚠ PeepSo offers no precedent to defer to: `usr_profile_acc`
        // appears in PeepSo's USER SEARCH only (`usersearch.php`), never
        // in its activity queries, so the stricter-of-the-two ladder is
        // BCC's own policy and this is BCC's own decision.
        //
        // ⚠ THE PERMALINK NOW AGREES, and that was not free — see
        // `groupTaggedDespiteProfileLevel()`. It used to enforce §F-02,
        // so a post a fellow member read in the room could 404 by link
        // when its author's profile was restricted. The permalink now
        // declines to let the author's profile level override the
        // group's answer, which is the same rule this surface applies.
        //
        // ⚠⚠ THE CARVE-OUT STOPS AT THESE TWO SURFACES (user
        // clarification, 2026-11-12). A `public_all` group post that is
        // SYNDICATED OUT of the room — onto /feed, /feed/hot or
        // /feed/tag — KEEPS its author's profile gate, because profile
        // privacy is exactly a statement about the main feed. Only this
        // room and that post's own permalink follow the group's rules.
        // Those three surfaces pass `enforcePostVisibility: true` and
        // are deliberately untouched by the permalink's second look.
        //
        // ⭐ THE PERMALINK NOW APPLIES THIS SAME ROOM RULE. It used to
        // admit only `public_all`, so a `members_only` post — the
        // DEFAULT here — 404'd by link even for the members reading it
        // in this room. It now defers the group-tagged case to
        // `FeedItemReportVisibility::canSeeHydratedItem()`, which asks
        // `GroupsService::gateGroupFeed()` exactly as the query below
        // does. So the room and the link agree: members see the post,
        // non-members get the teaser filter, secret non-members get
        // nothing.
        //
        // ⚠ Keep the two in lockstep. If this surface's rule changes,
        // the permalink's second look changes with it — they are now
        // two callers of one decision, not two decisions.
        //
        // ⚠ F-54: EXACT mutual-block filter over each page's authors. The        // `$excluded` list above is a cheap pre-filter and is NOT sufficient
        // — see keepUnblockedOrNull(). F-297: a page it empties is
        // read past, see fetchPastBlockedPages().
        $payload = self::fetchPastBlockedPages(
            fn (?string $pageCursor): array => $this->activityFeed->getFeed(
                $viewerId,
                ActivityFeedService::SCOPE_GROUP,
                $pageCursor,
                $limit,
                $excluded === [] ? null : $excluded,
                $hidden === []   ? null : $hidden,
                $groupId,
                null,
                $visibilityIn,
                null,
                $hallFeed === 'ranked' ? 'ranked' : 'main'
            ),
            $cursor,
            $viewerId
        );

        $payload['items'] = $this->hydrateFeedItems($payload['items'], $viewerId);
        return $payload;
    }

    // ──────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────

    /**
     * THE PER-VIEWER PAGE FILTERS — the one list every feed read applies to
     * the items it fetched, after the SQL and before hydration (and, for
     * /feed/hot, after the shared cache).
     *
     * Each is `callable(list $items, int $viewerId): ?list`:
     *   - OMIT an item to drop it; REWRITE an item to transform it (a
     *     rewritten item is kept, and counts as kept for the refill);
     *   - keep the input order;
     *   - return NULL only when the filter's own read failed and the whole
     *     page must fail closed (no items, no further reads). A filter that
     *     can fail more narrowly does so itself (the announcement filter
     *     drops only the notices).
     *
     * ⚠ ORDER IS NOT LOAD-BEARING: every filter only removes or rewrites
     * what it is about, so any order gives the same page. Add a filter here
     * and every surface gets it, including a page {@see fetchPastBlockedPages()}
     * reads to refill an emptied one.
     *
     * @return list<callable(list<array<string, mixed>>, int): (list<array<string, mixed>>|null)>
     */
    private static function pageFilters(): array
    {
        return [
            ...self::pageFiltersBeforeSuspension(),
            // A suspended member's posts, for as long as the suspension lasts.
            self::keepUnsuspended(...),
        ];
    }

    /**
     * {@see pageFilters()} without the suspension one. Only for a read whose
     * caller applies {@see keepUnsuspended()} itself, to a whole page at once.
     *
     * @return list<callable(list<array<string, mixed>>, int): (list<array<string, mixed>>|null)>
     */
    private static function pageFiltersBeforeSuspension(): array
    {
        return [
            // §K1 mutual blocks, exact (F-54).
            self::keepUnblockedOrNull(...),
            // A SECRET page's announcements (§4.32.8 projection): only the
            // page's author, admins, and its members and invitees see them.
            AnnouncementPageAccess::keepVisible(...),
            // F-346: a repost's ROOT may be an author this viewer blocks.
            // The root loader already applies it for a real viewer; this is
            // for the shared hot payload, built for nobody.
            self::keepRepostRootsVisibleOrNull(...),
            // An automatic watch post, and a repost of one, follows its
            // author's "Hide my watchlist" switch.
            self::keepVisibleWatchPosts(...),
            // An announcement, and a repost of one, follows its author's
            // "Pages you run" switch.
            self::keepAnnouncementsOfShownOperators(...),
        ];
    }

    /**
     * {@see WatchPostVisibility::keepVisible()}, which never fails a page.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function keepVisibleWatchPosts(array $items, int $viewerId): array
    {
        return WatchPostVisibility::keepVisible($items, $viewerId, self::withoutRepostRoot(...));
    }

    /**
     * An announcement's card follows its author's "Pages you run" switch
     * (contract §4.32.8), the same for every reader, like the OPERATOR mark.
     * The announcement stays on its page, comments too: those readers ask
     * {@see AnnouncementPageAccess}, which doesn't know this rule.
     *
     * One read for all authors, and none without an announcement. A switch
     * that can't be read counts as off, for the announcements only.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function keepAnnouncementsOfShownOperators(array $items): array
    {
        $rootOf   = static fn (array $item): array => is_array($item['repost_of'] ?? null) ? $item['repost_of'] : [];
        $isNotice = static fn (array $post): bool => ($post['post_kind'] ?? null) === AnnouncementPageAccess::POST_KIND;

        $authors = [];
        foreach ($items as $item) {
            foreach ([$item, $rootOf($item)] as $post) {
                if ($isNotice($post)) {
                    $authors[self::authorIdOf($post)] = true;
                }
            }
        }
        if ($authors === []) {
            return $items;
        }

        // An author nobody can name (0) is off: nobody can say what they chose.
        $known = array_values(array_filter(array_keys($authors), static fn (int $id): bool => $id > 0));
        $off   = array_fill_keys(
            [0, ...(ProfileSectionVisibility::switchedOffAmongOrUnknown(ProfileSectionVisibility::SECTION_OPERATOR, $known) ?? $known)],
            true
        );
        $isOff = static fn (array $post): bool => $isNotice($post) && isset($off[self::authorIdOf($post)]);

        $kept = [];
        foreach ($items as $item) {
            if ($isOff($item)) {
                continue;
            }
            if ($isOff($rootOf($item))) {
                $item = self::withoutRepostRoot($item);
            }
            if ($item !== null) {
                $kept[] = $item;
            }
        }

        return $kept;
    }

    /**
     * Every filter in $filters over one fetched page; null when one failed
     * closed.
     *
     * @param list<array<string, mixed>> $items
     * @param list<callable(list<array<string, mixed>>, int): (list<array<string, mixed>>|null)> $filters
     * @return list<array<string, mixed>>|null
     */
    private static function filterPage(array $items, int $viewerId, array $filters): ?array
    {
        foreach ($filters as $filter) {
            if ($items === []) {
                return [];
            }
            $items = $filter($items, $viewerId);
            if ($items === null) {
                return null;
            }
        }

        return $items;
    }

    /**
     * Every page filter, for a read that does not refill (the hot feed's
     * post-cache pass): a page that failed closed is simply empty.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function dropFilteredItems(array $items, int $viewerId): array
    {
        return self::filterPage($items, $viewerId, self::pageFilters()) ?? [];
    }

    /**
     * Drop items whose author is mutually blocked with the viewer — the
     * EXACT check, over this page's authors only. The first of
     * {@see pageFilters()}.
     *
     * ⚠⚠ WHY THE PRE-FILTER IS NOT ENOUGH (F-54). Every caller above
     * merges `getBlockedIds()` and `getBlockerIds()` into an `$excluded`
     * list that the SQL narrows on. Both are `LIMIT 500` with NO ordering
     * and NO completeness signal, so a viewer who blocks more than 500
     * people simply does not get the 501st excluded, and sees their posts.
     * There is not even a way to tell "exactly 500" from "500 and more".
     *
     * ⚠ AND THEY FAILED OPEN ON A DB ERROR. `$wpdb->get_col()` never
     * returns null; a failed query returns `[]`, which reads as "blocks
     * nobody" — so an unreadable block table showed every blocked author.
     * (F-455: the pre-filter now reads their OrUnknown twins and throws,
     * see blockedEitherWayOrThrow().)
     *
     * ⭐ THE CAP IS WHAT MOVES, AND THAT IS THE WHOLE FIX. Asking "which
     * of THESE authors is blocked" bounds the question by PAGE SIZE (at most
     * a few tens) instead of by how many people the viewer blocks
     * (unbounded, and 500+ is an ordinary number for a heavy blocker). The
     * pre-filter stays, as a cheap way to keep obvious noise out of the
     * query; correctness now comes from here.
     *
     * ⚠ FAIL CLOSED. `null` means the block read FAILED, not that nobody
     * is blocked, so the page is dropped rather than risk showing a blocked
     * author. Same rule and same reasoning as
     * {@see \BCC\Trust\Core\Services\MessagesService}'s inbox and thread
     * previews, which withhold every preview on an unreadable block table.
     * An empty feed on a DB fault is ugly, safe, and self-correcting on the
     * next request — and in practice the feed query itself is unlikely to
     * have survived whatever broke this one.
     *
     * ⚠ F-455: AN OUTAGE NO LONGER REACHES THIS. The pre-filter's block
     * reads run first and throw (503) before any page is read. What is left
     * here is a table that fails between those reads and this one, and it
     * stays an empty page (a 404 on the permalink), never a 503: this check
     * only runs when the page HAD posts, so it answers as if they were not
     * there (security, F-438 / F-455). A test pins the empty page, never
     * the unfiltered one.
     *
     * ⚠ CHUNKED, deliberately. `getMutuallyBlockedSetOrUnknown()` caps its
     * own candidate list, and the defect being fixed here IS a silent cap,
     * so this must not depend on another one. A page cannot currently reach
     * one chunk (REST clamps `limit` to 50), so the loop runs once; what it
     * buys is that raising a page limit later cannot quietly re-open this.
     *
     * ⚠ A failed block read answers NULL, not an empty page, so
     * {@see fetchPastBlockedPages()} can tell "everything here was blocked"
     * (read on) from "the block table is unreadable" (fail closed, read
     * nothing more).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>|null
     */
    private static function keepUnblockedOrNull(array $items, int $viewerId): ?array
    {
        if ($viewerId <= 0 || $items === []) {
            return $items;
        }

        $authorIds = self::authorIdsOf($items);
        if ($authorIds === []) {
            return $items;
        }

        $blocked = [];
        foreach (array_chunk($authorIds, self::BLOCK_PROBE_CHUNK) as $chunk) {
            $set = PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($viewerId, $chunk);
            if ($set === null) {
                return null;
            }
            foreach ($set as $id => $_) {
                $blocked[(int) $id] = true;
            }
        }

        if ($blocked === []) {
            return $items;
        }

        $kept = [];
        foreach ($items as $item) {
            $uid = self::authorIdOf($item);
            if ($uid > 0 && isset($blocked[$uid])) {
                continue;
            }
            $kept[] = $item;
        }

        return $kept;
    }

    /**
     * F-297: fetch a page, apply EVERY page filter ({@see pageFilters()}),
     * and when they leave NOTHING while the feed says there is more, read on
     * from the page's own `next_cursor` — up to BLOCK_REFILL_PAGES more pages.
     * (The name predates the second filter; callers outside this PR use it.)
     *
     * Without this, a viewer who blocks a prolific author (or more than the
     * pre-filter's 500), or who meets a run of a secret page's notices, could
     * get `items: []` with `has_more: true`, which the client renders as the
     * empty state with no way to load more, although older posts exist.
     *
     * ⚠⚠ A REFILLED PAGE PASSES EVERY FILTER, not only the one that emptied
     * the page before it: each page read goes through the same
     * {@see filterPage()}.
     *
     * Only an EMPTIED page is refilled; a short page, or one a filter only
     * REWROTE, is returned as is (the client pages on). The cursor of the
     * last page read is returned, so nothing is skipped or repeated. A filter
     * that fails closed (NULL) gives an empty page and no further reads. The
     * anonymous viewer (0) skips the block filter but not the secret-page
     * one.
     *
     * @param callable(?string): array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}} $fetch
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    private static function fetchPastBlockedPages(callable $fetch, ?string $cursor, int $viewerId): array
    {
        return self::fetchPastFilteredPages($fetch, $cursor, $viewerId, self::pageFilters());
    }

    /**
     * {@see fetchPastBlockedPages()} over an explicit filter list, so a test
     * can pin the refill against filters that drop, rewrite or fail.
     *
     * @param callable(?string): array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}} $fetch
     * @param list<callable(list<array<string, mixed>>, int): (list<array<string, mixed>>|null)> $filters
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    private static function fetchPastFilteredPages(callable $fetch, ?string $cursor, int $viewerId, array $filters): array
    {
        $payload = $fetch($cursor);
        for ($refills = 0; ; $refills++) {
            $fetched = $payload['items'];
            $kept    = self::filterPage($fetched, $viewerId, $filters);
            if ($kept === null) {
                $payload['items'] = [];
                return $payload;
            }
            $payload['items'] = $kept;

            $next = $payload['pagination']['next_cursor'] ?? null;
            if ($kept !== []
                || $fetched === []
                || $refills >= self::BLOCK_REFILL_PAGES
                || !($payload['pagination']['has_more'] ?? false)
                || $next === null
                || $next === $cursor
            ) {
                return $payload;
            }
            $cursor  = $next;
            $payload = $fetch($cursor);
        }
    }

    /**
     * Distinct author ids on a page.
     *
     * Same extraction as {@see FeedHydrationPipeline}'s batch resolvers,
     * which is where the shape is established: the author block is
     * pre-hydrated by bcc-core's `ActivityFeedService` (`'id' => (int)
     * $u->ID`) and so is an int by the time it reaches either of us.
     *
     * @param list<array<string, mixed>> $items
     * @return list<int>
     */
    private static function authorIdsOf(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            $uid = self::authorIdOf($item);
            if ($uid > 0) {
                $ids[$uid] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * F-346: an item that republishes a root nobody may show any more.
     *
     * A PLAIN repost (empty body text) carries nothing of its own, so it is
     * dropped (null). A QUOTE keeps the reposter's words with the neutral
     * marker, and none of the root's numbers. Used by the post-cache block
     * filter and by the cached-page delete sweep, so the two cannot disagree.
     *
     * ⚠ KNOWN, DELIBERATE DIFFERENCE: the stage and the counts tell plain from
     * quote by the STORED content (`post_content = ''`, in SQL); this reads the
     * hydrated body text, because the cached item does not carry the flag. A
     * quote whose stored content is non-empty but renders to no text (tags
     * only) is therefore dropped here instead of kept neutral. It errs on the
     * side of dropping and never discloses the root.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null
     */
    private static function withoutRepostRoot(array $item): ?array
    {
        $body = is_array($item['body'] ?? null) ? $item['body'] : [];
        $text = is_string($body['text'] ?? null) ? $body['text'] : '';
        if (trim($text) === '') {
            return null;
        }

        $item['repost_of']             = null;
        $item['repost_of_unavailable'] = true;
        $item['repost_count']          = null;
        $item['quote_count']           = null;
        $item['viewer_has_reposted']   = false;

        // As RepostReadSide does for a root nobody may read: the write routes
        // refuse it, so neither button is offered.
        $permissions = is_array($item['permissions'] ?? null) ? $item['permissions'] : [];
        foreach (['can_repost', 'can_quote'] as $key) {
            if (is_array($permissions[$key] ?? null)) {
                $permissions[$key]['allowed'] = false;
                $item['permissions']          = $permissions;
            }
        }

        return $item;
    }

    /**
     * F-346: for each item that carries a repost's root, apply the viewer's
     * mutual blocks to the ROOT's author.
     *
     * ⚠ WHY THIS EXISTS IN ADDITION TO THE ROOT LOADER. Every feed except
     * `/feed/hot` hydrates for the real viewer, so the loader's permalink
     * ladder has already applied this viewer's blocks to the root. The hot
     * feed is built once, for nobody (viewer 0), and cached for everyone, so
     * the root it embeds is the one an ANONYMOUS reader may see. A signed-in
     * reader who blocked (or is blocked by) that root's author must not read
     * the root through someone else's repost; this runs after the cache, on
     * the reader's own copy, and applies the same two outcomes as the
     * stage: a PLAIN repost is dropped whole, a QUOTE is kept with the
     * neutral marker and none of the root's numbers.
     *
     * Plain vs quote is told by the item's own body text here (empty = plain),
     * the same rule PeepSo and the counts apply to the stored content.
     *
     * ⚠ FAIL CLOSED like {@see keepUnblockedOrNull()}: null means the block
     * read failed, and the page is dropped rather than risk showing a blocked
     * author. No query at all when the page carries no repost root.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>|null
     */
    private static function keepRepostRootsVisibleOrNull(array $items, int $viewerId): ?array
    {
        if ($viewerId <= 0 || $items === []) {
            return $items;
        }

        $rootAuthorIds = [];
        foreach ($items as $item) {
            $root = $item['repost_of'] ?? null;
            if (is_array($root)) {
                $uid = self::authorIdOf($root);
                if ($uid > 0) {
                    $rootAuthorIds[$uid] = $uid;
                }
            }
        }
        if ($rootAuthorIds === []) {
            return $items;
        }

        $blocked = [];
        foreach (array_chunk(array_values($rootAuthorIds), self::BLOCK_PROBE_CHUNK) as $chunk) {
            $set = PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($viewerId, $chunk);
            if ($set === null) {
                return null;
            }
            foreach ($set as $id => $_) {
                $blocked[(int) $id] = true;
            }
        }
        if ($blocked === []) {
            return $items;
        }

        $kept = [];
        foreach ($items as $item) {
            $root = $item['repost_of'] ?? null;
            if (is_array($root) && isset($blocked[self::authorIdOf($root)])) {
                $item = self::withoutRepostRoot($item);
                if ($item === null) {
                    continue;
                }
            }
            $kept[] = $item;
        }

        return $kept;
    }

    /**
     * Posts by a suspended member leave every feed and the single-post page
     * while the suspension lasts (owner's decision, 2026-12-22). A repost
     * whose ROOT is theirs is treated as one whose root cannot be read
     * ({@see withoutRepostRoot()}). Their comments under other members' posts
     * are not feed items and stay.
     *
     * The exceptions are the profile's ({@see ProfileAccess}): the member
     * themselves, and site admins. The exemption is $viewerId's own, never the
     * request's user, because canView() asks for someone else.
     *
     * ⚠ FAILS OPEN, unlike the filters above and by the same decision as the
     * profile (F-182): a suspension that could not be read shows the posts. The
     * repository logs the failed read.
     *
     * ONE read per call, none when everyone on the page is the viewer. A page
     * is asked twice at most: its authors, then, only when it carries reposts,
     * again with their roots (hydrateFeedItems()). On /feed/hot it runs after
     * the shared cache, on the request's own copy, so an exempt reader's page
     * is never stored.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function keepUnsuspended(array $items, int $viewerId): array
    {
        $rootAuthorOf = static fn (array $item): int => is_array($item['repost_of'] ?? null) ? self::authorIdOf($item['repost_of']) : 0;

        $ids = [];
        foreach ($items as $item) {
            foreach ([self::authorIdOf($item), $rootAuthorOf($item)] as $id) {
                if ($id > 0 && $id !== $viewerId) {
                    $ids[$id] = $id;
                }
            }
        }
        if ($ids === []) {
            return $items;
        }

        $suspended = Plugin::instance()->userInfoRepository()->suspendedAmongOrUnknown(array_values($ids));
        if ($suspended === null || $suspended === [] || ProfileAccess::userIsExemptFromVisibility($viewerId)) {
            return $items;
        }

        $kept = [];
        foreach ($items as $item) {
            if (in_array(self::authorIdOf($item), $suspended, true)) {
                continue;
            }
            if (in_array($rootAuthorOf($item), $suspended, true)) {
                $item = self::withoutRepostRoot($item);
                if ($item === null) {
                    continue;
                }
            }
            $kept[] = $item;
        }

        return $kept;
    }

    /** @param array<string, mixed> $item */
    private static function authorIdOf(array $item): int
    {
        $author = is_array($item['author'] ?? null) ? $item['author'] : [];
        $id     = $author['id'] ?? null;

        // ⚠⚠ A NUMERIC STRING COUNTS, AND THIS IS A FAIL-OPEN GUARD RATHER
        // THAN TOLERANCE FOR ITS OWN SAKE. An `is_int`-only test returns 0
        // for `"42"`, every author id becomes 0, and the block filter then
        // silently matches nobody — a viewer would see blocked authors with
        // no error anywhere.
        //
        // ⚠ The hot-feed path makes that reachable: those items come back
        // through `wp_cache_get()`, so their types survive whatever the
        // object-cache backend does to them on the way out. Serialising
        // backends preserve ints; a backend that round-trips through JSON or
        // a text column does not, and this class is in no position to know
        // which is installed.
        //
        // ⚠ `ctype_digit` rather than `is_numeric`: ids are unsigned
        // integers, and `is_numeric` would also accept `"1e3"`, `" 7"` and
        // `"-1"`. The cast must mean what the string says.
        if (is_int($id)) {
            return $id;
        }

        return is_string($id) && $id !== '' && ctype_digit($id) ? (int) $id : 0;
    }

    /**
     * Merge multiple exclusion lists into a deduped, positive-int-only
     * list. Used to layer §O4.1 reputation shadow-limits with §K1 user
     * blocks under the same `excludedAuthorIds` interface.
     *
     * @param list<int> ...$lists
     * @return list<int>
     */
    private static function mergeExclusions(array ...$lists): array
    {
        $set = [];
        foreach ($lists as $list) {
            foreach ($list as $id) {
                $intId = (int) $id;
                if ($intId > 0) {
                    $set[$intId] = true;
                }
            }
        }
        return array_keys($set);
    }

    /**
     * §K1 mutual invisibility: everyone $viewerId blocks, and everyone who
     * blocks $viewerId, for the SQL pre-filter. The anonymous viewer (0)
     * blocks no one and reads nothing.
     *
     * ⚠ F-455: bcc-core's OrUnknown readers, because the old getBlockedIds()
     * / getBlockerIds() answer [] on a failed read, which drops every block
     * from the pre-filter. A null (the read did not run) throws, before any
     * page or post is read, so every surface answers the same 503 whatever
     * it would have held.
     *
     * @return list<int>
     * @throws ActivityReadFailedException when either block list could not be read
     */
    private static function blockedEitherWayOrThrow(int $viewerId): array
    {
        if ($viewerId <= 0) {
            return [];
        }

        $blocked  = PeepSoBlockRepository::getBlockedIdsOrUnknown($viewerId);
        $blockers = PeepSoBlockRepository::getBlockerIdsOrUnknown($viewerId);
        if ($blocked === null || $blockers === null) {
            throw new ActivityReadFailedException(
                '[bcc-trust] FeedRankingService: the viewer\'s block lists could not be read. An empty list here is NOT "blocks nobody".'
            );
        }

        return self::mergeExclusions($blocked, $blockers);
    }

    /**
     * The §K1-C moderation-hidden act ids, or a throw the routes answer
     * with 503.
     *
     * getAllHiddenIds() already serves its last-good list when a read fails,
     * and throws RepositoryException only when it has none. No route caught
     * that, so it was a 500 (F-438: the frontend replaced the whole page with
     * its error screen). It is now the read-failure every feed route maps to
     * a retryable 503.
     *
     * @return list<int>
     * @throws ActivityReadFailedException when the list could not be read and no last-good copy exists
     */
    private function hiddenIdsOrThrow(): array
    {
        try {
            return $this->hiddenRepo->getAllHiddenIds();
        } catch (RepositoryException $e) {
            throw new ActivityReadFailedException(
                '[bcc-trust] FeedRankingService: the moderation-hidden list could not be read, and no last-good copy exists.',
                0,
                $e
            );
        }
    }

    /**
     * The §O4.1 caution/risky shadow-limit list, whole, or a throw the
     * routes answer with 503.
     *
     * ⚠ F-454: THE EXCLUDING READER. getCautionAndRiskyUserIdsForExclusion()
     * serves its last-good list (24 h at most) when a read fails, and throws
     * when it has none; that becomes the read-failure every feed route
     * answers with a retryable 503. The old getCautionAndRiskyUserIds()
     * answered [] on a failed read, and every surface here EXCLUDES these
     * members, so it is not used here.
     *
     * @return list<int>
     * @throws ActivityReadFailedException when the list could not be read and no usable last-good list exists
     */
    private function cautionListOrThrow(): array
    {
        try {
            return $this->reputationRepo->getCautionAndRiskyUserIdsForExclusion();
        } catch (RepositoryException $e) {
            throw new ActivityReadFailedException(
                '[bcc-trust] FeedRankingService: the caution/risky list could not be read, and no usable last-good copy exists.',
                0,
                $e
            );
        }
    }

    /**
     * The accounts staff marked as not-for-public-surfaces.
     *
     * ⚠⚠ THROWS RATHER THAN ANSWERING `[]`, and that is the whole point. An
     * exclusion list read as empty when it could not be read publishes
     * precisely the content it was told to hide — the fail-open shape this
     * file already refuses twice over, in {@see cautionListOrThrow()} and
     * {@see hiddenIdsOrThrow()}. A 503 here is the same answer the hot feed
     * already gives when either of those reads fails, and nothing is
     * cached, so recovery is immediate.
     *
     * ⚠ The honest cost: a usermeta read failure takes the public hot feed
     * and the landing peek down, for an exclusion that is cosmetic rather
     * than protective. Two different failure postures inside ONE build path
     * is how the two drift, so this follows its siblings; if the owner would
     * rather the landing page stay up and risk showing a test post, this is
     * the one line to change.
     *
     * @return list<int>
     * @throws ActivityReadFailedException when the list could not be read
     */
    private function excludedAuthorsOrThrow(): array
    {
        $ids = \BCC\Trust\Core\Repositories\PublicExclusionRepository::excludedAuthorIds();
        if ($ids === null) {
            throw new ActivityReadFailedException(
                '[bcc-trust] FeedRankingService: the not-for-public-surfaces account list could not be read. An empty result here is NOT "no account is excluded".'
            );
        }

        return $ids;
    }

    /**
     * Merge two author-exclusion lists into one, de-duplicated and
     * re-indexed. Exclusions only ever NARROW a feed, so the union is
     * always the safe combination.
     *
     * @param  list<int> $a
     * @param  list<int> $b
     * @return list<int>
     */
    private static function mergeAuthorIds(array $a, array $b): array
    {
        if ($b === []) {
            return $a;
        }

        return array_values(array_unique(array_merge($a, $b)));
    }

    /**
     * The §O4.1 caution/risky shadow-limit list, WITHOUT the viewer.
     *
     * F-269 (user decision 2026-11-12): an author ALWAYS sees their own
     * posts, even while flagged; everyone else still doesn't. The shadow
     * limit is about reach, and hiding a flagged author's posts from the
     * author too read as "my post vanished" (the NFT-group carve-out in
     * getGroupFeed() exists for the same reason). Used by every per-viewer
     * surface; the anonymous hot feed has no viewer and keeps the full list.
     *
     * @return list<int>
     * @throws ActivityReadFailedException when the list could not be read (see cautionListOrThrow())
     */
    private function cautionListExceptViewer(int $viewerId): array
    {
        $ids = $this->cautionListOrThrow();
        if ($viewerId <= 0) {
            return $ids;
        }

        return array_values(array_filter(
            $ids,
            static fn ($id): bool => (int) $id !== $viewerId
        ));
    }
}
