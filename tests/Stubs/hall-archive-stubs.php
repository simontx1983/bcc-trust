<?php
/**
 * Topic Halls 3b (F-597): the WordPress write behind AdminHallsService's
 * archive / unarchive. Load AFTER hall-provision-stubs.php (its
 * HallRepository double holds the statuses this write moves) and
 * validator-step-up-stubs.php (WP_REST_Request and the password doubles).
 *
 * Required from setUp()/boot() of a #[RunTestsInSeparateProcesses] class,
 * never at file scope.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Error', false)) {
        class WP_Error
        {
            public function __construct(private string $code = '', private string $message = '')
            {
            }

            public function get_error_code(): string
            {
                return $this->code;
            }

            public function get_error_message(): string
            {
                return $this->message;
            }
        }
    }

    final class HallArchiveWorld
    {
        /** @var list<array{int, string}> [groupId, post_status] for every write */
        public static array $writes = [];

        /** The write answers a WP_Error. */
        public static bool $writeRefused = false;

        /** The write answers success but the row does not change (the read-back catches it). */
        public static bool $writeNotApplied = false;

        public static function reset(): void
        {
            self::$writes          = [];
            self::$writeRefused    = false;
            self::$writeNotApplied = false;
        }
    }
}

namespace BCC\Trust\Core\Services {
    if (!function_exists(__NAMESPACE__ . '\\wp_update_post')) {
        /** @param array{ID: int, post_status: string} $postarr */
        function wp_update_post(array $postarr, bool $wp_error = false): int|\WP_Error
        {
            \HallArchiveWorld::$writes[] = [(int) $postarr['ID'], (string) $postarr['post_status']];
            if (\HallArchiveWorld::$writeRefused) {
                return new \WP_Error('db_update_error', 'Could not update post in the database.');
            }
            if (!\HallArchiveWorld::$writeNotApplied) {
                \BCC\Trust\Onchain\Repositories\HallRepository::$statuses[(int) $postarr['ID']] = (string) $postarr['post_status'];
            }

            return (int) $postarr['ID'];
        }
    }
}
