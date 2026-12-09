<?php
/**
 * Stubs for HolderJoinReasonCodeTest.
 *
 * Loaded ONLY inside a PHPUnit subprocess (RunTestsInSeparateProcesses), so
 * nothing here can shadow a real definition in another suite.
 *
 * The not-eligible refusal builds its hint through
 * GatedGroupRepository::getGateConfig(), whose first read is the group's
 * kind meta. Answering '' (not a holder group) makes it return null before
 * any database read, so the hint takes its no-collection-name copy.
 */

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories {
    if (!function_exists(__NAMESPACE__ . '\\get_post_meta')) {
        /** @return mixed */
        function get_post_meta(int $postId, string $key = '', bool $single = false)
        {
            return $single ? '' : [];
        }
    }
}

namespace {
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
