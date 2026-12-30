<?php
/**
 * Doubles for EndorsementPagePictureTest: WordPress's post, meta and picture
 * calls, and the readers EndorsementService::hydrateEndorsementItems() and
 * CardViewService::pageAvatarUrls() ask.
 *
 * ⚠ SUBPROCESS-ONLY: it declares plugin classes under their real names. Require
 * it from setUp() of a test that runs in separate processes.
 *
 * Fixture ($GLOBALS['__bcc_vl']):
 *   meta[postId][key], thumbs[pageId] => URL, attachments[id] => URL,
 *   logos[pageId] => URL, operators[pageId] => user id, brands[userId] => attachment id,
 *   owners[pageId] => user id, authors[pageId] => user id (the operator when absent)
 *   calls => list<array{0: string, 1: list<int>}>  every batched read, in order
 */

declare(strict_types=1);

namespace {
    /** @param array<int, int> $ids */
    function bcc_vl_called(string $what, array $ids): void
    {
        $GLOBALS['__bcc_vl']['calls'][] = [$what, array_values($ids)];
    }

    function get_post_meta(int $postId, string $key = '', bool $single = false): mixed
    {
        return $GLOBALS['__bcc_vl']['meta'][$postId][$key] ?? '';
    }

    /** From the post cache: not a read of its own once the posts are primed. */
    function get_post_field(string $field, int $postId): string
    {
        $primed = array_merge(...array_column(array_filter($GLOBALS['__bcc_vl']['calls'], static fn (array $call): bool => $call[0] === 'prime'), 1));
        if ($field !== 'post_author' || !in_array($postId, $primed, true)) {
            throw new \LogicException("{$field} of post {$postId} was not primed");
        }

        return (string) ($GLOBALS['__bcc_vl']['authors'][$postId] ?? $GLOBALS['__bcc_vl']['operators'][$postId] ?? 0);
    }

    /** @param list<int> $ids */
    function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void
    {
        bcc_vl_called($meta ? 'prime' : 'prime without meta', $ids);
    }

    function get_the_post_thumbnail_url(int $postId = 0, string $size = 'post-thumbnail'): string|false
    {
        return $GLOBALS['__bcc_vl']['thumbs'][$postId] ?? false;
    }

    function wp_get_attachment_image_url(int $id, string $size = 'thumbnail'): string|false
    {
        return $GLOBALS['__bcc_vl']['attachments'][$id] ?? false;
    }

    function get_permalink(int $postId = 0): string
    {
        return 'https://example.test/pages/' . $postId;
    }

    function sanitize_key(string $key): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', $key));
    }

    function esc_url(string $url): string
    {
        return $url;
    }

    function wp_upload_dir(): array
    {
        return ['baseurl' => 'https://example.test/wp-content/uploads', 'basedir' => sys_get_temp_dir()];
    }
}

namespace BCC\Core\PeepSo {
    final class PeepSoMediaCache
    {
        /** @param list<int> $userIds @return array<int, string> */
        public static function avatarUrlBulk(array $userIds): array
        {
            \bcc_vl_called('member pictures', $userIds);

            return array_combine($userIds, array_map(static fn (int $id): string => "https://example.test/member-{$id}.jpg", $userIds));
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ValidatorRepository
    {
        /** @param list<int> $pageIds @return array<int, string> */
        public static function findLogosByPageIds(array $pageIds): array
        {
            \bcc_vl_called('logos', $pageIds);

            return array_intersect_key($GLOBALS['__bcc_vl']['logos'] ?? [], array_flip($pageIds));
        }

        public static function findLogoByPageId(int $pageId): ?string
        {
            throw new \LogicException('a list must not read logos one by one');
        }
    }

    final class ClaimRepository
    {
        /** @param list<int> $pageIds @return array{operators: array<int, array{state: string, user_id: int}>, methods: array<int, list<string>>} */
        public static function resolveVerifiedOperatorsWithMethodsForPages(array $pageIds): array
        {
            \bcc_vl_called('operators', $pageIds);
            $operators = array_intersect_key($GLOBALS['__bcc_vl']['operators'] ?? [], array_flip($pageIds));

            return ['operators' => array_map(static fn (int $id): array => ['state' => 'resolved', 'user_id' => $id], $operators), 'methods' => []];
        }
    }

    final class OperatorProfileRepository
    {
        /** @param array<int, array{state: string, user_id: int}> $operators @return array<int, array<string, mixed>> */
        public function findPublicForResolvedPages(array $operators): array
        {
            \bcc_vl_called('brands', array_keys($operators));

            return array_map(
                static fn (array $operator): array => ['logo_attachment_id' => $GLOBALS['__bcc_vl']['brands'][$operator['user_id']] ?? null],
                $operators
            );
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

        public function pageReadModelRepository(): object
        {
            return new class () {
                /** @param list<int> $pageIds @return array<int, object> */
                public function getByPageIds(array $pageIds): array
                {
                    $rows = [];
                    foreach ($pageIds as $id) {
                        $rows[$id] = (object) ['owner_id' => (string) ($GLOBALS['__bcc_vl']['owners'][$id] ?? 0), 'trust_score' => '61.4', 'reputation_tier' => 'trusted'];
                    }

                    return $rows;
                }
            };
        }

        public function scoreRepository(): object
        {
            return new class () {
                /** @param list<int> $ids @return array<int, array<string, mixed>> */
                public function getBatchScoreData(array $ids): array
                {
                    return array_fill_keys($ids, ['total_score' => 70.0, 'reputation_tier' => 'trusted']);
                }
            };
        }
    }
}
