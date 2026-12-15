<?php

declare(strict_types=1);

/** Subprocess-only upstream doubles. The prefetcher and Card identity builder are real. */
namespace {
    if (!defined('ABSPATH')) { define('ABSPATH', sys_get_temp_dir() . '/'); }
    final class PageIdentityWorld
    {
        public static array $posts = [];
        public static array $meta = [];
        public static array $cache = [];
        public static array $rows = [];
        public static array $logos = [];
        public static array $profiles = [];
        public static array $calls = [];
        public static bool $privacyUnavailable = false;
        public static array $unknownBrandingPages = [];
        public static int $viewer = 41;
        public static function page(int $id, string $name = 'Imported title'): object
        {
            return (object) ['ID' => $id, 'post_author' => 0, 'post_type' => 'peepso-page', 'post_status' => 'publish',
                'post_title' => $name, 'post_name' => 'validator-' . $id];
        }
    }
    class WP_Post
    {
        public int $ID;
        public int $post_author;
        public string $post_type;
        public string $post_status;
        public string $post_title;
        public string $post_name;
        public function __construct(object $post) { foreach (get_object_vars($post) as $key => $value) { $this->$key = $value; } }
    }
    function get_current_user_id(): int { return PageIdentityWorld::$viewer; }
    function _prime_post_caches(array $ids, bool $terms, bool $meta): void
    {
        PageIdentityWorld::$calls[] = ['prime', $ids];
        foreach ($ids as $id) {
            if (isset(PageIdentityWorld::$posts[$id])) { PageIdentityWorld::$cache['posts'][$id] = PageIdentityWorld::$posts[$id]; }
            if (array_key_exists($id, PageIdentityWorld::$meta)) { PageIdentityWorld::$cache['post_meta'][$id] = PageIdentityWorld::$meta[$id]; }
        }
    }
    function wp_cache_get(int $id, string $group): mixed { return PageIdentityWorld::$cache[$group][$id] ?? false; }
    function get_post(int $id): never { throw new \LogicException('Unexpected per-page post fallback.'); }
    function get_post_meta(int $id, string $key, bool $single = false): never { throw new \LogicException('Unexpected per-page meta fallback.'); }
    function get_the_post_thumbnail_url(int $pageId, string $size): string|false
    {
        $meta = wp_cache_get($pageId, 'post_meta');
        if (!is_array($meta)) { throw new \LogicException('Unprimed page metadata.'); }
        $id = (int) ($meta['_thumbnail_id'][0] ?? 0);
        return $id > 0 ? wp_get_attachment_image_url($id, $size) : false;
    }
    function wp_get_attachment_image_url(int $id, string $size): string|false
    {
        if (!is_object(wp_cache_get($id, 'posts')) || !is_array(wp_cache_get($id, 'post_meta'))) {
            throw new \LogicException('Unprimed attachment fallback.');
        }
        return 'https://example.test/media/' . $id . '/' . $size;
    }
}
namespace BCC\Trust\Core\Support {
    final class ProfileAccess { public static function viewerIsExemptFromVisibility(): bool { return false; } }
    final class PageAccess
    {
        public const HIDDEN_LIST_CAP = 100;
        public static function visiblePairs(array $pairs, array $authors): ?array
        {
            \PageIdentityWorld::$calls[] = ['visibility', $pairs];
            if (\PageIdentityWorld::$privacyUnavailable) { return null; }
            $out = [];
            foreach ($pairs as $pair) { $out[$pair['page_id'] . ':' . $pair['user_id']] = true; }
            return $out;
        }
    }
}
namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self { return new self(); }
        public function cardViewService(): \BCC\Trust\Core\Services\CardViewService
        {
            return (new \ReflectionClass(\BCC\Trust\Core\Services\CardViewService::class))->newInstanceWithoutConstructor();
        }
    }
}
namespace BCC\Trust\Onchain\Repositories {
    final class ValidatorRepository
    {
        public static function findCardRowsByPageIds(array $ids): array { \PageIdentityWorld::$calls[] = ['rows', $ids]; return array_intersect_key(\PageIdentityWorld::$rows, array_flip($ids)); }
        public static function findLogosByPageIds(array $ids): array { \PageIdentityWorld::$calls[] = ['logos', $ids]; return array_intersect_key(\PageIdentityWorld::$logos, array_flip($ids)); }
        public static function findCardRowsByPageIdsStrict(array $ids): ?array
        {
            $rows = self::findCardRowsByPageIds($ids);
            return array_intersect($ids, \PageIdentityWorld::$unknownBrandingPages) !== [] ? null : $rows;
        }
        public static function findLogosByPageIdsStrict(array $ids): ?array { return self::findLogosByPageIds($ids); }
    }
    final class ClaimRepository
    {
        public static function resolveVerifiedOperatorForPagesStrict(array $ids): array { return self::resolveVerifiedOperatorsWithMethodsForPages($ids)['operators']; }
        public static function resolveVerifiedOperatorsWithMethodsForPages(array $ids): array
        {
            \PageIdentityWorld::$calls[] = ['operators', $ids];
            return ['operators' => array_fill_keys($ids, ['state' => 'resolved', 'user_id' => 51]), 'methods' => []];
        }
    }
    final class OperatorProfileRepository
    {
        public function findPublicForResolvedPagesStrict(array $operators): ?array { return $this->findPublicForResolvedPages($operators); }
        public function findPublicForResolvedPages(array $operators): array
        {
            \PageIdentityWorld::$calls[] = ['profiles', array_keys($operators)];
            return array_intersect_key(\PageIdentityWorld::$profiles, $operators);
        }
    }
}
namespace BCC\Trust\Onchain\Support {
    final class LocalUploadUrl { public static function rebase(?string $url): ?string { return $url; } }
}
