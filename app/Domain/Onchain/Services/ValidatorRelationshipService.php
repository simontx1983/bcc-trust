<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\SolanaVoteRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Support\SolanaRowDecision;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The writer of validator owner relationships: a staff member links, revokes
 * or cancels a page owner, and a member's wallet proof claims a validator
 * (claimByWallet), superseding a staff-approved owner when there is one.
 *
 * ## One lock order, everywhere
 *
 *   GET_LOCK bcc_vrl_append → GET_LOCK bcc_claim:validator:{id}:operator
 *   → START TRANSACTION → step-up consume, owner read, claim rows, log rows
 *   → COMMIT / ROLLBACK → RELEASE the claim lock → advance the log anchor
 *   (only after a COMMIT) → RELEASE vrl (finally)
 *
 * A lock that cannot be taken means no write (503). Only claim rows and log
 * rows are written inside the transaction. Revocation releases ownership
 * after COMMIT. The PageOwnershipAligner retries page releases and applies
 * deferred ownership transfers.
 *
 * ## D3 (permanent)
 *
 * Staff may act only on a STAFF-APPROVED owner. An owner proven by a wallet
 * or a key proof, or whose method cannot be identified, is locked for staff:
 * no link over them, no revoke, no cancel — `wallet_owner_present`. The
 * system path, the owner's own actions and suspension are not staff actions
 * and are not refused here.
 *
 * Every method takes the acting user ids explicitly; nothing reads the
 * current user.
 *
 * @package BCC\Trust\Onchain\Services
 */
final class ValidatorRelationshipService
{
    public const EVIDENCE_TYPES       = ['website', 'keybase', 'manual'];
    public const STAFF_REVOKE_REASONS = ['linked_in_error', 'evidence_withdrawn', 'owner_requested', 'ownership_disputed'];

    public const MAX_EVIDENCE_NOTE = 2000;
    public const MAX_EVIDENCE_REF  = 2048;

    /** Who may end an owner claim outside the staff tool, as the log names them. */
    public const OWNER_END_ACTORS = ['member', 'staff', 'system'];

    /**
     * D3: is an owner proven by $method locked for staff? Everything except a
     * staff approval is; an unknown or missing method counts as locked.
     */
    public static function lockedForStaff(?string $method): bool
    {
        return $method !== 'staff';
    }

    /** A Solana node-key owner replaced by the validator's owner key (rev 3.13 §3). */
    public const SUPERSEDED_BY_OWNER_KEY = 'superseded_by_owner_key';

    /**
     * Why a wallet proof may supersede an incumbent owner proven by $method,
     * or null when it may not (`already_claimed`): a staff approval always
     * (`superseded_by_proof`, D3); a Solana node-key owner only to an
     * owner-key proof.
     */
    private static function supersedeReason(?string $method, bool $ownerKey): ?string
    {
        if (!self::lockedForStaff($method)) {
            return 'superseded_by_proof';
        }

        return $ownerKey && ClaimService::upgradableToOwnerKey($method) ? self::SUPERSEDED_BY_OWNER_KEY : null;
    }

    /**
     * A staff member links $userId as the owner of $pageId.
     *
     * While a claiming hold matters here, whoever set it needs $ownerYes, the
     * recorded yes of BCC's owner ({@see ClaimHoldService::linkNeedsYes()}),
     * and every administrator is emailed; mail_sent then says whether an email
     * went out.
     *
     * @return array{ok: true, link_id: int, mail_sent?: bool}|array{ok: false, reason: string, status: int}
     */
    public static function linkOwnerByStaff(
        int $staffId,
        int $pageId,
        int $userId,
        string $evidenceType,
        string $evidenceNote,
        ?string $evidenceRef,
        string $stepUpId,
        ?string $code,
        string $ownerYes = ''
    ): array {
        $ownerYes = trim($ownerYes);
        if ($staffId <= 0 || $userId <= 0 || $pageId <= 0) {
            return self::refused('invalid_request', 400);
        }
        if (!in_array($evidenceType, self::EVIDENCE_TYPES, true) || !self::evidenceIsValid($evidenceNote, $evidenceRef)) {
            return self::refused('invalid_evidence', 422);
        }
        $validator = ValidatorRepository::findFirstByPageIdStrict($pageId);
        if ($validator === null) {
            return self::refused('not_a_validator_page', 404);
        }
        $validatorId = (int) $validator->validator_id;

        $stepUpError = ValidatorStepUpService::checkCode($staffId, $stepUpId, $code);
        if ($stepUpError !== null) {
            return self::refused($stepUpError, 403);
        }
        try {
            $lockedPages = ClaimRepository::boundPagesFor('validator', $validatorId);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return self::refused('unavailable', 503);
        }

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($staffId, $pageId, $userId, $validatorId, $evidenceType, $evidenceNote, $evidenceRef, $stepUpId, $lockedPages, $ownerYes): array {
            // The member staff are about to make an owner must be a real,
            // known-not-suspended account with member powers (fail-closed).
            if (!ValidatorLinkTargetCheck::eligible($userId)) {
                throw new RelationshipRefusal('target_not_eligible', 422);
            }
            if (!ValidatorStepUpService::consumeInTransaction($staffId, $stepUpId, 'link_owner', $pageId, $userId, 'owner')) {
                throw new RelationshipRefusal('step_up_invalid', 403);
            }
            $owners = self::incumbentOwners($validatorId, $pageId);
            foreach ($owners as $owner) {
                if (self::lockedForStaff($owner['verification_method'])) {
                    throw new RelationshipRefusal('wallet_owner_present', 409);
                }
            }
            if ($owners !== []) {
                throw new RelationshipRefusal('owner_exists', 409);
            }
            $holds = ClaimHoldService::forLinkNow($pageId);
            if ($ownerYes === '' && ClaimHoldService::linkNeedsYes($holds, $staffId)) {
                throw new RelationshipRefusal('second_person_needed', 409);
            }

            $holdIds = array_column([...$holds['here'], ...$holds['elsewhere']], 'id');

            // Mirrors only on pages still bound now AND locked by this run.
            $write = ClaimRepository::writeRelationshipClaim(
                $userId, 'validator', $validatorId, 'operator', 'staff', $staffId, '', 0,
                array_values(array_intersect(ClaimRepository::boundPagesFor('validator', $validatorId), $lockedPages))
            );
            if (!$write['ok']) {
                throw new RelationshipRefusal('owner_exists', 409);
            }
            // The page had no owner, so a team still there is not theirs.
            $clearedTeams = [];
            foreach ($write['mirror_page_ids'] as $gainedPage) {
                $clearedTeams[$gainedPage] = self::endTeam($gainedPage, 'owner_changed', ['new_owner_user_id' => $userId]);
            }

            $appended = Log::append([
                'action'          => 'owner_linked',
                'page_id'         => $pageId,
                'subject_user_id' => $userId,
                'actor_kind'      => 'staff',
                'actor_user_id'   => $staffId,
                'payload'         => [
                    'prev'          => null,
                    'new'           => ['user_id' => $userId, 'method' => 'staff'],
                    'validator_id'  => $validatorId,
                    'evidence_type' => $evidenceType,
                    'step_up'       => 'password+code',
                ] + ($holdIds === [] ? [] : ['claim_hold_ids' => $holdIds, 'owner_yes' => $ownerYes]),
                'evidence_note'   => $evidenceNote,
                'evidence_ref'    => $evidenceRef,
            ]);
            $appended = self::appendMembershipEnds($write['converted_team_roles'], $userId, $staffId, 'staff') ?? $appended;

            return [
                'link_id'  => $write['claim_id'],
                'appended' => $appended,
                'pages'    => $write['mirror_page_ids'],
                'cleared_team' => $clearedTeams,
                'on_hold'  => $holdIds === [] ? null : ($holds['here'] === [] ? 'elsewhere' : 'here'),
            ];
        }, static function (array $done) use ($staffId, $pageId, $userId, $ownerYes): array {
            self::safely('audit', static fn () => AuditLogger::log('validator_owner_linked', $pageId, ['user_id' => $userId, 'link_id' => $done['link_id']], 'page', $staffId));
            self::afterOwnerGained($userId, $done['pages']);
            self::announceTeamEnds($done['cleared_team'], 'owner_changed');
            self::changed('owner_linked', $pageId, $userId, $staffId, (int) $done['link_id']);
            $mail = $done['on_hold'] === null ? [] : [
                'mail_sent' => \BCC\Trust\Core\Services\ClaimHoldMailer::linked($pageId, $staffId, $userId, $ownerYes, $done['on_hold'] === 'here'),
            ];

            return ['ok' => true, 'link_id' => (int) $done['link_id']] + $mail;
        }, $lockedPages);

        if (($result['ok'] ?? false) !== true) {
            return self::refused((string) ($result['reason'] ?? 'unavailable'), (int) ($result['status'] ?? 503));
        }

        return ['ok' => true, 'link_id' => (int) ($result['link_id'] ?? 0)]
            + (isset($result['mail_sent']) ? ['mail_sent' => $result['mail_sent'] === true] : []);
    }

    /**
     * A staff member revokes the staff-approved owner link $linkId on $pageId.
     *
     * @return array{ok: true}|array{ok: false, reason: string, status: int}
     */
    public static function revokeOwnerByStaff(int $staffId, int $pageId, int $linkId, string $reason, string $note, string $stepUpId, ?string $code): array
    {
        if (!in_array($reason, self::STAFF_REVOKE_REASONS, true)) {
            return self::refused('invalid_reason', 422);
        }

        return self::endLinkByStaff($staffId, $pageId, $linkId, $reason, $note, $stepUpId, $code, 'revoke_owner', 'owner_revoked');
    }

    /**
     * Any staff member cancels the staff-approved owner link $linkId on
     * $pageId (an undo). Delivered messages cannot be recalled; the page goes
     * back to whatever the claims now say (no other owner can exist: a link
     * is refused while one does).
     *
     * @return array{ok: true}|array{ok: false, reason: string, status: int}
     */
    public static function cancelLinkByStaff(int $staffId, int $pageId, int $linkId, string $note, string $stepUpId, ?string $code): array
    {
        return self::endLinkByStaff($staffId, $pageId, $linkId, 'link_cancelled', $note, $stepUpId, $code, 'cancel_link', 'owner_link_cancelled');
    }

    /**
     * A member's WALLET PROOF claims validator $validatorId as its operator
     * (the page-claim flow, ClaimService::claim()), and mirrors it onto
     * $pageId, all in one run under the lock order, with the log rows.
     *
     * Precedence (Phillip, D3): a proof outranks a staff approval. So an
     * incumbent owner approved by STAFF is superseded in the same run: their
     * claim (and its page mirrors) is revoked, `owner_superseded` and
     * `owner_linked` are logged, and the page ownership swap is left to the
     * aligner. An incumbent proven by a wallet or key, or whose method is
     * unknown, is never superseded: `already_claimed`, as before.
     *
     * A Solana OWNER-KEY proof ($ownerKey, rev 3.13 §3) also outranks the node
     * key: every incumbent owner proven by the validator's node key
     * (`solana_identity`) is superseded the same way, reason
     * `superseded_by_owner_key`, and is told in-app and by email. A member
     * who already owns the validator by its node key is UPGRADED in place
     * (R4): their claim becomes a wallet claim, `owner_linked` names the
     * previous method, and their team stays. An owner linked by STAFF who
     * proves the validator with their own wallet is upgraded the same way, by
     * any wallet proof. An owner-key or wallet owner
     * stays `already_claimed` (R3, until co-owners land).
     *
     * A wallet owner re-claiming is idempotent (no write, no log row). A team
     * row of theirs on the page becomes the owner row, and that membership's
     * end is logged (team_member_removed, became_owner). Every page bound
     * to the validator is locked, and each one the proof passes to the
     * claimer from anyone else (a superseded staff owner, or no owner at all)
     * has the rest of its live team ended in the same run (owner_changed):
     * the proven owner starts with no team they did not choose. A page that
     * stays its owner's, ends up contested, or still carries another user's
     * owner row keeps its team. A staff owner proving their own page keeps
     * it. A page that was CONTESTED before the proof, with the claimer one of
     * its owners, is settled by the proof: it passes to the claimer and its
     * team is cleared. Every page the proof passes to the claimer has its
     * PeepSo ownership aligned, not only $pageId. The page mirror is a
     * wallet claim like the claim it mirrors; it is skipped (logged) when
     * another user still holds an owner row on the page, as before.
     *
     * The wallet must still be linked when the claim is written: the link row
     * is read and locked first, in the same transaction. A wallet removed in
     * the meantime answers `transient`; trying again then gives the member
     * the real reason.
     *
     * A Solana proof names what it proved ($proven): the row is read again and
     * locked, and must still have that vote account and identity, and no open
     * question about its history. Otherwise `transient` too.
     *
     * A key on hold ({@see ClaimHolds}) proves nothing: `not_claimable`, in
     * the words of the card, and the try is recorded for staff. An owner by
     * wallet proof is not touched by it.
     *
     * @param array{vote_account: string, identity: string}|null $proven
     * @return array{success: true, claim_id: int, mirror_written: bool, superseded_user_ids: list<int>}|array{success: false, error: string, message: string, reason_code?: string}
     */
    public static function claimByWallet(int $userId, int $validatorId, string $walletAddress, int $chainId, int $pageId, bool $ownerKey = false, ?array $proven = null): array
    {
        if ($userId <= 0 || $validatorId <= 0 || trim($walletAddress) === '' || $chainId <= 0) {
            return ['success' => false, 'error' => 'invalid_request', 'message' => 'Invalid claim.'];
        }

        // Every page bound to the validator is locked: the proof can move the
        // ownership (and so clear the team) of each of them, not only $pageId.
        try {
            $lockedPages = ClaimRepository::boundPagesFor('validator', $validatorId);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return ['success' => false, 'error' => 'transient', 'message' => 'Could not complete the claim right now. Please try again.'];
        }
        if ($pageId > 0 && !in_array($pageId, $lockedPages, true)) {
            $lockedPages[] = $pageId;
        }
        sort($lockedPages);
        $hold = null;

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($userId, $validatorId, $walletAddress, $chainId, $pageId, $lockedPages, $ownerKey, $proven, &$hold): array {
            // First, before any claim row is locked.
            $walletLinked = WalletRepository::lockVerifiedLinkOrThrow($userId, $chainId, $walletAddress);
            // Belt: the page is mirrored (and named in the log) only when it
            // is bound to this validator, read strictly inside the run.
            $bound = ClaimRepository::boundPagesFor('validator', $validatorId);
            $page  = ($pageId > 0 && in_array($pageId, $bound, true)) ? $pageId : 0;
            // The pages whose team this proof may clear: bound now AND locked here.
            $teamPages = array_values(array_intersect($bound, $lockedPages));

            $mine   = null;
            $others = [];
            foreach (ClaimRepository::verifiedOwnerRowsForEntityStrict('validator', $validatorId) as $row) {
                if ($row['user_id'] === $userId) {
                    $mine = $row;
                } else {
                    $others[] = $row;
                }
            }
            // A proof that would supersede another owner upgrades the member's
            // own claim: a staff approval, or a node-key claim (R4).
            $upgradeFrom = ($mine !== null && self::supersedeReason($mine['verification_method'], $ownerKey) !== null)
                ? $mine['verification_method']
                : null;
            if ($mine !== null && $upgradeFrom === null) {
                return ['claim_id' => $mine['claim_id'], 'idempotent' => true, 'page' => $page];
            }
            foreach ($others as $other) {
                if (self::supersedeReason($other['verification_method'], $ownerKey) === null) {
                    throw new RelationshipRefusal('already_claimed', 409); // a proof owner is never superseded
                }
            }
            if (!$walletLinked) {
                throw new RelationshipRefusal('transient', 503); // removed since it was matched
            }
            $hold = ClaimHolds::onProof($validatorId, $walletAddress);
            if ($hold !== null) {
                throw new RelationshipRefusal('claim_on_hold', 409);
            }
            if ($proven !== null) {
                $now = SolanaVoteRepository::find($validatorId, true);
                if ($now === null || $now['vote_account'] !== $proven['vote_account'] || $now['operator_address'] !== $proven['identity']
                    || in_array($now['state']['case_state'], SolanaRowDecision::BLOCKED, true)
                ) {
                    throw new RelationshipRefusal('transient', 503); // changed since it was proven
                }
            }
            // Who owned each bound page before this proof: a page the proof
            // passes to the claimer from anyone else starts with no team (the
            // old owner's, or staff's, is cleared).
            $ownersBefore = [];
            foreach ($teamPages as $teamPage) {
                $ownersBefore[$teamPage] = ClaimRepository::resolveVerifiedOperatorForPageStrict($teamPage);
            }

            $superseded = [];
            $prev       = $upgradeFrom !== null ? ['user_id' => $userId, 'method' => $upgradeFrom] : null;
            foreach ($others as $other) {
                $reason  = (string) self::supersedeReason($other['verification_method'], $ownerKey);
                $revoked = ClaimRepository::revokeInTransaction($other['claim_id']);
                if (!$revoked['revoked']) {
                    throw new RelationshipRefusal('transient', 503); // changed under us: retry
                }
                $replaced = ['user_id' => $other['user_id'], 'method' => $other['verification_method']];
                if ($upgradeFrom === null) {
                    $prev = $replaced;
                }
                Log::append([
                    'action'          => 'owner_superseded',
                    'page_id'         => $page,
                    'subject_user_id' => $other['user_id'],
                    'actor_kind'      => 'member',
                    'actor_user_id'   => $userId,
                    'payload'         => [
                        'prev'         => $replaced,
                        'new'          => ['user_id' => $userId, 'method' => 'wallet'],
                        'validator_id' => $validatorId,
                        'reason'       => $reason,
                    ],
                ]);
                $superseded[] = ['claim_id' => $other['claim_id'], 'user_id' => $other['user_id'], 'reason' => $reason, 'result' => $revoked];
            }

            $claim = ClaimRepository::upsert($userId, 'validator', $validatorId, $walletAddress, $chainId, 'operator');
            if ($claim === false) {
                throw new \RuntimeException('wallet claim write failed');
            }

            $mirror    = false;
            $converted = [];
            if ($page > 0) {
                if (!self::otherOwnerRowOnPage($page, $userId)) {
                    $teamRole = ClaimRepository::teamRoleOnPageForUpdate($userId, $page);
                    if ($teamRole !== null) {
                        $converted[$page] = $teamRole;
                    }
                    if (ClaimRepository::upsert($userId, 'page', $page, $walletAddress, $chainId, 'operator') === false) {
                        throw new \RuntimeException('page mirror write failed');
                    }
                    $mirror = true;
                }
            }
            if ($upgradeFrom !== null) {
                self::bringOwnPageRowsAlong($teamPages, $userId, $upgradeFrom, $walletAddress, $chainId);
            }
            self::appendMembershipEnds($converted, $userId, $userId, 'member');
            // A page is taken when it now resolves to the claimer, did not
            // before, and no other user still holds an owner row on it (the
            // mirror-skip case). Each taken page's team is cleared.
            // Every page taken is aligned after commit, not only $page.
            $clearedTeams = [];
            $takenPages   = [];
            foreach ($teamPages as $teamPage) {
                $before = $ownersBefore[$teamPage];
                $after  = ClaimRepository::resolveVerifiedOperatorForPageStrict($teamPage);
                if ($after['state'] === ClaimRepository::OPERATOR_RESOLVED && $after['user_id'] === $userId
                    && !($before['state'] === ClaimRepository::OPERATOR_RESOLVED && $before['user_id'] === $userId)
                ) {
                    $takenPages[] = $teamPage;
                    if (!self::otherOwnerRowOnPage($teamPage, $userId)) {
                        $clearedTeams[$teamPage] = self::endTeam($teamPage, 'owner_changed', ['new_owner_user_id' => $userId]);
                    }
                }
            }

            $appended = Log::append([
                'action'          => 'owner_linked',
                'page_id'         => $page,
                'subject_user_id' => $userId,
                'actor_kind'      => 'member',
                'actor_user_id'   => $userId,
                'payload'         => [
                    'prev'           => $prev,
                    'new'            => ['user_id' => $userId, 'method' => 'wallet'],
                    'validator_id'   => $validatorId,
                    'page_mirrored'  => $mirror,
                ],
            ]);

            return [
                'claim_id'     => $claim['id'],
                'appended'     => $appended,
                'superseded'   => $superseded,
                'mirror'       => $mirror,
                'page'         => $page,
                'cleared_team' => $clearedTeams,
                'taken_pages'  => $takenPages,
            ];
        }, static function (array $done) use ($userId, $validatorId): array {
            $pageId = (int) ($done['page'] ?? 0);
            /** @var list<array{claim_id: int, user_id: int, reason: string, result: array{revoked: bool, user_id: int, entity_type: string, entity_id: int, claim_role: string, mirror_page_ids: list<int>, bound_page_ids: list<int>}}> $superseded */
            $superseded = $done['superseded'] ?? [];
            /** @var list<int> $takenPages */
            $takenPages = $done['taken_pages'] ?? [];
            $pages      = array_merge($pageId > 0 ? [$pageId] : [], $takenPages);
            foreach ($superseded as $old) {
                self::safely('revoke_followups', static fn () => ClaimService::afterRevokeCommitted($old['claim_id'], $old['result'], $old['reason'], false));
                $pages     = array_merge($pages, $old['result']['mirror_page_ids'], $old['result']['bound_page_ids']);
                $namedPage = $pageId > 0 ? $pageId : (int) ($old['result']['mirror_page_ids'][0] ?? 0);
                // The owner-key case is its own action: its listeners tell the
                // replaced owner in-app AND by email (bcc-trust.php).
                self::changed(
                    $old['reason'] === self::SUPERSEDED_BY_OWNER_KEY ? 'owner_superseded_by_owner_key' : 'owner_superseded',
                    $namedPage,
                    $old['user_id'],
                    $userId,
                    $old['claim_id']
                );
            }
            if (!($done['idempotent'] ?? false)) {
                foreach (array_values(array_unique(array_map('intval', $pages))) as $page) {
                    self::safely('read_model', static fn () => \BCC\Trust\Core\Services\PageReadModelSync::markDirty($page));
                    self::safely('align_schedule', static fn () => PageOwnershipAligner::schedule($page));
                }
            }
            /** @var array<int, list<array{membership_id: int, user_id: int, role: string}>> $clearedTeams */
            $clearedTeams = $done['cleared_team'] ?? [];
            self::announceTeamEnds($clearedTeams, 'owner_changed');
            $byReason = [];
            foreach ($superseded as $old) {
                $byReason[$old['reason']][] = $old['user_id'];
            }
            foreach ($byReason as $reason => $userIds) {
                self::safely('audit', static fn () => AuditLogger::log('validator_owner_superseded', $pageId, [
                    'validator_id' => $validatorId,
                    'superseded'   => $userIds,
                    'reason'       => (string) $reason,
                ], 'page', $userId));
            }
            if ($pageId > 0 && !($done['idempotent'] ?? false) && !($done['mirror'] ?? false)) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] page-claim mirror skipped: another user holds an owner row on the page; the claim stands', [
                    'user_id' => $userId,
                    'page_id' => $pageId,
                ]);
            }

            return [
                'ok'                  => true,
                'claim_id'            => (int) $done['claim_id'],
                'mirror_written'      => (bool) ($done['mirror'] ?? false),
                'superseded_user_ids' => array_map(static fn (array $o): int => $o['user_id'], $superseded),
            ];
        }, $lockedPages);

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'unavailable');
            if ($reason === 'already_claimed') {
                return ['success' => false, 'error' => 'already_claimed', 'message' => 'This project already has a verified Operator.'];
            }
            if ($reason === 'claim_on_hold' && $hold !== null) {
                ClaimHolds::noteTry($hold, $userId, $pageId, $validatorId);
                $support = ValidatorClaimSupport::onHold();

                return ['success' => false, 'error' => 'not_claimable', 'reason_code' => (string) $support['reason_code'], 'message' => (string) $support['hint']];
            }

            return ['success' => false, 'error' => 'transient', 'message' => 'Could not complete the claim right now. Please try again.'];
        }

        /** @var list<int> $supersededIds */
        $supersededIds = $result['superseded_user_ids'] ?? [];

        return [
            'success'             => true,
            'claim_id'            => (int) ($result['claim_id'] ?? 0),
            'mirror_written'      => (bool) ($result['mirror_written'] ?? false),
            'superseded_user_ids' => $supersededIds,
        ];
    }

    /**
     * A member-side or system END of a validator owner claim: the wallet
     * unlink, the weekly re-verify, an account deletion, the CLI break-glass
     * (ClaimService::revokeClaim routes every validator claim here). Under
     * the lock order, in one transaction: the claim and the page mirrors it
     * alone grants are revoked (FOR UPDATE), and `owner_revoked` is logged
     * ONLY when something was revoked, naming the real initiator. Release
     * page ownership after commit as in the original revoke path, since
     * some access checks still depend on PeepSo ownership or post_author.
     * A page left without an owner loses its team in the same transaction.
     *
     * The claim's entity is read first, unlocked, only to name the locks.
     * Whether anything is revoked is decided under them (a claim no longer
     * verified revokes nothing and logs nothing), and the revoked row must
     * still be that validator's claim in the same role, or the run is
     * abandoned and retried once.
     *
     * @param array<string, mixed> $payloadExtra added to the log payload (e.g. the break-glass approver)
     * @param string|null $evidenceNote kept in the log's redactable evidence column
     * @return bool true when revoked; false when there was nothing to revoke
     * @throws \RuntimeException on a lock timeout or a failed read or write; the caller treats it as a failed revoke, as before
     */
    public static function endOwnerClaim(int $claimId, string $reason, string $actorKind, ?int $actorId, array $payloadExtra = [], ?string $evidenceNote = null): bool
    {
        if (!in_array($actorKind, self::OWNER_END_ACTORS, true)) {
            throw new \InvalidArgumentException('Unknown owner-claim end actor: ' . $actorKind);
        }
        if ($evidenceNote !== null && !self::evidenceIsValid($evidenceNote, null)) {
            throw new \InvalidArgumentException('Evidence must be bounded, valid UTF-8 text.');
        }

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $claim = ClaimRepository::claimEntityStrict($claimId);
            if ($claim === null || $claim['entity_type'] !== 'validator'
                || !in_array($claim['claim_role'], PageClaimRolePolicy::OWNER_ROLES, true)
            ) {
                return false;
            }
            $validatorId = $claim['entity_id'];
            $pages       = ClaimRepository::boundPagesFor('validator', $validatorId);

            $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($claimId, $claim, $validatorId, $reason, $actorKind, $actorId, $payloadExtra, $evidenceNote, $pages): array {
                // A CLI preflight can precede a newly verified claim. Enforce
                // break-glass evidence at the locked owner-end boundary too.
                if (($payloadExtra['via'] ?? null) === 'cli') {
                    $approver = $payloadExtra['approver'] ?? null;
                    if (!is_string($approver) || trim($approver) === ''
                        || !self::evidenceIsValid($approver, null)
                        || $evidenceNote === null || trim($evidenceNote) === ''
                    ) {
                        throw new RelationshipRefusal('cli_approval_required', 422);
                    }
                }
                $revoked = ClaimRepository::revokeInTransaction($claimId);
                if (!$revoked['revoked']) {
                    return [];
                }
                if ($revoked['entity_type'] !== 'validator' || $revoked['entity_id'] !== $validatorId || $revoked['claim_role'] !== $claim['claim_role']) {
                    throw new RelationshipRefusal('claim_moved', 409); // not the claim the locks were taken for
                }
                $endedTeams = [];
                foreach (self::withoutOwner(array_intersect($revoked['bound_page_ids'], $pages)) as $leftPage) {
                    $endedTeams[$leftPage] = self::endTeam($leftPage, 'owner_left', ['former_owner_user_id' => $revoked['user_id']]);
                }
                $appended = Log::append([
                    'action'          => 'owner_revoked',
                    'page_id'         => $revoked['mirror_page_ids'][0] ?? ($revoked['bound_page_ids'][0] ?? 0),
                    'subject_user_id' => $revoked['user_id'],
                    'actor_kind'      => $actorKind,
                    'actor_user_id'   => $actorId,
                    'payload'         => [
                        'prev'         => ['user_id' => $revoked['user_id'], 'method' => $claim['verification_method']],
                        'new'          => null,
                        'reason'       => $reason,
                        'validator_id' => $validatorId,
                    ] + $payloadExtra,
                    'evidence_note'   => $evidenceNote,
                ]);

                return [
                    'appended' => $appended,
                    'release'  => static function () use ($claimId, $revoked, $reason, $actorKind, $actorId, $endedTeams): void {
                        self::safely('revoke_followups', static fn () => ClaimService::afterRevokeCommitted($claimId, $revoked, $reason, true));
                        foreach (array_values(array_unique(array_merge($revoked['mirror_page_ids'], $revoked['bound_page_ids']))) as $page) {
                            self::safely('align_schedule', static fn () => PageOwnershipAligner::schedule($page));
                        }
                        self::announceTeamEnds($endedTeams, 'owner_left');
                        // F-644 — tell the member their ownership ended,
                        // the way a staff end already tells them. This path
                        // raised nothing at all: the only bell was the
                        // weekly re-verify sweep's CLAIM_BADGE_REMOVED, and
                        // only in enforce mode, so a wallet unlink took a
                        // verified badge away in silence.
                        //
                        // The page and the subject are read from the REVOKED
                        // row, the same two values the `owner_revoked` log
                        // entry above names, so the bell and the log cannot
                        // disagree about which page ended. A revoked claim
                        // bound to no page gives 0, which the dispatcher
                        // already refuses.
                        self::changed(
                            'owner_revoked',
                            (int) ($revoked['mirror_page_ids'][0] ?? ($revoked['bound_page_ids'][0] ?? 0)),
                            (int) $revoked['user_id'],
                            $actorId,
                            $claimId,
                            [],
                            $actorKind,
                            $reason
                        );
                    },
                ];
            }, static function (array $done): array {
                $release = $done['release'] ?? null;
                if (!$release instanceof \Closure) {
                    return ['ok' => true, 'revoked' => false];
                }
                $release();
                return ['ok' => true, 'revoked' => true];
            }, $pages);

            if (($result['ok'] ?? false) === true) {
                return ($result['revoked'] ?? false) === true;
            }
            if (($result['reason'] ?? '') === 'claim_moved' && $attempt === 1) {
                continue;
            }

            throw new \RuntimeException('validator owner claim end failed: ' . (string) ($result['reason'] ?? 'unavailable'));
        }

        throw new \RuntimeException('validator owner claim end failed: claim_moved');
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * Revoke or cancel a staff-approved owner link, as staff.
     *
     * @return array{ok: true}|array{ok: false, reason: string, status: int}
     */
    private static function endLinkByStaff(int $staffId, int $pageId, int $linkId, string $reason, string $note, string $stepUpId, ?string $code, string $stepUpAction, string $logAction): array
    {
        if ($staffId <= 0 || $pageId <= 0 || $linkId <= 0) {
            return self::refused('invalid_request', 400);
        }
        if (!self::evidenceIsValid($note, null)) {
            return self::refused('invalid_evidence', 422);
        }
        $validator = ValidatorRepository::findFirstByPageIdStrict($pageId);
        if ($validator === null) {
            return self::refused('not_a_validator_page', 404);
        }
        $validatorId = (int) $validator->validator_id;

        $stepUpError = ValidatorStepUpService::checkCode($staffId, $stepUpId, $code);
        if ($stepUpError !== null) {
            return self::refused($stepUpError, 403);
        }
        try {
            $lockedPages = ClaimRepository::boundPagesFor('validator', $validatorId);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return self::refused('unavailable', 503);
        }

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($staffId, $pageId, $linkId, $reason, $note, $stepUpId, $stepUpAction, $logAction, $lockedPages): array {
            $link = null;
            foreach (ClaimRepository::ownerClaimsForPageStrict($pageId) as $owner) {
                if ($owner['claim_id'] === $linkId) {
                    $link = $owner;
                }
            }
            if ($link === null) {
                throw new RelationshipRefusal($stepUpAction === 'cancel_link' ? 'already_cancelled' : 'link_not_found', $stepUpAction === 'cancel_link' ? 409 : 404);
            }
            if (self::lockedForStaff($link['verification_method'])) {
                throw new RelationshipRefusal('wallet_owner_present', 409);
            }
            if (!ValidatorStepUpService::consumeInTransaction($staffId, $stepUpId, $stepUpAction, $pageId, $link['user_id'], 'owner')) {
                throw new RelationshipRefusal('step_up_invalid', 403);
            }

            $result = ClaimRepository::revokeInTransaction($linkId);
            if (!$result['revoked']) {
                throw new RelationshipRefusal('already_cancelled', 409);
            }
            $endedTeams = [];
            foreach (self::withoutOwner(array_intersect($result['bound_page_ids'], $lockedPages)) as $leftPage) {
                $endedTeams[$leftPage] = self::endTeam($leftPage, 'owner_left', ['former_owner_user_id' => $link['user_id']]);
            }
            $appended = Log::append([
                'action'          => $logAction,
                'page_id'         => $pageId,
                'subject_user_id' => $link['user_id'],
                'actor_kind'      => 'staff',
                'actor_user_id'   => $staffId,
                'payload'         => [
                    'prev'    => ['user_id' => $link['user_id'], 'method' => $link['verification_method']],
                    'new'     => null,
                    'reason'  => $reason,
                    'step_up' => 'password+code',
                ],
                'evidence_note'   => $note === '' ? null : $note,
            ]);

            return ['result' => $result, 'appended' => $appended, 'user_id' => $link['user_id'], 'cleared_team' => $endedTeams];
        }, static function (array $done) use ($staffId, $pageId, $linkId, $reason, $logAction): array {
            self::safely('audit', static fn () => AuditLogger::log('validator_' . $logAction, $pageId, ['user_id' => $done['user_id'], 'link_id' => $linkId, 'reason' => $reason], 'page', $staffId));
            // Existing page access checks can still depend on the stored
            // owner. Release now, and keep the aligner as a retry.
            self::safely('revoke_followups', static fn () => ClaimService::afterRevokeCommitted($linkId, $done['result'], $reason, true));
            foreach ($done['result']['mirror_page_ids'] as $lostPage) {
                self::safely('align_schedule', static fn () => PageOwnershipAligner::schedule((int) $lostPage));
            }
            self::announceTeamEnds($done['cleared_team'], 'owner_left');
            self::changed($logAction, $pageId, (int) $done['user_id'], $staffId, $linkId);

            return ['ok' => true];
        }, $lockedPages);

        if (($result['ok'] ?? false) !== true) {
            return self::refused((string) ($result['reason'] ?? 'unavailable'), (int) ($result['status'] ?? 503));
        }

        return ['ok' => true];
    }

    /**
     * Every verified owner of the validator, read under its claim lock (the
     * lock createExclusiveClaim() takes): the validator's own owner rows, and
     * for the requested page and EVERY page bound to the validator, the
     * owners the resolvers see plus the page's own owner rows. Fail-closed.
     *
     * @return list<array{claim_id: int, user_id: int, verification_method: string}>
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    private static function incumbentOwners(int $validatorId, int $pageId): array
    {
        $byClaim = [];
        foreach (ClaimRepository::verifiedOwnerRowsForEntityStrict('validator', $validatorId) as $row) {
            $byClaim[$row['claim_id']] = $row;
        }
        $pages   = ClaimRepository::boundPagesFor('validator', $validatorId);
        $pages[] = $pageId;
        foreach (array_values(array_unique($pages)) as $page) {
            foreach (ClaimRepository::ownerClaimsForPageStrict($page) as $row) {
                $byClaim[$row['claim_id']] = $row;
            }
            foreach (ClaimRepository::verifiedOwnerRowsForEntityStrict('page', $page) as $row) {
                $byClaim[$row['claim_id']] = $row;
            }
        }

        return array_values($byClaim);
    }

    /**
     * An upgraded claim has a new wallet, chain and method. The page rows it
     * wrote before must follow on EVERY bound page: ending a claim finds them
     * by exactly these. Only the member's own rows of the old method change,
     * so a row they hold through another claim stays as it is.
     *
     * @param list<int> $pages bound to the validator and locked in this run
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    private static function bringOwnPageRowsAlong(array $pages, int $userId, string $oldMethod, string $walletAddress, int $chainId): void
    {
        foreach ($pages as $page) {
            foreach (ClaimRepository::verifiedOwnerRowsForEntityStrict('page', $page) as $row) {
                if ($row['user_id'] === $userId && $row['verification_method'] === $oldMethod
                    && ClaimRepository::upsert($userId, 'page', $page, $walletAddress, $chainId, 'operator') === false
                ) {
                    throw new \RuntimeException('page row upgrade failed');
                }
            }
        }
    }

    /**
     * C-a: a team row that became the owner row ends that membership, on the
     * record.
     *
     * @param array<int, string> $converted page id => the team role it had
     * @return array{id: int, seq: int, row_hash: string}|null the last row appended
     */
    private static function appendMembershipEnds(array $converted, int $userId, ?int $actorId, string $actorKind): ?array
    {
        $last = null;
        foreach ($converted as $pageId => $role) {
            $last = Log::append([
                'action'          => 'team_member_removed',
                'page_id'         => (int) $pageId,
                'subject_user_id' => $userId,
                'actor_kind'      => $actorKind,
                'actor_user_id'   => $actorId,
                'payload'         => ['role' => $role, 'reason' => 'became_owner'],
            ]);
        }

        return $last;
    }

    /**
     * A page can be made AFTER its validator was claimed. The claim counts on
     * it at once; this writes the page row a claim writes, so the page also
     * says that it is claimed. Under the relationship locks, and only when
     * exactly one member owns the page and it has no owner row yet. No log
     * row: who owns the validator did not change.
     *
     * @return bool false = could not be done now, ask again; true = done, or nothing to do
     */
    public static function giveNewPageItsOwner(int $pageId): bool
    {
        try {
            $claim = self::claimWithoutPageRow($pageId);
            if ($claim === null) {
                return true;
            }
            $entity = ClaimRepository::claimEntityStrict($claim['claim_id']);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return false;
        }
        if ($entity === null || $entity['entity_type'] !== 'validator') {
            return true;
        }

        $result = ValidatorRelationshipLocks::underLocks($entity['entity_id'], static function () use ($pageId): array {
            // Read again under the locks: the claim may have ended, or its
            // member may have claimed the page meanwhile.
            $claim = self::claimWithoutPageRow($pageId);
            if ($claim === null) {
                return ['written' => false];
            }
            $teamRole = ClaimRepository::teamRoleOnPageForUpdate($claim['user_id'], $pageId);
            if (!ClaimRepository::copyValidatorClaimToPage($claim['claim_id'], $pageId)) {
                return ['written' => false];
            }
            $appended = $teamRole === null ? null : self::appendMembershipEnds([$pageId => $teamRole], $claim['user_id'], null, 'system');

            return ['written' => true, 'appended' => $appended];
        }, static function (array $done) use ($pageId): array {
            if ($done['written'] === true) {
                self::safely('read_model', static fn () => \BCC\Trust\Core\Services\PageReadModelSync::markDirty($pageId));
            }

            return ['ok' => true];
        }, [$pageId]);

        return ($result['ok'] ?? false) === true;
    }

    /**
     * The one claim that owns $pageId while the page has no owner row; null
     * when it has one, or when nobody or more than one member owns it.
     *
     * @return array{claim_id: int, user_id: int, verification_method: string}|null
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    private static function claimWithoutPageRow(int $pageId): ?array
    {
        if ($pageId <= 0 || ClaimRepository::verifiedOwnerRowsForEntityStrict('page', $pageId) !== []) {
            return null;
        }
        $claims = ClaimRepository::ownerClaimsForPageStrict($pageId, false);

        return count(array_unique(array_column($claims, 'user_id'))) === 1 ? $claims[0] : null;
    }

    /** Batches of the page's team one owner change may clear before it gives up (and rolls back). */
    private const MAX_TEAM_CLEAR_ROUNDS = 10;

    /**
     * Does a user other than $userId hold a verified owner row on $page? Then
     * a proof does not take that page: its mirror is skipped and its team
     * is left alone.
     *
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    private static function otherOwnerRowOnPage(int $page, int $userId): bool
    {
        foreach (ClaimRepository::verifiedOwnerRowsForEntityStrict('page', $page) as $row) {
            if ($row['user_id'] !== $userId) {
                return true;
            }
        }

        return false;
    }

    /**
     * A page's team is its owner's: every live team row there ends, active
     * members and invites that can still be accepted (staff invites
     * included). Two reasons:
     *  - `owner_changed` (Phillip, 2026-12-02): a DIFFERENT owner proved the
     *    page or was linked by staff, and starts with no team they did not
     *    choose. On the requested page the new owner's own team row has
     *    already become their owner row (`became_owner`); on another bound
     *    page of a wallet proof it ends here too.
     *  - `owner_left`: the page has no owner any more.
     * Each is revoked with one `team_member_removed` log row (actor
     * 'system'), inside the caller's locked transaction, which appends its
     * own row last. Expired invites are left as they are: they can never be
     * accepted, and reading only live rows keeps the clear within its bound
     * however many of them pile up.
     *
     * `lost_place` is true for an accepted member, who is told after the
     * commit; false for an invite, and for the page's new owner, whose role
     * became the ownership.
     *
     * @param array<string, int> $context extra log payload
     * @return list<array{membership_id: int, user_id: int, role: string, lost_place: bool, appended: array{id: int, seq: int, row_hash: string}}>
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     * @throws \RuntimeException when the team does not clear within the bound
     */
    private static function endTeam(int $pageId, string $reason, array $context): array
    {
        $cleared = [];
        $now     = time();
        for ($round = 0; $round < self::MAX_TEAM_CLEAR_ROUNDS; $round++) {
            $batch = ClaimRepository::liveTeamMembershipsForPageStrict($pageId, $now);
            foreach ($batch as $member) {
                ClaimRepository::updateTeamMembership($member, ['status' => \BCC\Trust\Onchain\ValueObjects\ClaimStatus::REVOKED]);
                $appended  = Log::append(ValidatorTeamService::systemEndEvent($member, $reason, $context));
                $cleared[] = ['membership_id' => $member['membership_id'], 'user_id' => $member['user_id'], 'role' => $member['role'], 'lost_place' => $member['status'] === \BCC\Trust\Onchain\ValueObjects\ClaimStatus::ACTIVE && $member['user_id'] !== ($context['new_owner_user_id'] ?? 0), 'appended' => $appended];
            }
            if (count($batch) < ClaimRepository::TEAM_READ_LIMIT) {
                return $cleared;
            }
        }

        throw new \RuntimeException('The page team did not clear within the bound.');
    }

    /**
     * The pages among $pageIds nobody owns now. A page somebody still owns,
     * or whose owners disagree, is not one: a team ends with the LAST owner.
     * Read fail-closed.
     *
     * @param array<int> $pageIds
     * @return list<int>
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    private static function withoutOwner(array $pageIds): array
    {
        $without = [];
        foreach ($pageIds as $pageId) {
            if (ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId)['state'] === ClaimRepository::OPERATOR_UNCLAIMED
                && !self::otherOwnerRowOnPage($pageId, 0)
            ) {
                $without[] = $pageId;
            }
        }

        return $without;
    }

    /**
     * The PageOwnershipAligner's step for a page nobody owns: end a team that
     * is still there (an account deletion whose claim end did not go
     * through). True when no team is left; false to try again later.
     */
    public static function endTeamOfUnownedPage(int $pageId): bool
    {
        try {
            if (ClaimRepository::liveTeamMembershipsForPageStrict($pageId, time()) === []) {
                return true;
            }
            $validator = ValidatorRepository::findFirstByPageIdStrict($pageId);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return false;
        }
        if ($validator === null) {
            return true; // no validator, no team action: ValidatorTeamService refuses the page
        }

        $result = ValidatorRelationshipLocks::underLocks((int) $validator->validator_id, static function () use ($pageId): array {
            $team = self::withoutOwner([$pageId]) === [] ? [] : self::endTeam($pageId, 'owner_left', []);

            return ['team' => $team] + ($team === [] ? [] : ['appended' => $team[count($team) - 1]['appended']]);
        }, static function (array $done) use ($pageId): array {
            self::announceTeamEnds([$pageId => $done['team']], 'owner_left');

            return ['ok' => true];
        }, [$pageId]);

        return ($result['ok'] ?? false) === true;
    }

    /**
     * After the commit: tell each member whose place on a team ended.
     *
     * @param array<int, list<array{membership_id: int, user_id: int, role: string}>> $teams page id => who
     */
    private static function announceTeamEnds(array $teams, string $reason): void
    {
        foreach ($teams as $pageId => $team) {
            if ($team !== []) {
                self::safely('team_cleared', static fn () => ValidatorTeamService::announceSystemEnds((int) $pageId, $team, $reason));
            }
        }
    }

    /**
     * After an owner claim commits: their bonus (a staff-approved owner earns
     * the operator bonus), the bound pages' read model, the verification hook,
     * and the ownership move for each page.
     *
     * @param list<int> $pages
     */
    private static function afterOwnerGained(int $userId, array $pages): void
    {
        self::safely('bonus', static function () use ($userId): void {
            $ownPage = \BCC\Core\ServiceLocator::resolvePageOwnerResolver()->getPageForOwner($userId);
            if ($ownPage) {
                BonusService::recomputeAndApply((int) $ownPage, $userId);
            }
        });
        foreach ($pages as $pageId) {
            self::safely('read_model', static fn () => \BCC\Trust\Core\Services\PageReadModelSync::markDirty((int) $pageId));
            self::safely('align_schedule', static fn () => PageOwnershipAligner::schedule((int) $pageId));
        }
        self::safely('verification_changed', static fn () => do_action('bcc_trust_verification_changed', $userId));
    }

    /**
     * One post-commit step: the change is COMMITTED, so a failure here is
     * logged and counted, never thrown (it must not report the change as
     * failed).
     */
    private static function safely(string $step, callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'followup_failed');
            \BCC\Core\Log\Logger::error('[bcc-trust] validator relationship follow-up failed', ['step' => $step, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Announce a committed relationship change (notifications listen).
     *
     * ⚠ `$actorKind` decides the AUDIENCE, never the wording. The staff
     * paths and both supersede paths leave it null, which means exactly
     * what it meant before: every administrator plus the member. A member
     * or system end passes its own kind and the dispatcher narrows the
     * audience from there — the rule, and why each case is what it is,
     * lives in one place, {@see
     * \BCC\Trust\Core\Services\NotificationDispatcher::onValidatorRelationshipChanged()}.
     *
     * @param list<int> $replaced
     * @param 'member'|'staff'|'system'|null $actorKind
     */
    private static function changed(string $action, int $pageId, int $subjectUserId, ?int $actorId, int $linkId, array $replaced = [], ?string $actorKind = null, ?string $reason = null): void
    {
        try {
            do_action('bcc_validator_relationship_changed', $action, $pageId, $subjectUserId, $actorId, $linkId, $replaced, $actorKind, $reason);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] relationship change listener failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }

    /** Evidence is text: bounded, valid UTF-8; a reference is an http(s) link. */
    private static function evidenceIsValid(string $note, ?string $ref): bool
    {
        if (!mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > self::MAX_EVIDENCE_NOTE) {
            return false;
        }
        if ($ref === null || $ref === '') {
            return true;
        }
        if (!mb_check_encoding($ref, 'UTF-8') || mb_strlen($ref) > self::MAX_EVIDENCE_REF) {
            return false;
        }
        $parts = parse_url($ref);

        return is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && (string) ($parts['host'] ?? '') !== '';
    }

    /** @return array{ok: false, reason: string, status: int} */
    private static function refused(string $reason, int $status): array
    {
        return ['ok' => false, 'reason' => $reason, 'status' => $status];
    }
}
