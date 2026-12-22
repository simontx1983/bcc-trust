<?php
/**
 * Stubs for FeedPermalinkIndexableTest and ArticlePagePermalinkTest.
 *
 * ⚠ FOR A PROCESS-ISOLATED TEST ONLY: it declares a double under the real
 * name of the Plugin container. The REAL FeedEndpoint runs; what it asks
 * for is doubled: the hydrated item, an article's text, and the public
 * index's answer. The
 * rule itself is proven on the real class and a real database
 * (PublicSitemapIndexIntegrationTest).
 */

declare(strict_types=1);

namespace BCC\Trust\Core {
    if (!class_exists('BCC\Trust\Core\Plugin', false)) {
        final class Plugin
        {
            /** @var array<string, mixed>|null the item the permalink read returns */
            public static ?array $item = null;

            /** Thrown by the permalink read when set. */
            public static ?\Throwable $readFailure = null;

            /** The public index's answer for every member asked about. */
            public static bool $answer = true;

            /** @var list<int> members the index answers "no" for */
            public static array $optedOut = [];

            /** @var list<int> member ids the public index was asked about */
            public static array $asked = [];

            /** @var array{full_text: string, updated_at: ?string, open_to_everyone: bool}|null an article's text */
            public static ?array $articleText = null;

            /** Thrown by the article text read when set. */
            public static ?\Throwable $articleFailure = null;

            /** @var list<array{int, int, string}> what the article text was asked for */
            public static array $articleAsked = [];

            private static ?self $instance = null;

            public static function instance(): self
            {
                return self::$instance ??= new self();
            }

            public function feedRankingService(): object
            {
                return new class {
                    /** @return array<string, mixed>|null */
                    public function getActivityById(int $actId, int $viewerId, mixed $exclusions = null): ?array
                    {
                        if (Plugin::$readFailure !== null) {
                            throw Plugin::$readFailure;
                        }

                        return Plugin::$item;
                    }
                };
            }

            public function blogService(): object
            {
                return new class {
                    /** @return array{full_text: string, updated_at: ?string, open_to_everyone: bool}|null */
                    public function articlePageText(int $postId, int $actId, string $postedAt): ?array
                    {
                        Plugin::$articleAsked[] = [$postId, $actId, $postedAt];
                        if (Plugin::$articleFailure !== null) {
                            throw Plugin::$articleFailure;
                        }

                        return Plugin::$articleText;
                    }
                };
            }

            public function publicProfileIndex(): object
            {
                return new class {
                    public function isIndexable(int $userId): bool
                    {
                        Plugin::$asked[] = $userId;

                        return Plugin::$answer && !in_array($userId, Plugin::$optedOut, true);
                    }
                };
            }
        }
    }
}

namespace {
    if (!defined('ABSPATH')) {
        define('ABSPATH', __DIR__ . '/');
    }

    // The REAL ApiResponse::ok reads the reaction ids through this.
    if (!function_exists('BCC\Trust\Core\Support\get_option')) {
        require_once __DIR__ . '/feed-permalink-indexable-options.php';
    }

    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) ($GLOBALS['__bcc_current_user'] ?? 0);
        }
    }

    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @param array<string, mixed> $params */
            public function __construct(private array $params = [])
            {
            }

            public function get_param(string $key): mixed
            {
                return $this->params[$key] ?? null;
            }
        }
    }

    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            /** @var array<string, string> */
            private array $headers = [];

            public function __construct(private mixed $data = null, private int $status = 200)
            {
            }

            public function get_data(): mixed
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }

            public function header(string $key, string $value): void
            {
                $this->headers[$key] = $value;
            }

            /** @return array<string, string> */
            public function get_headers(): array
            {
                return $this->headers;
            }
        }
    }
}
