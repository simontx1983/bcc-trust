<?php
/**
 * Blog Service — composes the §D6 per-user blog tab response.
 *
 * Surfaces blog-kinded peepso_activities rows for a single author with
 * the FULL body hydrated (post_excerpt + post_content), in contrast to
 * the Floor pipeline which hydrates only post_excerpt.
 *
 * Responsibilities:
 *   - Author scope: filter `act_user_id = userId AND act_module_id = 'blog'`
 *   - Body hydration: read post_excerpt + post_content from wp_posts
 *   - Author hydration: single get_userdata call (the surface is per-user)
 *   - Cursor pagination: same opaque format as FeedEndpoint
 *
 * Out of scope (V1):
 *   - Reactions, social proof, permissions per-item — defaults only.
 *     Adding them later means swapping in ActivityFeedService's batched
 *     hydrators when blog reactions land.
 *
 * @package BCC\Trust\Core\Services
 * @since V1 (2026-04, §D6 blog tab)
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\BlogChainTagRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\PostGroupFactsRepository;
use BCC\Trust\Core\Repositories\PostShortcodeRepository;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\GroupAttribution;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use BCC\Trust\Core\Support\RestrictedGroups;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type ActivityRow from PeepSoActivityRepository
 * @phpstan-import-type PostGroupFacts from PostGroupFactsRepository
 */
final class BlogService
{
    public const DEFAULT_LIMIT = 20;
    public const MAX_LIMIT     = 50;

    /** Reading speed behind `reading_minutes`. */
    private const WORDS_PER_MINUTE = 200;

    public function __construct(
        private readonly HiddenActivityRepository $hiddenRepo,
        // PR-A — chain-tag join read-side. Optional in the signature
        // so the legacy 1-arg constructor still works for tests; the
        // Plugin singleton always supplies the real repo.
        private readonly ?BlogChainTagRepository $chainTagRepo = null,
        // Post-shortcode permalink sidecar — this surface normalizes
        // items directly (it does NOT flow through FeedHydrationPipeline),
        // so it applies the same links.self rewrite itself. Optional for
        // the same legacy-constructor reason as chainTagRepo.
        private readonly ?PostShortcodeRepository $shortcodeRepo = null
    ) {
    }

    private function chainTags(): BlogChainTagRepository
    {
        return $this->chainTagRepo ?? new BlogChainTagRepository();
    }

    /**
     * Warm the chain-tag prefetch memo for a page of blog posts in one
     * bounded query — the feed pipeline calls this before its per-row
     * {@see hydrateForPostId} loop so the per-row
     * BlogChainTagRepository::findByPostId reads become in-memory
     * lookups (cold /feed/hot N+1 fix). Safe to skip: without the
     * prefetch every read still works, one query per row.
     *
     * @param list<int> $postIds
     */
    public function prefetchChainTags(array $postIds): void
    {
        if ($postIds === []) {
            return;
        }
        $this->chainTags()->prefetchForPostIds($postIds);
    }

    private function shortcodes(): PostShortcodeRepository
    {
        return $this->shortcodeRepo ?? new PostShortcodeRepository();
    }

    /**
     * Return paginated blog items authored by $userId, newest-first.
     *
     * Empty when the signed-in viewer and the author have blocked each other,
     * in either direction, as on the Activity tab (§K1).
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     * @throws ActivityReadFailedException when a read that decides did not run
     */
    public function getUserBlog(
        int $userId,
        int $viewerId,
        ?string $cursor = null,
        int $limit = self::DEFAULT_LIMIT
    ): array {
        if ($userId <= 0) {
            return self::emptyPage();
        }

        // ⚠⚠ F-341 — THE BLOGS SECTION SWITCH. PR 1 narrowed the profile
        // payload's blog COUNT; that alone is cosmetic, because a non-owner
        // could still read every post through /users/{handle}/blog. This is
        // the read itself, so gating here cannot be bypassed by a future
        // second caller — which a gate in the route could (the F-283
        // failure: one surface narrowed, the next one forgotten).
        //
        // A documented EMPTY via the SAME emptyPage() the other guards use,
        // never a 403: a refusal would itself disclose that the member has
        // posts they have chosen not to show, and an error would make the
        // client render a failure where the honest answer is "nothing to
        // show you". Using emptyPage() also guarantees the shape matches.
        //
        // The OWNER and admins are unaffected — ProfileSectionVisibility
        // handles both, through the same §F-02 exemption as the rest of
        // profile privacy.
        if (ProfileSectionVisibility::hides(
            ProfileSectionVisibility::SECTION_BLOGS,
            $userId,
            $viewerId
        )) {
            return self::emptyPage();
        }

        $limit = max(1, min(self::MAX_LIMIT, $limit));

        [$cursorTime, $cursorActId] = self::decodeCursor($cursor);

        // ⚠⚠ THE VIEWER IS TAKEN FROM THE SESSION, NOT FROM THE ARGUMENT.
        //
        // bcc-core's author-scope proof compares two ids the CALLER hands
        // it — `$authorIds` and `$viewerId` — so it can only prove that the
        // caller is self-consistent. The natural bug is a caller passing
        // the PROFILE OWNER as the viewer: the two ids would agree, the
        // proof would pass, and every visitor to that profile would get the
        // author's own unrestricted view. One wrong argument here is a
        // site-wide disclosure, so this method does not trust the argument
        // for the gate decision. `$viewerId` stays in the signature for
        // callers and tests, but the gate uses the session.
        //
        // An unauthenticated read yields 0, which is correct: anonymous is
        // a non-member of everything and can never be author-scoped.
        $sessionViewerId = self::sessionViewerId();

        // The argument is kept, and disagreement is reported rather than
        // silently ignored: a caller passing anything other than the
        // session viewer is the precise mistake described above, and it
        // would otherwise be invisible because the gate silently did the
        // right thing anyway. Logged, never obeyed.
        if ($viewerId !== $sessionViewerId) {
            Logger::warning('[BlogService] getUserBlog viewer argument ignored; session used', [
                'argument_viewer_id' => $viewerId,
                'session_viewer_id'  => $sessionViewerId,
                'profile_user_id'    => $userId,
            ]);
        }

        // §K1 blocks, exact for this one author. False without a query for
        // the author and for a signed-out visitor.
        $blocked = PeepSoBlockRepository::isMutuallyBlockedOrUnknown($sessionViewerId, $userId);
        if ($blocked === null) {
            throw new ActivityReadFailedException('[bcc-trust] BlogService: the block state could not be read.');
        }
        if ($blocked) {
            return self::emptyPage();
        }

        // Over-fetch by 1 to detect has_more without a separate count.
        // The group filter is applied in SQL, so the page is filled AFTER
        // exclusion and has_more stays truthful — a PHP-side filter here
        // would hand back short pages reporting has_more:false.
        $rows = $this->tabRows($userId, $sessionViewerId, null, $cursorTime, $cursorActId, $limit + 1);
        if ($rows === null) {
            return self::emptyPage();
        }

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $author = self::hydrateAuthor($userId);

        // §D6 group attribution — "Posted in {name} →" on a group blog.
        //
        // This emitter normalises directly and never passes through
        // FeedHydrationPipeline, so it has to compose the block itself. The
        // GATE is not re-implemented: Support\GroupAttribution owns the
        // secret-group rule for both surfaces. Only the batched reads are
        // local, and they are the same three the pipeline makes.
        $groupBlockByPost = $this->hydrateGroupBlocks($rows, $sessionViewerId);

        $items      = [];
        $rowActIds  = [];
        foreach ($rows as $row) {
            $item = FeedItemNormalizer::normalize(
                $row,
                $author,
                $this->hydrateBlogBody($row),
                null,  // reactions  — V1 default
                null,  // socialProof — V1 default
                null,  // attachedCard — V1 default
                []     // permissions — V1 default
            );
            // This emitter skips hydrate(), and a blog post is never written
            // for a page, so the FeedItem key is always null here.
            $item['page_context'] = null;

            // Set ONLY for a blog that lives in a group, matching the feed:
            // a wall blog carries no `group` key at all, rather than a null
            // one, so the two surfaces emit the same shape.
            $groupBlock = $groupBlockByPost[(int) $row->act_external_id] ?? null;
            if ($groupBlock !== null) {
                $item['group'] = $groupBlock;
            }

            $items[]     = $item;
            $rowActIds[] = (int) $row->act_id;
        }

        // Canonical post permalink — same links.self rewrite the
        // FeedHydrationPipeline links stage applies on Floor surfaces
        // (this emitter normalizes directly and never passes through
        // hydrate(), so it applies the shared composer itself). One
        // batched ensure per page (§4); items whose code or author
        // handle is unavailable keep the numeric /post/{act_id} fallback.
        $handle = is_string($author['handle'] ?? null) ? $author['handle'] : '';
        if ($handle !== '' && $rowActIds !== []) {
            $codesByAct = $this->shortcodes()->ensureForActIds($rowActIds);
            foreach ($items as $i => $item) {
                $actId = $rowActIds[$i] ?? 0;
                $code  = $codesByAct[$actId] ?? null;
                if ($code === null) {
                    continue;
                }
                $links         = is_array($item['links'] ?? null) ? $item['links'] : [];
                $links['self'] = CardUrlMap::postUrl($handle, $code);
                $items[$i]['links'] = $links;
            }
        }

        $nextCursor = null;
        if ($hasMore && $rows !== []) {
            $last       = $rows[count($rows) - 1];
            $nextCursor = self::encodeCursor((string) $last->act_time, (int) $last->act_id);
        }

        return [
            'items'      => $items,
            'pagination' => [
                'next_cursor' => $nextCursor,
                'has_more'    => $hasMore,
            ],
        ];
    }

    /** Who is signed in, 0 for nobody: the only reader this service trusts. */
    private static function sessionViewerId(): int
    {
        return function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
    }

    /**
     * The blog tab's own read: $authorId's articles that $readerId may read
     * there, newest first. NULL when no numeric blog module is registered,
     * or when $provenGroupsOnly is set and the restricted groups are unknown.
     *
     * One read for both askers, so they cannot disagree: the tab
     * ({@see getUserBlog()}) and the article's own page
     * ({@see articlePageText()}). The Blogs switch is not in here; each asker
     * checks it first.
     *
     * ⚠ $readerId is the signed-in viewer, or 0 to ask what a signed-out
     * reader gets. Never an id from a caller.
     *
     * @param bool|null $readerIsExempt the admin exemption; null = the
     *        signed-in user's. FALSE when asking about a signed-out reader,
     *        or an admin's request would answer as the admin.
     * @param bool $provenGroupsOnly the tab falls back to the global feed's
     *        gate when it cannot tell which groups are restricted; TRUE
     *        refuses instead. That gate admits a closed group's `public_all`
     *        article, which the article's own page shows as a summary.
     * @return list<ActivityRow>|null
     * @throws \BCC\Core\Contracts\ActivityReadFailedException when the read did not run
     */
    private function tabRows(
        int $authorId,
        int $readerId,
        ?bool $readerIsExempt,
        ?string $cursorTime,
        ?int $cursorActId,
        int $limit,
        bool $provenGroupsOnly = false
    ): ?array {
        // §K1 Phase C — moderation-hidden act_ids excluded so a flagged
        // blog post doesn't surface in its author's tab either.
        $hidden = $this->hiddenRepo->getAllHiddenIds();

        // ── Group visibility (§D6 group blogs) ───────────────────────
        //
        // This read USED to discard $viewerId ("V1: blog rows are public").
        // Once a blog can be published into a group that stopped being
        // true: a blog in a secret group would have surfaced on its
        // author's public profile. The rule is now the group's own —
        // a viewer sees a group blog exactly when they can see the group.
        //
        // The repository needs two things from us, and the pair is
        // load-bearing (see its docblock):
        //
        //   $restricted — groups to exclude, or NULL for "cannot say".
        //   $gateByGroupAccess — drop the global `public_all` requirement
        //                        and let group access decide instead.
        //
        // Without the second, a members_only group blog is invisible to
        // EVERYONE including the group's own members, because the global
        // feed gate admits a group-tagged post only when it is public_all.
        if ($readerId > 0 && $readerId === $authorId) {
            // The author reading their OWN tab. Every row this query can
            // return is already their own, so nothing is restricted — and
            // that stays true after they LEAVE the group: an author does
            // not lose sight of what they wrote.
            $restricted    = [];
            $gateMode      = PeepSoActivityRepository::GROUP_GATE_AUTHOR_SCOPED;
            $memberGroups  = null;
        } else {
            // Anyone else, signed in or anonymous.
            //
            // ⚠ NULL means the non-open set could not be PROVEN — a failed
            // query or a truncated one. An incomplete deny list
            // under-restricts, which is the leaking direction, so we send
            // null and the repository keeps its stricter global gate.
            // NEVER substitute []: that asserts "restricted from nothing"
            // and would publish every group blog on this profile.
            $restricted = RestrictedGroups::forViewerOrNull($readerId);
            if ($restricted === null && $provenGroupsOnly) {
                return null;
            }
            $gateMode   = $restricted === null
                ? null
                : PeepSoActivityRepository::GROUP_GATE_VIEWER_ACCESS;
            // members_only parity: a member of the post's group reads every
            // visibility; a non-member of a group they can merely SEE reads
            // only public_group / public_all.
            $memberGroups = $restricted === null
                ? null
                : RestrictedGroups::memberGroupsForViewer($readerId);
        }

        [$friendIds, $enforceF02] = ProfileAccess::postVisibilityArgs($readerId, $readerIsExempt);

        // F-392: ask for the NUMERIC module the writer stamps on a blog
        // (204), not the name. The name was bound as a string, which MySQL
        // casts to 0 against the SMALLINT column, so this tab matched legacy
        // module-0 rows and never a blog. A string of digits binds correctly
        // whether or not bcc-core resolves names itself.
        $blogModule = PeepSoActivityWriter::getNumericId('blog');
        if ($blogModule === null) {
            return null;
        }

        return PeepSoActivityRepository::getActivities(
            [$authorId],
            [(string) $blogModule],
            $cursorTime,
            $cursorActId,
            $limit,
            null,
            $hidden === [] ? null : $hidden,
            null,  // onlyForGroupId — this is the profile tab, not a group feed
            null,  // excludedGroupIds — INERT in bcc-core, never use it
            null,  // groupVisibilityIn — group-scoped path only
            null,  // hashtag
            null,  // hallFeed
            null,  // onlyForPageId
            $restricted,
            $gateMode,
            $memberGroups,
            // Never a caller-supplied viewer: the repository's author-scope
            // proof is anchored to who is actually signed in.
            $readerId,
            // §F-02 per-post visibility. This tab reads post CONTENT and
            // does not go through FeedRankingService, so the gate has to
            // be wired here as well — the blog tab is the surface built
            // to list an author's long-form posts, which makes it the
            // worst one to leave ungated.
            //
            // ⚠ The viewer is `$readerId`, never getUserBlog()'s
            // `$viewerId` argument: using that would let a caller choose
            // whose friend list and whose own-post exemption the gate
            // applies.
            //
            // Stacks with the group gate rather than replacing it: a post
            // must clear BOTH its group's visibility and its author's
            // profile level. The two answer different questions.
            $friendIds,   // viewerFriendIds
            $enforceF02,  // enforcePostVisibility
            // F-275: a read that did not run THROWS
            // ActivityReadFailedException instead of answering [], which
            // read as "this member has written nothing". UsersEndpoint::blog()
            // turns it into 503 bcc_unavailable.
            //
            // ⚠ POSITIONAL ON PURPOSE, and so are the two above (they used
            // to be named). A bcc-core that predates the flag ignores an
            // extra positional argument and keeps the old answer; a named
            // `throwOnReadFailure:` would be a fatal "unknown named
            // parameter" on every blog read, and a named argument cannot
            // be followed by a positional one.
            true          // throwOnReadFailure
        );
    }

    /**
     * What the article's OWN page (`GET /feed/{id}` and its short address)
     * adds to the summary every feed carries: the full text, when the
     * signed-in reader may have it, and whether a signed-out reader may.
     *
     * ⚠ Call it only for a post the page's own visibility check has already
     * let this reader open. That check alone decides hidden, blocked and
     * suspended; this only decides summary or full text.
     *
     * The reader comes from the session. `full_text` is '' and `updated_at`
     * null when this reader gets the summary.
     *
     * @return array{full_text: string, updated_at: ?string, open_to_everyone: bool}|null
     *         null = the article's group tags could not be read: refuse the
     *         page, as if it were missing
     * @throws \BCC\Core\Contracts\ActivityReadFailedException when the tab's read did not run
     */
    public function articlePageText(int $postId, int $actId, string $postedAt): ?array
    {
        $post  = $postId > 0 ? get_post($postId) : null;
        $facts = PostGroupFactsRepository::forPost($postId);
        if (!$post instanceof \WP_Post || $facts === null) {
            return null;
        }

        $authorId = (int) $post->post_author;
        $viewerId = self::sessionViewerId();

        // Everyone's answer first: what a signed-out reader gets, a signed-in
        // one gets by signing out.
        $openToEveryone = $this->mayReadInFull($facts, $authorId, 0, false, $actId, $postedAt);
        $full           = $openToEveryone
            || ($viewerId > 0 && $this->mayReadInFull($facts, $authorId, $viewerId, null, $actId, $postedAt));

        return [
            'full_text'        => $full ? PlainTextFields::textFromStored((string) $post->post_content) : '',
            'updated_at'       => $full ? self::isoUtc((string) $post->post_modified_gmt) : null,
            'open_to_everyone' => $openToEveryone,
        ];
    }

    /**
     * May $readerId have the whole article, or only its summary?
     *
     * Blogs switched off on the author's profile: the summary, before
     * anything else (the author and exempt admins excepted, as on the tab).
     * Otherwise the whole text when ONE of these holds:
     *
     *   (a) the article is in no group at all;
     *   (b) the reader is an active member of EVERY group it is tagged to,
     *       so a second tag can only narrow who reads it. A group that is
     *       missing, archived or secret to them counts as "not a member";
     *   (c) the author's blog tab lists it for this reader, asked through
     *       the tab's own read. In practice this helps in open groups only.
     *
     * @phpstan-param PostGroupFacts $facts
     */
    private function mayReadInFull(
        array $facts,
        int $authorId,
        int $readerId,
        ?bool $readerIsExempt,
        int $actId,
        string $postedAt
    ): bool {
        if ($authorId <= 0 || ProfileSectionVisibility::hides(
            ProfileSectionVisibility::SECTION_BLOGS,
            $authorId,
            $readerId
        )) {
            return false;
        }

        if ($facts['group_raw'] === '' && $facts['group_ids'] === []) {
            return true;
        }

        return self::isMemberOfEvery($facts['group_ids'], $readerId)
            || $this->tabLists($authorId, $readerId, $readerIsExempt, $actId, $postedAt);
    }

    /**
     * Active member of all of them. False for an empty list: a tag that
     * names no usable group is not a group the reader belongs to.
     *
     * @param list<int> $groupIds
     */
    private static function isMemberOfEvery(array $groupIds, int $readerId): bool
    {
        if ($readerId <= 0 || $groupIds === []) {
            return false;
        }

        $groups = Plugin::instance()->groupsService();
        foreach ($groupIds as $groupId) {
            $gate = $groups->gateGroupFeed($readerId, $groupId);
            if ($gate['kind'] !== 'allowed' || $gate['public_only']) {
                return false;
            }
        }

        return true;
    }

    /** Does the author's blog tab list this one article for $readerId? */
    private function tabLists(int $authorId, int $readerId, ?bool $readerIsExempt, int $actId, string $postedAt): bool
    {
        $ts = strtotime($postedAt);
        if ($actId <= 0 || $ts === false) {
            return false;
        }

        // The tab's keyset starts strictly below the cursor, so one id above
        // makes this article the first row, if the tab has it at all.
        $rows = $this->tabRows($authorId, $readerId, $readerIsExempt, gmdate('Y-m-d H:i:s', $ts), $actId + 1, 1, true);

        return $rows !== null && $rows !== [] && (int) $rows[0]->act_id === $actId;
    }

    /**
     * Per-row body hydrator — full_text included (blog-tab context, vs.
     * the Floor context which omits it; see ActivityFeedService::resolveBody).
     *
     * PR-A extends the body shape with the crypto-blog composer's
     * sidecar fields:
     *   - title           — closes the existing §3.3.8 contract gap
     *                       (the spec listed it; the hydrator omitted it)
     *   - category        — string|null from `_bcc_blog_category` post_meta
     *   - tags            — list<string>; [] when meta absent or invalid
     *   - chain_tags      — list of resolved chain rows (id/slug/name/color/icon)
     *   - disclosure      — {tickers, note}|null from `_bcc_blog_disclosure`
     *   - cover_image_url — large-size thumbnail URL or null when no thumbnail
     *
     * Backward compatibility: pre-PR-A blog posts have no `_bcc_blog_*`
     * post_meta keys + no chain-tag rows + no thumbnail. The hydrator
     * returns `null`/`[]` for every new field in that case rather than
     * throwing — readers must handle absence gracefully.
     *
     * @param object{act_external_id: int|numeric-string} $row
     * @return array{
     *   excerpt: string,
     *   full_text: string,
     *   wp_post_id: int,
     *   title: string,
     *   category: ?string,
     *   tags: list<string>,
     *   chain_tags: list<array{id: int, slug: string, name: string, color: ?string, icon_url: ?string}>,
     *   disclosure: ?array{tickers: list<string>, note: string},
     *   cover_image_url: ?string,
     *   cover_image_id: ?int,
     *   sources: list<string>,
     *   reading_minutes: int
     * }
     */
    private function hydrateBlogBody(object $row): array
    {
        $postId = (int) $row->act_external_id;
        return $this->hydrateForPostId($postId, true);
    }

    /**
     * Public §D6 body hydrator keyed on the wp_post id directly.
     *
     * Used by:
     *   - {@see hydrateBlogBody} (this class) — wraps for the blog-tab
     *     read surface (`/users/:handle/blog`). `$includeFullText=true`.
     *   - {@see FeedRankingService::loadBlogBodies} — for the Floor
     *     feed surface. `$includeFullText=false` (Floor context omits
     *     `full_text` per the §3.3.8 contract — the body is rendered
     *     by the standalone blog tab, not inline on the Floor).
     *
     * Stripping `full_text` server-side keeps Floor payloads small
     * (a 60KB body × 20 items = 1.2MB; 20 items × ~1KB excerpt is
     * negligible). The frontend's `BlogExcerptBody` only reads
     * title/excerpt/category/chain_tags/cover_image_url for the Floor
     * card; full_text never surfaces there.
     *
     * @return array{
     *   excerpt: string,
     *   full_text: string,
     *   wp_post_id: int,
     *   title: string,
     *   category: ?string,
     *   tags: list<string>,
     *   chain_tags: list<array{id: int, slug: string, name: string, color: ?string, icon_url: ?string}>,
     *   disclosure: ?array{tickers: list<string>, note: string},
     *   cover_image_url: ?string,
     *   cover_image_id: ?int,
     *   sources: list<string>,
     *   reading_minutes: int
     * }
     */
    public function hydrateForPostId(int $postId, bool $includeFullText): array
    {
        if ($postId <= 0) {
            return self::emptyBody(0);
        }
        $post = get_post($postId);
        if (!$post instanceof \WP_Post) {
            return self::emptyBody($postId);
        }
        $body = $this->loadBodyFromPost($post);
        if (!$includeFullText) {
            $body['full_text'] = '';
        }
        return $body;
    }

    /**
     * Owner-only edit-read: hydrate a single blog post for the §D6
     * composer's `?edit=<id>` cold-load / deep-link path.
     *
     * Mirrors {@see \BCC\Trust\Core\Services\PostsService::updateBlog}'s
     * identify + ownership guards so the read and write sides agree on
     * what "this is my blog post" means, then reuses
     * {@see hydrateForPostId} for the body and appends `status`.
     *
     * Unlike the blog-tab list path ({@see getUserBlog}) this works for
     * DRAFTS too: a draft has no `peepso_activities` row, so it never
     * surfaces on `/users/:handle/blog` and can only be reached by id —
     * which is exactly the cold-load edit case the composer needs.
     *
     * Returns an `{error, message}` envelope on failure (forwarded by the
     * REST layer) or the body + `status` on success.
     *
     * @return array{error: string, message: string}|array{
     *   excerpt: string,
     *   full_text: string,
     *   wp_post_id: int,
     *   title: string,
     *   category: ?string,
     *   tags: list<string>,
     *   chain_tags: list<array{id: int, slug: string, name: string, color: ?string, icon_url: ?string}>,
     *   disclosure: ?array{tickers: list<string>, note: string},
     *   cover_image_url: ?string,
     *   cover_image_id: ?int,
     *   sources: list<string>,
     *   status: string
     * }
     */
    public function getBlogForEdit(int $postId, int $viewerId): array
    {
        if ($viewerId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }
        // ⚠ EXISTENCE ORACLE (F-47): someone else's post reads as NOT
        // FOUND, byte-identical to a missing id. A 403 here confirmed that
        // an id was another member's blog, including an unpublished draft.
        $post = self::ownArticle($postId, $viewerId);
        if ($post === null) {
            return ['error' => 'bcc_not_found', 'message' => 'Blog post not found.'];
        }

        $body           = $this->hydrateForPostId($postId, true);
        $body['status'] = (string) $post->post_status;

        // §D6 group blogs — the editor needs to show where this will be
        // published, read-only once the post is published (the group is
        // immutable there) and editable while it is a draft.
        $body['group'] = $this->editGroupBlock($postId);

        return $body;
    }

    /**
     * Whether publishing this article now would be its first publication:
     * what the daily limit on new articles counts. Null when that cannot be
     * read.
     *
     * The proof is `_bcc_activity_sidecar_id`. ActivityStreamWriter writes it
     * when an article is published, in the same request, and nothing removes
     * it: not unpublishing, not the trash. An article that is published right
     * now is no first publication either, with or without it.
     *
     * An article that isn't this member's answers false: there is nothing to
     * count, and the edit itself answers "not found".
     */
    public function isFirstPublication(int $postId, int $authorId): ?bool
    {
        $post = self::ownArticle($postId, $authorId);
        if ($post === null || $post->post_status === 'publish') {
            return false;
        }
        $read = PostMetaRepository::valuesOrUnknown([$postId], ['_bcc_activity_sidecar_id']);

        return $read === null ? null : ($read[$postId]['_bcc_activity_sidecar_id'] ?? []) === [];
    }

    /**
     * The article with this id when it is this member's own, else null.
     *
     * Same discriminator and ownership rule as PostsService::updateBlog: the
     * canonical `peepso-post` CPT plus the `_bcc_activity_module='blog'` meta
     * marker. A status or review post (shared CPT), a foreign post type and
     * another member's article are all null, drafts included. So is an
     * article that is neither a draft nor published: a deleted article stays
     * deleted.
     */
    private static function ownArticle(int $postId, int $authorId): ?\WP_Post
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post instanceof \WP_Post
            || $post->post_type !== 'peepso-post'
            || !in_array($post->post_status, PostsService::BLOG_EDITABLE_STATUSES, true)
            || get_post_meta($postId, '_bcc_activity_module', true) !== 'blog'
            || (int) $post->post_author !== $authorId
        ) {
            return null;
        }

        return $post;
    }

    /**
     * The group an edit-load should display: `{id, name, slug}`, or null
     * for a wall blog.
     *
     * For a PUBLISHED blog that is the live `peepso_group_id`. For a DRAFT
     * it is the PARKED target, because a draft has deliberately not been
     * attached yet — showing the live marker would show nothing and the
     * author would think their choice had been lost.
     *
     * No privacy gate: this read is already owner-only, and the owner is
     * the person who chose the group. The name is shown even if they have
     * since left, because publishing will refuse and they need to know
     * which group it is refusing.
     *
     * @return array{id: int, name: string, slug: string}|null
     */
    private function editGroupBlock(int $postId): ?array
    {
        $groupId = (int) get_post_meta($postId, 'peepso_group_id', true);
        if ($groupId <= 0) {
            $groupId = (int) get_post_meta($postId, PostsService::BLOG_PENDING_GROUP_META, true);
        }
        if ($groupId <= 0) {
            return null;
        }

        $displays = PeepSoGroupRepository::findManyByIds([$groupId]);
        $display  = $displays[$groupId] ?? null;

        return [
            'id'   => $groupId,
            'name' => $display !== null ? (string) $display->post_title : '',
            'slug' => $display !== null ? (string) $display->post_name : '',
        ];
    }

    /**
     * Internal body builder — pulled out of hydrateBlogBody so both
     * the activity-row path (`hydrateBlogBody`) and the direct
     * post-id path (`hydrateForPostId`) share one implementation.
     *
     * @return array{
     *   excerpt: string,
     *   full_text: string,
     *   wp_post_id: int,
     *   title: string,
     *   category: ?string,
     *   tags: list<string>,
     *   chain_tags: list<array{id: int, slug: string, name: string, color: ?string, icon_url: ?string}>,
     *   disclosure: ?array{tickers: list<string>, note: string},
     *   cover_image_url: ?string,
     *   cover_image_id: ?int,
     *   sources: list<string>,
     *   reading_minutes: int
     * }
     */
    private function loadBodyFromPost(\WP_Post $post): array
    {
        $postId = (int) $post->ID;

        // ── Free-form tags from JSON post_meta ──────────────────────
        //
        // Pre-PR-A posts have no meta key → tags = []. A corrupted
        // JSON blob (manual SQL edit, schema drift) also resolves to
        // [] — we never throw inside a hydrator.
        $tagsRaw = get_post_meta($postId, '_bcc_blog_tags', true);
        $tags    = [];
        if (is_string($tagsRaw) && $tagsRaw !== '') {
            $decoded = json_decode($tagsRaw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $t) {
                    if (is_string($t) && $t !== '') {
                        $tags[] = $t;
                    }
                }
            }
        }

        // ── Category (string|null) ──────────────────────────────────
        $catRaw  = get_post_meta($postId, '_bcc_blog_category', true);
        $category = (is_string($catRaw) && $catRaw !== '') ? $catRaw : null;

        // ── Disclosure block ────────────────────────────────────────
        $discRaw = get_post_meta($postId, '_bcc_blog_disclosure', true);
        $disclosure = null;
        if (is_string($discRaw) && $discRaw !== '') {
            $decoded = json_decode($discRaw, true);
            if (is_array($decoded) && isset($decoded['tickers'], $decoded['note'])) {
                /** @var list<string> $tickersOut */
                $tickersOut = [];
                if (is_array($decoded['tickers'])) {
                    foreach ($decoded['tickers'] as $t) {
                        if (is_string($t) && $t !== '') {
                            $tickersOut[] = $t;
                        }
                    }
                }
                $note = is_string($decoded['note']) ? $decoded['note'] : '';
                $disclosure = ['tickers' => $tickersOut, 'note' => $note];
            }
        }

        // ── Chain tags — resolve via FK to bcc_onchain_chains ────────
        //
        // Per-post read, bounded by BLOG_CHAIN_TAGS_MAX. On the Floor
        // (multi-author feed) FeedHydrationPipeline::loadBlogBodies
        // warms the repository's prefetch memo via prefetchChainTags
        // first, so this per-row call is an in-memory lookup there;
        // the single-author blog tab stays per-post (cache-backed).
        // ChainRepository::getById below is already cache-backed.
        $chainIds = $this->chainTags()->findByPostId($postId);
        /** @var list<array{id: int, slug: string, name: string, color: ?string, icon_url: ?string}> $chainRows */
        $chainRows = [];
        foreach ($chainIds as $cid) {
            $chain = \BCC\Core\ServiceLocator::resolveChainRead()->getById($cid);
            if ($chain === null) {
                // Chain was deactivated / deleted after the blog was
                // tagged — silently drop from the hydrated body rather
                // than emitting a row with stale identifiers.
                continue;
            }
            // Defensive null-coalesce — pre-migration rows could still
            // be in the DB cache during the window between code deploy
            // and the dbDelta re-run picking up the new color column.
            // The ChainRow phpdoc declares `color: string|null` so this
            // narrows cleanly.
            $color   = is_string($chain->color)    ? $chain->color    : null;
            // A Media Library icon carries its host; a sibling-host copy
            // (DB restore) is served from this site (LocalUploadUrl).
            $iconUrl = is_string($chain->icon_url) ? \BCC\Trust\Onchain\Support\LocalUploadUrl::rebase($chain->icon_url) : null;
            $chainRows[] = [
                'id'       => (int) $chain->id,
                'slug'     => (string) $chain->slug,
                'name'     => (string) $chain->name,
                'color'    => $color,
                'icon_url' => $iconUrl,
            ];
        }

        // ── Cover image — large-size URL or null + attachment id ─────
        //
        // `cover_image_id` lets the edit-flow composer round-trip an
        // existing cover without re-uploading: the composer pre-fills
        // its CoverImageValue from `{attachment_id, url}` and only
        // sends `cover_image_id` back on PATCH when the writer
        // actually changed it (omit-to-unchanged contract).
        $coverUrl = get_the_post_thumbnail_url($postId, 'large');
        $coverImageUrl = is_string($coverUrl) ? $coverUrl : null;
        $coverImageId  = (int) get_post_thumbnail_id($postId);
        if ($coverImageId <= 0) {
            $coverImageId = null;
        }

        // ── Sources — numbered citations, free strings ───────────────
        //
        // Stored as JSON-encoded list<string> on `_bcc_blog_sources`.
        // Empty/missing meta key → []. Same defensive-parse posture
        // as tags: corrupted JSON yields [], never throws.
        $sourcesRaw = get_post_meta($postId, '_bcc_blog_sources', true);
        $sources    = [];
        if (is_string($sourcesRaw) && $sourcesRaw !== '') {
            $decoded = json_decode($sourcesRaw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $s) {
                    if (is_string($s) && $s !== '') {
                        $sources[] = $s;
                    }
                }
            }
        }

        $text = PlainTextFields::textFromStored((string) $post->post_content);

        return [
            'excerpt'         => PlainTextFields::textFromStored((string) $post->post_excerpt),
            'full_text'       => $text,
            'wp_post_id'      => $postId,
            'title'           => PlainTextFields::textFromStored((string) $post->post_title),
            'category'        => $category,
            'tags'            => $tags,
            'chain_tags'      => $chainRows,
            'disclosure'      => $disclosure,
            'cover_image_url' => $coverImageUrl,
            'cover_image_id'  => $coverImageId,
            'sources'         => $sources,
            'reading_minutes' => self::readingMinutes($text),
        ];
    }

    /**
     * Whole minutes to read an article, at least 1; 0 when there is nothing
     * to read. Pictures and link addresses are not words.
     */
    private static function readingMinutes(string $markdown): int
    {
        // ![alt](address) goes; [text](address) keeps its text. Every pattern
        // stops at the next opening bracket, so odd input stays cheap: this
        // runs for each article in a feed page.
        $text  = preg_replace(['/!\[[^\[\]]*+\]\([^()]*+\)/', '/\]\([^()]*+\)/'], ' ', $markdown) ?? $markdown;
        $words = preg_match_all('/[\p{L}\p{N}]\S*+/u', $text);

        return (int) ceil((int) $words / self::WORDS_PER_MINUTE);
    }

    /**
     * Empty-body shape — keeps the contract surface stable when the
     * underlying wp_post can't be loaded (deleted, never existed,
     * or the act_external_id was zero). Every new PR-A field is
     * present with its null/[] sentinel so the frontend never has
     * to branch on "field exists vs missing".
     *
     * @return array{
     *   excerpt: string,
     *   full_text: string,
     *   wp_post_id: int,
     *   title: string,
     *   category: null,
     *   tags: list<string>,
     *   chain_tags: list<array{id: int, slug: string, name: string, color: ?string, icon_url: ?string}>,
     *   disclosure: null,
     *   cover_image_url: null,
     *   cover_image_id: null,
     *   sources: list<string>,
     *   reading_minutes: int
     * }
     */
    private static function emptyBody(int $postId): array
    {
        return [
            'excerpt'         => '',
            'full_text'       => '',
            'wp_post_id'      => $postId,
            'title'           => '',
            'category'        => null,
            'tags'            => [],
            'chain_tags'      => [],
            'disclosure'      => null,
            'cover_image_url' => null,
            'cover_image_id'  => null,
            'sources'         => [],
            'reading_minutes' => 0,
        ];
    }

    /**
     * The `group` block for every blog on this page that lives in a group,
     * keyed by wp_post id.
     *
     * Three batched reads, mirroring what FeedHydrationPipeline does for
     * the feed, and no per-item query:
     *
     *   1. one warmed meta cache, then the `peepso_group_id` marker per post
     *   2. one context resolve + one display read for the groups present
     *   3. for an AUTHED viewer only, one membership read scoped to the
     *      SECRET groups — anonymous issues no query, and a non-secret
     *      group needs no membership check because the gate does not
     *      consult membership for it
     *
     * The privacy decision itself is {@see GroupAttribution::compose()},
     * shared with the feed. A viewer who may not know a secret group exists
     * receives the same `{id, type, verification}` shape as everyone else,
     * so the absence of `name`/`link` is not itself a signal.
     *
     * ⚠ The viewer here is the SESSION viewer, for the same reason the gate
     * above uses it: an argument-supplied viewer could be the profile owner
     * and would hand a visitor the owner's membership.
     *
     * @param list<object> $rows
     * @return array<int, array<string, mixed>>
     */
    private function hydrateGroupBlocks(array $rows, int $sessionViewerId): array
    {
        if ($rows === []) {
            return [];
        }

        $postIds = [];
        foreach ($rows as $row) {
            $pid = (int) ($row->act_external_id ?? 0);
            if ($pid > 0) {
                $postIds[] = $pid;
            }
        }
        if ($postIds === []) {
            return [];
        }

        // One round trip for every marker on the page.
        update_meta_cache('post', $postIds);

        $groupIdByPost = [];
        $allGroupIds   = [];
        foreach ($postIds as $pid) {
            $gid = (int) get_post_meta($pid, 'peepso_group_id', true);
            if ($gid > 0) {
                $groupIdByPost[$pid] = $gid;
                $allGroupIds[$gid]   = true;
            }
        }
        if ($groupIdByPost === []) {
            return [];
        }

        $groupIds = array_keys($allGroupIds);
        $contexts = Plugin::instance()->groupContextResolver()->forManyGroups($groupIds);
        if ($contexts === []) {
            return [];
        }
        $displays = PeepSoGroupRepository::findManyByIds($groupIds);

        $secretGroupIds = [];
        foreach ($contexts as $gid => $ctx) {
            if ($ctx instanceof GroupContext && $ctx->privacy === PeepSoPrivacy::Secret) {
                $secretGroupIds[] = (int) $gid;
            }
        }
        $secretMemberships = ($sessionViewerId > 0 && $secretGroupIds !== [])
            ? PeepSoGroupRepository::findUserMemberships($sessionViewerId, $secretGroupIds)
            : [];

        $out = [];
        foreach ($groupIdByPost as $pid => $gid) {
            $ctx = $contexts[$gid] ?? null;
            if (!($ctx instanceof GroupContext)) {
                continue;
            }
            $display = $displays[$gid] ?? null;

            $out[$pid] = GroupAttribution::compose(
                $ctx,
                $display !== null ? (string) $display->post_title : '',
                $display !== null ? (string) $display->post_name : '',
                // isset over the secret-only map == active member. Always
                // false for a non-secret group (never queried) and for an
                // anonymous viewer; the gate only consults it for secrets.
                isset($secretMemberships[$gid])
            );
        }

        return $out;
    }

    /**
     * Single-user author hydration — minimal block matching what
     * ActivityFeedService::hydrateAuthors emits, but skipping the bulk
     * lookups since this surface is always one author.
     *
     * @return array<string, mixed>
     */
    private static function hydrateAuthor(int $userId): array
    {
        $user = get_userdata($userId);
        if ($user === false) {
            return [
                'kind'                  => 'user',
                'id'                    => $userId,
                'handle'                => '',
                'display_name'          => '',
                'avatar_url'            => '',
                'reputation_tier'       => null,
                'rank_label'            => null,
                'is_in_good_standing'   => true,
                'is_followed_by_viewer' => false,
            ];
        }

        $handle    = \BCC\Trust\Core\Support\PublicIdentity::handle($userId, get_user_meta($userId, 'bcc_handle', true));
        // Cached seam (honors the avatar-change bust hook), not raw get_avatar_url.
        $avatarUrl = \BCC\Core\PeepSo\PeepSoMediaCache::avatarUrl($userId);

        return [
            'kind'                  => 'user',
            'id'                    => $userId,
            'handle'                => $handle,
            'display_name'          => \BCC\Trust\Core\Support\PublicIdentity::visibleName($userId, $user->display_name, $user->user_login, $handle),
            'avatar_url'            => $avatarUrl,
            // Trust-derived fields — leave as conservative defaults.
            // The blog tab is a per-user surface; the profile header
            // already shows the canonical card with proper trust state.
            'reputation_tier'       => null,
            'rank_label'            => null,
            'is_in_good_standing'   => true,
            'is_followed_by_viewer' => false,
        ];
    }

    /**
     * Cursor format mirrors ActivityFeedService — base64url-encoded JSON
     * `{"t":"<iso8601>","id":<act_id>}`. Kept independent so ranker /
     * non-ranker surfaces don't accidentally cross-decode each other.
     *
     * @return array{0: ?string, 1: ?int}
     */
    private static function decodeCursor(?string $cursor): array
    {
        if ($cursor === null || $cursor === '') {
            return [null, null];
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($decoded === false) {
            return [null, null];
        }

        $data = json_decode($decoded, true);
        if (!is_array($data) || !isset($data['t'], $data['id'])) {
            return [null, null];
        }

        $iso = (string) $data['t'];
        $ts  = strtotime($iso);
        if ($ts === false) {
            return [null, null];
        }

        return [gmdate('Y-m-d H:i:s', $ts), (int) $data['id']];
    }

    /** A stored GMT datetime as ISO UTC; null when there is none. */
    private static function isoUtc(string $mysqlDatetime): ?string
    {
        if ($mysqlDatetime === '' || str_starts_with($mysqlDatetime, '0000-')) {
            return null;
        }
        $ts = strtotime($mysqlDatetime . ' UTC');

        return $ts === false ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    private static function encodeCursor(string $mysqlDatetime, int $actId): string
    {
        $payload = json_encode(['t' => self::isoUtc($mysqlDatetime) ?? '', 'id' => $actId], JSON_UNESCAPED_SLASHES);
        return rtrim(strtr(base64_encode((string) $payload), '+/', '-_'), '=');
    }

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: null, has_more: false}}
     */
    private static function emptyPage(): array
    {
        return [
            'items'      => [],
            'pagination' => [
                'next_cursor' => null,
                'has_more'    => false,
            ],
        ];
    }
}
