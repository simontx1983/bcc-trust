<?php
/**
 * Stand-in for WordPress's wp-settings.php in EarlyPreflightTest.
 *
 * The real file is what opens the database connection, so "was this file
 * reached?" is the question the test asks. It writes one line to
 * reached.log per request that got here, then does what WordPress does with
 * the request as far as CORS goes: load the plugin through its own Composer
 * autoloader, run WordPressSignInGate's ajax gate (`init`, first), then
 * CorsHandler's preflight hook (`init`, 1), then its response hook.
 *
 * A request that is not answered as a preflight ends with a JSON body
 * describing what wp-config.php left in scope, so a site with the early line
 * can be compared with one without it.
 */

declare(strict_types=1);

namespace BCC\Core\Log {
    /** bcc-core's logger, which is loaded by the time WordPress runs. */
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            file_put_contents(
                ABSPATH . 'logger.log',
                json_encode([$message, $context]) . "\n",
                FILE_APPEND
            );
        }
    }
}

namespace {
    // What wp-config.php left behind, taken before anything below adds to it.
    $standInScope = [
        'variables' => array_values(array_diff(
            array_keys(get_defined_vars()),
            ['_GET', '_POST', '_COOKIE', '_FILES', '_SERVER', '_ENV', '_REQUEST', '_SESSION', 'argv', 'argc']
        )),
        'functions' => get_defined_functions()['user'],
        'constants' => array_keys(get_defined_constants(true)['user'] ?? []),
    ];

    file_put_contents(
        ABSPATH . 'reached.log',
        $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . ' classes=' . implode(',', array_filter(
            get_declared_classes(),
            static fn (string $class): bool => str_starts_with($class, 'BCC\\Trust\\')
        )) . "\n",
        FILE_APPEND
    );

    function status_header(int $code): void
    {
        header('HTTP/1.1 ' . $code . ' Stand-in', true, $code);
    }

    function rest_get_url_prefix(): string
    {
        return 'wp-json';
    }

    function nocache_headers(): void
    {
    }

    function get_current_user_id(): int
    {
        return 0;
    }

    function wp_doing_ajax(): bool
    {
        return false;
    }

    require dirname(__DIR__, 3) . '/vendor/autoload.php';

    \BCC\Trust\Core\Security\WordPressSignInGate::refuseWordPressAjax();
    \BCC\Trust\Core\Support\CorsHandler::handlePreflight();
    \BCC\Trust\Core\Support\CorsHandler::sendCorsHeaders(false);

    header('Content-Type: application/json');
    echo json_encode($standInScope);
}
