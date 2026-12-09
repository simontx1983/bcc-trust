<?php

/**
 * Recording shims for ChainsPage::enqueue_assets(): wp_enqueue_media() and
 * wp_enqueue_script(), plus the two plugin constants the enqueue reads.
 *
 * Layered on onchain-admin-render-stubs.php (capability, escaping and nonce
 * shims). Every definition is guarded, and ChainsPageMediaPickerTest runs
 * each test in its own process, so nothing here reaches another suite.
 */

declare(strict_types=1);

namespace {

    require_once __DIR__ . '/onchain-admin-render-stubs.php';

    if (!defined('BCC_TRUST_URL')) {
        define('BCC_TRUST_URL', 'https://cms.example/wp-content/plugins/bcc-trust/');
    }
    if (!defined('BCC_TRUST_VERSION')) {
        define('BCC_TRUST_VERSION', 'test');
    }

    if (!class_exists('BccEnqueueLog', false)) {
        /** What the enqueue shims were asked to load. */
        final class BccEnqueueLog
        {
            public static int $media = 0;

            /** @var list<array{handle: string, src: string, deps: list<string>, footer: bool}> */
            public static array $scripts = [];

            public static function reset(): void
            {
                self::$media   = 0;
                self::$scripts = [];
            }
        }
    }

    if (!function_exists('wp_enqueue_media')) {
        /** @param array<string, mixed> $args */
        function wp_enqueue_media(array $args = []): void
        {
            \BccEnqueueLog::$media++;
        }
    }

    if (!function_exists('wp_enqueue_script')) {
        /**
         * @param list<string>               $deps
         * @param string|bool|null           $ver
         * @param array<string, mixed>|bool  $args
         */
        function wp_enqueue_script(string $handle, string $src = '', array $deps = [], $ver = false, $args = []): void
        {
            \BccEnqueueLog::$scripts[] = [
                'handle' => $handle,
                'src'    => $src,
                'deps'   => $deps,
                'footer' => $args === true,
            ];
        }
    }
}
