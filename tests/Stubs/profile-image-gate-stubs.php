<?php
/**
 * The smallest stand-ins for what MyProfileEndpoint::extractFile() touches, so a unit test can run it on a real
 * temp file. Declared globally, so the consuming test runs in a separate process and requires this from the test.
 *
 * @package BCC\Trust\Tests\Stubs
 */

declare(strict_types=1);

namespace {

    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @return array<string, mixed> */
            public function get_file_params(): array
            {
                /** @var array<string, mixed> $files */
                $files = $GLOBALS['__bcc_profile_gate_files'] ?? [];

                return $files;
            }
        }
    }

    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            /** @param mixed $data */
            public function __construct(private mixed $data = null, private int $status = 200)
            {
            }

            public function get_status(): int
            {
                return $this->status;
            }

            public function get_data(): mixed
            {
                return $this->data;
            }
        }
    }

    if (!class_exists('WP_REST_Server', false)) {
        class WP_REST_Server
        {
        }
    }
}

namespace BCC\Trust\Core\REST {

    /**
     * The real function sniffs the file's content; this stand-in does the same through getimagesize.
     *
     * @return array{type: string|false, ext: string|false}
     */
    function wp_check_filetype_and_ext(string $file, string $filename): array
    {
        $info = @getimagesize($file);

        return is_array($info) ? ['type' => (string) $info['mime'], 'ext' => 'jpg'] : ['type' => false, 'ext' => false];
    }
}
