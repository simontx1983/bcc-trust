<?php
/**
 * Stubs for BlogChainOptionsEndpointTest.
 *
 * ⚠⚠ SUBPROCESS-ONLY. This declares `\BCC\Core\ServiceLocator` (its
 * `resolveChainRead()` answers from the fixture) and the global
 * `wp_upload_dir()`. The REST classes, `register_rest_route()` and the
 * Support-namespace `get_option()` come from cards-search-throttle-stubs.php,
 * which the test requires first. A declaration cannot be undone and the
 * first one wins for the rest of the process, so the consuming test is
 * `#[RunTestsInSeparateProcesses]` + `#[PreserveGlobalState(false)]`.
 *
 * Fixture ($GLOBALS['__bcc_bco']):
 *   chains            list<object>              what ChainRead::getActive() returns
 *   upload_dir        array{baseurl?: string}   what wp_upload_dir() returns; [] = no baseurl
 *   get_active_calls  list<?string>             the $chainType of every getActive() call
 */

declare(strict_types=1);

namespace BCC\Core {
    if (!class_exists(__NAMESPACE__ . '\\ServiceLocator', false)) {
        final class ServiceLocator
        {
            public static function resolveChainRead(): object
            {
                return new class {
                    /** @return list<object> */
                    public function getActive(?string $chainType = null): array
                    {
                        $GLOBALS['__bcc_bco']['get_active_calls'][] = $chainType;
                        return $GLOBALS['__bcc_bco']['chains'] ?? [];
                    }
                };
            }
        }
    }
}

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
}
