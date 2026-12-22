<?php
/**
 * Front controller of EarlyPreflightTest's local PHP server. Each request
 * names a small site in `X-Test-Site`; its wp-config.php is loaded in the
 * global scope, as WordPress's wp-load.php does.
 */

declare(strict_types=1);

if (preg_match('/^[a-z-]+$/D', (string) ($_SERVER['HTTP_X_TEST_SITE'] ?? '')) !== 1) {
    http_response_code(400);
    exit('no such test site');
}

require $_SERVER['DOCUMENT_ROOT'] . '/' . $_SERVER['HTTP_X_TEST_SITE'] . '/wp-config.php';
