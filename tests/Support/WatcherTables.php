<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Support;

use BCC\Trust\Core\Database\TableRegistry;
use PHPUnit\Framework\Assert;

/**
 * The two tables PageFollowRepository::watcherCountSql() counts in, for the
 * database suites whose lists or pages carry that number: PeepSo's follow
 * rows and our own. Created only when absent. Another suite may have made a
 * smaller copy of PeepSo's table, so a missing column is added.
 */
final class WatcherTables
{
    public static function ensure(): void
    {
        global $wpdb;

        $follows = $wpdb->prefix . 'peepso_user_followers';
        Assert::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS `{$follows}` (
            uf_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            uf_passive_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            uf_active_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            uf_follow TINYINT(1) NOT NULL DEFAULT 1
        )"), $wpdb->last_error);

        $columns = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $follows
        ));
        if (!in_array('uf_active_user_id', $columns, true)) {
            Assert::assertNotFalse($wpdb->query("ALTER TABLE `{$follows}` ADD COLUMN uf_active_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0"), $wpdb->last_error);
        }

        $own = TableRegistry::pageFollows();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $own)) !== $own) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-page-follows.php';
            \bcc_trust_create_page_follows_table();
        }
    }
}
