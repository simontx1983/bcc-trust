<?php
/**
 * PhotoAltEndpoint with the REAL photo repositories on a recording $wpdb.
 * The request answers get_url_params() from the path and get_param() from a
 * JSON body first, as WordPress does.
 *
 * Subprocess-only.
 */

declare(strict_types=1);

namespace {
    final class WP_REST_Request
    {
        /**
         * @param array<string, string> $url
         * @param array<string, mixed>  $json
         */
        public function __construct(private array $url, private array $json)
        {
        }

        /** @return array<string, string> */
        public function get_url_params(): array
        {
            return $this->url;
        }

        public function get_param(string $key): mixed
        {
            return $this->json[$key] ?? $this->url[$key] ?? null;
        }
    }

    final class WP_REST_Response
    {
        /** @param array<string, mixed> $data */
        public function __construct(private array $data, private int $status = 200)
        {
        }

        /** @return array<string, mixed> */
        public function get_data(): array
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }

        public function header(string $name, string $value): void
        {
        }
    }

    function get_current_user_id(): int
    {
        return 7;
    }

    function wp_strip_all_tags(string $text, bool $removeBreaks = false): string
    {
        return strip_tags($text);
    }

    function current_time(string $type, bool $gmt = false): string
    {
        return '2026-12-22 00:00:00';
    }

    /** Every photo belongs to member 7; the statements are kept with their values in place. */
    $GLOBALS['wpdb'] = new class {
        public string $prefix = 'wp_';
        public string $last_error = '';
        /** @var list<string> */
        public array $statements = [];

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf(str_replace('%s', "'%s'", $sql), $args);
        }

        public function get_var(string $sql): string
        {
            $this->statements[] = $sql;

            return '7';
        }

        public function query(string $sql): int
        {
            $this->statements[] = $sql;

            return 1;
        }

        /** @param array<string, mixed> $where */
        public function delete(string $table, array $where, mixed $format = null): int
        {
            $this->statements[] = 'DELETE ' . $table . ' ' . var_export($where['pho_id'], true);

            return 1;
        }
    };
}

namespace BCC\Core\Permissions {
    final class Permissions
    {
        public static function is_not_suspended(?int $userId = null, bool $allowAdminBypass = true): bool
        {
            return true;
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class ReactionTypeRegistry
    {
        /** @return array<string, int> */
        public static function all(): array
        {
            return [];
        }
    }

    final class CacheGeneration
    {
        public static function bump(string $key, string $group): void
        {
            $GLOBALS['__bumped'][] = $key;
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function photoRepository(): Repositories\PhotoRepository
        {
            return new Repositories\PhotoRepository();
        }

        public function photoAltRepository(): Repositories\PhotoAltRepository
        {
            return new Repositories\PhotoAltRepository();
        }
    }
}
