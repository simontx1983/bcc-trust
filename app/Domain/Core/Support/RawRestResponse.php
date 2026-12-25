<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Answers a REST request with a body that is sent exactly as given.
 *
 * WP_REST_Server JSON-encodes every body and {@see \BCC\Trust\Core\REST\Envelope}
 * wraps it in `{ data, _meta }`. For the few answers whose shape somebody else
 * fixed (a page for a browser, a list for another program), this uses
 * `rest_pre_serve_request`, the hook {@see CorsHandler} uses too: it prints the
 * body and returns true, so the server prints nothing of its own.
 */
final class RawRestResponse
{
    public static function make(
        string $body,
        int $status,
        string $contentType,
        string $cacheControl = 'no-store'
    ): WP_REST_Response {
        add_filter('rest_pre_serve_request', static function (bool $served) use ($body, $status, $contentType, $cacheControl): bool {
            if (!headers_sent()) {
                status_header($status);
                header('Content-Type: ' . $contentType);
                header('Cache-Control: ' . $cacheControl);
                header('X-Content-Type-Options: nosniff');
            }
            // Drop any buffered output (debug bars, sloppy autoloaders)
            // so it can't tail the body.
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            echo $body;
            return true;
        }, 10, 1);

        // Only lets the dispatch finish; its body is never printed.
        $response = new WP_REST_Response(null, $status);
        $response->header('Content-Type', $contentType);
        $response->header('Cache-Control', $cacheControl);

        return $response;
    }
}
