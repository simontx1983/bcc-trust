<?php
/**
 * Answer a CORS preflight before WordPress loads.
 *
 * A signed-in browser call from the app to WordPress is cross-origin and
 * carries an Authorization header, so the browser asks permission first
 * with an OPTIONS request (a preflight). The answer depends only on the
 * request and on BCC_FRONTEND_ORIGIN, yet reaching
 * {@see \BCC\Trust\Core\Support\CorsHandler} costs a database connection
 * and a full plugin boot. This file gives the same answer from
 * wp-config.php, before either.
 *
 * ⚠ NOTHING IN THE PLUGIN LOADS THIS FILE, and nothing may. It does
 * nothing until an operator adds this one line to wp-config.php, after
 * BCC_FRONTEND_ORIGIN and ABSPATH are defined and directly above
 * `require_once ABSPATH . 'wp-settings.php';`:
 *
 *     try { if (is_file(ABSPATH . 'wp-content/plugins/bcc-trust/includes/early-preflight.php')) { include ABSPATH . 'wp-content/plugins/bcc-trust/includes/early-preflight.php'; } } catch (\Throwable) {}
 *
 * To switch it off, delete that line: CorsHandler answers every preflight
 * again. Every part of the line is there so that a damaged plugin cannot
 * take the whole site down from wp-config.php:
 *
 *   - `is_file`: this file is absent;
 *   - `include`, not `require`: it disappears between the check and the load;
 *   - `try`/`catch`: it is cut short or does not parse.
 *
 * EarlyPreflightTest runs the line above, read from this comment, so keep
 * it on one line.
 *
 * ## Is it working?
 *
 * Every fallback is silent and both answers are the same, so ask for the
 * one URL they answer differently: a PeepSo ajax path, which
 * WordPressSignInGate refuses before CorsHandler runs.
 *
 *     curl -s -o /dev/null -w '%{http_code}\n' -X OPTIONS -H 'Origin: https://example.com' -H 'Access-Control-Request-Method: GET' 'https://<wordpress-host>/peepsoajax/check?rest_route=/bcc/v1/ranks'
 *
 * 403 means WordPress answered, 204 means this file did. Run it before and
 * after adding the line: it must change from 403 to 204. Nothing runs on
 * the server either way.
 *
 * ## Rules
 *
 *   - It acts only on OPTIONS with an Origin, an
 *     Access-Control-Request-Method and a REST URI. Everything else
 *     returns, and WordPress continues as if this file were not there.
 *   - It holds no CORS rule of its own. Methods, headers, max-age, route
 *     detection and the allow/deny decision are CorsPolicy's; the
 *     allowlist is FrontendOrigin's.
 *   - It fails towards WordPress. A missing or broken class file means
 *     return, never an error.
 *   - It runs in wp-config.php's scope, so it leaves nothing behind there:
 *     no variable, function or constant. The two classes are loaded only
 *     for a request that looks like a preflight. If that request then goes
 *     on to WordPress, Composer's autoloader is never asked for them, so
 *     they are not declared twice.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

// `return`, not the usual `exit`: a wp-config.php that has not defined
// ABSPATH yet must carry on. Opened directly over the web, the file ends
// here either way.
if (!defined('ABSPATH')) {
    return;
}

(static function (): void {
    // Cheapest checks first: an ordinary request stops at the first line.
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'OPTIONS') {
        return;
    }
    $requestedMethod = $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? '';
    if (!is_string($requestedMethod) || trim($requestedMethod) === '') {
        return;
    }
    if (!defined('BCC_FRONTEND_ORIGIN') || headers_sent()) {
        return;
    }

    try {
        $support = dirname(__DIR__) . '/app/Domain/Core/Support/';
        if (!is_file($support . 'CorsPolicy.php') || !is_file($support . 'FrontendOrigin.php')) {
            return;
        }
        // `include`, not `require`: a file that disappears after the check
        // above then ends in the catch below. A failed `require` cannot be
        // caught.
        include_once $support . 'FrontendOrigin.php';
        include_once $support . 'CorsPolicy.php';

        // `wp-json` is WordPress's default REST prefix, which this site
        // keeps. rest_get_url_prefix() does not exist yet. A site that
        // filtered it would only lose the shortcut: CorsHandler still asks.
        $route = \BCC\Trust\Core\Support\CorsPolicy::routeFromRequestUri(
            \BCC\Trust\Core\Support\CorsPolicy::requestUri($_SERVER),
            'wp-json'
        );
        $origin = \BCC\Trust\Core\Support\CorsPolicy::requestOrigin($_SERVER);
        if ($origin === null || !\BCC\Trust\Core\Support\CorsPolicy::ownsRoute($route)) {
            return;
        }

        // Everything that can fail happens before the first header goes
        // out, so WordPress never inherits half an answer.
        $managed = \BCC\Trust\Core\Support\CorsPolicy::MANAGED_HEADERS;
        $headers = \BCC\Trust\Core\Support\CorsPolicy::preflightHeaders($origin, headers_list());
    } catch (\Throwable $e) {
        return;
    }

    foreach ($managed as $name) {
        header_remove($name);
    }
    foreach ($headers as $line) {
        header($line);
    }
    http_response_code(204);

    // A 204 has no body: drop anything already buffered.
    while (ob_get_level() > 0 && ob_end_clean()) {
        continue;
    }
    exit;
})();
