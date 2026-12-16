<?php

/**
 * What the staff logo screen touches, scripted: WordPress's form helpers, the
 * repository, the service and the audit log. Load it in a separate process,
 * before anything autoloads the real classes.
 */

declare(strict_types=1);

namespace {
    final class LogoPanel
    {
        /** @var list<string> */
        public static array $caps = ['manage_options'];
        /** @var list<string> */
        public static array $nonces = [];
        /** @var list<array{string, int}> */
        public static array $serviceCalls = [];
        public static string $serviceResult = 'removed';
        public static ?\Throwable $serviceThrows = null;
        /** @var list<array{string, ?int, ?string}> action, target id, target type */
        public static array $audits = [];
        public static string $redirect = '';
        /** @var list<object> */
        public static array $found = [];
        /** @var list<object> */
        public static array $removed = [];
        /** @var list<string> */
        public static array $searches = [];
    }

    final class LogoPanelStop extends \RuntimeException
    {
    }
}

namespace BCC\Trust\Onchain\Admin {
    function current_user_can(string $capability): bool { return in_array($capability, \LogoPanel::$caps, true); }
    function get_current_user_id(): int { return 7; }
    function check_admin_referer(string $action, string $arg = '_wpnonce'): int { \LogoPanel::$nonces[] = $action; return 1; }
    function wp_die(string $message = '', string $title = '', array $args = []): never
    {
        throw new \LogoPanelStop('died ' . ($args['response'] ?? 0));
    }
    function wp_safe_redirect(string $url): never
    {
        \LogoPanel::$redirect = $url;
        throw new \LogoPanelStop('redirected');
    }
    function add_query_arg(array $args, string $url): string
    {
        $pairs = [];
        foreach ($args as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        return $url . '?' . implode('&', $pairs);
    }
    function admin_url(string $path = ''): string { return 'https://site.test/wp-admin/' . $path; }
    function wp_unslash(mixed $value): mixed { return $value; }
    function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
    function sanitize_key(string $value): string { return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
    function esc_html__(string $value, string $domain = ''): string { return $value; }
    function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function esc_url(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function wp_nonce_field(string $action): void { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($action) . '">'; }
}

namespace BCC\Trust\Onchain\Support {
    final class LocalUploadUrl
    {
        public static function rebase(?string $url): ?string { return $url; }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ValidatorRepository
    {
        public const LOGO_REMOVED_REF = 'removed-by-staff';

        /** @return list<object> */
        public static function searchForLogoStaff(string $term, int $limit): array
        {
            \LogoPanel::$searches[] = $term;

            return \LogoPanel::$found;
        }

        /** @return list<object> */
        public static function removedLogos(int $limit): array { return \LogoPanel::$removed; }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ValidatorLogoService
    {
        public static function remove(int $id): string { return self::call('remove', $id); }

        public static function allow(int $id): string { return self::call('allow', $id); }

        private static function call(string $what, int $id): string
        {
            \LogoPanel::$serviceCalls[] = [$what, $id];
            if (\LogoPanel::$serviceThrows !== null) {
                throw \LogoPanel::$serviceThrows;
            }

            return \LogoPanel::$serviceResult;
        }
    }
}

namespace BCC\Trust\Core\Security {
    final class AuditLogger
    {
        /** @param array<string, mixed> $meta */
        public static function log(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null): void
        {
            \LogoPanel::$audits[] = [$action, $targetId, $targetType];
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function info(string $message, array $context = []): void {}
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void {}
        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void {}
    }
}
