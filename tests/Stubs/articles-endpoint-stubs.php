<?php
/**
 * Stubs for ArticlesEndpointTest: the list read is doubled, the REAL
 * endpoint runs. Declared first, so the shared REST stubs below keep it.
 *
 * ⚠ FOR A PROCESS-ISOLATED TEST ONLY: a double under the container's name.
 */

declare(strict_types=1);

namespace BCC\Trust\Core {
    final class Plugin
    {
        /** @var list<array{int, ?string, int}> the reads asked for */
        public static array $asked = [];

        public static ?\Throwable $failure = null;

        public static function instance(): self
        {
            return new self();
        }

        public function feedRankingService(): object
        {
            return new class {
                /** @return array<string, mixed> */
                public function getArticles(int $viewerId, ?string $cursor, int $limit): array
                {
                    Plugin::$asked[] = [$viewerId, $cursor, $limit];
                    if (Plugin::$failure !== null) {
                        throw Plugin::$failure;
                    }

                    return ['items' => [['id' => 'feed_9']], 'pagination' => ['next_cursor' => null, 'has_more' => false]];
                }
            };
        }
    }
}

namespace {
    require_once __DIR__ . '/feed-permalink-indexable-stubs.php';
}
