<?php

declare(strict_types=1);

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            public static function error(string $message, array $context = []): void
            {
            }
        }
    }
}

namespace BCC\Trust\Tests\Stubs {
    final class ValidatorTeamReadWpdb
    {
        public string $prefix = 'wp_';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $last_error = '';
        public array $last_result = [];
        public array $rows = [];
        public array $queries = [];
        public bool $fail = false;
        public string $error = '';

        public function prepare(string $sql, mixed ...$args): string
        {
            foreach ($args as $value) {
                $replacement = is_string($value) ? "'" . str_replace("'", "''", $value) . "'" : (string) $value;
                $sql = (string) preg_replace_callback('/%[ds]/', static fn (): string => $replacement, $sql, 1);
            }
            return $sql;
        }

        public function query(string $sql): int|false
        {
            $this->queries[] = $sql;
            $this->last_error = $this->error;
            if ($this->fail) {
                return false;
            }
            $this->last_result = array_map(static fn (array $row): object => (object) $row, $this->rows);
            return count($this->last_result);
        }
    }
}
