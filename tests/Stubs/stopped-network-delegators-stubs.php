<?php
/**
 * delegator-group-stubs.php with the REAL chain reader.
 *
 * Only the wire is a double: `ApiRetry::get()` records the URL and answers an
 * empty, complete set of delegations. So "nobody was asked" and "the chain said
 * no" are told apart by CosmosFetcher itself.
 *
 * ⚠ Required from setUp() of a #[RunTestsInSeparateProcesses] class, never at
 * file scope, for the reason delegator-group-stubs.php gives.
 */

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support {
    final class ApiRetry
    {
        /** @return array{code: int, body: string} */
        public static function get(string $url, array $args = [], array $options = []): array
        {
            $GLOBALS['__bcc_wire'][] = $url;

            return ['code' => 200, 'body' => '{"delegation_responses":[],"pagination":{"next_key":null,"total":"0"}}'];
        }
    }
}

namespace {
    if (!function_exists('wp_remote_retrieve_response_code')) {
        function wp_remote_retrieve_response_code($response): int
        {
            return (int) ($response['code'] ?? 0);
        }
    }

    if (!function_exists('wp_remote_retrieve_body')) {
        function wp_remote_retrieve_body($response): string
        {
            return (string) ($response['body'] ?? '');
        }
    }

    // Before the shared file, which only declares a reader that is missing.
    class_exists(\BCC\Trust\Onchain\Fetchers\CosmosFetcher::class);
    class_exists(\BCC\Trust\Onchain\Factories\FetcherFactory::class);

    require_once __DIR__ . '/delegator-group-stubs.php';
}
