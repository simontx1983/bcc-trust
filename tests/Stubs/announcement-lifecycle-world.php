<?php

declare(strict_types=1);

/**
 * Recording dependency/persistence doubles, loaded in separate processes only.
 * This SQL model is not real-SQL proof; CI database tests cover the statements.
 */
require_once __DIR__ . '/page-power-access-stubs.php';
require_once __DIR__ . '/validator-content-attribution-stubs.php';

use BCC\Trust\Core\Announcements\AnnouncementVisibility as Vis;

final class AnnouncementLifecycleWorld
{
    public static array $posts = [];
    public static array $events = [];
    public static bool $unreadable = false;
    public static bool $failNativeWrite = false;
    public static ?\Closure $onNativeData = null;
    public static ?\Closure $afterNative = null;
    public static ?\Closure $onMetadataWrite = null;
    public static ?\Closure $onEvent = null;
    public static bool $pinInventoryUnreadable = false;
    public static array $requestsDuringPublication = [];
    public static bool $failPinRelease = false;
    public static array $auditRows = [];
    public static int $nextId = 800;

    public static function reset(): void
    {
        \PagePowerWorld::reset();
        \PagePowerWorld::$role = 'administrator';
        \PagePowerWorld::$settings = ['administrator' => ['publish_announcements' => true]];
        self::$posts = self::$events = [];
        self::$unreadable = self::$failNativeWrite = false;
        self::$onNativeData = self::$afterNative = null;
        self::$onMetadataWrite = self::$onEvent = null;
        self::$pinInventoryUnreadable = false;
        self::$requestsDuringPublication = [];
        self::$failPinRelease = false;
        self::$auditRows = [];
        self::$nextId = 800;
        \BCC\Core\Repositories\PostMetaRepository::$rows = [];
        \BCC\Core\Repositories\PostMetaRepository::$writes = [];
        \BCC\Core\Repositories\PostMetaRepository::$unavailable = false;
        \BCC\Core\Repositories\PostMetaRepository::$unavailableKeys = [];
        \BCC\Core\Repositories\PostMetaRepository::$failWrites = false;
    }

    public static function post(array $values = []): array
    {
        return $values + ['ID' => 800, 'post_author' => 602, 'post_type' => 'bcc_announcement',
            'post_status' => 'draft', 'post_parent' => 610, 'post_title' => 'Fixture notice',
            'post_excerpt' => 'Fixture summary', 'post_content' => 'Saved https://example.test/body',
            'post_date' => gmdate('Y-m-d H:i:s'), 'post_date_gmt' => gmdate('Y-m-d H:i:s'),
            'post_modified' => gmdate('Y-m-d H:i:s'), 'post_modified_gmt' => gmdate('Y-m-d H:i:s'),
            'post_name' => '', 'post_password' => '', 'post_content_filtered' => '',
            'comment_status' => 'open', 'ping_status' => 'closed', 'to_ping' => '', 'pinged' => '',
            'guid' => '', 'menu_order' => 0, 'post_mime_type' => '', 'comment_count' => 0];
    }

    public static function meta(int $postId, string $key): ?string
    {
        return \BCC\Core\Repositories\PostMetaRepository::$rows[$postId][$key][0] ?? null;
    }
}

final class AnnouncementLifecycleDb
{
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $comments = 'wp_comments';
    public string $last_error = '';
    public array $last_result = [];
    public int $insert_id = 0;

    public function prepare(string $sql, mixed ...$arguments): string
    {
        $next = 0;
        return preg_replace_callback('/%[ds]/', static function (array $match) use ($arguments, &$next): string {
            $value = $arguments[$next++];
            return $match[0] === '%d' ? (string) (int) $value : "'" . str_replace("'", "''", (string) $value) . "'";
        }, $sql);
    }

    public function query(string $sql): int|false
    {
        if (preg_match("/^SELECT RELEASE_LOCK\\('([^']+)'\\)/", $sql, $lock)) {
            \PagePowerWorld::$calls[] = 'release:' . $lock[1];
            if (AnnouncementLifecycleWorld::$failPinRelease) { throw new \RuntimeException('Pin release unavailable.'); }
            return 1;
        }
        \PagePowerWorld::$calls[] = 'read:announcement';
        if (AnnouncementLifecycleWorld::$unreadable) { return false; }
        if (str_contains($sql, "m.meta_key = '_bcc_announcement_pinned_at'")) {
            if (AnnouncementLifecycleWorld::$pinInventoryUnreadable) { return false; }
            if (!preg_match('/p.post_parent\s*=\s*(\d+)/', $sql, $page)) {
                throw new \RuntimeException('Unbound pin inventory fixture query.');
            }
            $this->last_result = [];
            foreach (AnnouncementLifecycleWorld::$posts as $post) {
                if ($post['post_type'] !== 'bcc_announcement' || (int) $post['post_parent'] !== (int) $page[1]) { continue; }
                foreach (\BCC\Core\Repositories\PostMetaRepository::$rows[$post['ID']]['_bcc_announcement_pinned_at'] ?? [] as $_value) {
                    $this->last_result[] = (object) ['ID' => $post['ID'], 'post_parent' => $post['post_parent'], 'post_type' => $post['post_type']];
                }
            }
            if (preg_match('/LIMIT (\d+)/', $sql, $bound)) { $this->last_result = array_slice($this->last_result, 0, (int) $bound[1]); }
            return count($this->last_result);
        }
        if (!preg_match('/(?:p\.)?ID\s*=\s*(\d+)/', $sql, $match)) {
            throw new \RuntimeException('Unexpected lifecycle fixture query.');
        }
        $id = (int) $match[1];
        $post = AnnouncementLifecycleWorld::$posts[$id] ?? null;
        $this->last_result = [];
        if ($post === null) { return 0; }
        foreach (['post_parent', 'post_author'] as $field) {
            if (preg_match('/p\.' . $field . '\s*=\s*(\d+)/', $sql, $binding) && (int) $post[$field] !== (int) $binding[1]) { return 0; }
        }
        if (str_contains($sql, "post_type = 'bcc_announcement'") && $post['post_type'] !== 'bcc_announcement') { return 0; }
        if ((str_contains($sql, "p.post_status <> 'auto-draft'") && $post['post_status'] === 'auto-draft')
            || (str_contains($sql, "p.post_status = 'auto-draft'") && $post['post_status'] !== 'auto-draft')) { return 0; }
        if (str_contains($sql, "p.post_status = 'publish'")) {
            $authorized = AnnouncementLifecycleWorld::meta($id, Vis::META_AUTHORIZED_AT);
            if ($post['post_status'] !== 'publish' || $post['post_date_gmt'] > gmdate('Y-m-d H:i:s')
                || $authorized === null || trim($authorized) === '' || $authorized > gmdate('Y-m-d H:i:s')
                || (int) AnnouncementLifecycleWorld::meta($id, Vis::META_AUTHORIZED_USER_ID) !== (int) $post['post_author']
                || AnnouncementLifecycleWorld::meta($id, Vis::META_MODERATION_HIDDEN_AT) !== null) { return 0; }
        }
        $row = $post + ['is_pinned' => '0', 'archived_at' => AnnouncementLifecycleWorld::meta($id, Vis::META_ARCHIVED_AT),
            'comments_enabled' => AnnouncementLifecycleWorld::meta($id, Vis::META_COMMENTS_ENABLED), 'publish_at' => null,
            'blocked_at' => AnnouncementLifecycleWorld::meta($id, '_bcc_announcement_blocked_at'),
            'moderation_hidden_at' => AnnouncementLifecycleWorld::meta($id, Vis::META_MODERATION_HIDDEN_AT)];
        $this->last_result = [(object) $row];
        return 1;
    }

    public function get_row(?string $sql = null): ?object
    {
        if ($sql !== null) { $this->query($sql); }
        return $this->last_result[0] ?? null;
    }

    public function get_results(?string $sql = null): array
    {
        if ($sql !== null) { $this->query($sql); }
        return $this->last_result;
    }

    public function get_col(?string $sql = null): array|false
    {
        if ($sql !== null && $this->query($sql) === false) { return false; }
        return array_map(static fn (object $row): mixed => $row->ID, $this->last_result);
    }

    public function insert(string $table, array $data, mixed $format = null): int|false
    {
        if ($table === $this->prefix . 'bcc_trust_activity') {
            AnnouncementLifecycleWorld::$auditRows[] = $data;
            $this->insert_id = 1000 + count(AnnouncementLifecycleWorld::$auditRows);
            return 1;
        }
        if ($table !== $this->posts) { throw new \RuntimeException('Unexpected lifecycle fixture insert.'); }
        if (AnnouncementLifecycleWorld::$failNativeWrite) { return false; }
        $id = isset($data['ID']) ? (int) $data['ID'] : AnnouncementLifecycleWorld::$nextId++;
        AnnouncementLifecycleWorld::$posts[$id] = AnnouncementLifecycleWorld::post(['ID' => $id] + $data);
        $this->insert_id = $id;
        return 1;
    }

    public function update(string $table, array $data, array $where, mixed $format = null, mixed $whereFormat = null): int|false
    {
        if ($table !== $this->posts) { throw new \RuntimeException('Unexpected lifecycle fixture update.'); }
        if (AnnouncementLifecycleWorld::$failNativeWrite) { return false; }
        $id = (int) $where['ID'];
        $post = AnnouncementLifecycleWorld::$posts[$id] ?? null;
        if ($post === null || (isset($where['post_type']) && $post['post_type'] !== $where['post_type'])) { return 0; }
        AnnouncementLifecycleWorld::$posts[$id] = array_replace($post, $data);
        return 1;
    }

    public function get_col_charset(string $table, string $column): string { return 'utf8mb4'; }
}
