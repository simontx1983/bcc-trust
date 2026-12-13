<?php

declare(strict_types=1);

namespace BCC\Core\DB {
    final class DB { public static function table(string $name): string { return 'wp_bcc_' . $name; } }
}
namespace BCC\Core\Log {
    final class Logger { public static function error(string $message, array $context = []): void {} }
}
namespace BCC\Core\Observability {
    final class DegradationMetrics { public static function record(string $subsystem, string $event): void {} }
}
namespace {
    function wp_cache_delete(mixed $key, string $group = ''): bool
    {
        $GLOBALS['acquisition_cache_deletes'][] = [$key, $group];
        return true;
    }

    /** Recording SQL dependencies only; never opens a database connection. */
    final class AcquisitionWpdb
    {
        use \BCC\Trust\Tests\Support\TxProbeAnswers;

        public string $prefix = 'wp_';
        public string $users = 'wp_users';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public mixed $last_result = [];
        public int $insert_id = 0;
        public array $prepared = [];
        public array $queries = [];
        public array $rows = [];
        public array $answers = [];
        public mixed $nextRead = 'stored';
        public bool $failReadBeforeFlush = false;
        public bool $failWriteBeforeApply = false;
        public bool $failWriteAfterApply = false;

        public function prepare(string $sql, mixed ...$args): string
        {
            $token = 'acquisition_query_' . count($this->prepared);
            $this->prepared[$token] = [$sql, $args];
            return $token;
        }

        public function query(string $token): int|false
        {
            $probe = $this->answerTxProbe($token);
            if ($probe !== null) { return $probe; }
            [$sql, $args] = $this->prepared[$token] ?? [$token, []];
            $this->queries[] = ['sql' => $sql, 'args' => $args];
            if (str_starts_with($sql, 'SELECT')) {
                if ($this->failReadBeforeFlush) { return false; }
                if ($this->answers !== []) {
                    $answer = array_shift($this->answers);
                    if ($answer === false) { return false; }
                    $this->last_result = $answer;
                } elseif ($this->nextRead !== 'stored') {
                    $this->last_result = $this->nextRead;
                } elseif (str_contains($sql, 'SELECT meta_id, post_id, meta_key, meta_value')) {
                    $key = $args[0];
                    $pages = array_slice($args, 1, -1);
                    $this->last_result = array_values(array_map(static fn (array $r): object => (object) $r,
                        array_filter($this->rows, static fn (array $r): bool => $r['meta_key'] === $key && in_array($r['post_id'], $pages, true))));
                } elseif (str_contains($sql, 'SELECT ID FROM wp_users')) {
                    $this->last_result = [(object) ['ID' => (string) $args[0]]];
                } else {
                    throw new \LogicException('Unexpected acquisition read: ' . $sql);
                }
                return is_array($this->last_result) ? count($this->last_result) : 0;
            }
            if ($this->failWriteBeforeApply) { return false; }
            $changed = 0;
            if (str_starts_with($sql, 'INSERT')) {
                [$page, $key, $raw] = $args;
                foreach ($this->rows as $row) {
                    if ($row['post_id'] === $page && $row['meta_key'] === $key) { return 0; }
                }
                $this->insert_id = $this->rows === [] ? 91 : max(array_keys($this->rows)) + 1;
                $this->rows[$this->insert_id] = ['meta_id' => $this->insert_id, 'post_id' => $page, 'meta_key' => $key, 'meta_value' => $raw];
                $changed = 1;
            } elseif (str_starts_with($sql, 'UPDATE')) {
                [$next, $metaId, $page, $key, $expected] = $args;
                $row = $this->rows[$metaId] ?? null;
                if ($row !== null && $row['post_id'] === $page && $row['meta_key'] === $key && $row['meta_value'] === $expected) {
                    $this->rows[$metaId]['meta_value'] = $next;
                    $changed = 1;
                }
            } else {
                throw new \LogicException('Unexpected acquisition write: ' . $sql);
            }
            return $this->failWriteAfterApply ? false : $changed;
        }

        public function get_results(string $sql): mixed { $this->query($sql); return $this->last_result; }
    }
}
