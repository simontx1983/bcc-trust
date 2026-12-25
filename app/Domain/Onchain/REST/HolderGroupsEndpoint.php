<?php
/**
 * HolderGroupsEndpoint — handles /bcc/v1/me/holder-groups.
 *
 * Five routes:
 *
 *   GET   /me/holder-groups               — joined + eligible_to_join + opted_out
 *   POST  /me/holder-groups/{id}/join     — explicit user-initiated join
 *   POST  /me/holder-groups/{id}/leave    — explicit leave (records opt-out)
 *   GET   /me/holder-groups/preferences   — read auto_join flag
 *   PATCH /me/holder-groups/preferences   — toggle auto_join (default off)
 *
 * Auth: required (self-only — every route is `me/...`).
 *
 * The GET response is the suggest-don't-auto-join surface. Three
 * buckets so the frontend can render "Your communities" + "You qualify
 * for these" + "Left previously" tabs without client-side filtering.
 *
 * Each item carries an `activity` block (heat / posts_last_7d /
 * last_activity_at) so the frontend can render heat indicators and
 * filter out ghost-town suggestions before the user clicks in. Heat
 * thresholds are server-tunable via the `bcc_group_heat_thresholds`
 * filter — see GroupActivityHeatService.
 *
 * @package BCC\Trust\Onchain\REST
 * @since V2 (NFT-gated holder groups)
 */

declare(strict_types=1);

namespace BCC\Trust\Onchain\REST;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Onchain\OnchainPlugin;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\ValueObjects\GroupVerification;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Services\GateIdentityResolver;
use BCC\Trust\Onchain\Services\HoldingsService;
use BCC\Trust\Onchain\ValueObjects\GatedGroupConfig;
use BCC\Trust\Onchain\ValueObjects\JoinResult;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class HolderGroupsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    /**
     * `opted_out[].opt_out_kind` wire values (F-158, contract v1.8X). Shared
     * with ValidatorGroupsEndpoint so the two listings cannot drift.
     *   left    — the member left (voluntary, TTL'd); an explicit Join
     *             overrides it, so the client may offer Join.
     *   removed — a moderator eviction (permanent); Join is refused.
     */
    public const OPT_OUT_KIND_LEFT    = 'left';
    public const OPT_OUT_KIND_REMOVED = 'removed';

    /** The row limit of one CollectionRepository::findManyByIds() read. */
    private const COLLECTION_READ_CHUNK = 200;

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/holder-groups',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'getList'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/holder-groups/(?P<id>\d+)/join',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'postJoin'],
                'permission_callback' => '__return_true',
                'args' => [
                    'id' => ['required' => true, 'sanitize_callback' => 'absint'],
                ],
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/holder-groups/(?P<id>\d+)/leave',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'postLeave'],
                'permission_callback' => '__return_true',
                'args' => [
                    'id' => ['required' => true, 'sanitize_callback' => 'absint'],
                ],
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/holder-groups/preferences',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$instance, 'getPreferences'],
                    'permission_callback' => '__return_true',
                ],
                [
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => [$instance, 'patchPreferences'],
                    'permission_callback' => '__return_true',
                ],
            ]
        );
    }

    // ──────────────────────────────────────────────────────────────────
    // GET /me/holder-groups
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function getList(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-viewer throttle: this read fans out to per-config chain
        // lookups plus a batched holdings RPC (HoldingsService::ownsAnyMany),
        // so a hostile refresh loop must not get to hammer the provider
        // path. Same posture and bucket as CollectionStancesEndpoint::getPanel.
        if (!\BCC\Core\Security\Throttle::allow('holder_groups_list:' . $userId, 20, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $configs = GatedGroupRepository::listAllGatedGroupConfigs();
        if ($configs === []) {
            $response = ApiResponse::ok([
                'joined'           => [],
                'eligible_to_join' => [],
                'opted_out'        => [],
            ]);
            $response->header('Cache-Control', 'private, no-store');
            return $response;
        }

        $groupIds = array_map(
            static fn(GatedGroupConfig $c): int => $c->groupId,
            $configs
        );
        $collectionIds = array_values(array_unique(array_filter(array_map(
            static fn(GatedGroupConfig $c): ?int => $c->collectionId,
            $configs
        ))));

        $displays    = PeepSoGroupRepository::findManyByIds($groupIds);
        $memberships = PeepSoGroupRepository::findUserMemberships($userId, $groupIds);
        $collections = self::collectionRows($collectionIds);
        $activity    = Plugin::instance()->groupActivityHeatService()->forGroups($groupIds);

        // PR 5b: resolve each gate's identity from its linked collection
        // row (read above, once for the whole list), then run the batched
        // holdings query on the CANONICAL identifiers. A gate whose identity is unresolved contributes no
        // pair, so no provider is asked about it.
        //
        // Note the asymmetry, which is deliberate: an unresolved group is
        // still listed under `joined`/`opted_out` (those are membership
        // facts, true regardless of whether the gate can be evaluated) but
        // can never appear under `eligible_to_join`, because we have no
        // basis to claim the viewer qualifies.
        //
        // PR 7.14: only groups that can land in `eligible_to_join` are asked
        // about. A joined or opted-out group's balance was never read below,
        // yet each one used to cost a provider walk per wallet. The listing
        // budget bounds what is left; a group it cannot reach is simply not
        // suggested this poll.
        $gateService = OnchainPlugin::instance()->nftGroupGateService();
        // F-271: a banned group is shown as removed, never offered as Join.
        $banned = $gateService->bannedGroupIdSet($userId, $groupIds);

        $balanceKeyByGroup = [];
        $pairs             = [];
        foreach ($configs as $cfg) {
            if (isset($memberships[$cfg->groupId])
                || isset($banned[$cfg->groupId])
                || $gateService->isOptOutActive($userId, $cfg->groupId)
            ) {
                continue;
            }
            $identity = GateIdentityResolver::resolveFromRows($cfg, $collections);
            if (!$identity->isResolved()) {
                continue;
            }
            $slug      = $identity->chainSlug();
            $canonical = $identity->canonical();
            $balanceKeyByGroup[$cfg->groupId] = $slug . ':' . $canonical;
            $pairs[] = [$slug, $canonical, $cfg->minBalance];
        }
        $balances = $pairs === []
            ? []
            : HoldingsService::ownsAnyMany(
                $userId,
                $pairs,
                HoldingsService::verificationBudget(HoldingsService::SURFACE_LISTING)
            );

        $joined    = [];
        $eligible  = [];
        $optedOut  = [];

        foreach ($configs as $cfg) {
            $display    = $displays[$cfg->groupId] ?? null;
            $collection = $cfg->collectionId !== null ? ($collections[$cfg->collectionId] ?? null) : null;
            $activityBlock = $activity[$cfg->groupId] ?? [
                'posts_last_7d'    => 0,
                'last_activity_at' => null,
                'heat'             => 'cold',
                'heat_label'       => 'Quiet',
            ];
            $item = $this->composeItem($cfg, $display, $collection, $activityBlock);

            if (isset($memberships[$cfg->groupId])) {
                $joined[] = $item;
                continue;
            }

            if (isset($banned[$cfg->groupId])) {
                // A PeepSo ban: a moderator removal, Join is refused.
                $item['opt_out_kind'] = self::OPT_OUT_KIND_REMOVED;
                $optedOut[] = $item;
                continue;
            }

            if ($gateService->isOptOutActive($userId, $cfg->groupId)) {
                // F-158: which KIND of opt-out, so the client offers Join
                // only where it can succeed. "left" = the member left
                // (voluntary; an explicit Join overrides it). "removed" = a
                // moderator eviction (permanent; Join is refused).
                $item['opt_out_kind'] = $gateService->isPermanentOptOut($userId, $cfg->groupId)
                    ? self::OPT_OUT_KIND_REMOVED
                    : self::OPT_OUT_KIND_LEFT;
                $optedOut[] = $item;
                continue;
            }

            $balKey = $balanceKeyByGroup[$cfg->groupId] ?? null;
            if ($balKey === null) {
                // Unresolved gate identity — never suggested as eligible.
                continue;
            }
            // null = UNKNOWN (provider outage). Do NOT surface an
            // unverifiable group as "eligible to join" — a false-positive
            // suggestion that 503s on the actual join attempt is worse than
            // silently omitting it this poll. The user simply doesn't see
            // the suggestion until verification succeeds (next request, once
            // the holdings cache warms or the provider recovers).
            //
            // array_key_exists (NOT `?? 0`): a present null is UNKNOWN and
            // `??` would collapse it to a false real-0.
            $balance = array_key_exists($balKey, $balances) ? $balances[$balKey] : 0;
            if ($balance !== null && $balance >= $cfg->minBalance) {
                $eligible[] = $item;
            }
        }

        $response = ApiResponse::ok([
            'joined'           => $joined,
            'eligible_to_join' => $eligible,
            'opted_out'        => $optedOut,
        ]);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    /**
     * The linked collection rows of the whole list, keyed by collection id.
     * Read in chunks, because findManyByIds() returns at most 200 rows and the
     * list can be longer.
     *
     * @param list<int> $collectionIds
     * @return array<int, object{
     *     id: string,
     *     chain_id: string,
     *     contract_address: string,
     *     canonical_identifier: string|null,
     *     collection_name: string|null,
     *     image_url: string|null,
     *     chain_slug: string,
     *     chain_type: string
     * }>
     */
    private static function collectionRows(array $collectionIds): array
    {
        $rows = [];
        foreach (array_chunk($collectionIds, self::COLLECTION_READ_CHUNK) as $chunk) {
            $rows += CollectionRepository::findManyByIds($chunk);
        }

        return $rows;
    }

    // ──────────────────────────────────────────────────────────────────
    // POST /me/holder-groups/{id}/join
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function postJoin(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Rate-limit FIRST (throttle-before-credentials rule): the cheap
        // fail-closed counter must reject floods before the suspension
        // gate's permission read runs, or an authed flood pays a DB-backed
        // suspension lookup per request. The gate service already does
        // eligibility / opt-out / chain / balance checks, but each call
        // touches the holdings RPC — so unbounded retry by a buggy client
        // amplifies upstream load. Per-user bucket prevents one viewer from
        // flooding without affecting others.
        if (!\BCC\Core\Security\Throttle::allow('holder_group_join:' . $userId, 10, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        // Suspended accounts must not walk back into a community — holding
        // the NFT is the eligibility gate, not an override of moderation.
        // The join lands members via the trusted PeepSoGroupWriter door
        // (bypassing PeepSo's own UI approval), so the suspension gate has
        // to be enforced HERE — NftGroupGateService checks opt-out and
        // holdings, never suspension. Admin bypass off: a suspended account
        // is blocked regardless of role. Parity with
        // MyGroupsEndpoint::postJoin [audit M — group-rejoin].
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403);
        }

        $groupId = (int) $request->get_param('id');
        $result  = OnchainPlugin::instance()->nftGroupGateService()->joinIfEligible($userId, $groupId);

        if ($result->success) {
            // §CRIT-05 accountability surface — holder-group joins are the
            // primary trusted-backend door (PeepSoGroupWriter::join bypasses
            // PeepSo's UI approval check). Audit only on an actual state
            // transition (CODE_OK): joinIfEligible returns success=true with
            // CODE_ALREADY_MEMBER for no-op re-join attempts (no PeepSo
            // write happened), and we don't want those inflating the audit
            // trail. The 200 OK response shape is unchanged either way so
            // the SPA can still surface "you're in this community" without
            // distinguishing first-join from re-join.
            if ($result->code === JoinResult::CODE_OK) {
                AuditLogger::log('holder_group_join', $groupId, [
                    'code' => $result->code,
                    'via'  => 'explicit',
                ], 'group', $userId);
            }

            return ApiResponse::ok([
                'joined'   => true,
                'group_id' => $groupId,
                'code'     => $result->code,
            ]);
        }

        return $this->translateFailure($result, $groupId);
    }

    // ──────────────────────────────────────────────────────────────────
    // POST /me/holder-groups/{id}/leave
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function postLeave(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        if (!\BCC\Core\Security\Throttle::allow('holder_group_leave:' . $userId, 10, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $groupId = (int) $request->get_param('id');
        $config  = GatedGroupRepository::getGateConfig($groupId);
        if ($config === null) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Not a holder group.',
                400
            );
        }

        // Owner → 403, failed read → 503, read BEFORE the write
        // (GroupLeaveGuard); a non-owner's false is never "you are the owner".
        [$refusal, $status] = \BCC\Trust\Core\Support\GroupLeaveGuard::precheck($userId, $groupId);
        if ($refusal !== null) {
            return $refusal;
        }

        // F-267: only a real member's Leave records an opt-out. A
        // moderator-removed (or banned) user has no active row; their Leave
        // used to write a voluntary opt-out over the permanent one, and an
        // explicit Join overrides a voluntary opt-out. Same guard as the
        // delegator leave; recordOptOut() also never downgrades a permanent
        // opt-out. Derived from the guard's fail-closed read (one read).
        $wasMember = self::isActiveMemberStatus($status);

        if (!\BCC\Core\PeepSo\PeepSoGroupWriter::leave($userId, $groupId)) {
            return \BCC\Trust\Core\Support\GroupLeaveGuard::unavailable();
        }

        if ($wasMember) {
            OnchainPlugin::instance()->nftGroupGateService()->recordOptOut($userId, $groupId);

            // §CRIT-05 — mirror of holder_group_join; records the 90-day opt-out
            // that prevents the reconcile sweep from re-adding the user.
            AuditLogger::log('holder_group_leave', $groupId, [], 'group', $userId);
        }

        return ApiResponse::ok([
            'left'     => true,
            'group_id' => $groupId,
        ]);
    }

    // ──────────────────────────────────────────────────────────────────
    // GET / PATCH /me/holder-groups/preferences
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function getPreferences(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        $response = ApiResponse::ok([
            'auto_join' => OnchainPlugin::instance()->nftGroupGateService()->autoJoinEnabled($userId),
        ]);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function patchPreferences(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // PATCH preferences can trigger reconcileForUser which fires N
        // PeepSoGroupWriter::join calls — flooding this endpoint amplifies
        // RPC + audit-log writes. Higher bucket than join/leave since the
        // toggle itself is cheap; the cost is in the optional reconcile.
        if (!\BCC\Core\Security\Throttle::allow('holder_group_prefs:' . $userId, 20, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $autoJoinRaw = $request->get_param('auto_join');
        if ($autoJoinRaw === null) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'No preference fields provided. Pass `auto_join`.',
                422
            );
        }

        $service = OnchainPlugin::instance()->nftGroupGateService();
        $enabled = filter_var($autoJoinRaw, FILTER_VALIDATE_BOOLEAN);
        $service->setAutoJoinEnabled($userId, $enabled);

        // If the user just turned auto-join ON, reconcile right now so
        // they don't have to wait for the next cron sweep — joining
        // their eligible groups immediately is what they asked for.
        $reconciled = ['joined' => 0, 'skipped' => 0];
        if ($enabled) {
            $reconciled = $service->reconcileForUser($userId);

            // Audit the user-triggered reconcile only when it actually joined
            // groups — toggling the flag with zero eligible groups is not a
            // mutation worth a log line. The cron sweep that performs the
            // same operation is intentionally NOT audited here because it is
            // a server-side reconciliation, not a Next.js mutation.
            if ($reconciled['joined'] > 0) {
                AuditLogger::log('holder_group_auto_reconciled', $userId, [
                    'joined'  => $reconciled['joined'],
                    'skipped' => $reconciled['skipped'],
                ], 'user', $userId);
            }
        }

        $response = ApiResponse::ok([
            'auto_join'  => $enabled,
            'reconciled' => $reconciled,
        ]);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    // ──────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param object{id: numeric-string, post_name: string, post_title: string, post_content: string, member_count: numeric-string}|null $display
     * @param object{id: string, chain_id: string, contract_address: string, collection_name: string|null, image_url: string|null, chain_slug: string, chain_type: string}|null $collection
     * @param array{posts_last_7d: int|null, active_members_7d?: int|null, last_activity_at: string|null, heat: string|null, heat_label: string|null} $activity
     * @return array<string, mixed>
     */
    private function composeItem(
        GatedGroupConfig $cfg,
        ?object $display,
        ?object $collection,
        array $activity
    ): array {
        // F-187: IPFS cover on the configured gateway + ipfs.io fallback.
        $image = \BCC\Trust\Onchain\ValueObjects\IpfsImageUrl::present($collection !== null ? $collection->image_url : null);

        return [
            'group_id'     => $cfg->groupId,
            'slug'         => $display !== null ? (string) $display->post_name : '',
            'name'         => $display !== null ? (string) $display->post_title : '',
            'member_count' => $display !== null ? (int) $display->member_count : 0,
            'collection'   => [
                'chain'     => $collection !== null ? (string) $collection->chain_slug : null,
                'contract'  => $cfg->contractAddress,
                'name'      => $collection !== null ? $collection->collection_name : null,
                'image_url'          => $image['url'],
                'image_fallback_url' => $image['fallback_url'],
            ],
            'verification' => GroupVerification::onChain()->toApiResponse(),
            'activity'     => $activity,
        ];
    }

    /**
     * An ACTIVE membership status (PeepSo `member%`: member, manager,
     * moderator, owner, readonly). pending_*, banned and block_invites are
     * not membership, and neither is no row (null). Shared with the
     * delegator leave.
     */
    public static function isActiveMemberStatus(?string $status): bool
    {
        return $status !== null && str_starts_with($status, 'member');
    }

    private function translateFailure(JoinResult $result, int $groupId): WP_REST_Response
    {
        switch ($result->code) {
            case JoinResult::CODE_NOT_A_HOLDER_GROUP:
                return ApiResponse::error(
                    'bcc_invalid_request',
                    'Not a holder group.',
                    400
                );

            case JoinResult::CODE_OPT_OUT_ACTIVE:
                // Since F-158 this is ONLY a moderator eviction (a voluntary
                // leave no longer blocks an explicit Join), so the copy says
                // so. The old "try again later or rejoin from the discovery
                // page" pointed at the very gate that was refusing.
                // `reason_code` as the delegator join sends it
                // (ValidatorGroupsEndpoint::translateFailure; F-506, private
                // tracker): the frontend may not render the message, so the
                // two 403s were indistinguishable without it. A ban maps here
                // too (NftGroupGateService::joinIfEligible).
                return ApiResponse::error(
                    'bcc_permission_denied',
                    'A moderator removed you from this community, so you cannot rejoin it.',
                    403,
                    ['reason_code' => 'opt_out_active']
                );

            case JoinResult::CODE_NOT_ELIGIBLE:
                // The requirement is sent as data too (F-669, private
                // tracker), so the frontend can word it without reading
                // `error.message`. One read feeds both.
                $minBalance     = max(1, $result->minBalance ?? 1);
                $collectionName = $this->gateCollectionName($groupId);
                return ApiResponse::error(
                    'bcc_permission_denied',
                    $this->buildNotEligibleHint($collectionName, $minBalance),
                    403,
                    [
                        'reason_code'     => 'not_eligible',
                        'min_balance'     => $minBalance,
                        'collection_name' => $collectionName,
                    ]
                );

            case JoinResult::CODE_CHAIN_UNSUPPORTED:
                return ApiResponse::error(
                    'bcc_internal_error',
                    'This community is on an unsupported chain right now. Please try again later.',
                    503
                );

            case JoinResult::CODE_VERIFY_UNAVAILABLE:
                // Provider couldn't verify ownership (timeout / 429 /
                // breaker-open). NOT a "you don't qualify" — a transient
                // "we couldn't check." 503 + retry framing so the client
                // re-attempts rather than telling the user they failed the
                // gate. Fail-closed: we did NOT join them.
                return ApiResponse::error(
                    'bcc_upstream_unavailable',
                    'We could not verify your NFT ownership right now. Please try again in a moment.',
                    503
                );

            case JoinResult::CODE_IDENTITY_UNRESOLVED:
                // PR 5b. The community's collection identity could not be
                // resolved, so NO provider was asked. Deliberately NOT
                // `bcc_upstream_unavailable`: §1.4.2 classes that as
                // Transient/"retry with backoff", and retrying cannot fix a
                // misconfigured gate — only an operator repair can. It is
                // also not `bcc_internal_error`, for the same retry reason
                // and because `chain_unsupported` already emits that code
                // here, which would make the two indistinguishable on the
                // one field §1.4.1 says clients MUST branch on.
                //
                // `bcc_gate_not_configured` joins the existing Configuration
                // class (`bcc_push_not_configured`, `x_not_configured`,
                // `github_not_configured` — all 503, all "the SERVER must be
                // reconfigured"). `data.reason` carries the specific cause
                // for logs and support without widening the code vocabulary.
                return ApiResponse::error(
                    'bcc_gate_not_configured',
                    'This community is not fully set up yet, so we could not check your access. An administrator has been notified.',
                    503,
                    ['reason' => JoinResult::CODE_IDENTITY_UNRESOLVED]
                );
        }

        return ApiResponse::error(
            'bcc_internal_error',
            'Could not join community.',
            500
        );
    }

    /** The gated collection's name, or null when none is linked or named. */
    private function gateCollectionName(int $groupId): ?string
    {
        $config = GatedGroupRepository::getGateConfig($groupId);
        if ($config === null || $config->collectionId === null) {
            return null;
        }
        $collections = CollectionRepository::findManyByIds([$config->collectionId]);
        $row = $collections[$config->collectionId] ?? null;

        return $row !== null && !empty($row->collection_name) ? (string) $row->collection_name : null;
    }

    private function buildNotEligibleHint(?string $name, int $minBalance): string
    {
        if ($minBalance > 1) {
            return $name !== null
                ? sprintf('Hold at least %d %s NFTs to join this community.', $minBalance, $name)
                : sprintf('Hold at least %d NFTs from this collection to join.', $minBalance);
        }

        return $name !== null
            ? sprintf('Hold a %s NFT to join this community.', $name)
            : 'Hold an NFT from this collection to join.';
    }
}
