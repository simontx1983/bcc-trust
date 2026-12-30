<?php
/**
 * What DisputeListTable needs to list disputes, for MemberDisputeTitleTest
 * only. ⚠ Require from setUp() in a separate process: it takes the place of
 * DisputeAdminRepository and of bcc-core's ServiceLocator.
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

namespace {
    class WP_List_Table
    {
        /** @var list<object> */
        public $items = [];

        /** @var array<int, mixed> */
        protected $_column_headers;

        /** @param array<string, mixed> $args */
        public function __construct(array $args = []) {}

        public function get_pagenum(): int { return 1; }

        /** @param array<string, mixed> $args */
        protected function set_pagination_args($args): void {}
    }

    /** Answers UserMiniRepository's one read and counts the reads. */
    final class BccMemberTitleWpdb
    {
        public string $users    = 'wp_users';
        public string $usermeta = 'wp_usermeta';
        public int $reads       = 0;
        /** @var array<int, string|null> member => stored handle */
        public array $handles   = [];

        public function prepare(string $sql, mixed ...$args): string { return vsprintf($sql, $args); }

        /** @return list<array<string, string|null>> */
        public function get_results(string $sql, string $output = 'OBJECT'): array
        {
            $this->reads++;
            preg_match('/u\.ID IN \(([\d,\s]+)\)/', $sql, $m);
            $rows = [];
            foreach (array_map('intval', explode(',', $m[1] ?? '')) as $id) {
                if (array_key_exists($id, $this->handles)) {
                    $rows[] = ['ID' => (string) $id, 'user_login' => 'login-' . $id, 'display_name' => 'Name ' . $id, 'handle' => $this->handles[$id]];
                }
            }
            return $rows;
        }
    }

    function __(string $text, string $domain = 'default'): string { return $text; }
    function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES); }
}

namespace BCC\Trust\Disputes\Repositories {
    final class DisputeAdminRepository
    {
        /** @var list<\BCC\Trust\Disputes\DTO\AdminDisputeRowDTO> */
        public static array $rows = [];

        public static function countDisputesForAdminList(?string $status): int { return count(self::$rows); }

        /** @return list<\BCC\Trust\Disputes\DTO\AdminDisputeRowDTO> */
        public static function getDisputesForAdminList(?string $status, string $orderBy, string $order, int $limit, int $offset): array
        {
            return self::$rows;
        }
    }
}

namespace BCC\Core {
    final class ServiceLocator
    {
        public static function resolveTrustReadService(): object
        {
            return new class {
                /** @param list<int> $ids @return array<int, array<string, mixed>> */
                public function getVotesByIds(array $ids): array { return []; }
            };
        }
    }
}
