<?php

declare(strict_types=1);

/** Domain tests only. These functions are doubles, not native WP evidence. */
#[\AllowDynamicProperties]
final class WP_Post
{
    public function __construct(object $row) { foreach (get_object_vars($row) as $key => $value) { $this->$key = $value; } }
}

final class WP_Error {}
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function get_post(int $id): ?WP_Post
{
    return isset(AnnouncementLifecycleWorld::$posts[$id]) ? new WP_Post((object) AnnouncementLifecycleWorld::$posts[$id]) : null;
}
function get_post_meta(int $id, string $key = '', bool $single = false): mixed
{
    $values = \BCC\Core\Repositories\PostMetaRepository::$rows[$id][$key] ?? [];
    return $single ? ($values[0] ?? '') : $values;
}
function update_post_meta(int $id, string $key, mixed $value): bool
{
    \PagePowerWorld::$calls[] = 'meta:update:' . $key;
    $write = static fn (): bool => \BCC\Core\Repositories\PostMetaRepository::replaceWithOneRow($id, $key, (string) $value);
    return AnnouncementLifecycleWorld::$onMetadataWrite !== null
        ? (AnnouncementLifecycleWorld::$onMetadataWrite)('update', $id, $key, $value, $write) : $write();
}
function delete_post_meta(int $id, string $key): bool
{
    \PagePowerWorld::$calls[] = 'meta:delete:' . $key;
    $write = static function () use ($id, $key): bool {
        $present = isset(\BCC\Core\Repositories\PostMetaRepository::$rows[$id][$key]);
        unset(\BCC\Core\Repositories\PostMetaRepository::$rows[$id][$key]);
        return $present;
    };
    return AnnouncementLifecycleWorld::$onMetadataWrite !== null
        ? (AnnouncementLifecycleWorld::$onMetadataWrite)('delete', $id, $key, null, $write) : $write();
}
function clean_post_cache(int $id): void {}
function has_filter(string $hook, mixed $callback = false): false { return false; }
function sanitize_text_field(string $value): string { return trim(strip_tags(str_replace(["\r", "\n"], ' ', $value))); }
function sanitize_textarea_field(string $value): string { return trim(strip_tags($value)); }
function wp_kses_post(string $value): string { return $value; }
function wp_slash(mixed $value): mixed { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash(mixed $value): mixed { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function get_current_user_id(): int { return 0; }
function current_time(string $type, bool $gmt = false): string|int
{
    return match ($type) { 'mysql' => gmdate('Y-m-d H:i:s'), 'timestamp', 'U' => time(), default => throw new \RuntimeException('Unexpected fixture time format.') };
}
function wp_clear_scheduled_hook(string $hook, array $arguments = []): int { return 1; }
function do_action(string $hook, mixed ...$arguments): void
{
    AnnouncementLifecycleWorld::$events[] = [$hook, $arguments];
    \PagePowerWorld::$calls[] = 'event:' . $hook;
    if (AnnouncementLifecycleWorld::$onEvent !== null) { (AnnouncementLifecycleWorld::$onEvent)($hook, $arguments); }
}

function announcement_fixture_after_write(int $id, string $previous): void
{
    $saved = get_post($id);
    \BCC\Trust\Core\Announcements\AnnouncementPublicationGuard::onTransition($saved->post_status, $previous, $saved);
    \PagePowerWorld::$calls[] = 'native:after-write';
    if (AnnouncementLifecycleWorld::$afterNative !== null) { (AnnouncementLifecycleWorld::$afterNative)($id); }
}

function wp_insert_post(array $values, bool $wpError = false): int|WP_Error
{
    $data = wp_unslash($values);
    if (AnnouncementLifecycleWorld::$onNativeData !== null) { $data = (AnnouncementLifecycleWorld::$onNativeData)($data, false); }
    \PagePowerWorld::$calls[] = 'native:insert:' . $data['post_status'];
    if ($GLOBALS['wpdb']->insert('wp_posts', $data) === false) { return new WP_Error(); }
    $id = $GLOBALS['wpdb']->insert_id;
    announcement_fixture_after_write($id, 'new');
    return $id;
}

function wp_update_post(array $values, bool $wpError = false): int|WP_Error
{
    $id = (int) $values['ID'];
    $previous = AnnouncementLifecycleWorld::$posts[$id]['post_status'];
    $data = wp_unslash($values);
    if (AnnouncementLifecycleWorld::$onNativeData !== null) { $data = (AnnouncementLifecycleWorld::$onNativeData)($data, true); }
    \PagePowerWorld::$calls[] = 'native:update:' . ($data['post_status'] ?? $previous);
    if ($GLOBALS['wpdb']->update('wp_posts', $data, ['ID' => $id]) === false) { return new WP_Error(); }
    announcement_fixture_after_write($id, $previous);
    return $id;
}

function wp_publish_post(int $id): void
{
    $post = get_post($id);
    if ($post === null || $post->post_status === 'publish') { return; }
    $GLOBALS['wpdb']->update('wp_posts', ['post_status' => 'publish'], ['ID' => $id]);
    announcement_fixture_after_write($id, $post->post_status);
}

function check_and_publish_future_post(int $id): void
{
    AnnouncementLifecycleWorld::$requestsDuringPublication[] = ['get' => $_GET ?? [], 'post' => $_POST ?? [], 'request' => $_REQUEST ?? []];
    $post = get_post($id);
    if ($post !== null && $post->post_status === 'future' && strtotime($post->post_date_gmt . ' GMT') <= time()) { wp_publish_post($id); }
}
