<?php
/**
 * AuthMailer — auth-flow transactional emails.
 *
 * Owns the "what and when" for auth-specific email sends. Generates
 * the HTML body and delegates delivery to BccMailer (in bcc-core),
 * which owns the "how": headers, wp_mail(), and DegradationMetrics.
 *
 * Current sends:
 *   - Email-address verification (OTP code + one-shot link)
 *   - Signup welcome (sent after email is confirmed)
 *
 * Constraints (inherited from AccountSecurityMailer discipline):
 *   - Never throws. All sends are best-effort side channels.
 *   - Callers must not let a failed send block a mutation or signup.
 *   - HTML content: all user-supplied values are htmlspecialchars()
 *     escaped before interpolation. No raw user data in the body.
 *
 * @package BCC\Trust\Core\Services
 * @since   2026-06-02 (email-verification track)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Mail\BccMailer;
use BCC\Trust\Core\Support\FrontendRedirect;
use BCC\Trust\Core\Support\PlainTextFields;

if (!defined('ABSPATH')) {
    exit;
}

final class AuthMailer
{
    private const VERIFY_EMAIL_FAILURE_EVENT      = 'verify_email_send_failed';
    private const WELCOME_FAILURE_EVENT            = 'welcome_email_send_failed';
    private const PASSWORD_RESET_FAILURE_EVENT     = 'password_reset_email_send_failed';
    private const TWO_FA_FAILURE_EVENT             = '2fa_email_send_failed';
    private const STEP_UP_FAILURE_EVENT            = 'step_up_email_send_failed';

    /**
     * Path of the masthead logo within the WordPress uploads tree.
     *
     * Kept as a path, not a URL: the logo is a /wp-content asset and must
     * follow the WordPress host. It was previously pinned to the bare apex,
     * which breaks the moment WP moves off it (the apex becomes the Next.js
     * app) — a 404 logo in every verification, welcome, reset and 2FA email.
     */
    private const LOGO_PATH = '/wp-content/uploads/2026/05/Blue-Collar-Crypto-Logo.png';

    /** Fallback link text when no frontend origin is configured. */
    private const SITE_LABEL_FALLBACK = 'bluecollarcrypto.io';

    /**
     * Masthead logo URL — always on the WordPress origin, since that is
     * where /wp-content is served from.
     *
     * `site_url()` (WP_SITEURL), NOT `home_url()`. This install runs the
     * headless split: WP_SITEURL is the WordPress origin (cms.*) while
     * WP_HOME stays the public front door (the apex, served by Next.js).
     * home_url() here would point /wp-content at the Next.js app and 404.
     */
    private static function logoUrl(): string
    {
        return site_url(self::LOGO_PATH);
    }

    /**
     * Human-facing site URL for the email footer — the Next.js app, not
     * WordPress. Falls back to the WP host when BCC_FRONTEND_ORIGIN is
     * unset, matching FrontendRedirect::defaultReturn().
     */
    private static function siteUrl(): string
    {
        return FrontendRedirect::firstOrigin() ?? home_url('/');
    }

    /** Bare host of siteUrl(), used as the visible footer link text. */
    private static function siteLabel(): string
    {
        $host = wp_parse_url(self::siteUrl(), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : self::SITE_LABEL_FALLBACK;
    }

    /**
     * Send the email-address verification email.
     *
     * The email contains two paths to verification:
     *   1. A 6-digit OTP the user types into the /verify-email page.
     *   2. A one-shot button/link that auto-verifies on click.
     *
     * Both paths have independent TTLs (OTP: 15 min, link: 24 h).
     *
     * The mail names the account's @handle (F-294): several wallet sign-ups
     * can hold one address pending, so its inbox can get a code for each,
     * and the display name is whatever each sign-up chose. The handle is
     * unique, so the inbox owner can tell which account a code confirms.
     * The merged design lets users on locked-down email clients (no
     * clickable links) still verify, while giving normal users the
     * lower-friction button path.
     *
     * Never throws. Failure is logged + recorded via BccMailer's
     * DegradationMetrics integration under BccMailer::SUBSYSTEM /
     * 'verify_email_send_failed'. Callers MUST NOT block the signup
     * flow on the return value — the user was already created.
     *
     * @param int    $userId    WP user ID of the newly created account.
     * @param string $to        Recipient address (= the address being verified).
     * @param string $otpCode   6-digit plain-text OTP (not the hash — the raw
     *                          code the user will type in).
     * @param string $verifyUrl One-shot token URL built by AuthEndpoint.
     */
    public static function sendVerificationEmail(
        int $userId,
        string $to,
        string $otpCode,
        string $verifyUrl
    ): void {
        if ($to === '' || !is_email($to)) {
            return;
        }

        $user = get_userdata($userId);
        if (!($user instanceof \WP_User)) {
            return;
        }

        $siteName    = get_bloginfo('name') ?: 'BCC';
        $displayName = PlainTextFields::forMail($user->display_name ?: $user->user_login);
        $handle      = trim((string) get_user_meta($userId, HandleService::META_HANDLE, true));
        $subject     = sprintf('[%s] Verify your email address', $siteName);

        BccMailer::send(
            $to,
            $subject,
            self::buildVerifyHtml($siteName, $displayName, $handle, $otpCode, $verifyUrl),
            self::VERIFY_EMAIL_FAILURE_EVENT
        );
    }

    /**
     * Send the post-verification welcome email.
     *
     * Dispatched after the user completes email verification — account is
     * now active. Confirms their handle and surfaces a CTA to the floor.
     *
     * Never throws. Failure is logged + recorded under BccMailer::SUBSYSTEM /
     * 'welcome_email_send_failed'. Callers MUST NOT block the verification
     * response on the return value.
     *
     * @param string $to       Recipient address (the verified email).
     * @param string $handle   The user's BCC handle (e.g. "tialuxe").
     * @param string $loginUrl Frontend URL to sign in / go to the floor.
     */
    public static function sendWelcomeEmail(
        string $to,
        string $handle,
        string $loginUrl
    ): void {
        if ($to === '' || !is_email($to)) {
            return;
        }

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf("Welcome to %s — you're on the floor", $siteName);

        BccMailer::send(
            $to,
            $subject,
            self::buildWelcomeHtml($siteName, $handle, $to, $loginUrl),
            self::WELCOME_FAILURE_EVENT
        );
    }

    /**
     * Send the password-reset request email.
     *
     * Dispatched when a user submits /auth/forgot-password. Contains a
     * single-use reset link (24h TTL) and request metadata (timestamp +
     * IP) so the user can recognise and investigate unexpected requests.
     *
     * Never throws. Failure is logged + recorded under BccMailer::SUBSYSTEM /
     * 'password_reset_email_send_failed'. Callers MUST NOT block the
     * forgot-password response on the return value.
     *
     * @param int    $userId     WP user ID.
     * @param string $to         Recipient address.
     * @param string $resetUrl   Single-use reset URL (24h TTL).
     * @param string $requestIp  Requester IP (shown in email; empty = omit).
     */
    public static function sendPasswordResetEmail(
        int $userId,
        string $to,
        string $resetUrl,
        string $requestIp = ''
    ): void {
        if ($to === '' || !is_email($to)) {
            return;
        }

        $user = get_userdata($userId);
        if (!($user instanceof \WP_User)) {
            return;
        }

        $siteName    = get_bloginfo('name') ?: 'BCC';
        $displayName = PlainTextFields::forMail($user->display_name ?: $user->user_login);
        $requestedAt = gmdate('Y-m-d H:i:s') . ' UTC';
        $subject     = sprintf('[%s] Reset your password', $siteName);

        BccMailer::send(
            $to,
            $subject,
            self::buildPasswordResetHtml($siteName, $displayName, $resetUrl, $requestIp, $requestedAt),
            self::PASSWORD_RESET_FAILURE_EVENT
        );
    }

    // ── HTML builders ─────────────────────────────────────────────

    /**
     * Verification email HTML.
     *
     * Dark-themed, table-based for maximum email-client compatibility.
     * Top accent stripe: BCC blue (#16b5e6).
     * OTP box: dark bg with blue border and blue digits.
     * Two paths: enter code in app OR click the button (24h link).
     * Names the account's @handle when it has one ('' omits the line;
     * every account that can finish verifying has a handle).
     */
    private static function buildVerifyHtml(
        string $siteName,
        string $displayName,
        string $handle,
        string $otpCode,
        string $verifyUrl
    ): string {
        $safeSiteName    = htmlspecialchars($siteName,    ENT_QUOTES, 'UTF-8');
        $safeDisplayName = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
        $accountLine     = $handle === '' ? '' : '<p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#c9d1d9;">'
            . 'This code confirms the email for <strong>@' . htmlspecialchars($handle, ENT_QUOTES, 'UTF-8') . '</strong>.'
            . ' If that isn&rsquo;t your account, ignore this email.</p>';
        $safeOtp         = htmlspecialchars($otpCode,     ENT_QUOTES, 'UTF-8');
        $safeVerifyUrl   = htmlspecialchars($verifyUrl,   ENT_QUOTES, 'UTF-8');
        $logoUrl         = htmlspecialchars(self::logoUrl(),   ENT_QUOTES, 'UTF-8');
        $siteUrl         = htmlspecialchars(self::siteUrl(),   ENT_QUOTES, 'UTF-8');
        $siteLabel       = htmlspecialchars(self::siteLabel(), ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="x-apple-disable-message-reformatting">
<title>Verify your email &mdash; {$safeSiteName}</title>
</head>
<body style="margin:0;padding:0;background-color:#0d1117;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#0d1117">
  <tr>
    <td align="center" style="padding:40px 16px 56px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;border-collapse:separate;">

        <tr>
          <td align="center" style="padding:0 0 24px;">
            <img src="{$logoUrl}"
                 alt="{$safeSiteName}" width="130" height="auto"
                 style="display:block;max-width:130px;height:auto;border:0;outline:none;text-decoration:none;">
          </td>
        </tr>

        <tr>
          <td bgcolor="#161b22" style="background-color:#161b22;border:1px solid #30363d;border-radius:16px;overflow:hidden;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">

              <tr>
                <td bgcolor="#16b5e6" style="background-color:#16b5e6;height:3px;font-size:3px;line-height:3px;">&nbsp;</td>
              </tr>

              <tr>
                <td style="padding:36px 36px 28px;">

                  <h1 style="margin:0 0 20px;font-size:22px;font-weight:600;color:#f0f6fc;line-height:1.3;">
                    Verify your email address
                  </h1>
                  <p style="margin:0 0 14px;font-size:16px;font-weight:500;color:#c9d1d9;line-height:1.5;">
                    Hello, {$safeDisplayName}
                  </p>
                  <p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#8b949e;">
                    Enter this code in the app to confirm your email and finish setting up your account.
                    The code is valid for&nbsp;15&nbsp;minutes.
                  </p>
                  {$accountLine}
                  <p style="margin:0 0 28px;font-size:15px;line-height:1.65;color:#c9d1d9;">
                    <strong>If you didn&rsquo;t create this account, ignore this email.</strong>
                    Don&rsquo;t enter the code or click the button &mdash; the address stays unverified unless you do.
                  </p>

                  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 28px;border-collapse:separate;">
                    <tr>
                      <td align="center" bgcolor="#0d1117"
                          style="background-color:#0d1117;border:1px solid #16b5e6;border-radius:12px;padding:28px 24px;">
                        <span style="display:block;font-family:'Courier New',Courier,monospace;font-size:44px;font-weight:700;letter-spacing:14px;color:#16b5e6;line-height:1;padding-left:14px;">{$safeOtp}</span>
                        <span style="display:block;margin-top:10px;font-size:12px;letter-spacing:0.5px;text-transform:uppercase;color:#484f58;">Expires in 15 minutes &middot; one-time use</span>
                      </td>
                    </tr>
                  </table>

                  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 28px;">
                    <tr>
                      <td style="border-top:1px solid #21262d;font-size:1px;line-height:1px;">&nbsp;</td>
                      <td align="center" style="white-space:nowrap;padding:0 14px;font-size:13px;color:#484f58;">
                        or verify by clicking below
                      </td>
                      <td style="border-top:1px solid #21262d;font-size:1px;line-height:1px;">&nbsp;</td>
                    </tr>
                  </table>

                  <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 32px;">
                    <tr>
                      <td align="center" bgcolor="#16b5e6" style="background-color:#16b5e6;border-radius:8px;">
                        <a href="{$safeVerifyUrl}"
                           style="display:inline-block;padding:13px 32px;color:#ffffff;text-decoration:none;font-size:15px;font-weight:600;line-height:1.4;white-space:nowrap;">
                          Verify my email &rarr;
                        </a>
                      </td>
                    </tr>
                  </table>

                  <p style="margin:0;font-size:13px;line-height:1.6;color:#6e7681;">
                    The button link expires in 24&nbsp;hours. If you didn&rsquo;t create a {$safeSiteName} account,
                    ignore this email &mdash; nothing is verified until the code is entered or the button is clicked.
                  </p>

                </td>
              </tr>

              <tr>
                <td style="padding:16px 36px;border-top:1px solid #21262d;text-align:center;">
                  <p style="margin:0;font-size:12px;color:#484f58;line-height:1.5;">
                    &copy; {$safeSiteName} &bull;
                    <a href="{$siteUrl}" style="color:#484f58;text-decoration:none;">{$siteLabel}</a>
                  </p>
                </td>
              </tr>

            </table>
          </td>
        </tr>

        <tr>
          <td align="center" style="padding:24px 16px 0;">
            <p style="margin:0;font-size:11px;color:#484f58;line-height:1.6;">
              You&rsquo;re receiving this because you registered a {$safeSiteName} account with this address.<br>
              For your security, please do not forward this email.
            </p>
          </td>
        </tr>

      </table>
    </td>
  </tr>
</table>
</body>
</html>
HTML;
    }

    /**
     * Welcome email HTML.
     *
     * Dark-themed, same shell as the verify email.
     * Top accent stripe: BCC orange (#f98a1c) — visually distinguishes
     * it from the blue verify email in a crowded inbox.
     * Shows @handle + email in an account info block, with a CTA to the floor.
     * No password shown — account security improvement over the old WP default.
     */
    private static function buildWelcomeHtml(
        string $siteName,
        string $handle,
        string $email,
        string $loginUrl
    ): string {
        $safeSiteName = htmlspecialchars($siteName,  ENT_QUOTES, 'UTF-8');
        $safeHandle   = htmlspecialchars($handle,    ENT_QUOTES, 'UTF-8');
        $safeEmail    = htmlspecialchars($email,     ENT_QUOTES, 'UTF-8');
        $safeLoginUrl = htmlspecialchars($loginUrl,  ENT_QUOTES, 'UTF-8');
        $logoUrl      = htmlspecialchars(self::logoUrl(),   ENT_QUOTES, 'UTF-8');
        $siteUrl      = htmlspecialchars(self::siteUrl(),   ENT_QUOTES, 'UTF-8');
        $siteLabel    = htmlspecialchars(self::siteLabel(), ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="x-apple-disable-message-reformatting">
<title>Welcome to {$safeSiteName}</title>
</head>
<body style="margin:0;padding:0;background-color:#0d1117;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#0d1117">
  <tr>
    <td align="center" style="padding:40px 16px 56px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;border-collapse:separate;">

        <tr>
          <td align="center" style="padding:0 0 24px;">
            <img src="{$logoUrl}"
                 alt="{$safeSiteName}" width="130" height="auto"
                 style="display:block;max-width:130px;height:auto;border:0;outline:none;text-decoration:none;">
          </td>
        </tr>

        <tr>
          <td bgcolor="#161b22" style="background-color:#161b22;border:1px solid #30363d;border-radius:16px;overflow:hidden;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">

              <tr>
                <td bgcolor="#f98a1c" style="background-color:#f98a1c;height:3px;font-size:3px;line-height:3px;">&nbsp;</td>
              </tr>

              <tr>
                <td style="padding:36px 36px 28px;">

                  <h1 style="margin:0 0 12px;font-size:22px;font-weight:600;color:#f0f6fc;line-height:1.3;">
                    You&rsquo;re on the floor, {$safeHandle}.
                  </h1>
                  <p style="margin:0 0 28px;font-size:15px;line-height:1.65;color:#8b949e;">
                    Your email is confirmed and your account is ready. Welcome to a community of
                    validators, builders, creators, and contributors.
                  </p>

                  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
                         style="margin:0 0 28px;background-color:#0d1117;border:1px solid #30363d;border-radius:12px;border-collapse:separate;">
                    <tr>
                      <td style="padding:20px 24px;">
                        <p style="margin:0 0 10px;font-size:12px;font-weight:600;color:#484f58;text-transform:uppercase;letter-spacing:0.8px;">
                          Your account
                        </p>
                        <p style="margin:0 0 5px;font-size:15px;color:#f0f6fc;">@{$safeHandle}</p>
                        <p style="margin:0;font-size:14px;color:#8b949e;">{$safeEmail}</p>
                      </td>
                    </tr>
                  </table>

                  <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 32px;">
                    <tr>
                      <td align="center" bgcolor="#16b5e6" style="background-color:#16b5e6;border-radius:8px;">
                        <a href="{$safeLoginUrl}"
                           style="display:inline-block;padding:13px 32px;color:#ffffff;text-decoration:none;font-size:15px;font-weight:600;line-height:1.4;white-space:nowrap;">
                          Head to the floor &rarr;
                        </a>
                      </td>
                    </tr>
                  </table>

                  <p style="margin:0;font-size:14px;line-height:1.7;color:#8b949e;">
                    See you on the floor,<br>
                    <span style="color:#f0f6fc;font-weight:500;">The BCC Team</span>
                  </p>

                </td>
              </tr>

              <tr>
                <td style="padding:16px 36px;border-top:1px solid #21262d;text-align:center;">
                  <p style="margin:0;font-size:12px;color:#484f58;line-height:1.5;">
                    &copy; {$safeSiteName} &bull;
                    <a href="{$siteUrl}" style="color:#484f58;text-decoration:none;">{$siteLabel}</a>
                  </p>
                </td>
              </tr>

            </table>
          </td>
        </tr>

        <tr>
          <td align="center" style="padding:24px 16px 0;">
            <p style="margin:0;font-size:11px;color:#484f58;line-height:1.6;">
              You&rsquo;re receiving this because you created a {$safeSiteName} account.<br>
              Blue Collar Crypto &bull; blockchain-powered community for validators, builders, creators, and contributors.
            </p>
          </td>
        </tr>

      </table>
    </td>
  </tr>
</table>
</body>
</html>
HTML;
    }

    /**
     * Password reset request email HTML.
     *
     * Dark-themed, same shell as verify/welcome emails.
     * Top accent stripe: red (#e5534b) — security-action colour.
     * Shows request timestamp + IP so the user can identify unexpected
     * requests. CTA uses BCC blue — consistent with all other emails.
     */
    private static function buildPasswordResetHtml(
        string $siteName,
        string $displayName,
        string $resetUrl,
        string $requestIp,
        string $requestedAt
    ): string {
        $safeSiteName    = htmlspecialchars($siteName,    ENT_QUOTES, 'UTF-8');
        $safeDisplayName = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
        $safeResetUrl    = htmlspecialchars($resetUrl,    ENT_QUOTES, 'UTF-8');
        $safeRequestedAt = htmlspecialchars($requestedAt, ENT_QUOTES, 'UTF-8');
        $logoUrl         = htmlspecialchars(self::logoUrl(),   ENT_QUOTES, 'UTF-8');
        $siteUrl         = htmlspecialchars(self::siteUrl(),   ENT_QUOTES, 'UTF-8');
        $siteLabel       = htmlspecialchars(self::siteLabel(), ENT_QUOTES, 'UTF-8');
        $ipLine = $requestIp !== ''
            ? '<p style="margin:0;font-size:14px;color:#8b949e;"><span style="color:#6e7681;">IP:&nbsp;&nbsp;&nbsp;</span>'
              . htmlspecialchars($requestIp, ENT_QUOTES, 'UTF-8') . '</p>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="x-apple-disable-message-reformatting">
<title>Reset your password &mdash; {$safeSiteName}</title>
</head>
<body style="margin:0;padding:0;background-color:#0d1117;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#0d1117">
  <tr>
    <td align="center" style="padding:40px 16px 56px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;border-collapse:separate;">

        <tr>
          <td align="center" style="padding:0 0 24px;">
            <img src="{$logoUrl}"
                 alt="{$safeSiteName}" width="130" height="auto"
                 style="display:block;max-width:130px;height:auto;border:0;outline:none;text-decoration:none;">
          </td>
        </tr>

        <tr>
          <td bgcolor="#161b22" style="background-color:#161b22;border:1px solid #30363d;border-radius:16px;overflow:hidden;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">

              <tr>
                <td bgcolor="#e5534b" style="background-color:#e5534b;height:3px;font-size:3px;line-height:3px;">&nbsp;</td>
              </tr>

              <tr>
                <td style="padding:36px 36px 28px;">

                  <h1 style="margin:0 0 20px;font-size:22px;font-weight:600;color:#f0f6fc;line-height:1.3;">
                    Reset your password
                  </h1>
                  <p style="margin:0 0 14px;font-size:16px;font-weight:500;color:#c9d1d9;line-height:1.5;">
                    Hello, {$safeDisplayName}
                  </p>
                  <p style="margin:0 0 24px;font-size:15px;line-height:1.65;color:#8b949e;">
                    Someone requested a password reset for your {$safeSiteName} account.
                    Click the button below to set a new password.
                  </p>

                  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
                         style="margin:0 0 28px;background-color:#0d1117;border:1px solid #30363d;border-radius:12px;border-collapse:separate;">
                    <tr>
                      <td style="padding:20px 24px;">
                        <p style="margin:0 0 8px;font-size:12px;font-weight:600;color:#484f58;text-transform:uppercase;letter-spacing:0.8px;">
                          Request details
                        </p>
                        <p style="margin:0 0 4px;font-size:14px;color:#8b949e;">
                          <span style="color:#6e7681;">When:&nbsp;</span>{$safeRequestedAt}
                        </p>
                        {$ipLine}
                      </td>
                    </tr>
                  </table>

                  <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 28px;">
                    <tr>
                      <td align="center" bgcolor="#16b5e6" style="background-color:#16b5e6;border-radius:8px;">
                        <a href="{$safeResetUrl}"
                           style="display:inline-block;padding:13px 32px;color:#ffffff;text-decoration:none;font-size:15px;font-weight:600;line-height:1.4;white-space:nowrap;">
                          Reset my password &rarr;
                        </a>
                      </td>
                    </tr>
                  </table>

                  <p style="margin:0 0 20px;font-size:13px;line-height:1.6;color:#6e7681;">
                    This link is single-use and expires in&nbsp;24&nbsp;hours. Only the most recent link works: requesting another one cancels this one.
                  </p>

                  <p style="margin:0;font-size:13px;line-height:1.65;color:#6e7681;">
                    If you did <strong style="color:#8b949e;">not</strong> request this, ignore this email &mdash;
                    your password stays the same. Repeated unexpected reset emails could mean someone
                    is targeting your account; reply if you&rsquo;d like help investigating.
                  </p>

                </td>
              </tr>

              <tr>
                <td style="padding:16px 36px;border-top:1px solid #21262d;text-align:center;">
                  <p style="margin:0;font-size:12px;color:#484f58;line-height:1.5;">
                    &copy; {$safeSiteName} &bull;
                    <a href="{$siteUrl}" style="color:#484f58;text-decoration:none;">{$siteLabel}</a>
                  </p>
                </td>
              </tr>

            </table>
          </td>
        </tr>

        <tr>
          <td align="center" style="padding:24px 16px 0;">
            <p style="margin:0;font-size:11px;color:#484f58;line-height:1.6;">
              You&rsquo;re receiving this because a password reset was requested for your {$safeSiteName} account.<br>
              For your security, please do not forward this email.
            </p>
          </td>
        </tr>

      </table>
    </td>
  </tr>
</table>
</body>
</html>
HTML;
    }

    /**
     * Send the 2FA login-verification email.
     *
     * Contains a 6-digit OTP the user enters on /login/two-factor to
     * complete sign-in. TTL is 5 minutes (controlled by the transient
     * in AuthEndpoint — this email just conveys the code).
     */
    public static function send2faCode(int $userId, string $to, string $otpCode): void
    {
        if ($to === '' || !is_email($to)) {
            return;
        }
        $user = get_userdata($userId);
        if (!($user instanceof \WP_User)) {
            return;
        }
        $siteName    = get_bloginfo('name') ?: 'BCC';
        $displayName = PlainTextFields::forMail($user->display_name ?: $user->user_login);
        $subject     = sprintf('[%s] Your login verification code', $siteName);
        BccMailer::send(
            $to,
            $subject,
            self::build2faHtml($siteName, $displayName, $otpCode),
            self::TWO_FA_FAILURE_EVENT
        );
    }

    private static function build2faHtml(
        string $siteName,
        string $displayName,
        string $otpCode
    ): string {
        $safeSiteName    = htmlspecialchars($siteName,    ENT_QUOTES, 'UTF-8');
        $safeDisplayName = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
        $safeOtp         = htmlspecialchars($otpCode,     ENT_QUOTES, 'UTF-8');
        $logoUrl         = htmlspecialchars(self::logoUrl(),   ENT_QUOTES, 'UTF-8');
        $siteUrl         = htmlspecialchars(self::siteUrl(),   ENT_QUOTES, 'UTF-8');
        $siteLabel       = htmlspecialchars(self::siteLabel(), ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="x-apple-disable-message-reformatting">
<title>Login verification &mdash; {$safeSiteName}</title>
</head>
<body style="margin:0;padding:0;background-color:#0d1117;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#0d1117">
  <tr>
    <td align="center" style="padding:40px 16px 56px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;border-collapse:separate;">

        <tr>
          <td align="center" style="padding:0 0 24px;">
            <img src="{$logoUrl}"
                 alt="{$safeSiteName}" width="130" height="auto"
                 style="display:block;max-width:130px;height:auto;border:0;outline:none;text-decoration:none;">
          </td>
        </tr>

        <tr>
          <td bgcolor="#161b22" style="background-color:#161b22;border:1px solid #30363d;border-radius:16px;overflow:hidden;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">

              <tr>
                <td bgcolor="#16b5e6" style="background-color:#16b5e6;height:3px;font-size:3px;line-height:3px;">&nbsp;</td>
              </tr>

              <tr>
                <td style="padding:36px 36px 28px;">

                  <h1 style="margin:0 0 20px;font-size:22px;font-weight:600;color:#f0f6fc;line-height:1.3;">
                    Login verification code
                  </h1>
                  <p style="margin:0 0 14px;font-size:16px;font-weight:500;color:#c9d1d9;line-height:1.5;">
                    Hello, {$safeDisplayName}
                  </p>
                  <p style="margin:0 0 28px;font-size:15px;line-height:1.65;color:#8b949e;">
                    Someone (hopefully you) is signing in to your {$safeSiteName} account.
                    Enter this code to complete your login. It expires in&nbsp;5&nbsp;minutes.
                  </p>

                  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 28px;border-collapse:separate;">
                    <tr>
                      <td align="center" bgcolor="#0d1117"
                          style="background-color:#0d1117;border:1px solid #16b5e6;border-radius:12px;padding:28px 24px;">
                        <span style="display:block;font-family:'Courier New',Courier,monospace;font-size:44px;font-weight:700;letter-spacing:14px;color:#16b5e6;line-height:1;padding-left:14px;">{$safeOtp}</span>
                        <span style="display:block;margin-top:10px;font-size:12px;letter-spacing:0.5px;text-transform:uppercase;color:#484f58;">Expires in 5 minutes &middot; one-time use</span>
                      </td>
                    </tr>
                  </table>

                  <p style="margin:0;font-size:13px;line-height:1.65;color:#6e7681;">
                    If you did <strong style="color:#8b949e;">not</strong> try to sign in,
                    your password may be compromised &mdash; change it immediately and
                    contact us if you need help.
                  </p>

                </td>
              </tr>

              <tr>
                <td style="padding:16px 36px;border-top:1px solid #21262d;text-align:center;">
                  <p style="margin:0;font-size:12px;color:#484f58;line-height:1.5;">
                    &copy; {$safeSiteName} &bull;
                    <a href="{$siteUrl}" style="color:#484f58;text-decoration:none;">{$siteLabel}</a>
                  </p>
                </td>
              </tr>

            </table>
          </td>
        </tr>

        <tr>
          <td align="center" style="padding:24px 16px 0;">
            <p style="margin:0;font-size:11px;color:#484f58;line-height:1.6;">
              You&rsquo;re receiving this because a sign-in was attempted on your {$safeSiteName} account.<br>
              For your security, please do not forward this email.
            </p>
          </td>
        </tr>

      </table>
    </td>
  </tr>
</table>
</body>
</html>
HTML;
    }

    /**
     * Send the recovery-email confirmation OTP.
     *
     * Mailed to a NEW address that a logged-in, wallet-authenticated user is
     * adding as their account-recovery email. Reading the OTP back is what
     * promotes the address to `user_email` (see RecoveryEmailEndpoint).
     * OTP-only — no auto-verify link — because the user is already signed in
     * and enters the code in-app.
     *
     * Never throws. Failure is recorded under BccMailer::SUBSYSTEM /
     * 'verify_email_send_failed' — a recovery OTP is an email-verification
     * send and shares the verify-email health bucket.
     *
     * @param string $to      The new recovery address being verified.
     * @param string $otpCode 6-digit plain-text OTP (not the hash).
     */
    public static function sendRecoveryEmailOtp(string $to, string $otpCode): void
    {
        if ($to === '' || !is_email($to)) {
            return;
        }

        $siteName = get_bloginfo('name') ?: 'BCC';
        $subject  = sprintf('[%s] Confirm your recovery email', $siteName);

        $safeSiteName = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');

        BccMailer::send(
            $to,
            $subject,
            self::buildCodeOnlyOtpHtml(
                $siteName,
                $otpCode,
                'Confirm your recovery email',
                "Enter this code in the app to set this address as your account-recovery\n"
                . "                    email. It lets you regain access if you ever lose your wallet. The code is\n"
                . '                    valid for&nbsp;15&nbsp;minutes.',
                "If you didn&rsquo;t request a recovery email on your {$safeSiteName} account,\n"
                . '                    you can ignore this message &mdash; nothing changes until the code is entered.'
            ),
            self::VERIFY_EMAIL_FAILURE_EVENT
        );
    }

    /**
     * Send the OTP that confirms a NEW account email (PATCH /me/account/email).
     *
     * Goes to the NEW address — that is what proves it. The account keeps its
     * old address until the code is entered (PendingEmailService), so the
     * copy says so. Never throws; shares the verify-email health bucket.
     *
     * @param string $to      The new address being verified.
     * @param string $otpCode 6-digit plain-text OTP (not the hash).
     */
    public static function sendEmailChangeOtp(string $to, string $otpCode): void
    {
        if ($to === '' || !is_email($to)) {
            return;
        }

        $siteName     = get_bloginfo('name') ?: 'BCC';
        $safeSiteName = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');

        BccMailer::send(
            $to,
            sprintf('[%s] Confirm your new email address', $siteName),
            self::buildCodeOnlyOtpHtml(
                $siteName,
                $otpCode,
                'Confirm your new email address',
                "Enter this code in the app to make this the email address of your {$safeSiteName}\n"
                . "                    account. Until you do, the account keeps its current address. The code is\n"
                . '                    valid for&nbsp;15&nbsp;minutes.',
                "<strong>If you didn&rsquo;t ask to change your {$safeSiteName} email to this address, ignore this email.</strong>\n"
                . '                    Don&rsquo;t enter the code &mdash; nothing changes unless you do.'
            ),
            self::VERIFY_EMAIL_FAILURE_EVENT
        );
    }

    /**
     * The one-time code a staff member types to confirm a validator
     * relationship change (link, revoke or cancel an owner). The action is
     * named so a code the recipient did not ask for is recognisable.
     */
    public static function sendValidatorStepUpCode(string $to, string $otpCode, string $actionLabel): bool
    {
        if ($to === '' || !is_email($to)) {
            return false;
        }

        $siteName   = get_bloginfo('name') ?: 'BCC';
        $safeAction = htmlspecialchars($actionLabel, ENT_QUOTES, 'UTF-8');

        return BccMailer::send(
            $to,
            sprintf('[%s] Confirm a validator change', $siteName),
            self::buildCodeOnlyOtpHtml(
                $siteName,
                $otpCode,
                'Confirm a validator change',
                "Enter this code in the admin tool to confirm: <strong>{$safeAction}</strong>.\n"
                . '                    The code is valid for&nbsp;10&nbsp;minutes and works once.',
                "<strong>If you didn&rsquo;t start this change, don&rsquo;t enter the code</strong> and tell\n"
                . '                    another administrator: someone has your password.'
            ),
            self::STEP_UP_FAILURE_EVENT
        );
    }

    /**
     * Code-only OTP HTML (recovery email, email change).
     *
     * Same dark shell as the verify email, blue accent, single code box —
     * no auto-verify link (the user is already signed in and types the code
     * in-app). Uses the shared logoUrl() / siteUrl() helpers. $title is plain
     * text (escaped here); $introHtml and $ignoreHtml are trusted, pre-escaped
     * HTML built by the senders above.
     */
    private static function buildCodeOnlyOtpHtml(
        string $siteName,
        string $otpCode,
        string $title,
        string $introHtml,
        string $ignoreHtml
    ): string {
        $safeTitle    = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $safeSiteName = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
        $safeOtp      = htmlspecialchars($otpCode,  ENT_QUOTES, 'UTF-8');
        $logoUrl      = htmlspecialchars(self::logoUrl(),   ENT_QUOTES, 'UTF-8');
        $siteUrl      = htmlspecialchars(self::siteUrl(),   ENT_QUOTES, 'UTF-8');
        $siteLabel    = htmlspecialchars(self::siteLabel(), ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="x-apple-disable-message-reformatting">
<title>{$safeTitle} &mdash; {$safeSiteName}</title>
</head>
<body style="margin:0;padding:0;background-color:#0d1117;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#0d1117">
  <tr>
    <td align="center" style="padding:40px 16px 56px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">

        <tr>
          <td align="center" style="padding:0 0 24px;">
            <img src="{$logoUrl}" alt="{$safeSiteName}" width="130" height="auto"
                 style="display:block;max-width:130px;height:auto;border:0;outline:none;text-decoration:none;">
          </td>
        </tr>

        <tr>
          <td bgcolor="#161b22" style="background-color:#161b22;border:1px solid #30363d;border-radius:8px;overflow:hidden;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">

              <tr>
                <td bgcolor="#16b5e6" style="background-color:#16b5e6;height:3px;font-size:3px;line-height:3px;">&nbsp;</td>
              </tr>

              <tr>
                <td style="padding:36px 36px 28px;">

                  <h1 style="margin:0 0 8px;font-size:22px;font-weight:600;color:#f0f6fc;line-height:1.3;">
                    {$safeTitle}
                  </h1>
                  <p style="margin:0 0 28px;font-size:15px;line-height:1.65;color:#8b949e;">
                    {$introHtml}
                  </p>

                  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 28px;">
                    <tr>
                      <td align="center" bgcolor="#0d1117"
                          style="background-color:#0d1117;border:1px solid #16b5e6;border-radius:6px;padding:28px 24px;">
                        <span style="display:block;font-family:'Courier New',Courier,monospace;font-size:44px;font-weight:700;letter-spacing:14px;color:#16b5e6;line-height:1;padding-left:14px;">{$safeOtp}</span>
                        <span style="display:block;margin-top:10px;font-size:12px;letter-spacing:0.5px;text-transform:uppercase;color:#484f58;">Expires in 15 minutes &middot; one-time use</span>
                      </td>
                    </tr>
                  </table>

                  <p style="margin:0;font-size:13px;line-height:1.6;color:#6e7681;">
                    {$ignoreHtml}
                  </p>

                </td>
              </tr>

              <tr>
                <td style="padding:16px 36px;border-top:1px solid #21262d;text-align:center;">
                  <p style="margin:0;font-size:12px;color:#484f58;line-height:1.5;">
                    &copy; {$safeSiteName} &bull;
                    <a href="{$siteUrl}" style="color:#484f58;text-decoration:none;">{$siteLabel}</a>
                  </p>
                </td>
              </tr>

            </table>
          </td>
        </tr>

      </table>
    </td>
  </tr>
</table>
</body>
</html>
HTML;
    }
}
