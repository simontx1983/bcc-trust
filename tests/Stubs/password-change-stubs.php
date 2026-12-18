<?php
/**
 * Password-change JWT-revocation test stubs (audit H-2 residual).
 *
 * Loaded ONLY from inside a #[RunTestsInSeparateProcesses] subprocess
 * (PasswordChangeRevokesTokensTest). Lets UserLifecycleService's
 * onProfileUpdate / onPasswordReset run without WordPress:
 *
 *   - $GLOBALS['__bcc_pw_fresh_user']  = the WP_User get_userdata() returns
 *     (its user_pass is the "current" hash after a profile save).
 *   - $GLOBALS['__bcc_token_versions'] = [userId => [key => value]] is the
 *     user-meta store (named for its first use). It backs get_user_meta /
 *     update_user_meta in JwtToken's namespace, so a
 *     JwtToken::revokeAllForUser() call is observable as a bumped counter,
 *     and in AuthSupport's, so AuthSupport::voidVerifyLinks() is observable
 *     as a bumped link generation. ONE store on purpose: the
 *     UserMetaRepository double (tests/bootstrap.php) reads through JwtToken's
 *     namespaced get_user_meta, and voidVerifyLinks() reads the generation
 *     that way (guarded) before it writes through AuthSupport's.
 *     $GLOBALS['__bcc_auth_meta_fail'] = true makes AuthSupport's
 *     update_user_meta answer false (a write that did not land).
 *   - $GLOBALS['__bcc_transients'] = [key => value] backs delete_transient in
 *     AuthSupport's namespace, so a burned email code
 *     (AuthSupport::burnEmailOtp()) is observable as a removed key.
 *   - $GLOBALS['__bcc_log_warnings'] = [[message, context]…] records
 *     Logger::warning().
 *
 * All definitions are guarded so a second require / the autoloader leaves
 * them alone.
 */

declare(strict_types=1);

namespace {
    // F-462: JwtToken reads token state through TokenStateRepository; these
    // suites test token behaviour, so they get its stand-in (see the file).
    require_once __DIR__ . '/token-state-stubs.php';
}

namespace {
    if (!class_exists('WP_User', false)) {
        final class WP_User
        {
            public int $ID = 0;
            public string $user_pass = '';
            // H1: onProfileUpdate also diffs user_email (equal here: no change).
            public string $user_email = '';
        }
    }
}

namespace BCC\Trust\Core\Services {
    // onProfileUpdate reads the post-save user + fires a quest signal.
    if (!function_exists('BCC\\Trust\\Core\\Services\\get_userdata')) {
        function get_userdata($userId)
        {
            return $GLOBALS['__bcc_pw_fresh_user'] ?? false;
        }
    }
    if (!function_exists('BCC\\Trust\\Core\\Services\\do_action')) {
        function do_action($hook, ...$args): void
        {
        }
    }
    // F-253: AccountRecoveryService::markHasPassword() writes here.
    if (!function_exists('BCC\\Trust\\Core\\Services\\update_user_meta')) {
        function update_user_meta($userId, $key, $value)
        {
            $GLOBALS['__bcc_user_meta'][(int) $userId][$key] = $value;
            return true;
        }
    }
}

namespace BCC\Trust\Core\Support {
    // JwtToken::revokeAllForUser() increments the per-user token version.
    if (!function_exists('BCC\\Trust\\Core\\Support\\get_user_meta')) {
        function get_user_meta($userId, $key, $single = false)
        {
            return $GLOBALS['__bcc_token_versions'][(int) $userId][$key] ?? '';
        }
    }
    if (!function_exists('BCC\\Trust\\Core\\Support\\update_user_meta')) {
        function update_user_meta($userId, $key, $value)
        {
            $GLOBALS['__bcc_token_versions'][(int) $userId][$key] = $value;
            return true;
        }
    }
}

namespace BCC\Trust\Core\REST\Auth {
    // AuthSupport::voidVerifyLinks() writes the next link generation here;
    // the same store as JwtToken's namespace (see the header).
    if (!function_exists('BCC\\Trust\\Core\\REST\\Auth\\get_user_meta')) {
        function get_user_meta($userId, $key, $single = false)
        {
            return $GLOBALS['__bcc_token_versions'][(int) $userId][$key] ?? '';
        }
    }
    if (!function_exists('BCC\\Trust\\Core\\REST\\Auth\\update_user_meta')) {
        function update_user_meta($userId, $key, $value)
        {
            if (!empty($GLOBALS['__bcc_auth_meta_fail'])) {
                return false;
            }
            $GLOBALS['__bcc_token_versions'][(int) $userId][$key] = $value;
            return true;
        }
    }
    // AuthSupport::burnEmailOtp() deletes the pending email code.
    if (!function_exists('BCC\\Trust\\Core\\REST\\Auth\\delete_transient')) {
        function delete_transient($key)
        {
            unset($GLOBALS['__bcc_transients'][(string) $key]);
            return true;
        }
    }
}

namespace BCC\Core\Log {
    // onPasswordReset logs a void that did not land.
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $context */
            public static function warning(string $message, array $context = []): void
            {
                $GLOBALS['__bcc_log_warnings'][] = [$message, $context];
            }

            /** @param array<string, mixed> $context */
            public static function error(string $message, array $context = []): void
            {
                $GLOBALS['__bcc_log_errors'][] = [$message, $context];
            }

            /** @param array<string, mixed> $context */
            public static function audit(string $message, array $context = []): void
            {
            }
        }
    }
}
