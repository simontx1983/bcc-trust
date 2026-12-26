<?php
/**
 * Stubs for HolderJoinReasonCodeTest.
 *
 * Loaded ONLY inside a PHPUnit subprocess (RunTestsInSeparateProcesses), so
 * nothing here can shadow a real definition in another suite.
 *
 * The not-eligible refusal names the collection through the real
 * GatedGroupRepository::getGateConfig() (group meta, from
 * $GLOBALS['__bcc_hj_meta']) and CollectionRepository::findManyByIds()
 * (a fake $wpdb answering $GLOBALS['__bcc_hj_rows']). With no meta, which
 * is the default, the group is not a holder group and no database read
 * happens.
 */

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories {
    if (!function_exists(__NAMESPACE__ . '\\get_post_meta')) {
        /** @return mixed */
        function get_post_meta(int $postId, string $key = '', bool $single = false)
        {
            $value = (string) ($GLOBALS['__bcc_hj_meta'][$key] ?? '');
            if ($single) {
                return $value;
            }
            // The core post-meta double reads the list shape (single = false):
            // answer with the stored value as a one-item list, or empty.
            return $value === '' ? [] : [$value];
        }
    }
}

namespace BCC\Core\DB {
    if (!class_exists(DB::class, false)) {
        class DB
        {
            public static function table(string $name): string
            {
                return 'wp_bcc_' . $name;
            }
        }
    }
}

namespace {
    final class BccHolderJoinFakeWpdb
    {
        public string $last_error = '';

        /** @var list<object> */
        public array $last_result = [];

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            unset($args);
            return $sql;
        }

        /** The collection read: runs the statement, then takes its rows. */
        public function query(string $sql): int
        {
            unset($sql);
            $this->last_result = $GLOBALS['__bcc_hj_rows'] ?? [];

            return count($this->last_result);
        }
    }

    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            /** @var mixed */
            public $data;
            public int $status;

            /**
             * @param mixed                $data
             * @param array<string, mixed> $headers
             */
            public function __construct($data = null, int $status = 200, array $headers = [])
            {
                $this->data   = $data;
                $this->status = $status;
            }

            /** @return mixed */
            public function get_data()
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }
        }
    }
}
