<?php
/**
 * SuggestionService — personalized "who to follow" recommender.
 *
 * AFFINITY-ONLY by hard product rule. This service answers "who is
 * relevant to you," NOT "who is popular / trusted / most-followed."
 * There is NO trust-score term and NO follower-count term anywhere in
 * the scoring model — see {@see FeedColdStartService} for the sibling
 * doctrine (discovery is never ranked by trust/followers). Reputation
 * enters this service ONLY as an exclusion (caution/risky/suspended
 * users are removed from the candidate set); it never adds to a score.
 *
 * Pipeline:
 *   1. Candidate generation (UNION of affinity sources):
 *        - reciprocity   : people who follow the viewer but aren't
 *                          followed back (PeepSoFollowerRepository)
 *        - 2nd-degree    : friends-of-friends + mutual-follow counts
 *                          (PeepSoFollowerRepository::getSecondDegreeCandidatesWithSamples),
 *                          only through followees who show their watchlist
 *                          ({@see secondDegreeCandidates()})
 *        - co-membership : every group both joined: Halls, holder,
 *                          delegator and member-made groups
 *                          (PeepSoGroupRepository::getCoMembersOfGroups).
 *                          A Hall gives `co_hall`; any other group gives
 *                          `co_nft_community`, named "In <group> with you".
 *      On-chain delegations (bcc_onchain_delegations) are deliberately NOT
 *      read: not as a source, a weight, a tie-break or a reason. Groups are
 *      kept, a validator's delegator group included, as the owner chose to
 *      keep all groups (2026-12-18). See docs/wallet-privacy-policy.md row 8.
 *   2. Exclusions (security-sensitive — applied to the candidate set):
 *        self, already-following, caution/risky, active-suspended,
 *        mutual blocks (either direction), watching-graph opt-out, and
 *        (§F-02) anyone this viewer may not see by the directory's rule
 *        (ProfileAccess::filterVisible), on the ranked pool, the
 *        cold-start top-up and the reason's sample avatars alike.
 *   3. Scoring (affinity weights only — see WEIGHT constants).
 *   4. Reason derivation: the single highest-CONTRIBUTING signal.
 *   5. Cold-start top-up: if fewer than `$limit` survive, top up with
 *      the EXISTING civic recent-operators source (reused from
 *      UserSyncRepository::getRecentlyActiveUserIds + the same stable
 *      daily shuffle FeedColdStartService uses), apply the SAME
 *      exclusions, dedupe, reason = null.
 *   6. View-model: reuse UserViewService::getSummary + the shared
 *      MemberSummaryPrefetcher bundle, projected to the 8 wire keys.
 *
 * No $wpdb here — every read is a repository call (§1).
 *
 * @package BCC\Trust\Core\Services
 * @since   v1.25 (who-to-follow suggestions)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\PeepSo\PeepSoMediaCache;
use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Core\Repositories\PeepSoFollowerRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\SuspensionRepository;
use BCC\Trust\Core\Repositories\WatchingRepository;
use BCC\Trust\Core\Support\MemberSummaryPrefetcher;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ReputationTierMap;

if (!defined('ABSPATH')) {
    exit;
}

final class SuggestionService
{
    // ── Affinity weights (tunable; AFFINITY ONLY — never trust/popularity) ──
    /** Candidate already follows the viewer (reciprocity nudge). */
    private const W_RECIP     = 3.0;
    /** Per mutual follow, capped at MUTUAL_CAP. */
    private const W_MUTUAL    = 2.0;
    /** Per shared Hall membership. */
    private const W_HALL      = 2.0;
    /** Per shared group that is not a Hall: holder, delegator or member-made. */
    private const W_NFT       = 2.0;
    /** Mutual-follow contribution saturates here (anti-celebrity). */
    private const MUTUAL_CAP  = 5;

    /** Hard cap on the unioned candidate pool before scoring. */
    private const CANDIDATE_POOL_CAP = 200;

    /** Recent-operators (cold-start top-up) recency window + pool. */
    private const COLD_WINDOW_DAYS  = 7;
    private const COLD_CANDIDATES   = 60;

    private UserViewService $userViewService;
    private ReputationRepository $reputationRepository;
    private SuspensionRepository $suspensionRepository;
    private ?WatchingRepository $watchingRepository;

    public function __construct(
        UserViewService $userViewService,
        ReputationRepository $reputationRepository,
        SuspensionRepository $suspensionRepository,
        ?WatchingRepository $watchingRepository = null
    ) {
        $this->userViewService      = $userViewService;
        $this->reputationRepository = $reputationRepository;
        $this->suspensionRepository = $suspensionRepository;
        $this->watchingRepository   = $watchingRepository;
    }

    /**
     * Suggested members for the viewer, best-first.
     *
     * @return list<array{
     *   id: int,
     *   handle: string,
     *   display_name: string,
     *   avatar_url: string,
     *   reputation_tier: string,
     *   reputation_tier_label: string,
     *   rank_label: string|null,
     *   is_in_good_standing: bool,
     *   suggestion_reason: array{
     *     code: string,
     *     label: string,
     *     avatars?: list<array{handle: string, avatar_url: string}>
     *   }|null
     * }>
     */
    public function getSuggestions(int $viewerId, int $limit): array
    {
        if ($viewerId <= 0) {
            return [];
        }
        $limit = max(1, min(24, $limit));

        // ── 1. Candidate generation (affinity sources) ────────────────
        $following  = PeepSoFollowerRepository::getFollowing($viewerId, self::CANDIDATE_POOL_CAP);
        $followers  = PeepSoFollowerRepository::getFollowers($viewerId, self::CANDIDATE_POOL_CAP);
        // WithSamples over the plain count-only variant — the mutual_follows
        // signal below needs a few sample user ids to drive the RSB
        // "Watched by [avatar][avatar] N you watch" UI, not just a number.
        $secondDeg  = self::secondDegreeCandidates($viewerId, $following);
        $viewerGrp  = PeepSoGroupRepository::getUserMemberGroupIds($viewerId);
        $coMembers  = $viewerGrp === []
            ? []
            : PeepSoGroupRepository::getCoMembersOfGroups($viewerGrp, $viewerId, self::CANDIDATE_POOL_CAP);

        $followingSet = array_fill_keys($following, true);

        // Reciprocity = follows-you minus already-followed-back.
        $reciprocal = [];
        foreach ($followers as $fid) {
            if (!isset($followingSet[$fid])) {
                $reciprocal[$fid] = true;
            }
        }

        // Classify shared groups (Hall vs any other group) once.
        $sharedGroupIds = [];
        foreach ($coMembers as $info) {
            $sharedGroupIds[$info['shared_group_id']] = true;
        }
        $groupInfo = $sharedGroupIds === []
            ? []
            : PeepSoGroupRepository::findManyByIds(array_keys($sharedGroupIds));
        // Warm the post-meta cache for the shared groups in one round-trip
        // so looksLikeHall() reads the `_bcc_group_kind` marker off the
        // warm cache rather than an N+1 of get_post_meta() calls.
        if ($sharedGroupIds !== []) {
            update_meta_cache('post', array_keys($sharedGroupIds));
        }

        // ── 2/3. Build the candidate set with per-signal contributions ──
        /** @var array<int, array{score: float, signals: array<string, array{contribution: float, label: string}>}> $pool */
        $pool = [];

        $touch = static function (int $candidateId) use (&$pool): void {
            if (!isset($pool[$candidateId])) {
                $pool[$candidateId] = ['score' => 0.0, 'signals' => []];
            }
        };

        // Reciprocity (binary).
        foreach (array_keys($reciprocal) as $cid) {
            $touch($cid);
            $contribution = self::W_RECIP;
            $pool[$cid]['score'] += $contribution;
            $pool[$cid]['signals']['follows_you'] = [
                'contribution' => $contribution,
                'label'        => 'Watches you',
            ];
        }

        // Mutual follows (capped).
        foreach ($secondDeg as $cid => $info) {
            $touch($cid);
            $mutualCount  = $info['count'];
            $capped       = min($mutualCount, self::MUTUAL_CAP);
            $contribution = self::W_MUTUAL * $capped;
            if ($contribution <= 0.0) {
                continue;
            }
            $pool[$cid]['score'] += $contribution;
            $pool[$cid]['signals']['mutual_follows'] = [
                'contribution' => $contribution,
                'label'        => sprintf(
                    'Watched by %d you watch',
                    $mutualCount
                ),
                // Small sample of WHICH mutual connections, for the tiny
                // overlapping-avatar UI — see topReason()'s pass-through.
                'sample_ids'   => $info['sample_ids'],
            ];
        }

        // Shared groups: Halls, and holder, delegator or member-made groups.
        foreach ($coMembers as $cid => $info) {
            $touch($cid);
            $sharedGroup = $groupInfo[$info['shared_group_id']] ?? null;
            $groupName   = $sharedGroup !== null ? (string) $sharedGroup->post_title : '';
            $isHall      = self::looksLikeHall($info['shared_group_id']);

            $weight       = $isHall ? self::W_HALL : self::W_NFT;
            $contribution = $weight * $info['shared_count'];
            $code         = $isHall ? 'co_hall' : 'co_nft_community';
            $label        = $isHall
                ? sprintf('In %s with you', $groupName !== '' ? $groupName : 'a Hall')
                : sprintf('In %s with you', $groupName !== '' ? $groupName : 'a community');

            $pool[$cid]['score'] += $contribution;
            $pool[$cid]['signals'][$code] = [
                'contribution' => $contribution,
                'label'        => $label,
            ];
        }

        // ── 2 (exclusions). Security-sensitive: applied to the pool. ───
        // Prime user meta for the whole pool. isPrivacyOptedOut reads the
        // switches through PrivacySettings, which update_meta_cache does not
        // fill, so they are primed on their own: one read, not one per
        // candidate (the pool can run to hundreds).
        update_meta_cache('user', array_keys($pool));
        PrivacySettings::prime(array_keys($pool));
        $exclude = $this->buildExclusionSet($viewerId, $following);
        if ($exclude === null) {
            // F-454: a list that must be excluded could not be read. No
            // suggestions rather than suggestions without it (they are an
            // optional panel; the next request retries).
            return [];
        }
        foreach (array_keys($pool) as $cid) {
            if (isset($exclude[$cid]) || $this->isPrivacyOptedOut($cid)) {
                unset($pool[$cid]);
            }
        }
        // EXACT already-following check over what is left (see
        // dropAlreadyFollowing): `$following` above is capped at
        // CANDIDATE_POOL_CAP, so a viewer following more than that would
        // otherwise be suggested members they already watch.
        $kept = array_fill_keys($this->dropAlreadyFollowing($viewerId, array_keys($pool)), true);
        foreach (array_keys($pool) as $cid) {
            if (!isset($kept[$cid])) {
                unset($pool[$cid]);
                $exclude[$cid] = true; // and never via the cold-start top-up
            }
        }

        // ── 3. Order by score desc, keep the first $limit the viewer may see ─
        $scored = self::rankVisible($pool, $limit);

        // ── 4. Resolve reason = single highest-contributing signal. ────
        /** @var array<int, array{code: string, label: string}|null> $reasonByUser */
        $reasonByUser = [];
        /** @var list<int> $chosenIds */
        $chosenIds = [];
        foreach ($scored as $row) {
            $chosenIds[]              = $row['id'];
            $reasonByUser[$row['id']] = self::topReason($row['signals']);
        }

        // ── 5. Cold-start top-up (reuse civic recent-operators source). ─
        if (count($chosenIds) < $limit) {
            $chosenSet = array_fill_keys($chosenIds, true);
            $topUp     = $this->dropAlreadyFollowing(
                $viewerId,
                $this->coldStartTopUp($viewerId, $exclude, $chosenSet, $limit - count($chosenIds))
            );
            foreach ($topUp as $cid) {
                $chosenIds[]        = $cid;
                $reasonByUser[$cid] = null; // civic fallback rows carry no reason
            }
        }

        if ($chosenIds === []) {
            return [];
        }

        // ── 6. View-model (reuse getSummary + shared prefetch bundle). ─
        $prefetched = MemberSummaryPrefetcher::primeFor($chosenIds, $viewerId);

        // Batch-resolve the mutual_follows reason's sample avatars — small
        // (≤3 per row) set of user ids, gathered across all chosen rows so
        // it's one avatar-cache lookup + one cache_users() warm, not N.
        $sampleUserIds = [];
        foreach ($reasonByUser as $reason) {
            foreach (($reason['sample_user_ids'] ?? []) as $sampleId) {
                $sampleUserIds[$sampleId] = true;
            }
        }
        $sampleAvatarsByUser = self::sampleAvatars(array_keys($sampleUserIds));

        $items = [];
        foreach ($chosenIds as $cid) {
            $summary = $this->userViewService->getSummary($cid, $viewerId, $prefetched);
            if ($summary === null) {
                continue; // user vanished between candidate-gen and hydration
            }
            $reason = $reasonByUser[$cid] ?? null;
            if ($reason !== null && isset($reason['sample_user_ids'])) {
                $avatars = [];
                foreach ($reason['sample_user_ids'] as $sampleId) {
                    if (isset($sampleAvatarsByUser[$sampleId])) {
                        $avatars[] = $sampleAvatarsByUser[$sampleId];
                    }
                }
                unset($reason['sample_user_ids']); // internal-only; never on the wire
                if ($avatars !== []) {
                    $reason['avatars'] = $avatars;
                }
            }
            $items[] = [
                'id'                  => (int) $summary['id'],
                'handle'              => (string) $summary['handle'],
                'display_name'        => (string) $summary['display_name'],
                'avatar_url'          => (string) $summary['avatar_url'],
                'reputation_tier'       => is_string($summary['reputation_tier']) ? $summary['reputation_tier'] : 'neutral',
                'reputation_tier_label' => is_string($summary['reputation_tier_label'])
                    ? $summary['reputation_tier_label']
                    : ReputationTierMap::toReputationTierLabel('neutral'),
                // Nullable since the Rank redesign Phase 5 cutover —
                // New Members carry no rank chip on suggestion rows.
                'rank_label'          => is_string($summary['rank_label']) ? $summary['rank_label'] : null,
                'is_in_good_standing' => (bool) $summary['is_in_good_standing'],
                'suggestion_reason'   => $reason,
            ];
        }

        return $items;
    }

    /**
     * Who the viewer's followees watch, counted ONLY through followees who
     * show their watchlist. "Watched by N you watch" says something about
     * what those N watch, so a followee who hides that (`watching_hidden`)
     * is no part of it: not of the number, not of the faces, and nobody is
     * suggested, or moved up, because of them.
     *
     * bcc-core counts through exactly the ids it is given, so a followee
     * whose switch was not read here cannot slip in. One read of the
     * switches; if it fails, or the bcc-core on this server is too old to
     * take the list, there are no second-degree candidates at all rather
     * than unfiltered ones. The other sources go on.
     *
     * @param list<int> $following the followees considered, at most CANDIDATE_POOL_CAP
     * @return array<int, array{count: int, sample_ids: list<int>}>
     */
    private static function secondDegreeCandidates(int $viewerId, array $following): array
    {
        if ($following === [] || !self::coreCountsThroughAList()) {
            return [];
        }

        PrivacySettings::prime($following);
        $unread  = PrivacySettings::unreadReads();
        $showing = [];
        foreach ($following as $id) {
            if (!PrivacySettings::flag($id, 'watching_hidden')) {
                $showing[] = $id;
            }
            if (PrivacySettings::unreadReads() !== $unread) {
                return [];
            }
        }

        return $showing === [] ? [] : PeepSoFollowerRepository::getSecondDegreeCandidatesWithSamples(
            $viewerId,
            self::CANDIDATE_POOL_CAP,
            throughIds: $showing
        );
    }

    /**
     * Does the bcc-core on this server take the list? An older one would end
     * in a fatal "unknown named parameter".
     */
    private static function coreCountsThroughAList(): bool
    {
        $method = new \ReflectionMethod(PeepSoFollowerRepository::class, 'getSecondDegreeCandidatesWithSamples');
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->getName() === 'throughIds') {
                return true;
            }
        }

        return false;
    }

    /**
     * The pool ranked best-first (score desc, id asc for stability), cut to
     * the first $limit candidates the current viewer may see.
     *
     * §F-02: suggestions are DISCOVERY, so they apply the directory's rule
     * (ProfileAccess::filterVisible: the profile ladder, banned and
     * unvalidated accounts, blocks either way, and hide_from_search), not a
     * roster's. Before, a member with a private profile, or one hidden from
     * search, was suggested by handle, name and avatar. Filtered after
     * ranking and before the cut, so a hidden candidate never takes a slot.
     *
     * @param array<int, array{score: float, signals: array<string, array{contribution: float, label: string, sample_ids?: list<int>}>}> $pool
     * @return list<array{id: int, score: float, signals: array<string, array{contribution: float, label: string, sample_ids?: list<int>}>}>
     */
    private static function rankVisible(array $pool, int $limit): array
    {
        $scored = [];
        foreach ($pool as $cid => $entry) {
            $scored[] = ['id' => $cid, 'score' => $entry['score'], 'signals' => $entry['signals']];
        }
        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return $a['id'] <=> $b['id'];
            }
            return $b['score'] <=> $a['score'];
        });

        $byId = [];
        foreach ($scored as $row) {
            $byId[$row['id']] = $row;
        }
        $out = [];
        foreach (self::firstVisible(array_keys($byId), $limit) as $id) {
            $out[] = $byId[$id];
        }
        return $out;
    }

    /**
     * The first $want of $orderedIds the current viewer may see (§F-02,
     * ProfileAccess::filterVisible), in their order.
     *
     * Asked in chunks of FILTER_VISIBLE_MAX: the scored pool can be larger
     * than one filterVisible call judges (it REFUSES an oversized set, so
     * one call over the whole pool would answer nothing). The walk stops
     * once $want are found, so it is usually one query.
     *
     * @param list<int> $orderedIds
     * @return list<int>
     */
    private static function firstVisible(array $orderedIds, int $want): array
    {
        $out = [];
        if ($want <= 0) {
            return $out;
        }
        foreach (array_chunk($orderedIds, ProfileAccess::FILTER_VISIBLE_MAX) as $chunk) {
            foreach (ProfileAccess::filterVisible($chunk) as $id) {
                $out[] = $id;
                if (count($out) >= $want) {
                    return $out;
                }
            }
        }
        return $out;
    }

    /**
     * Handle + avatar for the mutual_follows reason's sample members, for
     * the ones the current viewer may see (§F-02, the same rule as the
     * candidates: ProfileAccess::filterVisible). Small: at most three per
     * row, so one visibility query, one avatar-cache lookup and one
     * cache_users() warm for the whole response, not N.
     *
     * @param list<int> $sampleUserIds
     * @return array<int, array{handle: string, avatar_url: string}>
     */
    private static function sampleAvatars(array $sampleUserIds): array
    {
        $ids = ProfileAccess::filterVisible($sampleUserIds);
        if ($ids === []) {
            return [];
        }

        cache_users($ids);
        $avatarUrlById = PeepSoMediaCache::avatarUrlBulk($ids);
        $out = [];
        foreach ($ids as $id) {
            $user = get_userdata($id);
            if ($user === false) {
                continue;
            }
            $out[$id] = [
                'handle'     => \BCC\Trust\Core\Support\PublicIdentity::handle($id, get_user_meta($id, 'bcc_handle', true)),
                'avatar_url' => $avatarUrlById[$id] ?? '',
            ];
        }
        return $out;
    }

    /**
     * Pick the single highest-contributing signal as the reason.
     * Ties broken by a deterministic code priority so the wire output
     * is stable across requests for the same inputs.
     *
     * @param array<string, array{contribution: float, label: string, sample_ids?: list<int>}> $signals
     * @return array{code: string, label: string, sample_user_ids?: list<int>}|null
     */
    private static function topReason(array $signals): ?array
    {
        if ($signals === []) {
            return null;
        }

        // Deterministic priority for equal contributions.
        $priority = [
            'follows_you'      => 5,
            'mutual_follows'   => 4,
            'co_hall'          => 2,
            'co_nft_community' => 1,
        ];

        $bestCode    = null;
        $bestContrib = -INF;
        $bestPrio    = -1;
        foreach ($signals as $code => $signal) {
            $contrib = $signal['contribution'];
            $prio    = $priority[$code] ?? 0;
            if ($contrib > $bestContrib || ($contrib === $bestContrib && $prio > $bestPrio)) {
                $bestContrib = $contrib;
                $bestPrio    = $prio;
                $bestCode    = $code;
            }
        }

        if ($bestCode === null) {
            return null;
        }
        $reason = ['code' => $bestCode, 'label' => $signals[$bestCode]['label']];
        $sampleIds = $signals[$bestCode]['sample_ids'] ?? [];
        if ($sampleIds !== []) {
            $reason['sample_user_ids'] = $sampleIds;
        }
        return $reason;
    }

    /**
     * Drop the candidates the viewer already follows — EXACTLY, whatever
     * the size of the viewer's follow graph.
     *
     * The exclusion set's "already following" list is getFollowing()
     * capped at CANDIDATE_POOL_CAP (200): a viewer following more than 200
     * members was suggested ones they already watch, with a "Watch" button
     * that answered `already_watching`. User decision 2026-11-12: there is
     * no cap on how many things a member watches, so this asks the
     * question the other way round — "which of THESE candidates does the
     * viewer follow" — bounded by the candidate list, not the follow graph
     * (WatchingRepository::findActiveFollowIdsForFollowees, chunked IN()).
     *
     * A failed read leaves the capped exclusion in force and logs: a
     * suggestion of someone already followed is a cosmetic miss the click
     * corrects (`already_watching`), not a reason to fail the sidebar.
     *
     * @param list<int> $candidateIds
     * @return list<int> the candidates the viewer does NOT follow, in order
     */
    private function dropAlreadyFollowing(int $viewerId, array $candidateIds): array
    {
        if ($viewerId <= 0 || $candidateIds === []) {
            return $candidateIds;
        }

        try {
            $followed = ($this->watchingRepository ??= new WatchingRepository())
                ->findActiveFollowIdsForFollowees($viewerId, $candidateIds);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] suggestions: exact follow check failed, capped exclusion only', [
                'viewer_id' => $viewerId,
                'error'     => $e->getMessage(),
            ]);
            return $candidateIds;
        }

        return array_values(array_filter(
            $candidateIds,
            static fn (int $id): bool => !isset($followed[$id])
        ));
    }

    /**
     * Build the exclusion lookup. SECURITY-SENSITIVE — every key in the
     * returned map MUST NOT appear in suggestions. Popularity/trust is
     * NEVER a ranking term, but reputation IS an exclusion (caution/risky
     * and active-suspended accounts are removed here).
     *
     * ⚠ F-454: NULL WHEN THE CAUTION LIST OR A BLOCK LIST COULD NOT BE READ,
     * and the caller then suggests no one, rather than suggesting without
     * them. The caution list comes from the EXCLUDING reader (its last-good list, up to
     * 24 h, else a throw), and the block lists from bcc-core's OrUnknown
     * readers.
     *
     * @param list<int> $following  viewer→candidate uf_follow=1 set
     * @return array<int, true>|null
     */
    private function buildExclusionSet(int $viewerId, array $following): ?array
    {
        $exclude = [$viewerId => true];

        // already-following
        foreach ($following as $fid) {
            $exclude[$fid] = true;
        }

        // caution / risky reputation tiers
        try {
            $cautioned = $this->reputationRepository->getCautionAndRiskyUserIdsForExclusion();
        } catch (\BCC\Trust\Core\Exceptions\RepositoryException $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] suggestions: caution/risky list unreadable; no suggestions', [
                'viewer_id' => $viewerId,
            ]);
            return null;
        }
        foreach ($cautioned as $uid) {
            $exclude[$uid] = true;
        }

        // active suspensions
        foreach ($this->suspensionRepository->getActiveSuspendedUserIds() as $uid) {
            $exclude[$uid] = true;
        }

        // blocks — BOTH directions
        $blocked  = PeepSoBlockRepository::getBlockedIdsOrUnknown($viewerId);
        $blockers = PeepSoBlockRepository::getBlockerIdsOrUnknown($viewerId);
        if ($blocked === null || $blockers === null) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] suggestions: block lists unreadable; no suggestions', [
                'viewer_id' => $viewerId,
            ]);
            return null;
        }
        foreach ([...$blocked, ...$blockers] as $uid) {
            $exclude[$uid] = true;
        }

        return $exclude;
    }

    /**
     * Privacy opt-out: a candidate who hid their watching graph must not
     * be suggested — surfacing someone who concealed their follow graph
     * is a leak. Read via the canonical PrivacySettings seam.
     */
    private function isPrivacyOptedOut(int $candidateId): bool
    {
        $profile = PrivacySettings::readProfile($candidateId);
        return ($profile['watching_hidden'] ?? false) === true;
    }

    /**
     * Cold-start top-up. Dominant case for an empty-graph viewer.
     *
     * REUSE: the same civic recent-operators source
     * FeedColdStartService draws on — UserSyncRepository::
     * getRecentlyActiveUserIds (recency, NOT ranked) plus a stable
     * per-(viewer,day) shuffle so the panel rotates daily without
     * accumulating gravity on the same accounts. We deliberately do NOT
     * invent a second recency query.
     *
     * Applies the SAME exclusion set and visibility rule (§F-02,
     * firstVisible) as the scored path and dedupes against already-chosen
     * ids. Visibility is judged before the cut, so a hidden member never
     * takes a slot.
     *
     * @param array<int, true> $exclude
     * @param array<int, true> $alreadyChosen
     * @return list<int>
     */
    private function coldStartTopUp(int $viewerId, array $exclude, array $alreadyChosen, int $need): array
    {
        if ($need <= 0) {
            return [];
        }

        $candidates = \BCC\Trust\Core\Repositories\UserSyncRepository::getRecentlyActiveUserIds(
            self::COLD_WINDOW_DAYS,
            self::COLD_CANDIDATES,
            $viewerId
        );
        if ($candidates === []) {
            return [];
        }

        $candidates = self::stableShuffle($candidates, $viewerId);

        // Prime meta before the per-candidate privacy read (same N+1 as
        // the main pool filter above); the switches need their own read.
        update_meta_cache('user', $candidates);
        PrivacySettings::prime($candidates);

        $eligible = [];
        foreach ($candidates as $cid) {
            if ($cid <= 0 || isset($exclude[$cid]) || isset($alreadyChosen[$cid])) {
                continue;
            }
            if ($this->isPrivacyOptedOut($cid)) {
                continue;
            }
            $eligible[]          = $cid;
            $alreadyChosen[$cid] = true;
        }
        return self::firstVisible($eligible, $need);
    }

    /**
     * Is this group a BCC Hall? Reads the `_bcc_group_kind='hall'`
     * post-meta marker (the canonical discriminator PeepSoGroupRepository
     * filters on) rather than parsing the title. Callers warm the
     * post-meta cache for the shared-group set first so this stays off
     * the N+1 path. Any other shared group (holder, delegator or
     * member-made) counts as `co_nft_community`.
     */
    private static function looksLikeHall(int $groupId): bool
    {
        return (string) get_post_meta($groupId, '_bcc_group_kind', true) === 'hall';
    }

    /**
     * Deterministic Fisher–Yates shuffle seeded by (viewerId, UTC date).
     * Identical idiom to FeedColdStartService::stableShuffle — daily
     * rotation, no reliance on process-global mt_srand state. Kept local
     * to this service (the cold-start service's copy is private); the two
     * are intentionally paired civic-rotation helpers, not a shared util.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private static function stableShuffle(array $ids, int $viewerId): array
    {
        $count = count($ids);
        if ($count <= 1) {
            return $ids;
        }

        $seedInput = $viewerId . '|' . gmdate('Y-m-d');

        $arr = $ids;
        for ($i = $count - 1; $i > 0; $i--) {
            $hash = hash('sha256', $seedInput . '|' . $i, true);
            /** @var array{1: int} $bytes */
            $bytes = unpack('N', substr($hash, 0, 4));
            $rand  = $bytes[1];
            $j     = $rand % ($i + 1);

            $tmp     = $arr[$i];
            $arr[$i] = $arr[$j];
            $arr[$j] = $tmp;
        }
        return array_values($arr);
    }
}
