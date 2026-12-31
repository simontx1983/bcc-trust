<?php

declare(strict_types=1);

/**
 * WordPress and the two collaborators for AccountStandingTest and
 * LiftBanPageTest. Load only in a separate process.
 */

namespace {
    final class LiftBanStop extends \RuntimeException
    {
    }

    final class LiftBanWorld
    {
        public static bool $mayManage = true;
        public static bool $nonceIsGood = true;
        /** @var list<int> */
        public static array $lifted = [];
        /** @var list<string> */
        public static array $nonces = [];
        public static string $stoppedBy = '';
    }

    function add_action(string $hook, callable|string $callback, int $priority = 10, int $args = 1): void
    {
    }
    function current_user_can(string $capability): bool
    {
        return $capability === 'manage_options' && LiftBanWorld::$mayManage;
    }
    function check_admin_referer(string $action): bool
    {
        LiftBanWorld::$nonces[] = $action;
        return LiftBanWorld::$nonceIsGood ? true : throw new LiftBanStop('nonce');
    }
    function wp_die(string $message = ''): never
    {
        throw new LiftBanStop('wp_die');
    }
    function __(string $text, string $domain = ''): string
    {
        return $text;
    }
    function absint(mixed $value): int
    {
        return abs((int) $value);
    }
    function sanitize_key(string $value): string
    {
        return $value;
    }
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
    function wp_nonce_field(string $action): void
    {
        echo '<input type="hidden" name="_wpnonce" value="' . $action . '">';
    }
}

namespace BCC\Core\Admin {
    final class AdminUi
    {
        public static function badge(string $label, string $tone = ''): string
        {
            return '[' . esc_html($label) . ']';
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function moderationService(): object
        {
            return new class {
                public function liftBan(int $userId): void
                {
                    \LiftBanWorld::$lifted[] = $userId;
                }
            };
        }

        /** The first thing the user view asks for: the action has run by then. */
        public function adminDashboardRepository(): never
        {
            throw new \LiftBanStop('view');
        }
    }
}
