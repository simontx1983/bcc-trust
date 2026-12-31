<?php
/**
 * AccountSecurityMailer — side-channel notifications for credential /
 * identity-bearing-artifact changes.
 *
 * When an attacker hijacks a session and rotates the password (or
 * adds a wallet, or initiates account deletion), the legitimate user
 * has no in-app signal that anything happened — by the time they
 * notice they can't log in, the attacker has had hours of head-start.
 *
 * This mailer closes that gap by emailing the user out-of-band on
 * every credential or identity-bearing-artifact change. In-app
 * notifications and push are deliberately NOT used for these events:
 * an attacker with a live session can mark in-app rows read and
 * dismiss push payloads, but the user's email inbox is a separate
 * trust anchor.
 *
 * Constraints (load-bearing — do not relax):
 *
 *   - **Never throws.** Every send is wrapped in try/catch. The audit
 *     log already captured the mutation; the email is a best-effort
 *     side channel. Per Constitution §VIII.30, audit/telemetry MUST
 *     NOT break the mutation path.
 *
 *   - **Never retries.** A failed wp_mail records a DegradationMetric
 *     and gives up. Account-security emails are time-sensitive (the
 *     point is "tell the user within seconds"); a delayed retry from
 *     a sweep cron is operationally useless and creates a window
 *     where the user might re-trigger the action manually before the
 *     stale email arrives. The audit log is the second line of
 *     defense — admins can reconstruct.
 *
 *   - **Plain text only.** HTML emails widen the surface (rendering
 *     differences, image-pixel tracking, CSS expression engines on
 *     legacy mail clients). Keep it terse and unmistakably from BCC.
 *
 *   - **No secrets in body.** No password, no full wallet address, no
 *     session token. Truncate wallet addresses to first-4 / last-4
 *     so a forwarded email can't be replayed as proof of address
 *     ownership. The IP + timestamp are the actionable context.
 *
 *   - **Only to an inbox.** A member who joined with a wallet and confirmed
 *     no email has a stand-in address nobody reads, so no mail goes there
 *     (AccountRecoveryService::isPlaceholderEmail()). A member who could not
 *     be read is a failed notice, never "has no address".
 *
 *   - **Email-change special case.** Send to BOTH the old AND new
 *     address. The old gets the canary signal (user-detected
 *     compromise); the new gets the confirmation. If a single send
 *     fails, the other still goes — they are independent.
 *
 * Observability: failures record
 * `DegradationMetrics::record('account_security_mail', $event)` where
 * $event is one of {email_changed_send_failed,
 * password_changed_send_failed, account_deleted_send_failed,
 * wallet_linked_send_failed, wallet_unlinked_send_failed,
 * sessions_revoked_all_send_failed, password_reset_requested_send_failed,
 * validator_owner_replaced_send_failed, validator_team_changed_send_failed,
 * sign_in_method_added_send_failed}. The taxonomy is registered in
 * bcc-core/bcc-core.php so /system/health surfaces sustained failure
 * on a hot security surface.
 *
 * @package BCC\Trust\Core\Services
 * @since   2026-05-13 (operational-hardening track F)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Security\IpResolver;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Core\Support\FrontendRedirect;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\PublicIdentity;
use BCC\Trust\Onchain\Repositories\ClaimRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class AccountSecurityMailer
{
    /** "From" header for security mails; site_name keeps it recognisable. */
    private static function fromHeader(): string
    {
        // Use the WP admin_email as the From address; the site name is the
        // display name. This matches WordPress's own password-reset mails so
        // the user sees consistent sender identity.
        $email = get_option('admin_email');
        if (!is_string($email) || $email === '') {
            return '';
        }
        $name = get_bloginfo('name') ?: 'BCC';

        return sprintf('From: %s <%s>', $name, $email);
    }

    /**
     * Email change — send to BOTH the old AND new addresses.
     *
     * Old address gets the canary "this account no longer uses you"
     * signal; new address gets the "this account now uses you"
     * confirmation. The two sends are independent — failure of one
     * does not affect the other.
     */
    public static function emailChanged(int $userId, string $oldEmail, string $newEmail): void
    {
        // Both addresses are given, so a member who cannot be read costs the
        // name in the greeting and not the mail (as recoveryEmailConfirmed()).
        $user        = get_userdata($userId);
        $displayName = $user instanceof \WP_User ? PlainTextFields::forMail($user->display_name) : 'there';

        $siteName = get_bloginfo('name') ?: 'BCC';
        $ip       = self::clientIp();
        $when     = gmdate('Y-m-d H:i:s') . ' UTC';

        // To OLD address — the canary signal.
        $subjectOld = sprintf('[%s] Your account email was changed', $siteName);
        $bodyOld = sprintf(
            "Hello %s,\n\n"
            . "The email address on your %s account was just changed AWAY from this address.\n\n"
            . "When: %s\n"
            . "IP:   %s\n"
            . "New email: %s\n\n"
            . "If you made this change, no action is needed — this is the last email you'll receive at this address.\n\n"
            . "If you did NOT make this change, your account may be compromised. Reply to this email immediately or contact support; we can help you recover the account.\n\n"
            . "— The %s Team",
            $displayName,
            $siteName,
            $when,
            $ip,
            self::maskEmail($newEmail),
            $siteName
        );
        self::send($oldEmail, $subjectOld, $bodyOld, 'email_changed_send_failed', $userId);

        // To NEW address — the confirmation.
        $subjectNew = sprintf('[%s] Email change confirmed', $siteName);
        $bodyNew = sprintf(
            "Hello %s,\n\n"
            . "This email address is now associated with your %s account.\n\n"
            . "When: %s\n"
            . "IP:   %s\n\n"
            . "If you did not initiate this change, contact support immediately.\n\n"
            . "— The %s Team",
            $displayName,
            $siteName,
            $when,
            $ip,
            $siteName
        );
        self::send($newEmail, $subjectNew, $bodyNew, 'email_changed_send_failed', $userId);
    }

    /**
     * Password change — send to the user's CURRENT email (which equals
     * the email at the moment the password rotated; password change
     * doesn't change email).
     */
    public static function passwordChanged(int $userId): void
    {
        $user = self::recipient($userId, 'password_changed_send_failed');
        if ($user === null) {
            return;
        }

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] Your password was changed', $siteName);
        $body     = sprintf(
            "Hello %s,\n\n"
            . "Your %s account password was just changed.\n\n"
            . "When: %s\n"
            . "IP:   %s\n\n"
            . "If you made this change, no action is needed.\n\n"
            . "If you did NOT make this change, your account may be compromised. "
            . "Sign in and visit your account settings to rotate the password again, "
            . "or reply to this email and we will help you secure the account.\n\n"
            . "— The %s Team",
            PlainTextFields::forMail($user->display_name),
            $siteName,
            gmdate('Y-m-d H:i:s') . ' UTC',
            self::clientIp(),
            $siteName
        );

        self::send($user->user_email, $subject, $body, 'password_changed_send_failed', $userId);
    }

    /**
     * Recovery email confirmed — a logged-in, wallet-authenticated user just
     * verified and promoted a real recovery email onto an account that
     * previously had only the synthetic wallet-signup placeholder. There is
     * no old inbox to canary (the placeholder is undeliverable), so this is a
     * single confirmation to the NEW address.
     *
     * When REPLACING a real old email, callers use emailChanged() instead so
     * the old address still gets the both-addresses canary. Shares the
     * 'email_changed_send_failed' health bucket — it is an email-change-class
     * notification.
     */
    public static function recoveryEmailConfirmed(int $userId, string $newEmail): void
    {
        if ($newEmail === '' || !is_email($newEmail)) {
            return;
        }

        $user        = get_userdata($userId);
        $displayName  = $user instanceof \WP_User ? PlainTextFields::forMail($user->display_name) : 'there';

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] Recovery email added', $siteName);
        $body     = sprintf(
            "Hello %s,\n\n"
            . "This address is now the recovery email on your %s account. If you ever lose "
            . "access to your wallet, you can regain access from here using the "
            . "\"forgot password\" flow.\n\n"
            . "When: %s\n"
            . "IP:   %s\n\n"
            . "If you did NOT add this recovery email, your account may be compromised. "
            . "Reply to this email or contact support immediately.\n\n"
            . "— The %s Team",
            $displayName,
            $siteName,
            gmdate('Y-m-d H:i:s') . ' UTC',
            self::clientIp(),
            $siteName
        );

        self::send($newEmail, $subject, $body, 'email_changed_send_failed', $userId);
    }

    /**
     * Account deletion — caller MUST pass the email explicitly because
     * by the time wp_delete_user() returns, the wp_users row is gone
     * and get_userdata($userId) returns false. Capture before calling
     * this method; pass the email string in.
     *
     * The display name is similarly captured by the caller — we use
     * "you" in the body to keep this simple (no $userId resolution).
     */
    public static function accountDeleted(string $email, ?string $displayName = null): void
    {
        if ($email === '') {
            return;
        }

        $greetingName = PlainTextFields::forMail((string) $displayName);
        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] Your account was deleted', $siteName);
        $body     = sprintf(
            "Hello %s,\n\n"
            . "Your %s account was just deleted.\n\n"
            . "When: %s\n"
            . "IP:   %s\n\n"
            . "If you initiated this, you're all set — your account, votes, "
            . "endorsements, and on-chain links have been removed.\n\n"
            . "If you did NOT initiate this, contact support immediately. "
            . "We retain audit records that can help reconstruct the timeline "
            . "even after account deletion.\n\n"
            . "— The %s Team",
            $greetingName !== '' ? $greetingName : 'there',
            $siteName,
            gmdate('Y-m-d H:i:s') . ' UTC',
            self::clientIp(),
            $siteName
        );

        // Pass userId = 0 because the user row is about to be (or already
        // has been) deleted; the metric still records under the bucket but
        // the per-user context is intentionally lost.
        self::send($email, $subject, $body, 'account_deleted_send_failed', 0);
    }

    /**
     * Wallet link — a new on-chain identity is now associated with
     * the account, which broadens the auth surface (the user can now
     * sign in via that wallet). Notify out-of-band.
     */
    public static function walletLinked(int $userId, string $chainSlug, string $walletAddress): void
    {
        $user = self::recipient($userId, 'wallet_linked_send_failed');
        if ($user === null) {
            return;
        }

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] A wallet was linked to your account', $siteName);
        $body     = sprintf(
            "Hello %s,\n\n"
            . "A new wallet was just linked to your %s account.\n\n"
            . "Chain:   %s\n"
            . "Address: %s\n"
            . "When:    %s\n"
            . "IP:      %s\n\n"
            . "Linking a wallet means it can be used to sign in to this account. "
            . "If you initiated this, no action is needed.\n\n"
            . "If you did NOT link this wallet, sign in to your account immediately "
            . "and unlink it from the wallet settings. Contact support if you "
            . "need help.\n\n"
            . "— The %s Team",
            PlainTextFields::forMail($user->display_name),
            $siteName,
            $chainSlug,
            self::truncateAddress($walletAddress),
            gmdate('Y-m-d H:i:s') . ' UTC',
            self::clientIp(),
            $siteName
        );

        self::send($user->user_email, $subject, $body, 'wallet_linked_send_failed', $userId);
    }

    /**
     * A new way to sign in was attached to the account: a GitHub or X
     * connection that now signs its member in, or a provider linked by the
     * email match at sign-in. Like walletLinked(), it broadens who can reach
     * the account, so it is told out-of-band.
     *
     * Goes only to an address the member has proven (the account's email flag
     * is '1') and that is usable (not the wallet placeholder): an unproven
     * address may be someone else's. Names the provider only, never an
     * account id or handle. Carries no IP address: the request that adds a
     * method can come through the website's own server, so an address could
     * show ours and worry a member for nothing. Never throws; a failed send
     * is counted.
     *
     * @param string $provider the sign-in name: google, github or twitter
     * @param bool $removableInSettings whether the member can remove it under
     *        their connections (GitHub and X through Connect); a link made by
     *        the email match has no such setting
     */
    public static function signInMethodAdded(int $userId, string $provider, bool $removableInSettings): void
    {
        $user = get_userdata($userId);
        if (!$user instanceof \WP_User && self::memberCouldNotBeRead($userId, 'sign_in_method_added_send_failed')) {
            return;
        }
        if (!$user instanceof \WP_User || !$user->user_email) {
            self::noticeOutcome($userId, $provider, 'skipped', self::NOTICE_NO_ADDRESS);
            return;
        }
        if ((string) get_user_meta($userId, \BCC\Trust\Core\REST\Auth\AuthSupport::META_EMAIL_VERIFIED, true) !== '1') {
            self::noticeOutcome($userId, $provider, 'skipped', self::NOTICE_ADDRESS_UNPROVEN);
            return;
        }
        if (!AccountRecoveryService::isUsableEmail((string) $user->user_email)) {
            self::noticeOutcome($userId, $provider, 'skipped', self::NOTICE_ADDRESS_UNUSABLE);
            return;
        }

        $name = match ($provider) {
            'github'  => 'GitHub',
            'twitter' => 'X',
            'google'  => 'Google',
            default   => '',
        };
        if ($name === '') {
            self::noticeOutcome($userId, $provider, 'skipped', self::NOTICE_PROVIDER_UNKNOWN);
            return;
        }

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] A new way to sign in was added to your account', $siteName);
        $undo     = $removableInSettings
            ? 'sign in, remove the connection in your account settings, change your password, and contact support.'
            : 'sign in, change your password, and contact support.';
        $body     = sprintf(
            "Hello %s,\n\n"
            . "A way to sign in with %s was just added to your %s account.\n\n"
            . "When: %s\n\n"
            . "That %s account can now be used to sign in to this account. "
            . "If you did this, you don't need to do anything.\n\n"
            . "If you did not, %s\n\n"
            . "— The %s Team",
            PlainTextFields::forMail($user->display_name),
            $name,
            $siteName,
            gmdate('Y-m-d H:i:s') . ' UTC',
            $name,
            $undo,
            $siteName
        );

        if (self::send($user->user_email, $subject, $body, 'sign_in_method_added_send_failed', $userId)) {
            self::noticeOutcome($userId, $provider, 'sent');
        }
        // A failed send is logged and counted by send() itself.
    }

    /** Why the sign-in notice was not sent (the log line's `reason`). */
    public const NOTICE_ALREADY_HELD     = 'already_held';     // the member already held this sign-in: not a new way in
    public const NOTICE_NO_ADDRESS       = 'no_address';
    public const NOTICE_ADDRESS_UNPROVEN = 'address_unproven'; // the address is not confirmed ('0', or from before the flag)
    public const NOTICE_ADDRESS_UNUSABLE = 'address_unusable'; // a wallet placeholder, or not a well-formed address
    public const NOTICE_PROVIDER_UNKNOWN = 'provider_unknown';

    /**
     * One log line for the sign-in notice, so a missing mail can be explained:
     * `sent`, or `skipped` with the reason. No address, only the member's id,
     * as the failure lines of this class carry it.
     */
    public static function noticeOutcome(int $userId, string $provider, string $outcome, string $reason = ''): void
    {
        if (!class_exists('\\BCC\\Core\\Log\\Logger')) {
            return;
        }
        $context = [
            'event'    => 'sign_in_method_added',
            'outcome'  => $outcome,
            'provider' => in_array($provider, ['google', 'github', 'twitter'], true) ? $provider : 'other',
            'user_id'  => $userId,
        ];
        if ($reason !== '') {
            $context['reason'] = $reason;
        }
        \BCC\Core\Log\Logger::info('[bcc-trust] sign-in notice', $context);
    }

    /**
     * Wallet unlink — narrows the auth surface, but still notable.
     * Used by either user-initiated unlink OR admin removal; both
     * flow through the same email so the user knows.
     */
    public static function walletUnlinked(int $userId, string $chainSlug, string $walletAddress): void
    {
        $user = self::recipient($userId, 'wallet_unlinked_send_failed');
        if ($user === null) {
            return;
        }

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] A wallet was unlinked from your account', $siteName);
        $body     = sprintf(
            "Hello %s,\n\n"
            . "A wallet was just unlinked from your %s account.\n\n"
            . "Chain:   %s\n"
            . "Address: %s\n"
            . "When:    %s\n"
            . "IP:      %s\n\n"
            . "If you initiated this, no action is needed.\n\n"
            . "If you did NOT unlink this wallet, sign in and re-link it from the "
            . "wallet settings. Contact support if you need help.\n\n"
            . "— The %s Team",
            PlainTextFields::forMail($user->display_name),
            $siteName,
            $chainSlug,
            self::truncateAddress($walletAddress),
            gmdate('Y-m-d H:i:s') . ' UTC',
            self::clientIp(),
            $siteName
        );

        self::send($user->user_email, $subject, $body, 'wallet_unlinked_send_failed', $userId);
    }

    /**
     * A Solana validator page's NODE-KEY owner was replaced: another member
     * proved the validator's OWNER key (its vote account's withdraw
     * authority), which outranks the node key (rev 3.13 §3). Sent after the
     * change committed, from the `bcc_validator_relationship_changed`
     * listener.
     *
     * No IP and no member name: the request that caused this is the OTHER
     * member's, so neither belongs in this mail.
     */
    public static function validatorOwnerReplaced(int $userId, int $pageId): void
    {
        $user = self::recipient($userId, 'validator_owner_replaced_send_failed');
        if ($user === null) {
            return;
        }

        $title = $pageId > 0 ? html_entity_decode((string) get_the_title($pageId), ENT_QUOTES, 'UTF-8') : '';
        $title = $title !== '' ? mb_substr($title, 0, 80) : 'a validator page';

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] You are no longer the verified owner of a validator page', $siteName);
        $body     = sprintf(
            "Hello %s,\n\n"
            . "Another member proved they hold the owner key of %s on %s: the wallet "
            . "that controls the validator's vote account. The owner key outranks the "
            . "node key, so your node-key ownership of the page has ended.\n\n"
            . "When:    %s\n\n"
            . "If you hold the owner key, link that wallet and claim the page again.\n\n"
            . "If you did not expect this, contact support.\n\n"
            . "— The %s Team",
            PlainTextFields::forMail($user->display_name),
            $title,
            $siteName,
            gmdate('Y-m-d H:i:s') . ' UTC',
            $siteName
        );

        self::send($user->user_email, $subject, $body, 'validator_owner_replaced_send_failed', $userId);
    }

    /**
     * The current owner learns about other people's team changes, and
     * permission updates. This listener runs after commit. No request IP
     * is read or included: the request may belong to another member.
     * Staff use a generic label; the email never reveals their identity.
     * The optional event link opens a confirmation screen, never a write.
     */
    public static function validatorTeamChanged(string $event, int $pageId, int $memberId, int $actorId, string $actorKind, int $membershipId, string $role, int $eventId = 0): void
    {
        if ($pageId <= 0 || !in_array($event, ['invited', 'removed', 'accepted', 'left', 'reconfirmed', 'permissions_changed'], true)) {
            return;
        }
        try {
            $owner = ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId);
            if ($owner['state'] !== ClaimRepository::OPERATOR_RESOLVED || $owner['user_id'] === null) {
                return;
            }
            $ownerId = $owner['user_id'];
            if ($actorId === $ownerId && $event !== 'permissions_changed') {
                return;
            }
            $user = self::recipient($ownerId, 'validator_team_changed_send_failed');
            if ($user === null) {
                return;
            }
            PrivacySettings::prime($actorKind === 'member' ? [$actorId, $memberId] : [$memberId]);
            $actor = $actorKind === 'staff' ? 'BCC staff' : ($actorKind === 'system' ? 'The platform' : self::teamMailName($actorId, $ownerId));
            $member = self::teamMailName($memberId, $ownerId);
            $roleLabel = $role === 'administrator' ? 'administrator' : 'representative';
            $change = match ($event) {
                'invited' => sprintf('%s invited %s as a %s.', $actor, $member, $roleLabel),
                'removed' => sprintf('%s removed %s from the team.', $actor, $member),
                'accepted' => sprintf('%s accepted the invitation to join as a %s.', $member, $roleLabel),
                'left' => sprintf('%s left the team.', $member),
                'reconfirmed' => sprintf('%s re-confirmed %s as a %s.', $actor, $member, $roleLabel),
                'permissions_changed' => sprintf('%s updated the team permissions.', $actor),
            };
            $title = html_entity_decode((string) get_the_title($pageId), ENT_QUOTES, 'UTF-8');
            $title = $title !== '' ? mb_substr($title, 0, 80) : 'a validator page';
            $origin = FrontendRedirect::firstOrigin();
            $link = $origin === null ? '' : rtrim($origin, '/') . '/me/validator-pages/' . $pageId . '/team';
            $undo = $eventId > 0 && $actorKind === 'member' && $actorId !== $ownerId && in_array($event, ['invited', 'removed'], true);
            $body = sprintf("Hello %s,\n\nYour team on %s changed.\n\n%s\n\nWhen: %s UTC\n", PlainTextFields::forMail($user->display_name), $title, $change, gmdate('Y-m-d H:i:s'));
            if ($link !== '') {
                $body .= "\nView the team: " . $link . "\n";
                if ($undo) {
                    $body .= "\nReview this change for undo: " . $link . '?revert=' . $eventId . "\nAn eligible change can be undone once within 30 days. Confirm on the page to continue.\n";
                }
            }
            $siteName = get_bloginfo('name') ?: 'BCC';
            $body .= "\nIf you did not expect this change, contact support.\n\n— The " . $siteName . ' Team';
            self::send($user->user_email, sprintf('[%s] Validator team changed', $siteName), $body, 'validator_team_changed_send_failed', $ownerId);
        } catch (\Throwable $e) {
            \BCC\Core\Observability\DegradationMetrics::record('account_security_mail', 'validator_team_changed_send_failed');
            \BCC\Core\Log\Logger::error('[bcc-trust] Validator team owner email unavailable', ['page_id' => $pageId]);
        }
    }

    /** Invite emails one invitee gets per page per window, and per window across all pages. */
    private const TEAM_INVITE_MAIL_PER_PAGE   = 1;
    private const TEAM_INVITE_MAIL_PAGE_WINDOW = 7 * 86400;
    private const TEAM_INVITE_MAIL_PER_INVITEE = 3;
    private const TEAM_INVITE_MAIL_INVITEE_WINDOW = 86400;

    /**
     * The invited member learns of the invitation by email (the bell is
     * NotificationDispatcher::onValidatorTeamInvited). Runs after commit.
     *
     * An invitation is written whenever the inviter is allowed to invite, and
     * this mails a person the inviter chose, so the mail is throttled: at most
     * one per invitee and page per 7 days, and three per invitee per 24 hours
     * across pages. A throttled invitation still exists and still rings the
     * bell; only this email is skipped. The throttle is read through
     * RateLimiter without counting denied calls, so a burst does not extend
     * its own window.
     *
     * Plain text, a static subject, no request IP, no free text from anyone:
     * the page title, the role and a display name the invitee may see (staff
     * are "BCC staff"). The link opens a screen that asks, never a write; no
     * deadline or count is stated. Mail failure uses the team-change failure
     * event (already shown on /system/health). Never throws.
     *
     * @param 'member'|'staff'|'system' $actorKind
     */
    public static function validatorTeamInvitee(int $pageId, int $inviteeId, int $actorId, string $actorKind, string $role, int $eventId = 0): void
    {
        if ($pageId <= 0 || $inviteeId <= 0 || ($actorKind === 'member' && $actorId === $inviteeId)) {
            return;
        }
        try {
            // Before the throttle: a member without an inbox uses up no slot.
            $user = self::recipient($inviteeId, 'validator_team_changed_send_failed');
            if ($user === null) {
                return;
            }
            $pageKey = 'validator_team_invite_mail:p' . $inviteeId . ':' . $pageId;
            if (!RateLimiter::allowByKey($pageKey, self::TEAM_INVITE_MAIL_PER_PAGE, self::TEAM_INVITE_MAIL_PAGE_WINDOW, false)) {
                \BCC\Core\Log\Logger::info('[bcc-trust] Validator team invite email throttled', ['page_id' => $pageId, 'event_id' => $eventId]);
                return;
            }
            if (!RateLimiter::allowByKey('validator_team_invite_mail:u' . $inviteeId, self::TEAM_INVITE_MAIL_PER_INVITEE, self::TEAM_INVITE_MAIL_INVITEE_WINDOW, false)) {
                // The daily cap refused this one, so the page's weekly slot it just took is given back: a skip must not also block the next real invite for that page.
                RateLimiter::releaseByKey($pageKey, self::TEAM_INVITE_MAIL_PAGE_WINDOW);
                \BCC\Core\Log\Logger::info('[bcc-trust] Validator team invite email throttled', ['page_id' => $pageId, 'event_id' => $eventId]);
                return;
            }
            PrivacySettings::prime($actorKind === 'member' ? [$actorId] : []);
            $actor     = $actorKind === 'member' && $actorId > 0 ? self::teamMailName($actorId, $inviteeId) : 'BCC staff';
            $roleLabel = $role === 'administrator' ? 'administrator' : 'representative';
            $title     = self::teamMailText(html_entity_decode((string) get_the_title($pageId), ENT_QUOTES, 'UTF-8'), 'a validator page');
            $origin    = FrontendRedirect::firstOrigin();
            $link      = $origin === null ? '' : rtrim($origin, '/') . '/me/validator-pages';
            $siteName  = get_bloginfo('name') ?: 'BCC';

            $body = sprintf(
                "Hello %s,\n\n%s invited you to join the team of %s as %s.\n\nWhen: %s UTC\n",
                self::teamMailText(PlainTextFields::decode((string) $user->display_name), 'there'),
                $actor,
                $title,
                $roleLabel === 'administrator' ? 'an administrator' : 'a representative',
                gmdate('Y-m-d H:i:s')
            );
            if ($link !== '') {
                $body .= "\nReview the invitation: " . $link . "\n";
            }
            $body .= "\nNothing changes unless you accept the invitation on that page. If you do not recognise it, you can decline it there or leave it.\n\n— The " . $siteName . ' Team';

            self::send($user->user_email, sprintf('[%s] You have been invited to a validator team', $siteName), $body, 'validator_team_changed_send_failed', $inviteeId);
        } catch (\Throwable $e) {
            \BCC\Core\Observability\DegradationMetrics::record('account_security_mail', 'validator_team_changed_send_failed');
            \BCC\Core\Log\Logger::error('[bcc-trust] Validator team invitee email unavailable', ['page_id' => $pageId]);
        }
    }

    private static function teamMailName(int $userId, int $viewerId): string
    {
        $user = $userId > 0 ? get_userdata($userId) : false;

        return $user instanceof \WP_User ? self::teamMailText(PlainTextFields::decode(PublicIdentity::forUser($user, $viewerId)['display_name']), 'A member') : 'A member';
    }

    /**
     * A name or title another person typed, made safe to put in a plain-text
     * email: control characters and line breaks become single spaces, and
     * anything a mail client would turn into a link (a scheme URL, a "www."
     * address, a bare domain, an email address) is dropped. Capped at 80
     * characters; $fallback stands in when nothing is left.
     */
    private static function teamMailText(string $text, string $fallback): string
    {
        $text = (string) preg_replace('~(?:[a-z][a-z0-9+.-]*://|www\.)\S*~iu', ' ', $text);
        $text = (string) preg_replace('~\S+@\S+~u', ' ', $text);
        $text = (string) preg_replace('~(?:[a-z0-9-]+\.)+[a-z]{2,}(?:[/:?#]\S*)?~iu', ' ', $text);
        $text = (string) preg_replace('~[\p{C}\s]+~u', ' ', $text);
        $text = trim(mb_substr(trim($text), 0, 80));

        return $text !== '' ? $text : $fallback;
    }

    /**
     * Sessions revoked everywhere — the user (or an attacker) just
     * called `/auth/logout-everywhere`. Every outstanding token for
     * this account has been invalidated; the user will need to sign
     * back in on every device including this one.
     *
     * Track-F redundancy: an attacker who triggers this to lock the
     * legitimate user out still trips the email channel — the
     * out-of-band warning reaches the inbox the attacker can't
     * suppress.
     */
    public static function sessionsRevokedAll(int $userId): void
    {
        $user = self::recipient($userId, 'sessions_revoked_all_send_failed');
        if ($user === null) {
            return;
        }

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] All other devices signed out', $siteName);
        $body     = sprintf(
            "Hello %s,\n\n"
            . "Your %s account was just signed out of every device.\n\n"
            . "When: %s\n"
            . "IP:   %s\n\n"
            . "If you initiated this — for example, because you suspected a "
            . "stolen session — no action is needed. You'll be asked to sign "
            . "back in on every device the next time you use them.\n\n"
            . "If you did NOT initiate this, your account may have been "
            . "compromised. Change your password immediately, then sign back "
            . "in. Reply to this email if you need help.\n\n"
            . "— The %s Team",
            PlainTextFields::forMail($user->display_name),
            $siteName,
            gmdate('Y-m-d H:i:s') . ' UTC',
            self::clientIp(),
            $siteName
        );

        self::send($user->user_email, $subject, $body, 'sessions_revoked_all_send_failed', $userId);
    }

    /**
     * Password-reset link requested — the user (or someone claiming to
     * be them) hit /auth/forgot-password. The endpoint always responds
     * "ok" regardless of whether a matching user exists (anti-
     * enumeration); this mail is only sent when a real user was found.
     *
     * The reset URL is itself the secret (one-shot, 24-hour TTL via
     * WP's user_activation_key). Emitting it in plain text is the
     * standard WP behavior — the body around it carries the canary
     * signal so a user who didn't request the reset learns about an
     * unauthorized attempt against their account.
     */
    public static function passwordResetRequested(int $userId, string $resetUrl): void
    {
        $user = self::recipient($userId, 'password_reset_requested_send_failed');
        if ($user === null) {
            return;
        }

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] Reset your password', $siteName);
        $body     = sprintf(
            "Hello %s,\n\n"
            . "Someone requested a password reset for your %s account.\n\n"
            . "When: %s\n"
            . "IP:   %s\n\n"
            . "If this was you, click the link below to set a new password. "
            . "The link is single-use and expires in 24 hours:\n\n"
            . "%s\n\n"
            . "If you did NOT request this, ignore this email — your password "
            . "stays the same. Repeated unexpected reset emails could mean "
            . "someone is targeting your account; reply if you'd like help "
            . "investigating.\n\n"
            . "— The %s Team",
            PlainTextFields::forMail($user->display_name),
            $siteName,
            gmdate('Y-m-d H:i:s') . ' UTC',
            self::clientIp(),
            $resetUrl,
            $siteName
        );

        self::send($user->user_email, $subject, $body, 'password_reset_requested_send_failed', $userId);
    }

    // ── internals ─────────────────────────────────────────────────────

    /**
     * The member a notice goes to, or null when there is nobody to write to:
     *
     *   - the member has no inbox: no address, or the stand-in address a
     *     wallet sign-up gets. One log line, nothing is sent or counted;
     *   - the member could not be read: a notice that failed, logged and
     *     counted as one. "Could not read" is never "has no address";
     *   - the account is gone.
     *
     * An address that is not well formed is left to send(), which logs it.
     */
    private static function recipient(int $userId, string $failureEvent): ?\WP_User
    {
        $user = get_userdata($userId);
        if (!$user instanceof \WP_User) {
            self::memberCouldNotBeRead($userId, $failureEvent);
            return null;
        }

        return self::hasNoInbox((string) $user->user_email, $failureEvent, $userId) ? null : $user;
    }

    /**
     * get_userdata() answered nothing: is the account gone (false), or could
     * it not be read (true)? The second is a notice nobody gets, so it is
     * logged and counted like a failed send. Never throws.
     */
    private static function memberCouldNotBeRead(int $userId, string $failureEvent): bool
    {
        try {
            if (!ClaimRepository::accountExistsStrict($userId)) {
                return false;
            }
        } catch (\Throwable) {
            // The strict read did not run either.
        }

        \BCC\Core\Log\Logger::error('[bcc-trust] AccountSecurityMailer could not read the member; notice not sent', [
            'event'   => $failureEvent,
            'user_id' => $userId,
        ]);
        \BCC\Core\Observability\DegradationMetrics::record('account_security_mail', $failureEvent);

        return true;
    }

    /** No address, or a wallet sign-up's stand-in address: nobody reads mail there. */
    private static function hasNoInbox(string $email, string $failureEvent, int $userId): bool
    {
        if ($email !== '' && !AccountRecoveryService::isPlaceholderEmail($email)) {
            return false;
        }

        \BCC\Core\Log\Logger::info('[bcc-trust] AccountSecurityMailer: the member has no inbox, no mail sent', [
            'event'   => $failureEvent,
            'user_id' => $userId,
        ]);

        return true;
    }

    /**
     * Send wrapper. Never throws; logs + records DegradationMetric on
     * failure. Caller's mutation has already committed.
     */
    private static function send(string $to, string $subject, string $body, string $failureEvent, int $userId): bool
    {
        if (self::hasNoInbox($to, $failureEvent, $userId)) {
            return false;
        }
        if (!is_email($to)) {
            // Nothing was handed to the mail function, and an address that cannot receive
            // mail is not a mail-system fault: one line for triage (no address), no counter.
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] AccountSecurityMailer recipient is not a usable address', [
                    'event'   => $failureEvent,
                    'user_id' => $userId,
                ]);
            }

            return false;
        }

        $headers = [];
        $from = self::fromHeader();
        if ($from !== '') {
            $headers[] = $from;
        }

        $sent = false;
        try {
            $sent = (bool) wp_mail($to, $subject, $body, $headers);
        } catch (\Throwable $e) {
            // wp_mail itself shouldn't throw, but PHPMailer can if a
            // filter mis-configures it. Treat any throwable as failure.
            $sent = false;
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[bcc-trust] AccountSecurityMailer wp_mail threw', [
                    'event'   => $failureEvent,
                    'user_id' => $userId,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        if (!$sent) {
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[bcc-trust] AccountSecurityMailer wp_mail failed', [
                    'event'   => $failureEvent,
                    'user_id' => $userId,
                ]);
            }
            // Per /system/health surface — sustained activation here =
            // mail subsystem unhealthy on a security-critical path.
            \BCC\Core\Observability\DegradationMetrics::record('account_security_mail', $failureEvent);
        }

        return $sent;
    }

    /**
     * Resolve the client IP via IpResolver (spoof-proof, Cloudflare-aware).
     * Falls back to "unknown" when the resolver returns its safe default.
     */
    private static function clientIp(): string
    {
        $ip = IpResolver::getClientIp();
        return ($ip && $ip !== '0.0.0.0') ? $ip : 'unknown';
    }

    /**
     * Truncate a wallet address to first-6 / last-4. Full addresses in
     * outbound email = PII leak if the inbox is shared or quoted. Six
     * leading chars are enough to identify which wallet (chain prefix +
     * a few hex chars) without exposing the whole address.
     */
    private static function truncateAddress(string $address): string
    {
        $len = strlen($address);
        if ($len <= 12) {
            return $address;
        }
        return substr($address, 0, 6) . '…' . substr($address, $len - 4);
    }

    /**
     * Mask an email for use INSIDE another email's body. Keeps the
     * domain visible (so the user can confirm) and the first char of
     * the local part. "alice@example.com" → "a***@example.com".
     */
    private static function maskEmail(string $email): string
    {
        $at = strpos($email, '@');
        if ($at === false || $at < 1) {
            return $email;
        }
        $local  = substr($email, 0, $at);
        $domain = substr($email, $at);
        $first  = substr($local, 0, 1);
        return $first . str_repeat('*', max(1, strlen($local) - 1)) . $domain;
    }
}
