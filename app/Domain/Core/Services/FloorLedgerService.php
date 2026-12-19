<?php
/**
 * FloorLedgerService — the landing page's "REPUTATION LEDGER · THIS WEEK".
 *
 * A2 (2026-12-02): the landing page used to show a hard-coded sample
 * array. This replaces it with real events, and the whole design is built
 * around two properties.
 *
 * ── 1. VIEWER-INVARIANT BY CONSTRUCTION ─────────────────────────────────
 *
 * The payload is stored in an object cache that every reader shares,
 * including logged-out ones, and is served with a public Cache-Control, so
 * a CDN may hand one reader's copy to the next. Therefore EVERY gate here
 * is resolved for the ANONYMOUS viewer — a literal `0`, and an explicit
 * `false` for PageAccess's exemption argument — and nothing in this file
 * may consult `get_current_user_id()`.
 *
 * ⚠⚠ THAT IS WHY {@see ProfileAccess::filterVisible()} IS NOT USED, even
 * though it is the house list gate. It resolves the viewer as the request's
 * user and documents that a `$viewerId` parameter would be silently
 * ignored. Warmed by a signed-in member it would admit the members-only and
 * friends-only profiles THAT member may see — and then the shared cache
 * would serve them to everyone, including logged-out readers. The viewer-
 * independent {@see ProfileAccess::publicProfileAmong()} exists for this.
 *
 * ⚠ The same trap in PageAccess: `visibleAmong($ids, 0, false)` passes the
 * exemption explicitly, because the default consults the request's user and
 * an ADMIN warming this cache would otherwise publish secret pages to the
 * world. The `false` is load-bearing, not defensive.
 *
 * ── 2. UNKNOWN PUBLISHES NOTHING ────────────────────────────────────────
 *
 * Every read here can fail, and a failure must never read as "a quiet
 * week" — on this surface a silent empty list is harmless, while a row
 * that slipped past an unread gate is a disclosure. So:
 *   - either candidate read throwing → empty list, AND NOT CACHED;
 *   - the suspension read answering null (unknown) → empty list, not cached;
 *   - any single member or page that cannot be judged → that row is
 *     dropped, the rest of the list stands;
 *   - a name masked during the build because a privacy flag could not be
 *     read → the build is not written to the OBJECT cache, so the next
 *     request reads again (mirrors
 *     FeedRankingService::buildHotFeedForSharedCache()).
 * A genuinely empty week IS cached: the reads ran and the answer is true.
 *
 * ⚠⚠ "NOT CACHED" HERE MEANS THE SERVER'S OBJECT CACHE, AND ONLY THAT.
 * The endpoint's `Cache-Control: public, max-age=60, s-maxage=60` (built
 * from {@see self::CACHE_TTL}) is sent either way, so a CDN may still share a degraded response for its
 * TTL. That is safe because every degradation above DROPS the row or
 * masks the name before the response is built — what a shared cache can
 * hold is the conservative answer, never an unjudged one. Stated because
 * the looser phrasing this replaced led to a contract line claiming an
 * unknown "stops the response being share-cached", which is not true and
 * is not what this flag does. Rationale: #473 review (two Low).
 *
 * ── Which events, and which gates ───────────────────────────────────────
 *
 * `review | vouch | stand_behind`. Disputes are out (unresolved
 * accusations are not amplified), and so is anything whose TIMING is
 * private — wallet verification, page claims, group and team joins — under
 * the 2026-11-24 rule. A "recent" feed IS timing, which is also why the
 * response carries no per-item timestamp and the window is a coarse label.
 *
 * Gates, reused rather than restated (§11). Every one of them calls an
 * existing reader except F-02's, which needed a viewer-independent one:
 *   - suspension       — UserInfoRepository::suspendedAmongOrUnknown()
 *   - F-02 privacy     — ProfileAccess::publicProfileAmong()  ← the new one
 *   - shadow limiting  — ReputationRepository::getCautionAndRiskyUserIdsForExclusion()
 *   - listing opt-out  — PrivacySettings::flag(…, 'discovery_optout')
 *   - staff exclusion  — PublicExclusionRepository::excludedAuthorIds()
 *   - target page      — PageAccess::visibleAmong()
 * plus, for REVIEW events only, the actor's own F-341 Reviews switch
 * ({@see ProfileSectionVisibility::SECTION_REVIEWS}).
 *
 * ⚠ The list is deliberately NOT counted. It said "all four" and was
 * wrong twice in one day — once when the opt-out gate landed, and again
 * when I replaced the stale number with another number. A count in prose
 * goes stale exactly like a line number; the list itself is the count.
 *
 * ⚠⚠ WHY VOUCHES ARE NOT SECTION-GATED. There is NO Vouches section in
 * F-341 — {@see ProfileSectionVisibility::SECTIONS} has no such entry, and
 * attestations are public by design (contract §4.22). A vouch is therefore
 * gated by every member-level and page-level gate listed above — the same
 * ones a review answers to — and NOT by a per-section
 * switch, because there is no switch to read. Stretching the VERIFICATIONS
 * switch over it would make a member's wallet-count choice silently govern
 * a different fact. Decided 2026-12-02 (option 1).
 *
 * @package BCC\Trust\Core\Services
 * @since v1.NEXT (A2 landing ledger, 2026-12-02)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\PublicExclusionRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\Feed\ReviewBodyHydrator;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\PageTypeMap;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use BCC\Trust\Core\Support\PublicIdentity;
use BCC\Trust\Core\Support\SiteClock;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type LedgerParty array{handle?: string, display_name?: string, kind?: string, name?: string, links: array{self: string}}
 * @phpstan-type LedgerPayload array{items: list<array<string, mixed>>, window: string}
 */
final class FloorLedgerService
{
    /** The window, in days. Coarse on purpose — see the class docblock. */
    public const WINDOW_DAYS = 7;

    /** The label the response carries instead of any timestamp. */
    public const WINDOW_LABEL = '7d';

    public const DEFAULT_LIMIT = 8;
    public const MAX_LIMIT     = 20;

    /**
     * How many gate-surviving candidates get hydrated.
     *
     * Hydration resolves names and slugs, and can itself drop a row (a
     * member with no handle, a target page that is not published). So the
     * walk needs more survivors than `$limit` — but a BOUNDED number of
     * them, because each page target costs a post read.
     */
    private const HYDRATE_CANDIDATES = 60;

    private const CACHE_GROUP = 'bcc_floor_ledger';

    /**
     * 60s, for the object cache AND the endpoint's `Cache-Control`
     * `max-age` / `s-maxage`: FloorLedgerEndpoint builds its header from
     * this constant, so the object cache and the shared caches downstream
     * go stale together rather than one holding rows the other has dropped.
     * Public for that reason only.
     *
     * Why 60 and not 300: the ledger names members, so a change that
     * removes a row or masks a name (a member opting out of listings or
     * hiding their real name, a review taken down) must reach every cache
     * soon. The layers stack:
     * this object cache, the shared cache's `s-maxage` and the landing
     * page's own 60s refetch can each hold the old row for their full
     * TTL, so 60 each bounds the worst case at about three minutes, where
     * 300 allowed over ten (contract §4.36).
     */
    public const CACHE_TTL = 60;

    /** Attestation target_kind whose `target_id` is a USER id, not a page. */
    private const TARGET_KIND_MEMBER = 'user_profile';

    /**
     * Attestation `kind` values this surface publishes, as an EXPLICIT
     * allow-list rather than {@see AttestationRepository::KINDS}.
     *
     * ⚠ The two sets are identical today, and that is the point: a third
     * attestation kind added to the repository must not appear on the
     * landing page merely because it exists. It appears when somebody adds
     * it here and to the contract.
     *
     * @var list<string>
     */
    private const PUBLISHED_ATTESTATION_KINDS = ['vouch', 'stand_behind'];

    public function __construct(
        private readonly VoteRepository $voteRepo,
        private readonly AttestationRepository $attestationRepo,
        private readonly UserInfoRepository $userInfoRepo,
        private readonly ReputationRepository $reputationRepo,
        private readonly UserMiniRepository $userMiniRepo
    ) {
    }

    /**
     * The ledger payload, from the shared cache when one is warm.
     *
     * @phpstan-return LedgerPayload
     */
    public function ledger(int $limit): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $key    = 'ledger:v1:' . $limit;
        $cached = wp_cache_get($key, self::CACHE_GROUP);
        if (is_array($cached) && isset($cached['items'], $cached['window'])) {
            /** @phpstan-var LedgerPayload $cached */
            return $cached;
        }

        // ⚠ The write lives here and the build cannot reach it: a build
        // that could not judge something returns $cacheable = false, so a
        // degraded payload is STRUCTURALLY unable to enter a cache shared
        // by every reader. Same split, and the same reason, as
        // FeedRankingService::hotFeedPayload().
        [$payload, $cacheable] = $this->build($limit);
        if ($cacheable) {
            wp_cache_set($key, $payload, self::CACHE_GROUP, self::CACHE_TTL);
        }

        return $payload;
    }

    /**
     * @phpstan-return array{0: LedgerPayload, 1: bool} payload, may-cache
     */
    private function build(int $limit): array
    {
        $empty = ['items' => [], 'window' => self::WINDOW_LABEL];

        // ⚠ SITE-LOCAL, not gmdate(): both tables write `created_at` with
        // the site clock (F-87 L3), so a UTC boundary would shift the
        // window by the site's offset.
        $since = SiteClock::secondsAgo(self::WINDOW_DAYS * 86400);

        try {
            $reviews = $this->voteRepo->listRecentActiveReviews(
                $since,
                VoteRepository::RECENT_WINDOW_MAX_ROWS
            );
            $attestations = $this->attestationRepo->listRecentActive(
                $since,
                AttestationRepository::RECENT_WINDOW_MAX_ROWS
            );
        } catch (RepositoryReadFailure $e) {
            // Not cached: an unreadable table recovering must not leave
            // every reader an empty ledger for the whole TTL.
            Logger::error('[FloorLedgerService] candidate read failed — publishing nothing', [
                'error' => $e->getMessage(),
            ]);

            return [$empty, false];
        }

        $candidates = self::candidates($reviews, $attestations);
        if ($candidates === []) {
            // A true quiet week. The reads RAN, so this answer is a fact
            // and may be shared.
            return [$empty, true];
        }

        $unreadBefore = PrivacySettings::unreadReads();

        $gated = $this->gate($candidates);
        if ($gated === null) {
            return [$empty, false];
        }

        $items = $this->hydrate(array_slice($gated, 0, self::HYDRATE_CANDIDATES), $limit);

        // A name masked because a privacy flag could not be read makes
        // this payload true for this request only.
        $cacheable = PrivacySettings::unreadReads() === $unreadBefore;

        return [['items' => $items, 'window' => self::WINDOW_LABEL], $cacheable];
    }

    /**
     * Normalise both raw reads into one newest-first candidate list.
     *
     * ⚠ The sort is the response's ONLY time signal and it is deliberately
     * coarse: `created_at` orders the list, then a fixed source rank, then
     * the row id, so the order is stable and two events in the same second
     * do not shuffle between requests (a shuffling order would leak more
     * than a stable one, by letting a watcher separate them).
     *
     * @param list<object> $reviews
     * @param list<object> $attestations
     * @return list<array<string, mixed>>
     */
    private static function candidates(array $reviews, array $attestations): array
    {
        $out = [];

        foreach ($reviews as $row) {
            $actorId = (int) ($row->voter_user_id ?? 0);
            $pageId  = (int) ($row->page_id ?? 0);
            if ($actorId <= 0 || $pageId <= 0) {
                continue;
            }

            $out[] = [
                'kind'     => 'review',
                'actor_id' => $actorId,
                'target'   => MemberSelfPageService::isSelfPage($pageId)
                    ? ['type' => 'member', 'id' => MemberSelfPageService::ownerOfSelfPage($pageId)]
                    : ['type' => 'page', 'id' => $pageId],
                // The ONE converter, shared with the feed rather than
                // copied (§11) — see ReviewBodyHydrator::voteTypeToGrade().
                'grade'    => ReviewBodyHydrator::voteTypeToGrade((int) ($row->vote_type ?? 0)),
                'sort'     => [(string) ($row->created_at ?? ''), 0, (int) ($row->id ?? 0)],
            ];
        }

        foreach ($attestations as $row) {
            $kind    = (string) ($row->kind ?? '');
            $actorId = (int) ($row->attestor_user_id ?? 0);
            $targetId = (int) ($row->target_id ?? 0);
            $targetKind = (string) ($row->target_kind ?? '');

            if ($actorId <= 0 || $targetId <= 0) {
                continue;
            }
            // Explicit allow-list, not the repository's KINDS — see the
            // constant's docblock.
            if (!in_array($kind, self::PUBLISHED_ATTESTATION_KINDS, true)) {
                continue;
            }

            if ($targetKind === self::TARGET_KIND_MEMBER) {
                // ⚠ `user_profile`'s target_id is a RAW USER ID, never a
                // page id — the repository's own standing invariant.
                $target = ['type' => 'member', 'id' => $targetId];
            } elseif (in_array($targetKind, AttestationRepository::PAGE_TARGET_KINDS, true)) {
                $target = ['type' => 'page', 'id' => $targetId];
            } else {
                // An unknown target_kind is not guessed at.
                continue;
            }

            $out[] = [
                'kind'     => $kind,
                'actor_id' => $actorId,
                'target'   => $target,
                'grade'    => null,
                'sort'     => [(string) ($row->created_at ?? ''), 1, (int) ($row->id ?? 0)],
            ];
        }

        usort($out, static function (array $a, array $b): int {
            /** @var array{0: string, 1: int, 2: int} $sa */
            $sa = $a['sort'];
            /** @var array{0: string, 1: int, 2: int} $sb */
            $sb = $b['sort'];

            return ($sb[0] <=> $sa[0])   // created_at, newest first
                ?: ($sa[1] <=> $sb[1])   // source rank, reviews first
                ?: ($sb[2] <=> $sa[2]);  // row id, highest first
        });

        return $out;
    }

    /**
     * Apply every privacy gate, for the ANONYMOUS viewer.
     *
     * ⚠⚠ THE ONE PLACE. Both candidate readers deliberately apply no
     * privacy, so this method is the whole policy; a filter split between
     * the SQL and here is how half of it comes to be forgotten.
     *
     * @param list<array<string, mixed>> $candidates
     * @return list<array<string, mixed>>|null null = something could not be
     *         judged for the whole set, so NOTHING may be published
     */
    private function gate(array $candidates): ?array
    {
        $memberIds = [];
        $pageIds   = [];
        $actorIds  = [];
        foreach ($candidates as $c) {
            $actorId = (int) $c['actor_id'];
            $memberIds[$actorId] = true;
            $actorIds[$actorId]  = true;

            /** @var array{type: string, id: int} $target */
            $target = $c['target'];
            if ($target['type'] === 'member') {
                $memberIds[$target['id']] = true;
            } else {
                $pageIds[$target['id']] = true;
            }
        }

        // ⚠ null is UNKNOWN, never "nobody is suspended". A suspended
        // member's row on the landing page is the disclosure this guards.
        $suspendedList = $this->userInfoRepo->suspendedAmongOrUnknown(array_keys($memberIds));
        if ($suspendedList === null) {
            Logger::error('[FloorLedgerService] suspension read unknown — publishing nothing');

            return null;
        }
        $suspended = array_flip($suspendedList);

        // ⭐ THE STAFF "NOT FOR PUBLIC SURFACES" FLAG — the test and demo
        // accounts an administrator has marked (owner decision 2026-12-02,
        // A3: the data is KEPT, it is just kept off the surfaces a
        // newcomer sees first). This panel is one of those surfaces; a test
        // account's vouch under a "THIS WEEK" banner is the same
        // disclosure the landing peek already excludes.
        //
        // ⚠ Reused, not restated. It is the SAME flag throughout: the hot
        // feed reads it through this very reader, and the public member
        // directory and member search apply it as a SQL clause
        // ({@see \BCC\Trust\Core\Repositories\UserSyncRepository::publicExclusionSql()})
        // because they have a query to attach it to — one flag, two
        // shapes, so no public surface can hold a different idea of who is
        // marked. Account-level by design: it covers every event the
        // account has already produced and every one it produces later,
        // and nothing anywhere reads what a post says.
        //
        // ⚠⚠ `null` IS UNKNOWN, NEVER "nobody is flagged". An exclusion
        // list read as empty publishes precisely the content it was told
        // to hide, so an unknown publishes nothing at all — the same
        // direction as the suspension read above, and the same direction
        // {@see \BCC\Trust\Core\Services\Feed\FeedRankingService} takes
        // for this identical list.
        //
        // ⚠ The ENVELOPE differs from the feed's and that is deliberate
        // rather than drift: there the read throws and the endpoint
        // answers 503, while contract §4.36 pins THIS surface to 200 with
        // an empty `items`, because the panel is off the critical path and
        // the landing page omits it entirely. Both fail closed; only the
        // way they say so differs.
        //
        // ⚠ NOT `ViewerExclusions::excludedAuthorIds()`. That same-named
        // method is the VIEWER's blocks and mutes and returns `array`
        // rather than `?array`, so reaching for it here would silently
        // discard the unknown this whole block exists for.
        $excludedList = PublicExclusionRepository::excludedAuthorIds();
        if ($excludedList === null) {
            Logger::error('[FloorLedgerService] not-for-public-surfaces list unknown — publishing nothing');

            return null;
        }
        $excluded = array_flip($excludedList);

        // Viewer-INDEPENDENT F-02: the public rung and a listable role.
        // Anything it cannot judge is absent, so the default is to drop.
        $publicProfile = array_flip(ProfileAccess::publicProfileAmong(array_keys($memberIds)));

        // §O4.1 shadow limiting. The ForExclusion reader never answers a
        // failed read with an empty list (F-454) — it serves last-good —
        // so there is no unknown to handle here.
        $shadowLimited = array_flip($this->reputationRepo->getCautionAndRiskyUserIdsForExclusion());

        // ⚠ `0, false`: the anonymous viewer, and NO exemption. The
        // default would read the request's user, and an admin warming
        // this cache would publish secret pages to everyone.
        $visiblePages = array_flip(PageAccess::visibleAmong(array_keys($pageIds), 0, false));

        // One batched read of the F-341 show-flags for every actor, so the
        // per-actor hides() calls below are memo hits rather than N+1.
        ProfileSectionVisibility::prime(array_keys($actorIds));

        // ⚠ primeWithSearchOptOut(), NOT prime(): a read of
        // `discovery_optout` also asks for the legacy opt-out key, the memo
        // is per (member, key), and a set primed without it leaves every
        // later call one key short — so it reads again, per member, and
        // silently. See that method's docblock.
        PrivacySettings::primeWithSearchOptOut(array_keys($memberIds));

        $kept = [];
        foreach ($candidates as $c) {
            $actorId = (int) $c['actor_id'];
            if (!self::memberPasses($actorId, $suspended, $publicProfile, $shadowLimited, $excluded)) {
                continue;
            }

            /** @var array{type: string, id: int} $target */
            $target = $c['target'];
            if ($target['type'] === 'member') {
                if (!self::memberPasses($target['id'], $suspended, $publicProfile, $shadowLimited, $excluded)) {
                    continue;
                }
            } elseif (!isset($visiblePages[$target['id']])) {
                continue;
            }

            // F-341, REVIEW EVENTS ONLY: a member who hid the Reviews
            // section hid the reviews they wrote, so those reviews are not
            // republished here. hides() answers "hidden" on an untrusted
            // read, which is the direction that drops the row.
            if ($c['kind'] === 'review'
                && ProfileSectionVisibility::hides(
                    ProfileSectionVisibility::SECTION_REVIEWS,
                    $actorId,
                    0
                )
            ) {
                continue;
            }

            $kept[] = $c;
        }

        return $kept;
    }

    /**
     * ⚠ EVERY SET-SHAPED GATE IS APPLIED HERE, and this method is called
     * for the actor AND for a member target — so a gate added as an
     * argument covers both parties at once, which is the point of the
     * shape. A gate applied at one of the two call sites instead would
     * read as working on half the rows.
     *
     * @param array<int, int|string> $suspended
     * @param array<int, int|string> $publicProfile
     * @param array<int, int|string> $shadowLimited
     * @param array<int, int|string> $excluded      staff not-for-public flag
     */
    private static function memberPasses(
        int $userId,
        array $suspended,
        array $publicProfile,
        array $shadowLimited,
        array $excluded
    ): bool {
        if ($userId <= 0
            || isset($suspended[$userId])
            || !isset($publicProfile[$userId])
            || isset($shadowLimited[$userId])
            || isset($excluded[$userId])
        ) {
            return false;
        }

        // ⭐ THE LISTING OPT-OUT ("hide me from member search"), owner
        // decision 2026-12-02. A member who asked not to be listed is not
        // listed here either: this panel is a public roll-call of named
        // members, which is the thing that setting is about, whatever the
        // surface is called.
        //
        // ⚠⚠ `flag()` RATHER THAN `flagOrUnknown()`, and that choice does
        // two jobs at once — which is why it is a single line and not a
        // branch:
        //   - an UNREADABLE flag reads as ON, so the row DROPS. Fail
        //     closed, the same direction as every other gate here.
        //   - `flag()` also increments PrivacySettings::unreadReads(),
        //     which build() already snapshots around the whole build — so
        //     a build containing a member whose setting could not be read
        //     is not written to the OBJECT cache, so the next request reads
        //     again. No extra plumbing, and no second definition of "this
        //     build was degraded". ⚠ The HTTP `Cache-Control` is unchanged
        //     either way — see the class docblock.
        //
        // `discovery_optout` is the wire key; PrivacySettings maps it onto
        // PeepSo's `peepso_is_hide_profile_from_user_listing`, folds the
        // legacy F-257 key while that still counts, and answers exactly as
        // SEARCH applies it (its searchOptOut() is documented as the
        // per-member form of UserSyncRepository::listingOptOutSql()). So
        // this surface and member search cannot disagree about who opted
        // out — which is the whole point of reading it through here.
        return !PrivacySettings::flag($userId, 'discovery_optout');
    }

    /**
     * Resolve names and links, emitting at most $limit rows.
     *
     * ⚠ A row whose link cannot be built is DROPPED, never emitted with an
     * empty href: a member with no `bcc_handle` has no profile URL, and a
     * target page that is not PUBLISHED must not have its title and slug
     * read out to the world (F-90 — the same published-only rule
     * ReviewBodyHydrator applies). `user_login` is never a fallback.
     *
     * ⚠ No refill beyond the slice it is given. A short list is returned
     * short, as the hot feed does; the landing page simply does not render
     * the panel below five rows.
     *
     * @param list<array<string, mixed>> $gated
     * @return list<array<string, mixed>>
     */
    private function hydrate(array $gated, int $limit): array
    {
        $memberIds = [];
        $pageIds   = [];
        foreach ($gated as $c) {
            $memberIds[(int) $c['actor_id']] = true;
            /** @var array{type: string, id: int} $target */
            $target = $c['target'];
            if ($target['type'] === 'member') {
                $memberIds[$target['id']] = true;
            } else {
                $pageIds[$target['id']] = true;
            }
        }

        $members = $memberIds === []
            ? []
            : $this->userMiniRepo->getRowsByIds(array_keys($memberIds));

        $pages = [];
        if ($pageIds !== []) {
            // PUBLISHED `peepso-page` only (F-90), exactly as
            // ReviewBodyHydrator resolves a review's target.
            /** @var list<\WP_Post> $rows */
            $rows = get_posts([
                'post_type'      => 'peepso-page',
                'post__in'       => array_keys($pageIds),
                'posts_per_page' => count($pageIds),
                'post_status'    => 'publish',
                'orderby'        => 'post__in',
            ]);
            foreach ($rows as $post) {
                $pages[(int) $post->ID] = $post;
            }
        }

        $items = [];
        foreach ($gated as $c) {
            if (count($items) >= $limit) {
                break;
            }

            $actor = self::memberParty((int) $c['actor_id'], $members);
            if ($actor === null) {
                continue;
            }

            /** @var array{type: string, id: int} $target */
            $target = $c['target'];
            $targetParty = $target['type'] === 'member'
                ? self::memberTargetParty($target['id'], $members)
                : self::pageTargetParty($target['id'], $pages);
            if ($targetParty === null) {
                continue;
            }

            $item = [
                'kind'   => (string) $c['kind'],
                'actor'  => $actor,
                'target' => $targetParty,
            ];
            // `grade` only on reviews, per the A2 shape.
            if ($c['kind'] === 'review' && is_string($c['grade'])) {
                $item['grade'] = $c['grade'];
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param array<int, array{id: int, user_login: string, display_name: string, handle: string|null}> $members
     * @return array{handle: string, display_name: string, links: array{self: string}}|null
     */
    private static function memberParty(int $userId, array $members): ?array
    {
        $row    = $members[$userId] ?? null;
        $handle = $row !== null && is_string($row['handle'] ?? null) ? (string) $row['handle'] : '';
        if ($row === null || $handle === '') {
            return null;
        }

        return [
            'handle' => $handle,
            // F-28: honours "hide my real name", and never falls back to
            // the login. Viewer 0 — see the class docblock.
            'display_name' => PublicIdentity::visibleName(
                $userId,
                $row['display_name'],
                $row['user_login'],
                $handle,
                0
            ),
            'links' => ['self' => CardUrlMap::frontendUrl('member', $handle)],
        ];
    }

    /**
     * A member TARGET carries `kind` + `name`, not a handle — the A2 shape
     * is the same for every target type so the client renders one row.
     *
     * @param array<int, array{id: int, user_login: string, display_name: string, handle: string|null}> $members
     * @return array{kind: string, name: string, links: array{self: string}}|null
     */
    private static function memberTargetParty(int $userId, array $members): ?array
    {
        $party = self::memberParty($userId, $members);
        if ($party === null) {
            return null;
        }

        return [
            'kind'  => 'member',
            'name'  => $party['display_name'],
            'links' => $party['links'],
        ];
    }

    /**
     * @param array<int, \WP_Post> $pages
     * @return array{kind: string, name: string, links: array{self: string}}|null
     */
    private static function pageTargetParty(int $pageId, array $pages): ?array
    {
        $page = $pages[$pageId] ?? null;
        if ($page === null) {
            return null;
        }

        $slug = (string) $page->post_name;
        $name = (string) $page->post_title;
        if ($slug === '' || $name === '') {
            return null;
        }

        // ⚠ The kind comes from the PAGE, not from the attestation's
        // `target_kind`: the link prefix must match what the page actually
        // is, and a row written against an older type would otherwise send
        // readers to /v/ for a project.
        //
        // ⚠⚠ `kindForStoredPageType()`, NOT `kindForPageType()`. A LEGACY
        // page written before the meta existed has NO `_bcc_page_type`, and
        // '' means PROJECT — the '' → 'builder' default that
        // CardViewService, PageReadModelRepository and PageCardPrefetcher
        // all apply. Reading the raw value instead dropped every such page
        // from the ledger: privacy-safe, but it silently lost real events
        // and made this surface disagree with every other page surface
        // about what an untyped page is. Found in review of #942.
        //
        // null is still an UNRECOGNISED type, and that is dropped: an
        // unmapped type has no link prefix, so there is no row to build.
        $rawType = (string) get_post_meta($pageId, '_bcc_page_type', true);
        $kind    = PageTypeMap::kindForStoredPageType($rawType) ?? '';
        if ($kind === '') {
            return null;
        }

        return [
            'kind'  => $kind,
            'name'  => $name,
            'links' => ['self' => CardUrlMap::frontendUrl($kind, $slug)],
        ];
    }
}
