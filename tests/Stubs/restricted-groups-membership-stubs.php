<?php
/**
 * A `$wpdb` that answers bcc-core's group reads from member rows, for
 * RestrictedGroupsMembershipTest. Both membership reads are modelled, the
 * plain one and the ranked one, so the test tells them apart by what they
 * answer.
 *
 * ⚠ Required from setUp() of a #[RunTestsInSeparateProcesses] class only.
 */

declare(strict_types=1);

namespace {
    if (!function_exists('wp_cache_get')) {
        function wp_cache_get(string $key, string $group = ''): mixed
        {
            return false;
        }
    }
    if (!function_exists('wp_cache_set')) {
        function wp_cache_set(string $key, mixed $value, string $group = '', int $ttl = 0): bool
        {
            return true;
        }
    }
    if (!function_exists('wp_cache_add')) {
        function wp_cache_add(string $key, mixed $value, string $group = '', int $ttl = 0): bool
        {
            return true;
        }
    }

    final class BccMembershipWpdb
    {
        public string $prefix     = 'wp_';
        public string $posts      = 'wp_posts';
        public string $postmeta   = 'wp_postmeta';
        public string $last_error = '';

        /** @var list<object> */
        public array $last_result = [];

        /** @var list<int> closed and secret groups */
        public array $nonOpen = [];

        /** @var list<int> */
        public array $unpublished = [];

        /** Statements containing this text fail. */
        public string $fail = '';

        /** @var list<string> */
        public array $queries = [];

        /** @var list<array{user: int, group: int, status: string}> in gm_id order */
        private array $rows = [];

        public function join(int $user, int $group, string ...$statuses): void
        {
            foreach ($statuses as $status) {
                $this->rows[] = ['user' => $user, 'group' => $group, 'status' => $status];
            }
        }

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf(str_replace('%s', "'%s'", $sql), $args);
        }

        public function query(string $sql): int|false
        {
            $this->queries[]  = $sql;
            $this->last_error = '';
            if ($this->fail !== '' && str_contains($sql, $this->fail)) {
                $this->last_error  = 'MySQL server has gone away';
                $this->last_result = [];

                return false;
            }
            $this->last_result = $this->answer($sql);

            return count($this->last_result);
        }

        /** @return list<string> */
        public function get_col(?string $sql = null): array
        {
            if ($sql !== null) {
                $this->query($sql);
            }

            return array_map(static fn (object $row): string => (string) array_values(get_object_vars($row))[0], $this->last_result);
        }

        /** @return list<object> */
        public function get_results(?string $sql = null): array
        {
            if ($sql !== null) {
                $this->query($sql);
            }

            return $this->last_result;
        }

        /** @return list<string> */
        public function membershipReads(): array
        {
            return array_values(array_filter($this->queries, static fn (string $sql): bool => str_contains($sql, 'peepso_group_members')));
        }

        /** @return list<object> */
        private function answer(string $sql): array
        {
            if (!str_contains($sql, 'peepso_group_members')) {
                // The non-open groups, or the unpublished Halls among some: none here is a Hall.
                return str_contains($sql, 'peepso_group_privacy')
                    ? array_map(static fn (int $id): object => (object) ['ID' => (string) $id], $this->nonOpen)
                    : [];
            }

            preg_match('/gm_user_id\s*= (\d+)/', $sql, $user);
            preg_match('/LIMIT (\d+)/', $sql, $limit);
            $rows = array_values(array_filter($this->rows, static fn (array $r): bool => $r['user'] === (int) $user[1]));

            if (preg_match('/gm_group_id IN \(([\d,]+)\)/', $sql, $m) === 1) {
                $asked = array_map('intval', explode(',', $m[1]));
                $rows  = array_values(array_filter($rows, static fn (array $r): bool => in_array($r['group'], $asked, true)));
                if (str_contains($sql, "ORDER BY (gm_user_status = 'banned') DESC, gm_id ASC")) {
                    usort($rows, static fn (array $a, array $b): int => ($b['status'] === 'banned') <=> ($a['status'] === 'banned'));
                }

                return array_map(
                    static fn (array $r): object => (object) ['gm_group_id' => (string) $r['group'], 'gm_user_status' => $r['status']],
                    array_slice($rows, 0, (int) $limit[1])
                );
            }

            $groups = [];
            foreach ($rows as $r) {
                if (str_starts_with($r['status'], 'member')
                    && !(str_contains($sql, "p.post_status     = 'publish'") && in_array($r['group'], $this->unpublished, true))
                ) {
                    $groups[] = $r['group'];
                }
            }
            if (str_contains($sql, 'GROUP BY gm.gm_group_id')) {
                $groups = array_values(array_unique($groups));
            }

            return array_map(
                static fn (int $id): object => (object) ['gm_group_id' => (string) $id],
                array_slice($groups, 0, (int) $limit[1])
            );
        }
    }
}
