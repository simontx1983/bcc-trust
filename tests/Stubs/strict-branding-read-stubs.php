<?php

declare(strict_types=1);

namespace {
    if (!defined('ABSPATH')) { define('ABSPATH', sys_get_temp_dir() . '/'); }
    final class StrictBrandingWpdb
    {
        public string $prefix = 'wp_';
        public string $users = 'wp_users';
        public string $usermeta = 'wp_usermeta';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $last_error = '';
        public mixed $last_result = [];
        public array $answers = [];
        public array $queries = [];
        public function prepare(string $sql, mixed ...$args): string
        {
            $at = 0;
            return (string) preg_replace_callback('/%[ds]/', static function(array $match) use ($args, &$at): string {
                $value = $args[$at++];
                return $match[0] === '%d' ? (string) (int) $value : "'" . str_replace("'", "''", (string) $value) . "'";
            }, $sql);
        }
        public function query(string $sql): int|false
        {
            $this->queries[] = $sql;
            $answer = array_shift($this->answers);
            if ($answer === false) { return false; } // faithful pre-flush stale-result path
            $this->last_result = $answer;
            return is_array($answer) ? count($answer) : 0;
        }
        public function get_results(string $sql): mixed { $this->query($sql); return $this->last_result; }
    }
}
namespace BCC\Core\DB { final class DB { public static function table(string $name): string { return 'wp_bcc_' . $name; } } }
namespace BCC\Core\Log { final class Logger { public static function error(string $message, array $context = []): void {} } }
namespace BCC\Trust\Core\Database {
    final class TableRegistry
    {
        public static array $exists = ['wp_bcc_operator_profiles' => true, 'wp_bcc_operator_profile_overrides' => true];
        public static function operatorProfiles(): string { return 'wp_bcc_operator_profiles'; }
        public static function operatorProfileOverrides(): string { return 'wp_bcc_operator_profile_overrides'; }
        public static function userInfo(): string { return 'wp_bcc_user_info'; }
        public static function scores(): string { return 'wp_bcc_page_scores'; }
        public static function exists(string $table): bool { return self::existsOrUnknown($table) === true; }
        public static function existsOrUnknown(string $table): ?bool { return self::$exists[$table] ?? null; }
    }
}
namespace BCC\Trust\Onchain\Repositories {
    final class WalletRepository { public static function table(): string { return 'wp_bcc_wallet_links'; } }
    final class ChainRepository { public static function table(): string { return 'wp_bcc_onchain_chains'; } }
}
