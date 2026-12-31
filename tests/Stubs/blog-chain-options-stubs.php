<?php
/**
 * Stubs for BlogChainOptionsEndpointTest and ChainCatalogUnreadTest.
 *
 * ⚠⚠ SUBPROCESS-ONLY. This declares the global `wp_upload_dir()` and the
 * `$wpdb` stand-in ChainRepository reads. The REST classes,
 * `register_rest_route()` and the Support-namespace `get_option()` come from
 * cards-search-throttle-stubs.php, the caches from
 * page-discovery-chain-applied-stubs.php; the test requires both first. A declaration cannot be undone and the
 * first one wins for the rest of the process, so the consuming test is
 * `#[RunTestsInSeparateProcesses]` + `#[PreserveGlobalState(false)]`.
 *
 * Fixture ($GLOBALS['__bcc_bco']):
 *   chains            list<object>              the active rows of the chains table
 *   fails             bool                      whether that read fails
 *   upload_dir        array{baseurl?: string}   what wp_upload_dir() returns; [] = no baseurl
 *   reads             list<string>              the SQL of every read
 */

declare(strict_types=1);

namespace {
    if (!function_exists('wp_upload_dir')) {
        /**
         * LocalUploadUrl::rebase() reads this site's upload baseurl here.
         *
         * @param mixed $time
         * @return array<string, mixed>
         */
        function wp_upload_dir($time = null, bool $create = true, bool $refresh_cache = false): array
        {
            unset($time, $create, $refresh_cache);
            return $GLOBALS['__bcc_bco']['upload_dir'] ?? [];
        }
    }

    final class BccBlogChainOptionsWpdb
    {
        public string $prefix     = 'wp_';
        public string $last_error = '';

        /** @var list<object> */
        public array $last_result = [];

        public function suppress_errors(bool $suppress = true): bool
        {
            return false;
        }

        /** @return int|false */
        public function query(string $sql)
        {
            $GLOBALS['__bcc_bco']['reads'][] = $sql;
            $fails             = (bool) ($GLOBALS['__bcc_bco']['fails'] ?? false);
            $this->last_error  = $fails ? 'made-up failure' : '';
            $this->last_result = $fails ? [] : ($GLOBALS['__bcc_bco']['chains'] ?? []);

            return $fails ? false : count($this->last_result);
        }

        /** @return list<object> */
        public function get_results(string $sql): array
        {
            $this->query($sql);

            return $this->last_result;
        }
    }
}
