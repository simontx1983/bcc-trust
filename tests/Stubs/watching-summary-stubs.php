<?php

declare(strict_types=1);

namespace BCC\Core\Log {
    final class Logger
    {
        public static function error(string $message, array $context = []): void
        {
        }
    }
}

namespace BCC\Trust\Tests\Unit {
    final class WatchingSummaryWpdb
    {
        public string $prefix = 'wp_test_';
        public string $last_error = '';
        public array $last_result = [];
        public array $rows = [];
        public array $legacyRows = [];
        public array $queries = [];
        public bool $fail = false;

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf($sql, $args);
        }

        public function query(string $sql): int|false
        {
            $this->queries[] = $sql;
            if ($this->fail) {
                return false;
            }
            $this->last_result = str_contains($sql, 'UNION ALL') ? $this->rows : [(object) ['n' => '0']];
            return count($this->last_result);
        }

        public function get_results(string $sql): array
        {
            return $this->legacyRows;
        }

        public function get_var(string $sql): string
        {
            return str_contains($sql, 'peepso_user_followers') ? '3' : '0';
        }
    }
}
