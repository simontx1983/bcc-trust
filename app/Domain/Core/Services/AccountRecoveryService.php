<?php
/**
 * AccountRecoveryService — single source of truth for "can this account
 * be recovered without the wallet it signed up with?"
 *
 * Wallet-signup accounts are minted with a random, never-shown password
 * and (when the user supplies no email) a deterministic, undeliverable
 * placeholder address (see AuthEndpoint::placeholderEmailForWallet). For
 * such an account the wallet is the ONLY credential: forgot-password
 * mails the dead placeholder, and the email-change endpoint requires the
 * password the user never had. Losing the wallet = permanent lockout.
 *
 * This service centralises the "does a real recovery channel exist?"
 * question so the unlink guard, the (Phase 2) recovery-email endpoint,
 * and the (Phase 3) /me posture all agree on one definition rather than
 * re-deriving it. A recovery email is a validly-formatted address that
 * is NOT the placeholder domain AND whose inbox is not still pending proof
 * (F-332): an address typed at wallet sign-up starts unverified
 * (`_bcc_email_verified` = '0', a code mailed to it) and only becomes the
 * account's way back in once POST /auth/verify-email confirms it. Until
 * then nobody has shown they read that inbox, so it can't count as a
 * recovery channel — and the member can still replace a typo through the
 * recovery-email route. A legacy account with no flag at all ('') keeps
 * counting, as it always has.
 *
 * @package BCC\Trust\Core\Services
 * @since   2026-06-10 (wallet recovery, phase 1)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\REST\Auth\AuthSupport;

if (!defined('ABSPATH')) {
    exit;
}

final class AccountRecoveryService
{
    /**
     * Domain used for the stand-in address of an account that has no
     * confirmed one: a wallet sign-up, or a sign-up with a provider that
     * confirmed no address. `.local` keeps these firmly out of any real-MX
     * collision class; `noreply` makes the no-mail intent explicit.
     * AuthSupport::placeholderEmailForWallet() and newPlaceholderEmail() are
     * the only generators — everything that needs to RECOGNISE a placeholder
     * routes through isPlaceholderEmail() here.
     */
    public const PLACEHOLDER_EMAIL_DOMAIN = 'noreply.bcc.local';

    /**
     * True when $email is a synthetic wallet-signup placeholder (an
     * address on PLACEHOLDER_EMAIL_DOMAIN) rather than a real inbox the
     * user can receive mail at. Case-insensitive on the domain.
     */
    public static function isPlaceholderEmail(string $email): bool
    {
        return str_ends_with(strtolower($email), '@' . self::PLACEHOLDER_EMAIL_DOMAIN);
    }

    /**
     * F-458: may a TYPED $email be stored as an account's address? Only a
     * well-formed email that is not on the reserved PLACEHOLDER_EMAIL_DOMAIN.
     *
     * The domain is BCC's own marker for "minted by a wallet sign-up, no
     * inbox". isPlaceholderEmail() decides on it in several places:
     *   - knowsPassword(): an account on the domain never chose a password;
     *   - AuthSupport::verificationAddress(): the pending address is proven
     *     instead;
     *   - MyAccountEndpoint's change notice: no old inbox to tell.
     *
     * So an ordinary account that typed an address on it would pass for a
     * wallet account. Every input that stores a typed address refuses
     * anything else, each with its own "not a valid email" answer:
     * password sign-up, the wallet sign-up's typed email, OAuth completion,
     * the email change, and the recovery email.
     */
    public static function isUsableEmail(string $email): bool
    {
        return $email !== '' && is_email($email) !== false && !self::isPlaceholderEmail($email);
    }

    /**
     * True when the user has a real (non-placeholder, well-formed) email
     * that is not pending verification — a channel /auth/forgot-password
     * can actually reach, owned by the member. This is the account's
     * email-based way back in if every linked wallet is lost.
     *
     * For display. A failed read of the "proven" mark looks like an older
     * account without one, so it answers true. Whatever is decided on it asks
     * {@see hasRecoveryEmailOrUnknown()}.
     */
    public static function hasRecoveryEmail(int $userId): bool
    {
        // F-332: an address still awaiting its verification code ('0') is
        // not a recovery channel yet. '1' (proven) and '' (legacy) are.
        return self::accountEmailIsUsable($userId)
            && (string) get_user_meta($userId, AuthSupport::META_EMAIL_VERIFIED, true) !== '0';
    }

    /**
     * hasRecoveryEmail() for decisions: null when the "proven" mark could not
     * be read. Asks the database, not the meta cache.
     */
    public static function hasRecoveryEmailOrUnknown(int $userId): ?bool
    {
        if (!self::accountEmailIsUsable($userId)) {
            return false;
        }

        $read = UserMetaRepository::firstValuesOrUnknown([$userId], [AuthSupport::META_EMAIL_VERIFIED], true);

        return $read === null ? null : ($read[$userId][AuthSupport::META_EMAIL_VERIFIED] ?? '') !== '0';
    }

    private static function accountEmailIsUsable(int $userId): bool
    {
        $user = $userId > 0 ? get_userdata($userId) : false;

        return $user instanceof \WP_User && self::isUsableEmail((string) $user->user_email);
    }

    /**
     * Is the account's own address confirmed by its owner? The settings page
     * uses it to offer "Confirm my email".
     *
     * true  = the address is proven ('1');
     * false = a real address that is not proven yet: waiting for its code
     *         ('0') or from before the flag existed ('', which signs in and
     *         recovers as proven but gets no sign-in notices);
     * null  = nothing to confirm: no address, one that is not well formed, or
     *         a stand-in one while no typed address is waiting for its code
     *         (the same test the mailer and the resend route use,
     *         isUsableEmail()).
     *
     * A typed address that is still waiting (PendingEmailService::
     * META_PENDING_SIGNUP_EMAIL) is `false`: it is what the member's code
     * will confirm.
     *
     * Own account only; it carries no address. {@see ownEmail()} does.
     */
    public static function emailConfirmed(int $userId): ?bool
    {
        if ($userId <= 0) {
            return null;
        }

        $user = get_userdata($userId);
        if (!$user instanceof \WP_User) {
            return null;
        }
        if (self::isPlaceholderEmail((string) $user->user_email)) {
            return self::isUsableEmail(PendingEmailService::pendingSignupEmail($userId)) ? false : null;
        }
        if (!self::isUsableEmail((string) $user->user_email)) {
            return null;
        }

        return (string) get_user_meta($userId, \BCC\Trust\Core\REST\Auth\AuthSupport::META_EMAIL_VERIFIED, true) === '1';
    }

    /**
     * The account's address and its emailConfirmed() state, for the member
     * themselves only. While an address typed at sign-up waits for its code,
     * it is that address, not confirmed. Both are null when there is no usable
     * address: the stand-in one is never handed out. The whole answer is null
     * when the account, the waiting address or the state could not be read, so
     * a failed read never passes for "no email".
     *
     * @return array{email: string|null, email_confirmed: bool|null}|null
     */
    public static function ownEmail(int $userId): ?array
    {
        $user = $userId > 0 ? get_userdata($userId) : false;
        if (!$user instanceof \WP_User) {
            return null;
        }

        $email   = (string) $user->user_email;
        $standIn = self::isPlaceholderEmail($email);
        if (!$standIn && !self::isUsableEmail($email)) {
            return ['email' => null, 'email_confirmed' => null];
        }

        $key  = $standIn ? PendingEmailService::META_PENDING_SIGNUP_EMAIL : \BCC\Trust\Core\REST\Auth\AuthSupport::META_EMAIL_VERIFIED;
        $read = \BCC\Core\Repositories\UserMetaRepository::firstValuesOrUnknown([$userId], [$key], true);
        if ($read === null) {
            return null;
        }

        $value = $read[$userId][$key] ?? '';
        if ($standIn) {
            return self::isUsableEmail($value) ? ['email' => $value, 'email_confirmed' => false] : ['email' => null, 'email_confirmed' => null];
        }

        return ['email' => $email, 'email_confirmed' => $value === '1'];
    }

    /**
     * F-253: '1' when the member knows their password, '0' when the account
     * was minted with a random, never-shown one (wallet and OAuth signup).
     * Written at signup; flipped to '1' whenever a password is actually set
     * (reset, in-app change, wp-admin edit — UserLifecycleService).
     */
    public const META_HAS_PASSWORD = 'bcc_has_password';

    /** createAccount()'s error while another request is giving the same address away. Nothing was created. */
    public const ADDRESS_BUSY = 'bcc_address_busy';

    /** True while createAccount() is inside wp_insert_user(): see {@see self::isCreatingAccount()}. */
    private static bool $creatingAccount = false;

    /**
     * The ONE way an account is created, so its has-a-password record is
     * written once and right.
     *
     * Core fires `wp_set_password` inside wp_insert_user() for a NEW user,
     * before it saves `meta_input`, and our hook for it
     * (UserLifecycleService::onPasswordSet) writes '1'. Core then ADDS
     * `meta_input` rows with add_user_meta(), so a '0' passed in `meta_input`
     * became a second row behind the '1' and was never read. While this runs
     * the hook stands aside ({@see self::isCreatingAccount()}), so the one
     * row is the one passed here: '1' when the member chose the password,
     * '0' when it is random and never shown (wallet and OAuth sign-up).
     *
     * A real address is looked up and taken in one step
     * (PendingEmailService::whileHoldingAddress()): two requests for the same
     * address never both get it.
     *
     * The member's yes to "18 or older, and the Terms" is written in the same
     * step ({@see TermsConfirmation::createWithRecord()}). While it is
     * required, a caller that does not pass it gets NOT_CONFIRMED and nothing
     * is created: a way to sign up that forgets it is refused here.
     *
     * @param array<string, mixed> $userdata as for wp_insert_user(); a record of its own in
     *        `meta_input` is replaced
     * @param array{terms: string, privacy: string}|null $confirmedTexts the versions the member
     *        said yes to in this request ({@see TermsConfirmation::shownIn()}), null for no yes
     * @return int|\WP_Error the new user id, or the error wp_insert_user() gave
     */
    public static function createAccount(
        array $userdata,
        bool $memberChoseThePassword,
        ?array $confirmedTexts = null
    ): int|\WP_Error {
        if ($confirmedTexts === null && TermsConfirmation::isRequired()) {
            return new \WP_Error(TermsConfirmation::NOT_CONFIRMED, TermsConfirmation::NOT_CONFIRMED_MESSAGE);
        }

        $meta = isset($userdata['meta_input']) && is_array($userdata['meta_input']) ? $userdata['meta_input'] : [];
        $meta[self::META_HAS_PASSWORD] = $memberChoseThePassword ? '1' : '0';
        $userdata['meta_input']        = $meta;

        $email = (string) ($userdata['user_email'] ?? '');
        if (!self::isUsableEmail($email)) {
            return self::insertAccount($userdata, $confirmedTexts);
        }

        return PendingEmailService::whileHoldingAddress(
            $email,
            static fn (): int|\WP_Error => self::insertAccount($userdata, $confirmedTexts),
            static fn (): \WP_Error => new \WP_Error(self::ADDRESS_BUSY, 'The address is being used by another request.')
        );
    }

    /**
     * @param array<string, mixed> $userdata
     * @param array{terms: string, privacy: string}|null $confirmedTexts
     */
    private static function insertAccount(array $userdata, ?array $confirmedTexts): int|\WP_Error
    {
        $outer                 = self::$creatingAccount;
        self::$creatingAccount = true;
        try {
            return TermsConfirmation::createWithRecord(
                $userdata,
                $confirmedTexts,
                static fn (array $data): int|\WP_Error => wp_insert_user($data)
            );
        } finally {
            self::$creatingAccount = $outer;
        }
    }

    /**
     * Is an account being created right now by createAccount()? The
     * `wp_set_password` hook ignores a password set as part of creation: it
     * records what the member did, and creating the account is not that.
     */
    public static function isCreatingAccount(): bool
    {
        return self::$creatingAccount;
    }

    /**
     * Does the member have a password they know? Drives which confirmation
     * the settings forms show (password field, or "sign with your wallet").
     *
     *   true  — they set one (password signup, or any later set/reset)
     *   false — never: a wallet/OAuth signup that has not set one, or an
     *           older wallet signup still on its placeholder email (no
     *           reset could ever have reached it)
     *   null  — unknown: an account from before F-253 with a real email
     *           (a password signup, or an OAuth signup — can't be told
     *           apart). The client offers both confirmations.
     */
    public static function hasPassword(int $userId): ?bool
    {
        if ($userId <= 0) {
            return null;
        }

        // Every row, not the first. An account made before createAccount()
        // has two rows when it was created without a password the member
        // knows: '1' (core's wp_set_password hook) then '0'. A real password
        // set later rewrites ALL rows to '1' (update_user_meta), so a '0' row
        // means no password was ever set, and it wins over a '1'.
        $rows = get_user_meta($userId, self::META_HAS_PASSWORD, false);
        $rows = is_array($rows) ? $rows : [$rows];
        $flags = array_map(static fn ($row): string => (string) $row, $rows);
        if (in_array('0', $flags, true)) {
            return false;
        }
        if (in_array('1', $flags, true)) {
            return true;
        }

        $user = get_userdata($userId);
        if ($user instanceof \WP_User && self::isPlaceholderEmail((string) $user->user_email)) {
            return false;
        }

        return null;
    }

    /**
     * F-253: the wallet_links id of the wallet the account was CREATED with,
     * written by POST /auth/wallet-signup once that link commits — and
     * nowhere else. Its exact link row: a relink (a new row) is not it, and
     * an OAuth / password account never has one. Read by
     * AccountCredentialCheck's signup-wallet exception.
     */
    public const META_SIGNUP_WALLET_LINK = 'bcc_signup_wallet_link';

    public static function markHasPassword(int $userId): void
    {
        if ($userId > 0) {
            update_user_meta($userId, self::META_HAS_PASSWORD, '1');
        }
    }
}
