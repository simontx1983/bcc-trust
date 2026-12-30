<?php
/**
 * Onboarding Endpoints — handles the post-signup wizard surface.
 *
 * Routes:
 *   - PATCH /me/handle              — change handle (§B6, 7-day cooldown)
 *   - GET   /onboarding/suggestions — admin-curated first-pull candidates (§B4)
 *   - POST  /me/onboarding/complete — flip wp_usermeta.bcc_onboarding_completed
 *   - GET   /me/onboarding/status   — fresh-read of the onboarding flag
 *                                     (used by the frontend's /onboarding
 *                                     gate to skip the wizard for already-
 *                                     onboarded users; cheap + always-fresh)
 *
 * All routes require authentication. Auth is checked inside each
 * handler so unauthenticated requests return the canonical
 * {error: {code, message, status}} envelope (per ApiResponse contract).
 *
 * Suggestions sourcing: PageDiscoveryService::query() ranks by trust
 * score (§F1 — same single-brain ranker that drives the Floor feed).
 * The endpoint requests four entries per type-bucket from
 * PageDiscoveryService, then re-hydrates each entry through
 * CardViewService::getCard() so the response matches the §L5
 * polymorphic card view-model exactly. No new ranking logic.
 *
 * The bucket→page_type mapping (validators, projects, creators) and the
 * card-kind it's rendered under is locked in this file's
 * `BUCKETS` constant. Add a new bucket here, not by inventing a
 * second mapping somewhere else.
 *
 * @package BCC\Trust\Core\REST
 * @since V1 (2026-04, Phase 2 onboarding)
 */

namespace BCC\Trust\Core\REST;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\PageCardPrefetcher;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class OnboardingEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    /** §B4 wizard step 2 — four cards per bucket × three buckets = 12 total. */
    private const SUGGESTIONS_LIMIT_PER_TYPE = 4;

    /** wp_usermeta keys for the onboarding-completion flag. */
    private const META_ONBOARDED      = 'bcc_onboarding_completed';
    private const META_ONBOARDED_AT   = 'bcc_onboarding_completed_at';

    /** wp_usermeta key for the user's chosen home chain (§B4 wizard step 1). */
    private const META_HOME_CHAIN     = 'bcc_home_chain';

    /**
     * Allowlist of home-chain identifiers accepted on POST /me/onboarding/complete.
     * Independent allowlist of home-chain slugs. The read side filters
     * Halls by the `_bcc_chain_tag` chain-id meta (ChainRepository), so
     * this list stands on its own. Values are lowercased and trimmed
     * before the allowlist check; stored verbatim.
     *
     * V1 wizard surfaces five (cosmos, osmosis, injective, ethereum, solana)
     * but the storage allowlist keeps the broader set so a settings-page
     * change can swap to polkadot/thorchain/near later without a backend
     * migration.
     *
     * @var list<string>
     */
    private const HOME_CHAINS = [
        'cosmos', 'osmosis', 'injective', 'ethereum', 'solana',
        'polkadot', 'thorchain', 'near',
    ];

    /**
     * Bucket layout for /onboarding/suggestions. Maps the response key
     * (the bucket name in `data.{bucket}`) to:
     *   - page_type — `_bcc_page_type` meta value used by
     *     PageDiscoveryService::query(['types' => …]) for filtering
     *   - card_kind — argument passed to CardViewService::getCard so
     *     the returned view-model carries the right `card_kind` field
     *
     * @var array<string, array{page_type: string, card_kind: string}>
     */
    private const BUCKETS = [
        'validators' => ['page_type' => 'validator', 'card_kind' => 'validator'],
        'projects'   => ['page_type' => 'builder',   'card_kind' => 'project'],
        'creators'   => ['page_type' => 'nft',       'card_kind' => 'creator'],
    ];

    /**
     * F-439: the only bucket `?chain=` can re-rank. A validator page carries
     * its chain (`_bcc_onchain_validator_id` → the validator's chain), which
     * PageDiscoveryService's `chain_slug` filter joins through. Builder pages
     * carry no chain at all, and an NFT creator's chain is only reachable
     * through collection claims, so neither is biased: claiming they were
     * would be false.
     */
    private const CHAIN_BIASED_BUCKET = 'validators';

    public static function register(): void
    {
        $instance = new self();

        // PATCH /me/handle — also accept POST/PUT via WP_REST_Server::EDITABLE.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/handle',
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [$instance, 'updateHandle'],
                'permission_callback' => '__return_true',
                'args' => [
                    'handle' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/onboarding/suggestions',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'suggestions'],
                'permission_callback' => '__return_true',
                'args' => [
                    // F-439: optional home-chain bias for the validators bucket.
                    'chain' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/onboarding/complete',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'completeOnboarding'],
                'permission_callback' => '__return_true',
                'args' => [
                    'home_chain' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/onboarding/status',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'onboardingStatus'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    public function updateHandle(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $userId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        // §M suspension gate (F-109): a suspended account must not rename
        // itself, which would sidestep reports and mentions keyed on the handle.
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403);
        }

        $handleService = Plugin::instance()->handleService();

        $handle  = strtolower(trim((string) $request->get_param('handle')));
        $current = $handleService->getHandle($userId);

        // No-op rename short-circuits, cooldown or not: resubmitting your
        // CURRENT handle changes nothing, arms nothing and says nothing about
        // any other handle, so it is the documented 200 even inside the
        // 7-day window (it used to answer 429, F-294).
        if ($current !== '' && $current === $handle) {
            $resp = ApiResponse::ok([
                'handle'         => $handle,
                'next_change_at' => null,
            ]);
            $resp->header('Cache-Control', 'no-store');
            return $resp;
        }

        // Cooldown check FIRST so a user mashing the rename button
        // can't probe handle availability via 422 responses while
        // they're locked out anyway.
        $expiresAt = $handleService->cooldownExpiresAt($userId);
        if ($expiresAt !== null) {
            // `next_change_at` (F-333): the client error object does not
            // surface headers, so the date rides in the body too.
            $resp = ApiResponse::error(
                'bcc_rate_limited',
                'Handle can only be changed once every 7 days.',
                429,
                ['next_change_at' => $handleService->nextChangeAt($userId)]
            );
            $resp->header('Retry-After', (string) max(0, $expiresAt - time()));
            return $resp;
        }

        $err = $handleService->validate($handle);
        if ($err !== null) {
            return ApiResponse::error($err, self::handleErrorMessage($err), 422);
        }
        if (!$handleService->isAvailable($handle, $userId)) {
            return ApiResponse::error('bcc_conflict', 'That handle is already taken.', 409);
        }

        // A handle CHANGE is rarer and costlier: its own per-account hourly
        // cap (F-134), charged only here — after suspension, cooldown,
        // validation, availability and the no-op check — so attempts on taken
        // or invalid names don't burn it.
        if (!\BCC\Core\Security\Throttle::allow('me_handle', \BCC\Trust\Core\REST\Auth\AuthSupport::HANDLE_CHANGE_RATE_LIMIT, 3600, 'me_handle:' . $userId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many handle changes. Try again later.', 429);
        }

        // F-280: the outgoing handle becomes this member's RETIRED handle,
        // written BEFORE the new one (the order rotate-login-handles.php
        // uses), so there is no moment when it is neither held nor
        // reserved. Old /u/<old> links and @old mentions then keep
        // resolving to this member (UserSlugResolver), and nobody else can
        // take the handle. Not written twice: renaming back and forth must
        // not pile up rows. If the write fails the rename does not happen,
        // or the old handle would be up for grabs with links still on it.
        if ($current !== '') {
            /** @var list<string> $retired */
            $retired = (array) get_user_meta($userId, HandleService::META_HANDLE_RETIRED, false);
            if (!in_array($current, $retired, true)
                && add_user_meta($userId, HandleService::META_HANDLE_RETIRED, $current, false) === false
            ) {
                return ApiResponse::error('bcc_internal_error', 'Could not change your handle. Please try again.', 500);
            }
        }

        $now = time();
        update_user_meta($userId, HandleService::META_HANDLE, $handle);
        update_user_meta($userId, HandleService::META_HANDLE_LAST_CHANGED, $now);

        // Reclaiming one of this member's OWN retired handles
        // (HandleService::isAvailable allows it): it is current again, so
        // drop the retired row, AFTER the write, so links never stop
        // resolving. A no-op when $handle was never retired.
        delete_user_meta($userId, HandleService::META_HANDLE_RETIRED, $handle);

        self::moveNameWithHandle($userId, $current, $handle);

        Logger::audit('handle_changed', [
            'user_id'        => $userId,
            'previous'       => $current,
            'handle'         => $handle,
        ]);

        do_action('bcc_handle_changed', $userId, $current, $handle);

        $nextChangeAt = $now + HandleService::COOLDOWN_SECONDS;

        $resp = ApiResponse::ok([
            'handle'         => $handle,
            'next_change_at' => gmdate('Y-m-d\TH:i:s\Z', $nextChangeAt),
        ]);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    /**
     * A display name left empty at sign-up is stored as the handle, so it
     * follows the handle. A name the member chose stays as it is. The row is
     * read fresh, because the stored name decides here.
     *
     * The handle is already changed here, so a failed write is logged and
     * does not fail the request; the member can set the name in Settings.
     */
    private static function moveNameWithHandle(int $userId, string $previous, string $handle): void
    {
        wp_cache_delete($userId, 'users');
        $user = get_userdata($userId);
        if ($user === false || strcasecmp(trim((string) $user->display_name), $previous) !== 0) {
            return;
        }

        $result = wp_update_user(['ID' => $userId, 'display_name' => $handle]);
        if (is_wp_error($result)) {
            Logger::error('[bcc-trust] display name did not follow the handle', [
                'user_id' => $userId,
                'error'   => $result->get_error_code(),
            ]);
        }
    }

    public function suggestions(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // F-439: optional `?chain=` (a home-chain slug, the same allowlist
        // as POST /me/onboarding/complete). Unknown → 400, never a silent
        // unbiased answer to a typo.
        $chain    = null;
        $chainRaw = $request->get_param('chain');
        if (is_string($chainRaw) && trim($chainRaw) !== '') {
            $candidate = strtolower(trim($chainRaw));
            if (!in_array($candidate, self::HOME_CHAINS, true)) {
                return ApiResponse::error('bcc_invalid_request', 'chain must be a known home chain.', 400);
            }
            $chain = $candidate;
        }

        $cardSvc   = Plugin::instance()->cardViewService();
        $discovery = Plugin::instance()->pageDiscoveryService();

        $out = [
            'validators' => [],
            'projects'   => [],
            'creators'   => [],
        ];

        // Two passes: collect every bucket's page ids first, then prime
        // ONE PageCardPrefetcher bundle across all candidates so the
        // per-card hydration below doesn't N+1 (all three buckets are
        // page kinds — the bundle groups by target_kind internally).
        //
        // F-439: with `?chain=`, the biased bucket's candidates are that
        // chain's pages first, then its plain ranking. The plain query is
        // the very one the unbiased path runs (same args, same cache key).
        $bucketPageIds = [];
        $chainPageIds  = [];
        foreach (self::BUCKETS as $bucket => $spec) {
            $bucketPageIds[$bucket] = self::suggestionPageIds(
                $discovery->query(self::suggestionQuery($spec['page_type'], self::SUGGESTIONS_LIMIT_PER_TYPE))
            );
            if ($chain !== null && $bucket === self::CHAIN_BIASED_BUCKET) {
                $chainPageIds           = self::chainFirstPageIds($discovery, $spec['page_type'], $chain);
                $bucketPageIds[$bucket] = array_merge($chainPageIds, $bucketPageIds[$bucket]);
            }
        }

        // Decided from the cards actually built, not from the ids asked
        // for: a page can build no card for this viewer.
        $biasApplied = false;
        $fromChain   = array_flip($chainPageIds);
        $allPageIds  = array_values(array_unique(array_merge(...array_values($bucketPageIds))));
        if ($allPageIds !== []) {
            $prefetched = PageCardPrefetcher::primeFor($allPageIds, $userId);
            foreach (self::BUCKETS as $bucket => $spec) {
                // In order, skipping repeats and pages that build no card,
                // until the bucket is full. Chain pages come first, so a
                // biased bucket holds every chain card that was built and
                // then the plain cards, and is never smaller than the plain
                // bucket alone.
                $seen = [];
                foreach ($bucketPageIds[$bucket] as $pageId) {
                    if (count($out[$bucket]) >= self::SUGGESTIONS_LIMIT_PER_TYPE) {
                        break;
                    }
                    if (isset($seen[$pageId])) {
                        continue;
                    }
                    $seen[$pageId] = true;
                    $card = $cardSvc->getPageCardForList($spec['card_kind'], $pageId, $userId, $prefetched);
                    if ($card === null) {
                        continue;
                    }
                    $out[$bucket][] = $card;
                    if ($bucket === self::CHAIN_BIASED_BUCKET && isset($fromChain[$pageId])) {
                        $biasApplied = true;
                    }
                }
            }
        }

        // F-439: what the bias actually did, so the wizard can say so.
        // null without `?chain=`. With one, `applied_to` names the buckets the
        // chain really re-ranked: empty when discovery could not filter by
        // chain (legacy fallback) or no card from that chain made the cut.
        $out['bias'] = $chain === null ? null : [
            'chain'      => $chain,
            'applied_to' => $biasApplied ? [self::CHAIN_BIASED_BUCKET] : [],
        ];

        $resp = ApiResponse::ok($out);
        // Suggestions are per-user (viewer state baked into card permissions)
        // but stable enough for short browser caching during the wizard.
        // `?chain=` is part of the URL, so each chain caches separately.
        $resp->header('Cache-Control', 'private, max-age=60');
        // `private` is per cache, not per sign-in: a browser that signs out and
        // in as someone else would reuse this member's stored response for the
        // TTL. Vary keys the stored copy on the credential.
        $resp->header('Vary', 'Authorization, Cookie');
        return $resp;
    }

    /**
     * F-439: `$chain`'s pages of a type, by the same trust ranking, up to
     * the bucket size. Empty when discovery could not filter by chain: its
     * legacy fallback ignores chain_slug, so those rows are the plain
     * ranking, and counting them as "chain first" would lie.
     *
     * @return list<int>
     */
    private static function chainFirstPageIds(
        \BCC\Trust\Core\Services\PageDiscoveryService $discovery,
        string $pageType,
        string $chain
    ): array {
        $result = $discovery->query(
            self::suggestionQuery($pageType, self::SUGGESTIONS_LIMIT_PER_TYPE) + ['chain_slug' => $chain]
        );
        return ($result['chain_applied'] ?? false) === true ? self::suggestionPageIds($result) : [];
    }

    /**
     * The discovery query every bucket uses (§F1 trust ranker).
     *
     * @return array<string, mixed>
     */
    private static function suggestionQuery(string $pageType, int $limit): array
    {
        return [
            'types'         => [$pageType],
            'sort'          => 'trust',
            'verified_only' => false,
            'limit'         => $limit,
            'page'          => 1,
        ];
    }

    /**
     * Positive page ids from a PageDiscoveryService::query() result.
     *
     * @param array<string, mixed> $result
     * @return list<int>
     */
    private static function suggestionPageIds(array $result): array
    {
        $ids   = [];
        $items = is_array($result['results'] ?? null) ? $result['results'] : [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $pageId = (int) ($item['page_id'] ?? 0);
            if ($pageId > 0) {
                $ids[] = $pageId;
            }
        }
        return $ids;
    }

    public function onboardingStatus(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        $onboarded = (string) get_user_meta($userId, self::META_ONBOARDED, true) === '1';

        $resp = ApiResponse::ok([
            'onboarded' => $onboarded,
        ]);
        // No-store: cheap to recompute, and the frontend's /onboarding
        // gate depends on a current value (stale would mean returning
        // users see the wizard one extra time after completing).
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    public function completeOnboarding(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $userId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        // Optional home-chain pick from wizard step 1. Skipping that step
        // sends no field; we treat null + empty string identically.
        $homeChainRaw = $request->get_param('home_chain');
        $homeChain    = null;
        if (is_string($homeChainRaw) && $homeChainRaw !== '') {
            $candidate = strtolower(trim($homeChainRaw));
            if (!in_array($candidate, self::HOME_CHAINS, true)) {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    'Unknown home chain.',
                    422
                );
            }
            $homeChain = $candidate;
        }

        $alreadyCompleted = (string) get_user_meta($userId, self::META_ONBOARDED, true) === '1';

        update_user_meta($userId, self::META_ONBOARDED, '1');
        if (!$alreadyCompleted) {
            update_user_meta($userId, self::META_ONBOARDED_AT, time());
        }
        if ($homeChain !== null) {
            // Persist on every completion call that carries one — the user
            // re-running the wizard is rare, but if they do, last-write-wins.
            update_user_meta($userId, self::META_HOME_CHAIN, $homeChain);
        }

        // Idempotent fire — subscribers (rank service, notification
        // dispatcher, etc.) MUST treat repeat events as no-ops. The
        // first-time gate above prevents duplicate `_at` timestamps but
        // we still emit the event so a subscriber recovering from a
        // failed first run can replay against `bcc_onboarding_completed`
        // without depending on the timestamp.
        do_action('bcc_onboarding_completed', $userId);

        if (!$alreadyCompleted) {
            Logger::audit('onboarding_completed', [
                'user_id'    => $userId,
                'home_chain' => $homeChain,
            ]);
        }

        // §A2 — surface the user's current member state so the wizard
        // can render honestly. Since the Rank redesign Phase 5 cutover
        // a just-onboarded user is a New Member (no rank_state row):
        // member_state='new_member', rank_label=null. That is CORRECT
        // and expected by the new contract — Apprentice is earned via
        // the §5.2 readiness path, never granted by finishing a wizard.
        $state = Plugin::instance()->rankStateService()->memberState($userId);

        $resp = ApiResponse::ok([
            'completed'    => true,
            'home_chain'   => $homeChain,
            'member_state' => $state['member_state'],
            'rank_label'   => $state['rank_label'],
        ]);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    private static function handleErrorMessage(string $code): string
    {
        return match ($code) {
            HandleService::ERR_RESERVED => 'That handle is reserved.',
            default                     => 'Handle must be 3–20 chars, lowercase letters, digits, or hyphens, '
                                            . 'with no leading, trailing, or consecutive hyphens.',
        };
    }
}
