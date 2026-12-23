<?php
/**
 * Stubs for AnnouncementTextAsTypedTest: the article world's in-memory post
 * table (article-text-as-typed-stubs.php), whose writes clean every text field
 * once more, with a filter registry and a database that answers with its rows.
 * Subprocess-only.
 */

declare(strict_types=1);

require_once __DIR__ . '/article-text-as-typed-stubs.php';
require_once __DIR__ . '/kses-window-hook-stubs.php';
require_once __DIR__ . '/core-post-meta-double.php';

if (!class_exists('AnnouncementTextWpdb', false)) {
    final class AnnouncementTextWpdb
    {
        public string $prefix     = 'wp_';
        public string $posts      = 'wp_posts';
        public string $postmeta   = 'wp_postmeta';
        public string $last_error = '';

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            return $sql;
        }

        /** The one announcement of the test, as the driver returns it. */
        public function get_row(string $sql): ?\stdClass
        {
            $row = end($GLOBALS['__bcc_rows']);

            return $row === false ? null : (object) get_object_vars($row);
        }

        /** @return list<object> */
        public function get_results(string $sql): array
        {
            return [];
        }
    }
}
