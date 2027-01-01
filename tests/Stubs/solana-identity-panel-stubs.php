<?php

/**
 * What the staff list of Solana validators touches, scripted: WordPress's form
 * helpers, the repository, the check behind the button and the audit log.
 * Load it in a separate process, before anything autoloads the real classes.
 */

declare(strict_types=1);

namespace {
    final class IdentityPanel
    {
        public static bool $staff = true;
        /** @var list<string> */
        public static array $nonces = [];
        /** @var list<array{int, string}> */
        public static array $confirmed = [];
        public static string $result = 'changed';
        public static ?\Throwable $throws = null;
        public static int $pageFactsCleared = 0;
        /** @var list<string> */
        public static array $audits = [];
        public static string $redirect = '';
        /** @var list<array<string, mixed>>|null null: the read fails */
        public static ?array $cases = [];
        /** @var list<bool> with suspected ones? */
        public static array $listed = [];
        public static mixed $brake = null;
        /** @var list<array<string, mixed>> */
        public static array $heldBack = [];
    }

    final class IdentityPanelStop extends \RuntimeException
    {
    }
}

namespace BCC\Trust\Onchain\Admin {
    function current_user_can(string $capability): bool { return \IdentityPanel::$staff; }
    function get_current_user_id(): int { return 7; }
    function check_admin_referer(string $action, string $arg = '_wpnonce'): int { \IdentityPanel::$nonces[] = $action; return 1; }
    function wp_die(string $message = '', string $title = '', array $args = []): never
    {
        throw new \IdentityPanelStop('died ' . ($args['response'] ?? 0));
    }
    function wp_safe_redirect(string $url): never
    {
        \IdentityPanel::$redirect = $url;
        throw new \IdentityPanelStop('redirected');
    }
    function add_query_arg(array $args, string $url): string { return $url . '?' . http_build_query($args); }
    function admin_url(string $path = ''): string { return 'https://site.test/wp-admin/' . $path; }
    function get_option(string $name, mixed $default = false): mixed 
    {
        return match ($name) {
            \BCC\Trust\Onchain\Services\SolanaVoteGate::BRAKE_OPTION     => \IdentityPanel::$brake ?? $default,
            \BCC\Trust\Onchain\Services\SolanaVoteGate::HELD_BACK_OPTION => \IdentityPanel::$heldBack,
        };
    }
    function wp_unslash(mixed $value): mixed { return $value; }
    function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
    function sanitize_key(string $value): string { return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
    function esc_html__(string $value, string $domain = ''): string { return $value; }
    function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function esc_url(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function wp_nonce_field(string $action): void { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($action) . '">'; }
}

namespace BCC\Trust\Onchain\Repositories {
    final class SolanaVoteRepository
    {
        /** @return list<array<string, mixed>> */
        public static function openCases(string $unclearBefore, bool $withSuspected, int $limit): array
        {
            \IdentityPanel::$listed[] = $withSuspected;

            return \IdentityPanel::$cases ?? throw new \RuntimeException('secret table name');
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class SolanaIdentityChange
    {
        public static function confirm(int $validatorId, string $seenIdentity): string
        {
            \IdentityPanel::$confirmed[] = [$validatorId, $seenIdentity];

            return \IdentityPanel::$throws === null ? \IdentityPanel::$result : throw \IdentityPanel::$throws;
        }
    }

    final class ValidatorPageFacts
    {
        public static function bumpGeneration(): void { \IdentityPanel::$pageFactsCleared++; }
    }
}

namespace BCC\Trust\Core\Security {
    final class AuditLogger
    {
        /** @param array<string, mixed> $meta */
        public static function log(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null): void
        {
            \IdentityPanel::$audits[] = $action;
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
