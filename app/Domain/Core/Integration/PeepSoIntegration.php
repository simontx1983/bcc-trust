<?php

namespace BCC\Trust\Core\Integration;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Services\PeepSoPageResolver;
use BCC\Trust\Core\Support\Formatting;
use BCC\Core\PeepSo\PeepSoAddPostGuard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * PeepSo Pages integration for the Trust Engine.
 *
 * Data-sync only: page creation/deletion/save/owner-change hooks and
 * email-verification mirroring. UI rendering moved to Next.js.
 */
class PeepSoIntegration
{
    private ScoreRepository $scoreRepo;
    private UserInfoRepository $userInfoRepo;
    /** @var array<int, true> Author resets whose owner bookkeeping is handled by releaseClaimedPage(). */
    private array $releasingPages = [];

    public function __construct(
        ScoreRepository    $scoreRepo,
        UserInfoRepository $userInfoRepo
    ) {
        $this->scoreRepo    = $scoreRepo;
        $this->userInfoRepo = $userInfoRepo;
    }

    /**
     * Register all PeepSo hooks. Called from bootstrap.
     */
    public function register(): void
    {
        add_action('peepso_page_after_create', [$this, 'onPageCreated'], 10, 2);
        add_action('peepso_page_after_delete', [$this, 'onPageDeleted']);
        add_action('save_post_peepso-page', [$this, 'onPageSaved'], 10, 3);
        add_filter('peepso_page_create_response', [$this, 'onPageCreateResponse']);

        // System-minted placeholder pages (ValidatorPageMinter) start with
        // post_author=0 because nobody owned them at mint time. On a verified
        // claim, transfer authorship to the claimer so WP-native /wp-admin
        // listings, peepso byline rendering, and post_count queries
        // attribute the page correctly. Idempotent: only fires when the page
        // is currently author-0; already-owned pages are left alone.
        add_action('bcc_page_claimed', [$this, 'onPageClaimed'], 20, 2);

        // Retry for the LAST steps ALONE, fired by
        // PagesEndpoint::dispatchPageClaimed() when a resubmitted claim
        // finds the ownership transfer already done. onPageClaimed() moves
        // `post_author` first, and the dispatcher gates its re-fire on
        // `post_author === 0`, so nothing would otherwise come back for the
        // owner's membership row and the watches a new owner ends. Same
        // priority as the subscriber it repairs.
        add_action('bcc_page_claim_followers_drain', [$this, 'onClaimFollowersDrain'], 20, 2);

        // Email verification is delegated to PeepSo. When a user completes
        // activation via their shortcode flow, PeepSo fires this action with
        // a PeepSoUser instance; we mirror the verified state into
        // bcc_trust_user_info.is_verified so downstream trust logic
        // (VoteEligibilityChecker, FraudDetector) sees it.
        add_action('peepso_register_verified', [$this, 'onEmailVerified'], 10, 1);
    }

    // ── Lifecycle hooks ─────────────────────────────────────────────────

    /**
     * PeepSo fires `peepso_register_verified` after a successful activation
     * (peepso/classes/registershortcode.php::activate_account). Mirror the
     * verified state into user_info so the trust engine's own checks pass,
     * then fan out to downstream listeners.
     *
     * @param mixed $wpuser PeepSoUser instance with ID/get_user_id().
     */
    public function onEmailVerified($wpuser): void
    {
        $userId = 0;
        if (is_object($wpuser)) {
            if (method_exists($wpuser, 'get_user_id')) {
                $userId = (int) $wpuser->get_user_id();
            } elseif (isset($wpuser->ID)) {
                $userId = (int) $wpuser->ID;
            }
        }

        if ($userId <= 0) {
            return;
        }

        try {
            Plugin::instance()->userInfoRepository()->updateVerificationStatus($userId, true);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] onEmailVerified: updateVerificationStatus failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            return;
        }

        AuditLogger::verificationComplete($userId);

        // Fire the read-model sync action (listened to by PageReadModelSync::onOwnerDataChanged)
        // so the owner's pages pick up the new is_verified flag without waiting for the
        // daily full sync. Same action XVerificationService/GitHubVerificationService use.
        do_action('bcc_trust_verification_changed', $userId);

        // Domain extensibility point (kept for third-party listeners).
        do_action('bcc_trust_user_verified', $userId);
    }

    public function onPageCreated(int $pageId, int $userId): void
    {
        $this->scoreRepo->createDefault($pageId, $userId);
        $this->userInfoRepo->incrementPageCount($userId, $pageId);

        // Eagerly sync the read model so brand-new pages are immediately
        // visible in /discover and have trust data in /search — rather than
        // waiting for the first vote or the daily full sync.
        Plugin::instance()->pageReadModelRepository()->syncPage($pageId);

        AuditLogger::log('page_created', $pageId, [
            'user_id' => $userId,
            'action'  => 'create',
        ], 'page');
    }

    public function onPageDeleted(int $pageId): void
    {
        $ownerId = $this->scoreRepo->getPageOwnerId($pageId);

        $this->scoreRepo->delete($pageId);

        if ($ownerId) {
            $this->userInfoRepo->decrementPageCount($ownerId, $pageId);
        }
    }

    /**
     * Transfer authorship from `post_author=0` to the claimer on a
     * verified claim. Only fires for system-minted placeholder pages
     * (ValidatorPageMinter and any future on-chain entity placeholders);
     * pages with a real author are left alone so a re-claim attempt
     * can never overwrite the existing owner.
     *
     * The trust-engine source of truth for "who claimed this" remains
     * the bcc_onchain_claims table — this handler is purely so WP-native
     * surfaces (/wp-admin, post_author queries, PeepSo byline rendering)
     * agree with what the claim flow already established.
     *
     * Hooked at priority 20 so BonusService::applyClaimBonus (10) has
     * already run and read scoreRepo state under the pre-claim author.
     *
     * The claim is read again right before anything here is written: it is
     * committed before this runs, and the wallet behind it can be removed in
     * between. Without a claim, or when it can't be read, nothing changes
     * hands and the page stays as it is.
     *
     * And once more after the writes: a removal that finished in the middle
     * found a page that wasn't theirs yet and released nothing. A claim that
     * is gone by then frees the page here, through releaseClaimedPage().
     *
     * The claim's bonus is on the page before this runs. A page that ends up
     * without an owner here doesn't keep it.
     */
    public function onPageClaimed(int $userId, int $pageId): void
    {
        if ($userId <= 0 || $pageId <= 0) {
            return;
        }

        $currentAuthor = (int) get_post_field('post_author', $pageId);
        if ($currentAuthor !== 0) {
            // ⛔ DELIBERATELY NO AUTOMATIC TRANSFER.
            //
            // A page keeps its owner. Nothing here moves `post_author`, and
            // nothing moves the owner-keyed `bcc_trust_page_scores` row.
            //
            // The condition this guards is real: claims are deleted when a
            // wallet is disconnected or an account is removed, which frees
            // the exclusive operator slot — so a DIFFERENT user can later
            // hold the only verified claim on this validator while the page
            // still belongs to the original claimer. Transferring on its own
            // would take a page away from a live account and strand that
            // account's score row, and a routine key rotation would trigger
            // it. So the mismatch is REPORTED, not resolved.
            //
            // Reassignment, if it is ever wanted, is an explicit operator- or
            // admin-initiated action that also decides what happens to the
            // previous owner's score row.
            if ($currentAuthor !== $userId) {
                \BCC\Core\Log\Logger::warning(
                    '[bcc-trust] page_claimed by a user who is not the page author — ownership left unchanged',
                    [
                        'page_id'        => $pageId,
                        'claiming_user'  => $userId,
                        'current_author' => $currentAuthor,
                        'note'           => 'no automatic transfer by design; needs an explicit reassignment decision',
                    ]
                );
            } else {
                // F-299: already this user's page — make sure the PeepSo
                // owner row exists too (idempotent; heals pre-F-299 claims).
                if (self::claimStillStands($userId, $pageId) === true) {
                    self::ensurePageOwnerMembership($pageId, $userId);
                    if (self::claimStillStands($userId, $pageId) === false) {
                        $this->releaseClaimedPage($pageId, $userId);
                        self::clearBonusWithoutOwner($pageId);
                    }
                }
            }

            return;
        }

        $stands = self::claimStillStands($userId, $pageId);
        if ($stands === false) {
            self::clearBonusWithoutOwner($pageId);
        }
        if ($stands !== true) {
            return;
        }

        // F-361 — pinned: `wp_update_post()` calls `wp_insert_post()`,
        // which fires the `wp_insert_post` action, where third-party
        // listeners run. This write must stay inside `pinOnly`.
        // Rationale: F-361 (private tracker).
        $update = PeepSoAddPostGuard::pinOnly(
            [], // a page author change drives nothing through the request
            static fn () => wp_update_post([
                'ID'          => $pageId,
                'post_author' => $userId,
            ], true)
        );

        if (is_wp_error($update)) {
            \BCC\Core\Log\Logger::error('[bcc-trust] onPageClaimed: wp_update_post failed', [
                'page_id' => $pageId,
                'user_id' => $userId,
                'error'   => $update->get_error_message(),
            ]);
            return;
        }

        $this->userInfoRepo->incrementPageCount($userId, $pageId);

        // F-334: a page freed by a revoked claim keeps its score rows: at
        // owner 0 since the release moves them (owner-0), or still keyed to
        // the previous owner if that move failed. The new operator takes the
        // page over, its score history included. A page claimed for the first
        // time has no score row (an unowned page cannot get one), so this is
        // a no-op there.
        $previousScoreOwner = $this->scoreRepo->getPageOwnerId($pageId);
        if ($previousScoreOwner !== $userId
            && ($previousScoreOwner > 0 || $this->scoreRepo->existsForPage($pageId))
        ) {
            $this->scoreRepo->updateOwner($pageId, $userId);
            AuditLogger::log('page_owner_changed', $pageId, [
                'old_owner' => $previousScoreOwner,
                'new_owner' => $userId,
                'via'       => 'claim_after_release',
            ], 'page');
        }

        // F-299: record the claimer as the page's PeepSo OWNER too. Every
        // directory and card owner signal (the /members VALIDATORS filter
        // and chip counts, owned-page counts on member cards) reads the
        // `peepso_page_members` `member_owner` row, and moving post_author
        // alone never wrote one — so a verified operator never appeared as
        // the owner of the page they had just claimed. Best-effort and
        // logged: the claim itself is already recorded.
        self::ensurePageOwnerMembership($pageId, $userId);

        // Definitely gone, not "couldn't be read": the claim stood when the
        // writes above began.
        if (self::claimStillStands($userId, $pageId) === false) {
            $this->releaseClaimedPage($pageId, $userId);
            self::clearBonusWithoutOwner($pageId);
            return;
        }

        // Whoever watched the page keeps watching the page, and follows
        // nobody by it. ⚠ This is the LAST step and the transfer above is
        // the FIRST; a failed delete is retried through
        // `bcc_page_claim_followers_drain`, see onClaimFollowersDrain().
        self::endWatchesAgainstOwner($pageId, $userId);
    }

    /**
     * The claim is definitely gone. A page that was not freed (banned owner,
     * another claim, a failed step) still has its author, and the bonus. So
     * does one whose author can't be read: WordPress answers '' then, not 0.
     */
    private static function clearBonusWithoutOwner(int $pageId): void
    {
        try {
            clean_post_cache($pageId);
            if (in_array(get_post_field('post_author', $pageId), ['0', 0], true)) {
                \BCC\Trust\Onchain\Services\BonusService::clearForUnownedPage($pageId);
            }
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] onPageClaimed: the bonus of a page without an owner was not cleared', [
                'page_id' => $pageId,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * Does the claim behind this hand-over still stand? False when it is
     * gone, null when that could not be read; both are logged.
     *
     * @phpstan-impure two looks in one request can answer differently
     */
    private static function claimStillStands(int $userId, int $pageId): ?bool
    {
        try {
            if (\BCC\Trust\Onchain\Repositories\ClaimRepository::userOwnsPageThroughClaim($userId, $pageId)) {
                return true;
            }
            \BCC\Core\Log\Logger::warning('[bcc-trust] onPageClaimed: the claim is gone - the page is not theirs', [
                'page_id' => $pageId,
                'user_id' => $userId,
            ]);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] onPageClaimed: the claim could not be read - page left as it is', [
                'page_id' => $pageId,
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);

            return null;
        }

        return false;
    }

    /**
     * The last steps of a claim, once more, for a page whose ownership
     * transfer has ALREADY completed: the owner's membership row, and the
     * watches a new owner ends. Both can be repeated without changing
     * anything that is already right. (The hook's name is older than what it
     * does: a claim no longer moves anybody's watch.)
     *
     * ⛔ OWNERSHIP IS NEITHER CHANGED NOR ASSUMED. It runs only when
     * `$userId` IS the page author. A claimer who is not the author gets the
     * same treatment as in onPageClaimed(): nothing changes, and the
     * mismatch is logged. An author-0 page is refused here too — that is the
     * re-fire path's job, not this one's.
     */
    public function onClaimFollowersDrain(int $userId, int $pageId): void
    {
        if ($userId <= 0 || $pageId <= 0) {
            return;
        }

        $currentAuthor = (int) get_post_field('post_author', $pageId);

        if ($currentAuthor !== $userId) {
            \BCC\Core\Log\Logger::warning(
                '[bcc-trust] claim retry skipped - claimer is not the page author',
                [
                    'page_id'        => $pageId,
                    'claiming_user'  => $userId,
                    'current_author' => $currentAuthor,
                    'note'           => 'no automatic transfer by design',
                ]
            );
            return;
        }

        // F-299: the resubmitted-claim path for a page this user already
        // owns. It also heals a missing `member_owner` row — a claim made
        // before F-299, or one whose owner write failed — idempotently.
        self::ensurePageOwnerMembership($pageId, $userId);

        self::endWatchesAgainstOwner($pageId, $userId);
    }

    /**
     * F-334 (user decision): a REVOKED claim frees the page, so the next
     * verified operator's claim takes it over.
     *
     * For a page the revoked user lost (ClaimRepository::revoke()'s
     * `mirror_page_ids`):
     *   - nothing happens if ANY verified operator/creator claim still binds
     *     the page (a multi-chain page can be held through another
     *     validator) — read fail-closed: unknown never frees a page;
     *   - nothing happens either if the old owner is BANNED on the page
     *     (F-360: no ban is lifted and no page is split automatically; one
     *     `page_owner_release_skipped` audit row asks for manual review);
     *   - their PeepSo `member_owner` row is demoted to `member` (F-299
     *     wrote it); they stay a member/follower;
     *   - `post_author` goes back to 0, only if it is still this user (an
     *     admin reassignment since the claim is left alone), and their
     *     owned-page count drops;
     *   - one `page_owner_released` audit row records the old owner.
     *
     * ⚠ The DEMOTION RUNS FIRST, so a step that fails can never leave a
     * page half-freed. A failed demotion stops before `post_author` is
     * touched, and the page stays fully owned. A failed author reset after
     * the demotion leaves `post_author` on the old owner, and onPageClaimed()
     * refuses a page with a different author. Author-first, a failed
     * demotion left an author-0 page: the next claimer became its author
     * while the old `member_owner` row kept PeepSo ownership.
     *
     * Then the page's score rows move off the old owner (owner-0, user
     * decision 2026-11-17): to 0 when nobody owns the page now, or to the
     * admin-reassigned owner. Rows still keyed to the old owner made
     * getPageForOwner() pick a page they no longer own, so their bonus,
     * owner fields and fraud reads followed it. The next claim moves the
     * rows from 0 to the claimer (onPageClaimed). The caller clears the
     * on-chain bonus of a page left unowned (BonusService::clearForUnownedPage).
     *
     * Called from ClaimService::revokeClaim's isolated post-commit steps:
     * answers false on any failure, never throws.
     */
    public function releaseClaimedPage(int $pageId, int $userId): bool
    {
        if ($pageId <= 0 || $userId <= 0) {
            return false;
        }

        try {
            if (\BCC\Trust\Onchain\Repositories\ClaimRepository::anyPrimaryClaimBoundToPage($pageId)) {
                \BCC\Core\Log\Logger::info('[bcc-trust] page release skipped - another verified claim still holds the page', [
                    'page_id' => $pageId,
                    'user_id' => $userId,
                ]);
                return false;
            }

            // 1. Demote first (see the ⚠ above). Nothing has changed yet,
            //    so any stop here leaves the page fully owned.
            //    F-360: decided on ONE ranked read of the old owner's rows,
            //    never on PeepSoPageUser's flags (one ARBITRARY row of the
            //    pair, while member_modify() rewrites EVERY row of it).
            $read = \BCC\Trust\Core\Repositories\PeepSoQueryRepository::claimerPageStatus($pageId, $userId);
            if ($read === null) {
                \BCC\Core\Log\Logger::error('[bcc-trust] page release: owner status read failed - page left owned', [
                    'page_id' => $pageId,
                    'user_id' => $userId,
                ]);
                return false;
            }
            if ($read['status'] === 'banned') {
                // A ban on the pair: member_modify() would lift it, and
                // resetting the author alone could leave an owner row behind
                // (a split page). Neither is done automatically.
                \BCC\Core\Log\Logger::warning('[bcc-trust] page release skipped for manual review - the old owner is banned on the page', [
                    'page_id' => $pageId,
                    'user_id' => $userId,
                ]);
                AuditLogger::log('page_owner_release_skipped', $pageId, [
                    'old_owner' => $userId,
                    'reason'    => 'banned',
                ], 'page');
                return false;
            }

            $ownerRow = 'none';
            if ($read['status'] === 'member_owner') {
                if (!class_exists('PeepSoPageUser')) {
                    \BCC\Core\Log\Logger::error('[bcc-trust] page release: PeepSo Pages is not loaded - page left owned', [
                        'page_id' => $pageId,
                        'user_id' => $userId,
                    ]);
                    return false;
                }
                $member = new \PeepSoPageUser($pageId, $userId);
                if ($member->member_modify('member') !== true) {
                    \BCC\Core\Log\Logger::error('[bcc-trust] page release: member_owner demotion failed - page left owned', [
                        'page_id' => $pageId,
                        'user_id' => $userId,
                    ]);
                    return false;
                }
                $ownerRow = 'demoted';
            }

            // 2. Then the author.
            $authorReset       = false;
            $authorResetFailed = false;
            if ((int) get_post_field('post_author', $pageId) === $userId) {
                // F-361 — pinned, same reason as the claim above.
                $previousReleases = $this->releasingPages;
                $this->releasingPages[$pageId] = true;
                try {
                    $update = PeepSoAddPostGuard::pinOnly(
                        [],
                        static fn () => wp_update_post(['ID' => $pageId, 'post_author' => 0], true)
                    );
                } finally {
                    $this->releasingPages = $previousReleases;
                }
                if (is_wp_error($update)) {
                    $authorResetFailed = true;
                    \BCC\Core\Log\Logger::error('[bcc-trust] page release: post_author reset failed', [
                        'page_id'   => $pageId,
                        'user_id'   => $userId,
                        'owner_row' => $ownerRow,
                        'error'     => $update->get_error_message(),
                    ]);
                } else {
                    $this->userInfoRepo->decrementPageCount($userId, $pageId);
                    $authorReset = true;
                }
            }

            if ($authorResetFailed && $ownerRow === 'none') {
                return false; // nothing changed: no release to record
            }

            $meta = [
                'old_owner'    => $userId,
                'author_reset' => $authorReset,
                'owner_row'    => $ownerRow,
            ];
            if ($authorResetFailed) {
                $meta['author_reset_failed'] = true; // the demotion DID happen
            } else {
                // 3. The score rows follow the page's owner after the reset.
                $toOwner = (int) get_post_field('post_author', $pageId);
                try {
                    $meta['score_rows_moved'] = $this->scoreRepo->releaseOwner($pageId, $userId, $toOwner);
                    $meta['score_owner']      = $toOwner;
                } catch (\Throwable $e) {
                    $meta['score_rows_move_failed'] = true;
                    \BCC\Core\Log\Logger::error('[bcc-trust] page release: score rows not moved off the old owner', [
                        'page_id' => $pageId,
                        'user_id' => $userId,
                        'error'   => $e->getMessage(),
                    ]);
                }
            }
            AuditLogger::log('page_owner_released', $pageId, $meta, 'page');

            return !$authorResetFailed;
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] page release failed', [
                'page_id' => $pageId,
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Move a page from an owner who LOST their claim to the page's new
     * verified owner (a wallet proof superseded a staff approval). Run only
     * by PageOwnershipAligner, from cron, under its per-page lock, after it
     * re-read the claims:
     *   - nothing happens if EITHER user is banned on the page (F-360: no
     *     ban is lifted; one `page_owner_swap_skipped` audit row asks for
     *     manual review), or a status read fails;
     *   - the old owner's `member_owner` row is demoted FIRST (a stop here
     *     leaves the page fully the old owner's);
     *   - post_author moves old → new only if it is still the old owner, by
     *     one compare-and-set UPDATE (no post-save handlers run);
     *   - owned-page counts move, the new owner's PeepSo owner row is
     *     ensured, and the score rows keyed to the old owner move to the new
     *     one; one `page_owner_swapped` audit row records it.
     *
     * Answers false on any failure, never throws.
     */
    public function swapClaimedPageOwner(int $pageId, int $fromUserId, int $toUserId): bool
    {
        if ($pageId <= 0 || $fromUserId <= 0 || $toUserId <= 0 || $fromUserId === $toUserId) {
            return false;
        }

        try {
            $from = \BCC\Trust\Core\Repositories\PeepSoQueryRepository::claimerPageStatus($pageId, $fromUserId);
            $to   = \BCC\Trust\Core\Repositories\PeepSoQueryRepository::claimerPageStatus($pageId, $toUserId);
            if ($from === null || $to === null) {
                \BCC\Core\Log\Logger::error('[bcc-trust] page owner swap: status read failed - page left as is', [
                    'page_id' => $pageId,
                    'from'    => $fromUserId,
                    'to'      => $toUserId,
                ]);
                return false;
            }
            if ($from['status'] === 'banned' || $to['status'] === 'banned') {
                \BCC\Core\Log\Logger::warning('[bcc-trust] page owner swap skipped for manual review - a ban is on the page', [
                    'page_id' => $pageId,
                    'from'    => $fromUserId,
                    'to'      => $toUserId,
                ]);
                AuditLogger::log('page_owner_swap_skipped', $pageId, [
                    'old_owner' => $fromUserId,
                    'new_owner' => $toUserId,
                    'reason'    => 'banned',
                ], 'page');
                return false;
            }

            if ($from['status'] === 'member_owner') {
                if (!class_exists('PeepSoPageUser')) {
                    \BCC\Core\Log\Logger::error('[bcc-trust] page owner swap: PeepSo Pages is not loaded - page left as is', ['page_id' => $pageId]);
                    return false;
                }
                $member = new \PeepSoPageUser($pageId, $fromUserId);
                if ($member->member_modify('member') !== true) {
                    \BCC\Core\Log\Logger::error('[bcc-trust] page owner swap: member_owner demotion failed - page left as is', [
                        'page_id' => $pageId,
                        'from'    => $fromUserId,
                    ]);
                    return false;
                }
            }

            $moved = \BCC\Trust\Core\Repositories\PeepSoQueryRepository::compareAndSetPageAuthor($pageId, $fromUserId, $toUserId);
            clean_post_cache($pageId);
            if ($moved !== true) {
                \BCC\Core\Log\Logger::error('[bcc-trust] page owner swap: post_author not moved', [
                    'page_id' => $pageId,
                    'from'    => $fromUserId,
                    'to'      => $toUserId,
                    'reason'  => $moved === null ? 'write_failed' : 'author_changed',
                ]);
                return false;
            }

            $this->userInfoRepo->decrementPageCount($fromUserId, $pageId);
            $this->userInfoRepo->incrementPageCount($toUserId, $pageId);
            $meta = [
                'old_owner' => $fromUserId,
                'new_owner' => $toUserId,
                'owner_row' => self::ensurePageOwnerMembership($pageId, $toUserId),
            ];
            try {
                $meta['score_rows_moved'] = $this->scoreRepo->releaseOwner($pageId, $fromUserId, $toUserId);
            } catch (\Throwable $e) {
                $meta['score_rows_move_failed'] = true;
                \BCC\Core\Log\Logger::error('[bcc-trust] page owner swap: score rows not moved', [
                    'page_id' => $pageId,
                    'error'   => $e->getMessage(),
                ]);
            }
            AuditLogger::log('page_owner_swapped', $pageId, $meta, 'page');
            self::endWatchesAgainstOwner($pageId, $toUserId);

            return true;
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] page owner swap failed', [
                'page_id' => $pageId,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * F-299: make $userId the PeepSo `member_owner` of $pageId, through
     * PeepSo's own model — the same `member_join()` + `member_modify(
     * 'member_owner')` pair PeepSoPage::create() runs for a page's creator,
     * which also recounts the page's members.
     *
     * Idempotent: an existing owner row is left alone; an existing row of
     * another status is promoted without a join (a join on an existing row
     * would rewrite it to plain `member` first). Silent on success; any
     * failure is logged and answered `false`, never thrown — the claim is
     * already committed when this runs, and the drain retry heals it.
     *
     * Exposed (public static) for the one-off backfill command, which must
     * write exactly what a claim writes.
     */
    public static function ensurePageOwnerMembership(int $pageId, int $userId): bool
    {
        if ($pageId <= 0 || $userId <= 0) {
            return false;
        }

        if (!class_exists('PeepSoPageUser')) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] page owner membership not written - PeepSo Pages is not loaded', [
                'page_id' => $pageId,
                'user_id' => $userId,
            ]);
            return false;
        }

        try {
            // F-360: decide on ONE ranked read of the claimer's own rows,
            // never on PeepSoPageUser's flags. PeepSo's model reads one
            // ARBITRARY row of the pair, and member_modify() rewrites EVERY
            // row of it, so [member, banned] read as `member` would have been
            // promoted, rewriting the banned row and lifting the ban.
            $read = \BCC\Trust\Core\Repositories\PeepSoQueryRepository::claimerPageStatus($pageId, $userId);
            if ($read === null) {
                \BCC\Core\Log\Logger::error('[bcc-trust] page owner membership not written - claimer status read failed', [
                    'page_id' => $pageId,
                    'user_id' => $userId,
                ]);
                return false;
            }
            $claimerStatus = $read['status'];
            if ($claimerStatus === 'member_owner') {
                return true; // ranked read: an owner row and no ban
            }

            // F-299 live guard — the SAME decision the backfill makes
            // (PageOwnerDecision): a claim never lifts a ban and never adds
            // a second owner. Either case is skipped, logged and recorded in
            // the admin audit log for manual review. An unreadable owner
            // check writes nothing (never risk a second owner).
            $otherOwner = \BCC\Trust\Core\Repositories\PeepSoQueryRepository::otherPageOwnerId($pageId, $userId);
            if ($otherOwner === null) {
                \BCC\Core\Log\Logger::error('[bcc-trust] page owner membership not written - owner check failed', [
                    'page_id' => $pageId,
                    'user_id' => $userId,
                ]);
                return false;
            }
            $decision = \BCC\Trust\Core\Support\PageOwnerDecision::decide($claimerStatus, $otherOwner);
            if (\BCC\Trust\Core\Support\PageOwnerDecision::isSkip($decision)) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] page owner membership skipped for manual review', [
                    'page_id'     => $pageId,
                    'user_id'     => $userId,
                    'reason'      => $decision,
                    'other_owner' => $otherOwner,
                ]);
                AuditLogger::log('page_owner_membership_skipped', $pageId, [
                    'user_id'     => $userId,
                    'reason'      => $decision,
                    'other_owner' => $otherOwner,
                ], 'page', $userId);
                return false;
            }

            // Only JOIN or PROMOTE reach here: the pair has no `banned` row
            // (that is SKIP_BANNED), so member_modify() lifts no ban.
            $member = new \PeepSoPageUser($pageId, $userId);
            if ($decision === \BCC\Trust\Core\Support\PageOwnerDecision::JOIN && $member->member_join() !== true) {
                \BCC\Core\Log\Logger::error('[bcc-trust] page owner membership: member_join failed', [
                    'page_id' => $pageId,
                    'user_id' => $userId,
                ]);
                return false;
            }

            if ($member->member_modify('member_owner') !== true || $member->is_owner !== true) {
                \BCC\Core\Log\Logger::error('[bcc-trust] page owner membership: promotion to member_owner failed', [
                    'page_id' => $pageId,
                    'user_id' => $userId,
                    'role'    => is_string($member->role) ? $member->role : '',
                ]);
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] page owner membership: write threw', [
                'page_id' => $pageId,
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * A page got an owner: the owner's own watch of it ends, and so does the
     * watch of everyone in a block with them. Every other watch stays as it
     * is.
     */
    private static function endWatchesAgainstOwner(int $pageId, int $ownerId): void
    {
        $deleted = Plugin::instance()->pageFollowRepository()->deleteForNewOwner($pageId, $ownerId);
        if ($deleted === false) {
            \BCC\Core\Log\Logger::error('[bcc-trust] page owner: the watches the new owner ends were NOT removed', [
                'page_id'  => $pageId,
                'owner_id' => $ownerId,
            ]);

            return;
        }
        if ($deleted > 0) {
            \BCC\Trust\Core\Services\PageReadModelSync::markDirty($pageId);
        }
    }

    public function onPageSaved(int $postId, \WP_Post $post, bool $update): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (!current_user_can('edit_post', $postId)) {
            return;
        }
        if ($post->post_type !== 'peepso-page') {
            return;
        }

        if (!$update) {
            $this->onPageCreated($postId, (int) $post->post_author);
            return;
        }
        if (isset($this->releasingPages[$postId])) {
            return;
        }
        // Given to somebody else by hand: what ended for the former author is settled.
        \BCC\Trust\Onchain\Repositories\ClaimRepository::deleteRowsOfFormerAuthors($postId);

        $old_owner = get_post_meta($postId, '_peepso_page_owner_id', true);
        $new_owner = (int) $post->post_author;
        if ($old_owner && (int) $old_owner !== $new_owner) {
            $this->handleOwnerChange($postId, $new_owner);
        }
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    public function onPageCreateResponse(array $response): array
    {
        if (!empty($response['success']) && !empty($response['id'])) {
            $this->onPageCreated((int) $response['id'], get_current_user_id());
            $response['trust_score'] = (float) BCC_TRUST_NEUTRAL_SCORE;
            $response['trust_tier']  = 'neutral';
        }
        return $response;
    }

    // ── Owner change ────────────────────────────────────────────────────

    private function handleOwnerChange(int $pageId, int $newOwnerId): void
    {
        $oldOwner = $this->scoreRepo->getPageOwnerId($pageId);
        if ($oldOwner === $newOwnerId) {
            return;
        }
        if ($newOwnerId > 0) {
            self::endWatchesAgainstOwner($pageId, $newOwnerId);
        }
        // Old owner 0 is a RELEASED page's row (owner-0), which still moves;
        // no row at all has nothing to move.
        if ($oldOwner <= 0 && !$this->scoreRepo->existsForPage($pageId)) {
            return;
        }

        $this->scoreRepo->updateOwner($pageId, $newOwnerId);

        if ($oldOwner > 0 && $newOwnerId > 0) {
            $this->userInfoRepo->transferPageOwnership($oldOwner, $newOwnerId, $pageId);
        } elseif ($oldOwner > 0) {
            $this->userInfoRepo->decrementPageCount($oldOwner, $pageId);
        } else {
            $this->userInfoRepo->incrementPageCount($newOwnerId, $pageId);
        }

        AuditLogger::log('page_owner_changed', $pageId, [
            'old_owner' => $oldOwner,
            'new_owner' => $newOwnerId,
        ], 'page');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    public static function isPeepSoPagesActive(): bool
    {
        return class_exists('PeepSoPage')
            || defined('PEEPSO_PAGES_PLUGIN_VERSION')
            || function_exists('PeepSoPage');
    }
}
