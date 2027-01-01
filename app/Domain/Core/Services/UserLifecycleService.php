<?php

namespace BCC\Trust\Core\Services;

use BCC\Core\Media\MemberFolders;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\FeedbackRepository;
use BCC\Trust\Core\Repositories\PageFollowRepository;
use BCC\Trust\Core\Repositories\PageReadModelRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\WatchMetaRepository;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Security\IpResolver;
use BCC\Trust\Core\Support\JwtToken;
use BCC\Trust\Infrastructure\EdgeCache;
use BCC\Trust\Onchain\Repositories\OperatorProfileRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles user lifecycle events: registration, login, deletion, page creation.
 *
 * Migrated from includes/database/hooks.php.
 */
class UserLifecycleService
{
    /** Watch details per statement when an account is deleted. */
    private const WATCH_DETAILS_BATCH = 1000;
    /** How long {@see onUserDeletedWatchDetails()} and {@see onUserDeletedPageWatches()} may each work while somebody waits for the answer. */
    private const WATCH_DETAILS_SECONDS = 3.0;

    private UserSyncService $syncService;
    private ScoreRepository $scoreRepo;

    /**
     * Handles captured on `delete_user` (row + meta still present) for
     * the edge purge on `deleted_user` (row gone — nothing resolvable).
     *
     * @var array<int, string>
     */
    private array $pendingDeleteHandles = [];

    public function __construct(
        UserSyncService $syncService,
        ScoreRepository $scoreRepo
    ) {
        $this->syncService = $syncService;
        $this->scoreRepo   = $scoreRepo;
    }

    /**
     * Register all WordPress lifecycle hooks.
     */
    public function register(): void
    {
        add_action('user_register', [$this, 'onUserRegister']);
        add_action('profile_update', [$this, 'onProfileUpdate'], 10, 2);
        add_action('delete_user', [$this, 'onUserDelete']);
        // Edge purge runs on `deleted_user` (AFTER the wp_users row is
        // gone) so a request racing the purge can't re-cache the member
        // list with the user still present.
        add_action('deleted_user', [$this, 'onUserDeleted']);
        // Priority 10 is the order: bcc-core removes the follow rows of a
        // deleted account at 20, and the watch details are found through them.
        add_action('deleted_user', [$this, 'onUserDeletedWatchDetails'], 10);
        add_action('deleted_user', [$this, 'onUserDeletedPageWatches'], 10);
        add_action('deleted_user', [$this, 'onUserDeletedFeedback']);

        // JWT revocation on credential change outside the BCC REST
        // endpoints (audit H-2 residual). WP core reset_password() fires
        // after_password_reset — this also covers PeepSo's own
        // reset-password shortcode, which calls reset_password(). A password
        // set through wp_update_user() (wp-admin user edit, wp-cli) is caught
        // by the hash diff in onProfileUpdate below. PeepSo's own profile
        // page is NOT: it calls wp_set_password() before wp_update_user(),
        // so the diff sees no change there. A planned follow-up (PR-B2)
        // acts on the wp_set_password action instead.
        add_action('after_password_reset', [$this, 'onPasswordReset'], 10, 1);
        // F-253: wp_set_password() — the in-app change and core
        // reset_password() both go through it — means the member now knows
        // their password. (The wp-admin edit is the hash diff below.)
        add_action('wp_set_password', [$this, 'onPasswordSet'], 10, 2);
        add_action('wp_login', [$this, 'onLogin'], 10, 2);
        add_action('peepso_page_created', [$this, 'onPageCreated']);
        add_action('before_delete_post', [$this, 'onPageDelete'], 10, 1);
        // F-324: purge a post's reach counters on PERMANENT deletion, and
        // with them an article's activity row.
        //
        // ⚠ A SEPARATE handler, not a branch inside onPageDelete: that one
        // returns early unless the post is a `peepso-page`, and member posts
        // are not. Piggybacking there would have silently never fired.
        add_action('before_delete_post', [$this, 'onActivityPostDelete'], 10, 1);

        // PeepSo avatar changes don't trigger WP's profile_update hook.
        // Listen for PeepSo's avatar event to re-evaluate the complete_profile quest.
        add_action('peepso_user_after_change_avatar', [$this, 'onPeepSoAvatarChange']);

        // Retired 2026-11-11: admin_action_bcc_trust_sync_all_users and the
        // wp_ajax_bcc_trust_{sync_user,bulk_sync_users,init_page_score} handlers
        // (no caller anywhere; admin-nonce + manage_options only). The Repair
        // page keeps admin_post_bcc_trust_sync_users (RepairService).

        // NOTE: bcc_trust_archive_activity_event hook removed — retired cron, never scheduled.
        // NOTE: bcc_quest_complete_share_x and bcc_quest_disconnect AJAX handlers
        // retired in the FSE/blocks cleanup — replace with REST endpoints if/when
        // the quest UI returns in Next.js.
    }

    public function onUserRegister(int $userId): void
    {
        $this->syncService->sync($userId);
    }

    /**
     * WP `profile_update` — fires on every profile save. The second arg is
     * the pre-update WP_User snapshot (accepted_args=2).
     *
     * @param \WP_User|mixed $oldUserData pre-update user row, when supplied
     */
    public function onProfileUpdate(int $userId, mixed $oldUserData = null): void
    {
        $this->syncService->sync($userId);

        // Revoke bearer JWTs when the PASSWORD actually changed (audit H-2
        // residual). profile_update fires on every save, so diff the stored
        // hash — bumping the token version unconditionally would log the
        // user out of the frontend on any profile edit. This closes the
        // path where a password changes OUTSIDE the BCC REST endpoints
        // through wp_update_user() (wp-admin user edit, wp-cli), which those
        // endpoints' point-wise revokes don't cover. It does NOT catch
        // PeepSo's profile page, which writes the password with
        // wp_set_password() first, so the stored hash already matches here
        // (planned follow-up PR-B2: the wp_set_password action).
        if ($oldUserData instanceof \WP_User) {
            $fresh = get_userdata($userId);
            if ($fresh instanceof \WP_User
                && is_string($fresh->user_pass)
                && $fresh->user_pass !== $oldUserData->user_pass
            ) {
                JwtToken::revokeAllForUser($userId);
                AccountRecoveryService::markHasPassword($userId);
                // A password set by staff (wp-admin user-edit, or wp-cli
                // through wp_update_user) is a rotation like any other: the
                // emailed sign-in proofs end with it, as the tokens do.
                self::voidEmailProofsOrWarn($userId, 'password set outside the app');
            }

            // H1: an email change made OUTSIDE PendingEmailService (core REST
            // /wp/v2/users, wp-admin profile.php / user-edit.php, any plugin
            // calling wp_update_user) puts an address nobody proved into
            // user_email, while the account's '1' still vouched for the OLD
            // one. OAuth links a Google sign-in into an account by email
            // whenever that flag is '1', so a member could point their
            // account at someone else's address and receive that person's
            // first Google sign-in. Revoke the verification instead.
            if ($fresh instanceof \WP_User) {
                $this->revokeUnprovenEmail($userId, (string) $oldUserData->user_email, (string) $fresh->user_email);
            }
        }

        // Attempt to auto-complete the profile quest whenever the user
        // saves their profile. The quest signal is validated server-side
        // by QuestValidator::validateCompleteProfile() which checks
        // PeepSo avatar + display name + bio/social link — so firing
        // the signal on every save is safe (no-op if conditions aren't met).
        do_action('bcc_trust_quest_signal', $userId, 'complete_profile');
    }

    /**
     * H1: user_email went from $oldEmail to $newEmail. Unless that write was
     * PendingEmailService's own (a proven address, marked while it writes),
     * the new address is unproven: revoke the account's email verification
     * (flag '0', pending code burned, emailed links voided). The audit entry
     * carries no address.
     */
    private function revokeUnprovenEmail(int $userId, string $oldEmail, string $newEmail): void
    {
        if (strtolower(trim($newEmail)) === strtolower(trim($oldEmail)) || PendingEmailService::isOwnWrite($userId, $newEmail)) {
            return;
        }

        AuthSupport::revokeEmailVerification($userId);
        \BCC\Core\Log\Logger::audit('email_verification_revoked', [
            'user_id' => $userId,
            'via'     => 'profile_update',
        ]);
    }

    /**
     * WP `after_password_reset` — fires from core reset_password(), used by
     * WP's own reset flow AND PeepSo's reset-password shortcode. Revoke
     * every bearer JWT so a token stolen before the reset can't outlive it,
     * then end every emailed sign-in proof mailed before it (the verify links
     * and the pending email code, AuthSupport::voidEmailProofsAfterRotation()):
     * each one signs its account in, so none may outlive a reset either.
     * WP passes ($user, $new_pass); only the user is needed.
     *
     * An account still waiting on its email confirmation loses its pending
     * link and code here WITHOUT being confirmed (unlike the app's route,
     * which confirms a pure email sign-up); the member asks for a new link,
     * which goes to the same inbox.
     *
     * The app's own POST /auth/reset-password also calls reset_password(),
     * after it has already revoked the tokens and ended the emailed proofs
     * (before its password write, where a failure can still be refused).
     * This hook covers a reset finished anywhere else; on the app's path the
     * second bump and burn are harmless. Here the password is already
     * written, so nothing can be refused: the code is burned even when the
     * link void did not land, a void that did not land is logged, and the
     * tokens are revoked either way.
     *
     * @param \WP_User|mixed $user
     */
    public function onPasswordReset(mixed $user): void
    {
        if (!$user instanceof \WP_User) {
            return;
        }
        $userId = (int) $user->ID;

        JwtToken::revokeAllForUser($userId);

        self::voidEmailProofsOrWarn($userId, 'password reset');
    }

    /**
     * End $userId's emailed sign-in proofs after a password was already
     * written (AuthSupport::voidEmailProofsAfterRotation(): the code is burned
     * whatever the link void's result). Nothing can be refused at that point,
     * so a void that did not land is logged, with the user id only; a code
     * that could not be burned is logged by AuthSupport::burnEmailOtp().
     */
    private static function voidEmailProofsOrWarn(int $userId, string $what): void
    {
        if (!AuthSupport::voidEmailProofsAfterRotation($userId)) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] ' . $what . ': verify links not voided; links mailed before it still work', [
                'user_id' => $userId,
            ]);
        }
    }

    /**
     * WP `wp_set_password` (WP 6.2+) — ($password, $user_id). F-253: a set
     * password is one the member knows, so the settings forms stop treating
     * the account as wallet-only. The plaintext is never touched.
     */
    public function onPasswordSet(mixed $password, mixed $userId): void
    {
        unset($password);
        // Creating an account sets a password, but that is not the member
        // setting one: AccountRecoveryService::createAccount() writes the
        // record itself.
        if (AccountRecoveryService::isCreatingAccount()) {
            return;
        }
        AccountRecoveryService::markHasPassword((int) $userId);
    }

    /**
     * PeepSo avatar change — re-evaluate the complete_profile quest.
     * PeepSo passes (user_id, thumb_path, full_path, orig_path).
     */
    public function onPeepSoAvatarChange(int $userId): void
    {
        do_action('bcc_trust_quest_signal', $userId, 'complete_profile');
    }

    /**
     * Remove every attestation tied to an account that is being (or has
     * been) deleted: rows the user cast AND rows cast against the user's
     * profile (target_kind='user_profile'). The ONE implementation, for
     * account deletion and for the orphan prune CLI
     * (`wp bcc-trust attestations prune-orphans`).
     *
     * The distinct targets the user actively backed are snapshotted FIRST so
     * their scores can be re-synthesized after the delete — with the
     * endorsement_count denorm + attestation_bonus both sourced from
     * attestations, a deleted user's vouches must stop counting
     * immediately, not at the next nightly decay sweep.
     *
     * When that list can't be read, NOTHING is deleted and the answer is
     * false. Deleted without it, the vouches would be gone while the targets
     * kept their points, with no row left to find them by. The rows that stay
     * are what `wp bcc-trust attestations prune-orphans` looks for, and it
     * runs this same cleanup. Nothing runs that command by itself, so the log
     * line names it.
     *
     * The account's saved reliability row goes too, once its own vouches are
     * gone. Before that the nightly job would only write it again. If only
     * that row stays, prune-orphans doesn't find the account again (it looks
     * for vouches); the nightly job sets the row to zero.
     *
     * The repository answers per leg (and logs each failed one):
     *   - CAST leg did not run: the rows the user cast still count, so
     *     there is nothing to recompute. Answers false and skips it;
     *   - TARGETED leg did not run: the cast rows ARE gone, so their
     *     targets are still re-synthesized; answers false afterwards, as the
     *     rows cast against the profile survive.
     */
    public function purgeAttestationsFor(int $userId): bool
    {
        $plugin = Plugin::instance();

        try {
            $activeCasts = $plugin->attestationRepository()->listActiveByAttestor($userId, 5000, true);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] user-delete attestation purge skipped: the backed targets could not be read; run `wp bcc-trust attestations prune-orphans` once the account is gone', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }

        $castTargets = [];
        foreach ($activeCasts as $row) {
            $castTargets[$row->target_kind . ':' . $row->target_id] = [$row->target_kind, $row->target_id];
        }

        $legs = $plugin->attestationRepository()->deleteForUser($userId);
        if (!$legs['cast']) {
            \BCC\Core\Log\Logger::error('[bcc-trust] user-delete attestation purge failed — target recompute skipped; run `wp bcc-trust attestations prune-orphans` once the account is gone', [
                'user_id' => $userId,
            ]);
            return false;
        }

        foreach ($castTargets as [$targetKind, $targetId]) {
            try {
                $plugin->attestationScoreSynthesis()->recomputeFor($targetKind, $targetId);
            } catch (\Throwable $e) {
                \BCC\Core\Log\Logger::error('[bcc-trust] user-delete attestation recompute failed', [
                    'target_kind' => $targetKind,
                    'target_id'   => $targetId,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        $rowGone = $plugin->attestorReliabilityCacheRepository()->deleteForUser($userId);
        if (!$rowGone) {
            \BCC\Core\Log\Logger::error('[bcc-trust] user-delete reliability row was not deleted', [
                'user_id' => $userId,
            ]);
        }

        return $legs['targeted'] && $rowGone;
    }

    /**
     * An operator profile is deleted with its account: the shared texts, the
     * texts for single pages, and the logo.
     *
     * WordPress removes a deleted member's pictures itself, except when staff
     * hand the member's content to somebody else. So the logo goes here, by
     * the one rule for uploaded pictures (the member's own, and used nowhere
     * else).
     *
     * A failure is logged, without the member's number, and never stops the
     * deletion of the account.
     */
    public function deleteOperatorProfileOf(int $userId): void
    {
        $complete = false;
        try {
            ['complete' => $complete, 'logo_attachment_id' => $logoId] = (new OperatorProfileRepository())->deleteForUser($userId);
            if ($logoId !== null) {
                Plugin::instance()->storedPictureRemovalService()->releaseAttachment($logoId, $userId);
            }
        } catch (\Throwable $e) {
            $complete = false;
            \BCC\Core\Log\Logger::warning('[bcc-trust] a deleted member\'s operator logo was not checked', ['error' => $e->getMessage()]);
        }
        if (!$complete) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] a deleted member\'s operator profile was not completely removed');
        }
    }

    public function onUserDelete(int $userId): void
    {
        // Before anything else goes: from here on nobody can take the
        // member's handles. A list that can't be written doesn't stop the
        // deletion; it is logged.
        GoneHandles::remember($userId);

        $plugin = Plugin::instance();

        // Capture the public handle while usermeta still exists — the
        // deleted_user purge below needs it to target the profile URL.
        $handle = get_user_meta($userId, 'bcc_handle', true);
        if (!is_string($handle) || $handle === '') {
            $user   = get_userdata($userId);
            $handle = $user instanceof \WP_User ? $user->user_nicename : '';
        }
        $this->pendingDeleteHandles[$userId] = $handle;

        // Remove the user's active votes through the single removal path, so
        // the pages they voted on are recalculated (F-81: this path used to
        // soft-delete with no recalc at all, leaving phantom scores) and the
        // vote ids are audited. Dispute-removed votes keep their status.
        // A failure must not block the WordPress account deletion itself:
        // it is logged loudly instead.
        try {
            $plugin->voteRemovalService()->removeVotesCastBy([$userId], 'user_deleted_votes', get_current_user_id());
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] onUserDelete vote removal failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        }

        // Endorsement parity: the legacy endorsements table is retired.
        // The user's vouch/stand_behind footprint is removed by the
        // attestationRepository()->deleteForUser() call below (rows they
        // cast AND rows cast against their profile), which also stops the
        // attestation-backed endorsement_count denorm from counting them
        // on the next per-target recompute.

        // Hard-delete analytics data
        //
        // F-324 post reach: the table is POST-keyed, so unlike every other
        // purge here this cannot be one user-keyed DELETE — the member's
        // act_ids are resolved first (authorship lives on
        // `wp_posts.post_author`, not on the activities table). Batched so a
        // prolific member cannot turn account deletion into one long lock,
        // and bounded so a repository that keeps answering "more" can never
        // spin here.
        $reachBatches = 0;
        while ($reachBatches < 50) {
            $purged = \BCC\Trust\Core\Repositories\PostReachRepository::deleteForAuthor($userId);
            if ($purged === null) {
                \BCC\Core\Log\Logger::error('[bcc-trust] post-reach purge failed on user delete', [
                    'user_id' => $userId,
                    'batches' => $reachBatches,
                ]);
                break;
            }
            if ($purged === 0) {
                break;
            }
            $reachBatches++;
        }

        $plugin->userInfoRepository()->deleteByUserId($userId);
        // Architecture A: the member's trust now lives on their self-page
        // score row, not the legacy reputation snapshot — delete that instead.
        $plugin->scoreRepository()->deleteSelfPage(
            MemberSelfPageService::selfPageId($userId)
        );
        (new \BCC\Trust\Core\Repositories\DeviceFingerprintRepository())->deleteForUser($userId);
        $plugin->fraudAnalysisRepository()->deleteForUser($userId);

        // Delete edges where user is source or target
        $plugin->edgeRepository()->deleteByUser($userId);

        // Clean up additional tables not covered by the above repositories.
        PageReadModelRepository::deleteUserData($userId, [
            TableRegistry::questLog()    => 'user_id',
            TableRegistry::patterns()    => 'user_id',
            TableRegistry::suspensions() => 'user_id',
            TableRegistry::pageFlags()   => 'user_id',
            TableRegistry::scoreEvents() => 'actor_user_id',
            // F-618: the digest send ledger. Its TTL would age these out
            // within two windows anyway, but erasure must not wait on a
            // retention sweep, and the schema docblock promises the row
            // goes with the member.
            TableRegistry::digestSends() => 'user_id',
        ]);

        // Identity verifications (github / x / wallet).
        $plugin->verificationRepository()->deleteForUser($userId);

        // Push subscriptions.
        (new \BCC\Trust\Core\Repositories\PushSubscriptionRepository())->deleteAllForUser($userId);

        // Trust attestations: rows the user cast AND rows cast against the
        // user's profile, then the targets they backed are re-synthesized.
        $this->purgeAttestationsFor($userId);

        // Dispute footprint: panel seats, credited participations, and
        // user-reports in both directions (reporter + reported). Dispute
        // rows themselves are page-scoped and survive — see deleteForUser.
        \BCC\Trust\Disputes\Repositories\DisputeRepository::deleteForUser($userId);

        // On-chain wallet data. NFT holdings have no user_id of their own —
        // they resolve ownership via a join to wallet_links, so they MUST be
        // deleted BEFORE the wallet links are removed (otherwise the join
        // finds nothing and the holdings orphan). Selections key on user_id
        // directly. Claims and onchain signals also key on user_id.
        \BCC\Trust\Onchain\Repositories\NftHoldingsRepository::deleteForUser($userId);
        \BCC\Trust\Onchain\Repositories\NftSelectionRepository::deleteForUser($userId);
        // F-521: revoke-and-release each verified claim (audited, frees the
        // page it granted), then purge the rows. See purgeForDeletedUser().
        // The initiator is read once here, at the boundary: the member
        // deleting their own account, a staff member, or the system.
        [$claimActorKind, $claimActorId] = \BCC\Trust\Onchain\Services\ClaimService::initiatorFor($userId, get_current_user_id());
        \BCC\Trust\Onchain\Services\ClaimService::purgeForDeletedUser($userId, $claimActorKind, $claimActorId);
        // After the claims: without one, nobody can save this profile again.
        $this->deleteOperatorProfileOf($userId);
        \BCC\Trust\Onchain\Repositories\WalletRepository::deleteForUser($userId);
        // ⛔ NOT a duplicate of the purge above. A claim that is being written
        // locks its wallet link, so the delete of the links waits for it: a
        // claim written after the first purge is there by now, and only this
        // one ends it. The first has to stay too, because a revoke finds some
        // pages through the wallet link. Not covered: such a page, when its
        // claim is only found here, and a claim that needs no wallet link
        // (a staff approval) and is written after this line.
        \BCC\Trust\Onchain\Services\ClaimService::purgeForDeletedUser($userId, $claimActorKind, $claimActorId);

        // Wallet signals: delegate to onchain-signals via contract.
        \BCC\Trust\Core\Repositories\WalletSignalRepository::deleteForUser($userId);
    }

    /**
     * WP `deleted_user` — the wp_users row is gone. Purge the LiteSpeed
     * edge entries that still show the user: the anon member directory
     * (tag) and the user's own profile REST URL (best-effort — query
     * variants fall back to the 15s/ttl_rest bound). Without this, the
     * edge serves the deleted member until its configured TTL expires;
     * `wp cache flush` never reaches it.
     *
     * ⚠ Both purges are INERT today: the directory and the profile route
     * are /bcc/v1 routes, which EdgeCache::init() keeps out of the edge
     * (see EdgeCache::TAG_MEMBERS). They stay so they work again if that
     * exclusion is lifted.
     */
    public function onUserDeleted(int $userId): void
    {
        EdgeCache::purge(EdgeCache::TAG_MEMBERS);

        $handle = $this->pendingDeleteHandles[$userId] ?? '';
        unset($this->pendingDeleteHandles[$userId]);
        if ($handle !== '') {
            EdgeCache::purgeUrl(rest_url('bcc/v1/users/' . rawurlencode($handle)));
        }
    }

    /**
     * WP `deleted_user`: what the member told the team goes too.
     *
     * If that fails it is logged, and the daily clean-up deletes the rows:
     * it takes every row whose member has no account.
     */
    public function onUserDeletedFeedback(int $userId): void
    {
        if (!(new FeedbackRepository())->deleteForMember($userId)) {
            \BCC\Core\Log\Logger::error('[bcc-trust] a deleted member\'s feedback was not removed', ['user_id' => $userId]);
        }
    }

    /**
     * WP `deleted_user`: the details of the watches this member made or got
     * go (when, at which tier, in which batch).
     *
     * The account is already deleted, so a failure is logged and stops
     * nothing.
     */
    public function onUserDeletedWatchDetails(int $userId): void
    {
        $answer = 'refused';
        // The account must be PROVEN gone; a lookup that failed is not proof.
        if ($userId > 0 && MemberFolders::isGone($userId)) {
            $until      = microtime(true) + self::WATCH_DETAILS_SECONDS;
            $repository = new WatchMetaRepository();
            try {
                do {
                    $found = $repository->deleteForMember($userId, self::WATCH_DETAILS_BATCH);
                } while ($found === self::WATCH_DETAILS_BATCH && microtime(true) < $until);
                $answer = $found === self::WATCH_DETAILS_BATCH ? 'more' : 'done';
            } catch (RepositoryReadFailure) {
                $answer = 'failed';
            }
        }
        if ($answer !== 'done') {
            \BCC\Core\Log\Logger::warning('[bcc-trust] a deleted member\'s watch details were not all removed', ['answer' => $answer]);
        }
    }

    /**
     * WP `deleted_user`: the pages this member watched are watched by one
     * member less.
     *
     * The account is already deleted, so a failure is logged and stops
     * nothing.
     */
    public function onUserDeletedPageWatches(int $userId): void
    {
        $answer = 'refused';
        // The account must be PROVEN gone; a lookup that failed is not proof.
        if ($userId > 0 && MemberFolders::isGone($userId)) {
            $until      = microtime(true) + self::WATCH_DETAILS_SECONDS;
            $repository = new PageFollowRepository();
            try {
                do {
                    $pages   = $repository->findRowsOfMember($userId);
                    $deleted = $repository->deleteByIds(array_keys($pages));
                    if ($deleted === false) {
                        break;
                    }
                    array_map(PageReadModelSync::markDirty(...), $pages);
                } while (count($pages) === PageFollowRepository::DELETE_BATCH && microtime(true) < $until);
                $answer = match (true) {
                    $deleted === false                                  => 'failed',
                    count($pages) === PageFollowRepository::DELETE_BATCH => 'more',
                    default                                             => 'done',
                };
            } catch (RepositoryReadFailure) {
                $answer = 'failed';
            }
        }
        if ($answer !== 'done') {
            \BCC\Core\Log\Logger::warning('[bcc-trust] a deleted member\'s page watches were not all removed', ['answer' => $answer]);
        }
    }

    /**
     * Clean up trust data when a PeepSo page (post) is permanently deleted.
     *
     * Only acts on 'peepso-page' post type. Soft-deletes votes
     * (preserving audit trail), hard-deletes scores, flags, score
     * events, read model, dirty queue entries, watches, and the page-target
     * attestations (the endorse-shaped signal since the legacy
     * endorsements-table retirement).
     */
    public function onPageDelete(int $postId): void
    {
        $post = get_post($postId);
        if (!$post || $post->post_type !== 'peepso-page') {
            return;
        }

        $plugin = Plugin::instance();

        // Soft-delete all votes on this page.
        PageReadModelRepository::softDeleteVotesForPage($postId);

        // Hard-delete derived/materialized data (no audit value).
        PageReadModelRepository::deletePageData($postId, [
            TableRegistry::scores()       => 'page_id',
            TableRegistry::scoreVelocity() => 'page_id',
            TableRegistry::pageFlags()     => 'page_id',
            TableRegistry::scoreEvents()   => 'page_id',
            TableRegistry::dirtyQueue()    => 'page_id',
            TableRegistry::pageReadModel() => 'page_id',
            TableRegistry::pageFollows()   => 'page_id',
        ]);

        // Disputes attached to this page — cascade panel + participation
        // children FIRST, then the disputes, in one transaction (the SQL
        // lives in the Disputes domain per §1).
        \BCC\Trust\Disputes\Repositories\DisputeRepository::deleteForPage($postId);

        // Card-attestations cast AGAINST this page (validator/project/creator
        // target_kinds key target_id = page_id) and the §J.8 divergence-state
        // sidecar rows for the same page-keyed kinds.
        $plugin->attestationRepository()->deleteForPageTarget($postId);
        $plugin->targetDivergenceStateRepository()->deleteForPageTarget($postId);

        // Invalidate caches.
        $plugin->scoreRepository()->invalidateCache($postId);
    }

    /**
     * F-324 — drop a post's reach counters, and an article's activity row,
     * when the post is PERMANENTLY deleted.
     *
     * ⚠⚠ PERMANENT ONLY, deliberately. `PostsService::deletePost()` calls
     * `wp_trash_post()`, which is recoverable — so trashing a post keeps its
     * analytics and restoring it brings them back intact. Cascading on
     * trash would make a reversible action irreversibly destroy the
     * counters, which is the one thing a restore cannot undo.
     *
     * ⚠ No post-type filter. The id is handed to
     * `PostReachRepository::deleteForWpPost()`, which resolves it through
     * the indexed `act_external_id` and deletes nothing when there is no
     * activity behind it. Filtering here would mean hard-coding PeepSo's
     * CPT list (status, photo, gif, …) and silently missing any type added
     * later — a cheap indexed lookup on a rare event is the better trade.
     *
     * Dedupe rows are intentionally NOT purged here: they are at most 48
     * hours from expiry anyway, and deleting by post would add an extra
     * scan on a table whose only index is on `seen_at`.
     *
     * It then removes a BLOG's activity row. An article keeps one row for
     * life, through draft and trash, so this is the only place it goes.
     * PeepSo does not do it: on `before_delete_post` it cleans up only its
     * own embeds of WordPress articles, and its own delete removes only its
     * own module's rows. The module in the WHERE (204) leaves every other
     * row alone.
     *
     * ⚠ THE ROW GOES LAST: the reach purge finds the act_id through it.
     */
    public function onActivityPostDelete(int $postId): void
    {
        if ($postId <= 0) {
            return;
        }

        $deleted = \BCC\Trust\Core\Repositories\PostReachRepository::deleteForWpPost($postId);

        if ($deleted === null) {
            // Fail loud in the log, never block the deletion itself.
            \BCC\Core\Log\Logger::error('[bcc-trust] post-reach purge failed on permanent delete', [
                'wp_post_id' => $postId,
            ]);
        }

        $rows = (new \BCC\Trust\Core\Repositories\PeepSoActivityWriter())->deleteForExternal('blog', $postId);

        if ($rows === null) {
            \BCC\Core\Log\Logger::error('[bcc-trust] blog activity row not removed on permanent delete', [
                'wp_post_id' => $postId,
            ]);
        }
    }

    public function onLogin(string $userLogin, \WP_User $user): void
    {
        $ip = IpResolver::getClientIp();
        update_user_meta($user->ID, 'bcc_trust_last_ip', $ip);
        // The bcc_trust_last_login usermeta write retired here (Rank
        // Phase 1): RankLoginListener's login_days row is the canonical
        // login record, and DormancyDetector reads it. The stale meta
        // rows are drained by the cleanup_last_login_usermeta migration.
        $this->syncService->sync($user->ID);
    }

    public function onPageCreated(int $pageId): void
    {
        $ownerId = (int) \BCC\Trust\Core\Services\PeepSoPageResolver::getOwnerId($pageId);
        if (!$ownerId) {
            $post = get_post($pageId);
            $ownerId = $post ? (int) $post->post_author : 0;
        }

        if (!$ownerId || !$pageId) {
            return;
        }

        $this->scoreRepo->initializeForPage($pageId, $ownerId);
    }

    /**
     * Archive old activity logs (90+ days) to archive table.
     */
    public function archiveActivity(): void
    {
        if (get_transient('bcc_archive_lock')) {
            return;
        }
        set_transient('bcc_archive_lock', 1, HOUR_IN_SECONDS);

        try {
            $auditLogRepo = new \BCC\Trust\Core\Repositories\AuditLogRepository();
            $auditLogRepo->archiveBatch(5000);
        } finally {
            delete_transient('bcc_archive_lock');
        }
    }
}
