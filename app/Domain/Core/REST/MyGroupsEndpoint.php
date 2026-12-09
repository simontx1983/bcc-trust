<?php
/**
 * MyGroupsEndpoint — handles /bcc/v1/me/groups for plain (non-gated,
 * non-Hall) user/system PeepSo groups.
 *
 *   POST /me/groups/{id}/join     — join an open group
 *   POST /me/groups/{id}/leave    — leave any group I'm a member of
 *   POST /me/groups/{id}/transfer — hand ownership to another member
 *                                    (Rank Phase 7 §21.2 custody gates)
 *
 * Holder groups use /me/holder-groups; Halls use /me/halls — both
 * have their own gate/policy. This endpoint is for the residual case:
 * plain peepso-groups (created by users via PeepSo's UI) where the
 * frontend wants a uniform action URL on the profile Groups tab.
 *
 * Closed and secret groups are rejected with `bcc_permission_denied`
 * + a hint pointing to PeepSo's group page (where the request flow
 * with admin approval / invitation lives). We don't replicate
 * PeepSo's pending_admin / invitation machinery here.
 *
 * @package BCC\Trust\Core\REST
 * @since V2 (Profile Groups tab)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class MyGroupsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/groups/(?P<id>\d+)/join',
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
            '/me/groups/(?P<id>\d+)/leave',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'postLeave'],
                'permission_callback' => '__return_true',
                'args' => [
                    'id' => ['required' => true, 'sanitize_callback' => 'absint'],
                ],
            ]
        );

        // V1.6 — create a plain peepso-group owned by the viewer.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/groups',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'postCreate'],
                'permission_callback' => '__return_true',
                'args' => [
                    'name' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'description' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'wp_kses_post',
                    ],
                    'privacy' => [
                        'required'          => false,
                        'type'              => 'string',
                        // Four canonical privacy modes:
                        //   open    → anyone can join, public read
                        //   closed  → admin approves each join
                        //   secret  → invite-only; hidden from discovery
                        //   trust   → join gated on viewer's reputation
                        //             score ≥ trust_min (separate field)
                        'enum'              => ['open', 'closed', 'secret', 'trust'],
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    // Required only when privacy=trust. One of the
                    // canonical tier values (25/50/75) — server rejects
                    // anything else so a client can't smuggle in an
                    // arbitrary threshold that trivializes or breaks
                    // the gate.
                    'trust_min' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'enum'              => [25, 50, 75],
                        'sanitize_callback' => 'absint',
                    ],
                    // Required chain-tag slug. Locks the new group to
                    // one chain — immutable after creation per the
                    // create-flow contract. Validated against active
                    // chains so a typo can't smuggle in junk.
                    'chain' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]
        );

        // Rank Phase 7 (§21.2) — transfer ownership of a User-kind
        // (member-created) community to another active member. Gate
        // chain lives in CommunityCustodyService: owner-only, User-kind
        // only, giver can('transfer_community'), receiver already a
        // member + can('receive_community'); the PeepSo write goes
        // through PeepSoGroupWriter::transferOwnership. Both parties'
        // 30-day custody cooldowns (re)arm on success.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/groups/(?P<id>\d+)/transfer',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'postTransfer'],
                'permission_callback' => '__return_true',
                'args' => [
                    'id' => ['required' => true, 'sanitize_callback' => 'absint'],
                    'to_user_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // Owner control: toggle whether ordinary members of a
        // closed/secret group may set visibility='public_all' (syndicate
        // to the global feed). Owner/site-admin only — enforced in
        // GroupsService::setPublicAllMembersPolicy. No effect on open
        // groups (members may already syndicate there).
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/groups/(?P<id>\d+)/post-policy',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'postPostPolicy'],
                'permission_callback' => '__return_true',
                'args' => [
                    'id' => ['required' => true, 'sanitize_callback' => 'absint'],
                    // Whether ordinary members may choose public_all in a
                    // closed/secret group. WP coerces "1"/"true"/true.
                    'public_all_members' => [
                        'required' => true,
                        'type'     => 'boolean',
                    ],
                ],
            ]
        );
    }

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
        // fail-closed counter rejects floods before the suspension gate's
        // permission read. Lower than the holder group bucket since this
        // surface doesn't gate behind an NFT check and a flood could
        // create more peepso_group_user rows faster.
        if (!\BCC\Core\Security\Throttle::allow('group_join:' . $userId, 10, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        // Suspended/banned accounts must not walk back into a community.
        // The join lands members via the trusted PeepSoGroupWriter door
        // (bypassing PeepSo's own UI approval), so the suspension gate has
        // to be enforced HERE — nothing downstream re-checks it. Admin
        // bypass off: a suspended account is blocked regardless of role.
        // [audit M — group-rejoin]
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403);
        }

        $groupId = (int) $request->get_param('id');
        // ⚠ EXISTENCE ORACLE (F-47). resolveGroupAccess() is null for a
        // missing group AND for a SECRET group the caller is not an active
        // member of; both get this one 404. Before, a secret group answered
        // 403 "invite-only" on join and 200 on leave, which confirmed that the
        // id was a secret group.
        $access = Plugin::instance()->groupsService()->resolveGroupAccess($userId, $groupId);
        if ($access === null) {
            return ApiResponse::error('bcc_invalid_request', 'Group not found.', 404);
        }
        $context = $access['ctx'];

        // Holder groups, Halls, and delegator communities route through
        // their own endpoints; reject here so the frontend doesn't
        // accidentally call the wrong path — AND so the plain-join door
        // can never bypass the delegation gate (this endpoint would land
        // membership via PeepSoGroupWriter without any on-chain check).
        if ($context->type === GroupType::Nft
            || $context->type === GroupType::Hall
            || $context->type === GroupType::Validator
        ) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'This community has its own join endpoint. Use /me/holder-groups, /me/halls, or /me/validator-groups.',
                400
            );
        }

        // Trust gate — checked BEFORE the privacy reject so trust-gated
        // groups (which use PeepSo's open privacy under the hood) don't
        // fall through to the privacy=closed branch. The meta value is
        // the canonical threshold (25/50/75); reputation is fetched
        // via the same ReputationRepository the rest of the trust engine
        // already uses so there's a single source of truth for the score.
        // F-463: read through ProbesReads, never get_post_meta(); a minimum
        // that cannot be read refuses the join (retryable) before any write.
        $trustMin = self::trustGateMin($groupId);
        if ($trustMin === null) {
            return ApiResponse::error(
                'bcc_unavailable',
                'We couldn\'t check this community\'s requirements. Please try again.',
                503
            );
        }
        if ($trustMin > 0) {
            // F-469: a score that could not be read refuses the join
            // (retryable) before any write, never the neutral 50.
            $score = Plugin::instance()->reputationRepository()->getScoreOrUnknown($userId);
            if ($score === null) {
                return ApiResponse::error(
                    'bcc_unavailable',
                    'We couldn\'t check your reputation just now. Please try again.',
                    503
                );
            }
            $viewerScore = (int) round($score);
            if ($viewerScore < $trustMin) {
                return ApiResponse::error(
                    'bcc_permission_denied',
                    sprintf(
                        'Earn a reputation score of %d to join this community. You\'re at %d.',
                        $trustMin,
                        $viewerScore
                    ),
                    403
                );
            }
            // Score passes — fall through to the PeepSoGroupWriter::join
            // call below. PeepSo privacy for trust groups is `open` per
            // the create-flow mapping, so the privacy rejects below are
            // a no-op for this path.
        }

        if ($context->privacy === PeepSoPrivacy::Closed) {
            return ApiResponse::error(
                'bcc_permission_denied',
                'This community requires admin approval. Visit the group page to request access.',
                403
            );
        }
        if ($context->privacy === PeepSoPrivacy::Secret) {
            return ApiResponse::error(
                'bcc_permission_denied',
                'This community is invite-only.',
                403
            );
        }

        // PeepSoGroupWriter::join returns true for both INSERT-happened and
        // already-a-member-no-op cases (its contract documents this at
        // bcc-core/src/PeepSo/PeepSoGroupWriter.php:46-50). Determine the
        // actual state transition BEFORE the writer call so the audit log
        // captures only real joins, not idempotent re-attempts.
        $priorStatus = \BCC\Core\Repositories\PeepSoGroupRepository::getMembershipStatus(
            $userId,
            $groupId
        );
        // F-271: a PeepSo ban is a moderator removal. Say so (403) instead
        // of the writer's refusal surfacing as a 503 "unavailable".
        // `reason_code` as the delegator join sends it for the same refusal
        // (ValidatorGroupsEndpoint::translateFailure; F-662, private
        // tracker): the frontend branches on the code, never on the message.
        if ($priorStatus === 'banned') {
            return ApiResponse::error(
                'bcc_permission_denied',
                'A moderator removed you from this community, so you cannot rejoin it.',
                403,
                ['reason_code' => 'opt_out_active']
            );
        }
        $wasAlreadyMember = $priorStatus !== null;

        // Honor the writer's verdict: false = PeepSo absent OR an existing
        // banned membership row (the writer refuses to flip a group-level
        // ban back to member). Fail closed with the same surface
        // HallsService::joinHall uses — never report a join that did
        // not happen.
        if (!\BCC\Core\PeepSo\PeepSoGroupWriter::join($userId, $groupId)) {
            return ApiResponse::error('bcc_unavailable', 'Group membership service is unavailable.', 503);
        }

        // Audit only on the non-member → member transition. Disambiguated
        // from holder_group_join (Onchain/REST/HolderGroupsEndpoint) so
        // admin queries can segment NFT-gated joins from plain peepso-group
        // joins. Privacy = open was already enforced above; closed/secret
        // were rejected before reaching the writer.
        if (!$wasAlreadyMember) {
            AuditLogger::log('group_join', $groupId, [
                'group_type' => $context->type->value,
                'privacy'    => $context->privacy->value,
            ], 'group', $userId);
        }

        return ApiResponse::ok([
            'joined'   => true,
            'group_id' => $groupId,
        ]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function postLeave(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        if (!\BCC\Core\Security\Throttle::allow('group_leave:' . $userId, 10, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $groupId = (int) $request->get_param('id');
        // ⚠ EXISTENCE ORACLE (F-47). resolveGroupAccess() is null for a
        // missing group AND for a SECRET group the caller is not an active
        // member of; both get this one 404. Before, a secret group answered
        // 403 "invite-only" on join and 200 on leave, which confirmed that the
        // id was a secret group.
        $access = Plugin::instance()->groupsService()->resolveGroupAccess($userId, $groupId);
        if ($access === null) {
            return ApiResponse::error('bcc_invalid_request', 'Group not found.', 404);
        }
        $context = $access['ctx'];

        // Holder + delegator groups need to record an opt-out; Halls have
        // their own leave behavior. Route through this endpoint only for
        // plain user/system groups.
        if ($context->type === GroupType::Nft
            || $context->type === GroupType::Hall
            || $context->type === GroupType::Validator
        ) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'This community has its own leave endpoint. Use /me/holder-groups, /me/halls, or /me/validator-groups.',
                400
            );
        }

        // PeepSoGroupWriter::leave returns true for both real-deletion and
        // no-existing-row-to-delete cases. Determine the actual state
        // transition BEFORE the writer call so the audit log captures only
        // real leaves, not idempotent re-attempts on a non-membership.
        // The same fail-closed read also decides the refusal: owner → 403,
        // a failed read → 503 (GroupLeaveGuard).
        [$refusal, $status] = \BCC\Trust\Core\Support\GroupLeaveGuard::precheck($userId, $groupId);
        if ($refusal !== null) {
            return $refusal;
        }
        // ACTIVE membership only (F-267): pending_*, banned and
        // block_invites are not a membership, so leaving one is not
        // audited as a leave. Same predicate as the holder/delegator leaves.
        $wasMember = \BCC\Trust\Onchain\REST\HolderGroupsEndpoint::isActiveMemberStatus($status);

        // A non-owner's false is a busy lock, a failed write or PeepSo
        // absent — never "you are the owner".
        if (!\BCC\Core\PeepSo\PeepSoGroupWriter::leave($userId, $groupId)) {
            return \BCC\Trust\Core\Support\GroupLeaveGuard::unavailable();
        }

        // Audit only on the member → non-member transition. Disambiguated
        // from holder_group_leave — plain group leaves do not record an
        // opt-out (no 90-day cooldown), so they're a distinct admin signal.
        if ($wasMember) {
            AuditLogger::log('group_leave', $groupId, [
                'group_type' => $context->type->value,
                'privacy'    => $context->privacy->value,
            ], 'group', $userId);
        }

        return ApiResponse::ok([
            'left'     => true,
            'group_id' => $groupId,
        ]);
    }

    /**
     * POST /me/groups — create a plain peepso-group owned by the viewer.
     *
     * V1: name + optional description + privacy=open|closed only.
     * Secret groups are excluded from the open-create surface (they'd
     * never appear in /communities discovery — the user creating one
     * via this endpoint would lose their own group). Holder + Halls
     * have separate create paths (admin-driven for holder groups via
     * GatedGroupProvisioningService; Halls are infra-managed).
     *
     * Rate-limited (5 per hour per user) to prevent abuse — group
     * creation is a heavier write than join/leave (wp_posts + many
     * meta rows + member_join + activity hook).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function postCreate(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Rate-limit FIRST (throttle-before-credentials rule): the cheap
        // fail-closed counter rejects floods before the suspension gate's
        // permission read.
        if (!\BCC\Core\Security\Throttle::allow('group_create:' . $userId, 5, 3600)) {
            return ApiResponse::error(
                'bcc_rate_limited',
                'You\'ve created enough communities for now. Try again in an hour.',
                429
            );
        }

        // Suspended accounts must not create communities — creation is a
        // heavier membership write than join (the creator lands as
        // member_owner of a brand-new group), so it gets the same gate as
        // postJoin above. Admin bypass off: a suspended account is blocked
        // regardless of role. [audit M — group-rejoin]
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403);
        }

        // Rank Phase 7 (§21.2) — the custody acquisition gate:
        // Apprentice+ AND Neutral+ AND not in Rank recovery AND under
        // the per-rank ownership cap AND outside the 30-day global
        // custody cooldown. The resolver is authoritative; the stable
        // deny reason rides in error.data.reason for the frontend.
        $decision = Plugin::instance()->capabilityResolver()->can($userId, 'create_community');
        if (!$decision->isAllowed()) {
            return self::createDenyResponse($decision->reason);
        }

        $name         = trim((string) $request->get_param('name'));
        $description  = trim((string) $request->get_param('description'));
        $privacyRaw   = (string) ($request->get_param('privacy') ?: 'open');
        $trustMinRaw  = (int) $request->get_param('trust_min');
        $chainSlug    = (string) $request->get_param('chain');

        if ($name === '' || strlen($name) < 3) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Community name must be at least 3 characters.',
                400
            );
        }
        if (mb_strlen($name) > 100) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Community name must be 100 characters or fewer.',
                400
            );
        }
        if (mb_strlen($description) > 2000) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Description must be 2000 characters or fewer.',
                400
            );
        }

        // Chain tag — required, immutable. Resolve slug → id at the
        // boundary so the writer always receives the canonical id and
        // a stale slug gets rejected with a clear 400 instead of being
        // silently dropped.
        if ($chainSlug === '') {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Pick a chain tag for your community. This locks at creation and can\'t be changed later.',
                400
            );
        }
        $chain = \BCC\Core\ServiceLocator::resolveChainRead()->getBySlug($chainSlug);
        if ($chain === null) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Unknown chain tag. Pick a chain from the list.',
                400
            );
        }
        $chainTagId = (int) $chain->id;

        // Map BCC's four-option privacy field to PeepSo's three native
        // privacy values + the optional BCC trust-gate meta:
        //   open    → privacy=0,     no trust gate
        //   closed  → privacy=1,     no trust gate (admin approval flow)
        //   secret  → privacy=2,     no trust gate (invite-only, hidden)
        //   trust   → privacy=0,     trust_gate_min=<25|50|75>
        //
        // "trust" intentionally uses PeepSo's open privacy because the
        // gate is at JOIN time (BCC's reputation check), not at READ
        // time. Non-members can still read trust-gated group feeds —
        // joining + posting is what's gated. If the product later wants
        // gated reading, we'd flip this to privacy=1 + adjust the join
        // handler to bypass PeepSo's pending_admin status.
        $trustMin = 0;
        switch ($privacyRaw) {
            case 'closed':
                $privacyInt = 1;
                break;
            case 'secret':
                $privacyInt = 2;
                break;
            case 'trust':
                if (!in_array($trustMinRaw, [25, 50, 75], true)) {
                    return ApiResponse::error(
                        'bcc_invalid_request',
                        'Trust-gated communities need a threshold of 25, 50, or 75.',
                        400
                    );
                }
                $privacyInt = 0;
                $trustMin   = $trustMinRaw;
                break;
            case 'open':
            default:
                $privacyInt = 0;
                break;
        }

        // ── §21.2 TOCTOU close ───────────────────────────────────────
        // Serialize the cap/cooldown check-then-act under a per-user
        // advisory lock so two tightly-timed create requests can't each
        // pass the cap gate before either records its ledger row (which
        // would leave the user over their rank ownership cap or with a
        // double-armed cooldown). The outer create_community gate above
        // is a fast-fail for UX; the RE-CHECK inside the lock is
        // authoritative and atomic with the create + ledger write.
        // Contention fails CLOSED with a retryable 409 rather than
        // proceeding unlocked. NOTE: this path can't be exercised by the
        // unit suite (it needs a live MySQL session for GET_LOCK + the
        // PeepSo writer) — covered by CommunityCustodyServiceTest's
        // contention pin on the sibling transfer path.
        $lockKey = 'bcc_community_custody_' . $userId;
        if (!self::acquireCustodyLock($lockKey)) {
            return ApiResponse::error('bcc_conflict', 'Please retry.', 409);
        }

        try {
            // Authoritative re-read of the cap/cooldown gate INSIDE the
            // lock. Own-status reasons stay specific here (self-disclosure
            // — this is the creator's OWN account), unlike the receiver
            // collapse on the transfer path.
            $recheck = Plugin::instance()->capabilityResolver()->can($userId, 'create_community');
            if (!$recheck->isAllowed()) {
                // ⚠ The SAME helper as the pre-lock check above. These two
                // sites answered the same gate with duplicated response
                // code, and a reason handled in one but not the other would
                // be invisible from the route's happy path.
                return self::createDenyResponse($recheck->reason);
            }

            $groupId = \BCC\Core\PeepSo\PeepSoGroupWriter::createPlainGroup(
                $userId,
                $name,
                $description,
                $privacyInt,
                $chainTagId,
                $trustMin
            );
            if ($groupId === 0) {
                return ApiResponse::error(
                    'bcc_internal_error',
                    'Could not create the community. Try again in a moment.',
                    500
                );
            }

            AuditLogger::log('group_create', $groupId, [
                'privacy'   => $privacyRaw,
                'chain_tag' => $chain->slug,
                'trust_min' => $trustMin > 0 ? $trustMin : null,
            ], 'group', $userId);

            // Custody ledger (§21.2) — 'create' (re)arms the 30-day global
            // cooldown. Non-fatal: the group exists either way, but a
            // failed ledger write means the cooldown did NOT arm, so it is
            // error-logged loudly rather than swallowed.
            $custodyLogged = Plugin::instance()
                ->communityOwnershipLogRepository()
                ->record($userId, $groupId, 'create', null);
            if (!$custodyLogged) {
                \BCC\Core\Log\Logger::error('[bcc-trust] custody ledger write failed on create — cooldown NOT armed', [
                    'user_id'  => $userId,
                    'group_id' => $groupId,
                ]);
            }

            $post = get_post($groupId);
            $slug = $post instanceof \WP_Post ? (string) $post->post_name : '';

            $response = ApiResponse::ok([
                'group_id'  => $groupId,
                'slug'      => $slug,
                'name'      => $name,
                'privacy'   => $privacyRaw,
                'chain_tag' => $chain->slug,
                // Echo trust_min when set so the client can show a
                // confirmation toast ("Trust 50+ group created"); null
                // for the other three privacy modes.
                'trust_min' => $trustMin > 0 ? $trustMin : null,
            ]);
            $response->set_status(201);
            return $response;
        } finally {
            self::releaseCustodyLock($lockKey);
        }
    }

    /**
     * Acquire the per-user §21.2 custody advisory lock (non-blocking).
     * Fails CLOSED when bcc-core's AdvisoryLock primitive is unavailable —
     * the cap/cooldown critical section never runs unlocked. NULL-vs-0
     * handling (driver error vs held-elsewhere) lives inside
     * AdvisoryLock::acquire; both map to false here. Mirrors
     * DisputeRepository::acquireAutoResolveLock.
     */
    private static function acquireCustodyLock(string $key): bool
    {
        if (!class_exists('\\BCC\\Core\\DB\\AdvisoryLock')) {
            return false;
        }
        return \BCC\Core\DB\AdvisoryLock::acquire($key, 0);
    }

    /** Release the per-user custody advisory lock (safe no-op if not held). */
    private static function releaseCustodyLock(string $key): void
    {
        if (class_exists('\\BCC\\Core\\DB\\AdvisoryLock')) {
            \BCC\Core\DB\AdvisoryLock::release($key);
        }
    }

    /**
     * POST /me/groups/{id}/transfer — hand a User-kind community to
     * another active member (Rank Phase 7, §21.2).
     *
     * The full gate chain + write + custody ledger live in
     * CommunityCustodyService::transfer; this handler is auth +
     * throttle + envelope mapping only. Response on success:
     * { ok: true, group_id, new_owner_id }. Deny reasons (stable
     * snake_case, receiver-side prefixed `receiver_*`) ride in
     * error.data.reason.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function postTransfer(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Rate-limit before every non-auth read (throttle-before-
        // credentials): transfers are rare, deliberate actions — 5/hour
        // matches the create bucket and caps cooldown-ledger churn.
        if (!\BCC\Core\Security\Throttle::allow('group_transfer:' . $userId, 5, 3600)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Try again in an hour.', 429);
        }

        $groupId  = (int) $request->get_param('id');
        $toUserId = (int) $request->get_param('to_user_id');

        $result = Plugin::instance()->communityCustodyService()->transfer($userId, $groupId, $toUserId);

        if (isset($result['error'])) {
            $code   = (string) $result['error'];
            $status = match ($code) {
                'bcc_not_found'      => 404,
                'bcc_forbidden'      => 403,
                // Advisory-lock contention on the receiver's custody
                // critical section — retryable (§21.2 TOCTOU fail-closed).
                'bcc_conflict'       => 409,
                // ⚠ A read the service could not TRUST (F-503) — also
                // retryable. Without this entry it would fall to the
                // `default` below and answer 400, which tells the client
                // its request was malformed when nothing was wrong with it.
                'bcc_unavailable'    => 503,
                'bcc_internal_error' => 500,
                default              => 400,
            };
            /** @var array<string, mixed>|null $data */
            $data = isset($result['data']) && is_array($result['data']) ? $result['data'] : null;
            return ApiResponse::error($code, (string) ($result['message'] ?? ''), $status, $data);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Plain state descriptions per create_community deny reason —
     * no cadence pressure, no nudges. The stable machine reason is in
     * error.data.reason; this is the human sentence beside it.
     */
    /**
     * The create gate's refusal, as a response.
     *
     * ⚠⚠ `unavailable` is RETRYABLE and must not be a 403. It means the
     * ownership count (F-503) or, since F-469, the trust tier could not be
     * READ, not that the member is ineligible — a 403 tells them to stop trying, and the generic copy
     * ("You can't create a community right now.") reads as a permanent no
     * for what is a transient server fault. Everything else here IS a
     * property of their account and stays a 403 with its stable
     * `error.data.reason`.
     *
     * ⚠ Used by BOTH create denial sites — the pre-lock gate and the
     * authoritative recheck inside the lock. They answer the same gate, so
     * a reason handled in one and not the other would be a half-fix that
     * the happy path cannot reveal.
     *
     * Same §F-438 / §F-462 convention as the other retryable refusals:
     * `bcc_unavailable` + 503, so the frontend can offer a retry.
     */
    private static function createDenyResponse(string $reason): WP_REST_Response
    {
        if ($reason === 'unavailable') {
            return ApiResponse::error(
                'bcc_unavailable',
                'We couldn\'t check whether you can create a community just now. Please try again.',
                503,
                ['reason' => $reason]
            );
        }

        return ApiResponse::error(
            'bcc_forbidden',
            self::createDenyMessage($reason),
            403,
            ['reason' => $reason]
        );
    }

    private static function createDenyMessage(string $reason): string
    {
        return match ($reason) {
            'suspended'       => 'Your account is suspended.',
            'new_member'      => 'Reach Apprentice rank to create a community.',
            'below_neutral'   => 'Your standing must be Neutral or better to create a community.',
            'in_recovery'     => 'Community actions are paused while your rank is in recovery.',
            'cap_reached'     => 'You own the maximum number of communities for your rank.',
            'cooldown_active' => 'A 30-day cooldown follows creating, receiving, or transferring a community. Yours is still active.',
            default           => 'You can\'t create a community right now.',
        };
    }

    /**
     * The group's trust-score minimum for the plain join (F-463), read
     * through bcc-core's PostMetaRepository: through ProbesReads, never
     * get_post_meta(); a read that cannot be trusted answers null, and the
     * join refuses.
     *
     *   - no row (or only empty rows) is 0: no minimum, a real answer;
     *   - duplicate rows: the HIGHEST counts;
     *   - a non-empty value that is not a number is unknown (null), never 0.
     */
    private static function trustGateMin(int $groupId): ?int
    {
        $rows = \BCC\Core\Repositories\PostMetaRepository::valuesOrUnknown([$groupId], ['_bcc_trust_gate_min']);
        if ($rows === null) {
            return null;
        }
        $min = 0;
        foreach ($rows[$groupId]['_bcc_trust_gate_min'] ?? [] as $value) {
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            if (!is_numeric($value)) {
                return null;
            }
            $min = max($min, (int) $value);
        }
        return $min;
    }

    /**
     * POST /me/groups/{id}/post-policy — owner/site-admin toggle for
     * whether ordinary members of a closed/secret group may set
     * visibility='public_all' (syndicate to the global feed).
     *
     * The authorization (owner or manage_options) + existence checks live
     * in GroupsService::setPublicAllMembersPolicy; this handler only maps
     * the resulting envelope to an HTTP status. Idempotent boolean set.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function postPostPolicy(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        if (!\BCC\Core\Security\Throttle::allow('group_post_policy:' . $userId, 20, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $groupId = (int) $request->get_param('id');
        $enabled = (bool) $request->get_param('public_all_members');

        $result = Plugin::instance()->groupsService()->setPublicAllMembersPolicy(
            $userId,
            $groupId,
            $enabled
        );

        if (isset($result['error'])) {
            $code   = (string) $result['error'];
            $status = match ($code) {
                'bcc_not_found'         => 404,
                'bcc_permission_denied' => 403,
                default                 => 400,
            };
            return ApiResponse::error($code, (string) ($result['message'] ?? ''), $status);
        }

        return ApiResponse::ok($result);
    }
}
