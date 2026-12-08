<?php

declare(strict_types=1);

/**
 * Doubles for {@see \BCC\Trust\Onchain\Services\SolanaVoteAuthorityFetcher}.
 *
 * Built on the REAL transport stack (enumeration-real-transport-stubs:
 * ApiRetry and the breaker are production code). Only the wire is scripted,
 * by URL ({@see \BccWire::$routes}); this file adds wp_remote_post on the
 * same wire, recording each body. Log messages land in the shared
 * \BccBreakerStore::$log, so a test can prove no endpoint URL or key is logged.
 * A recording DegradationMetrics stands in for bcc-core's (not loaded in the
 * unit context).
 */

namespace BCC\Core\Observability {
    if (!class_exists(__NAMESPACE__ . '\\DegradationMetrics', false)) {
        final class DegradationMetrics
        {
            /** @var list<array{0: string, 1: string}> */
            public static array $records = [];

            public static function record(string $subsystem, string $event): void
            {
                self::$records[] = [$subsystem, $event];
            }
        }
    }
}

namespace {
    require_once __DIR__ . '/enumeration-real-transport-stubs.php';

    if (!function_exists('wp_remote_post')) {
        /** @param array<string, mixed> $args */
        function wp_remote_post(string $url, array $args = [])
        {
            \BccSolanaWire::$bodies[] = [$url, (string) ($args['body'] ?? '')];

            return \BccWire::next($url);
        }
    }

    /** Scripted getAccountInfo answers for one scenario. */
    final class BccSolanaWire
    {
        /** @var list<array{0: string, 1: string}> [url, body] per POST */
        public static array $bodies = [];

        public static function reset(): void
        {
            self::$bodies = [];
            \BccWire::reset();
        }

        /** Answer every URL containing $needle with $response. */
        public static function route(string $needle, $response): void
        {
            \BccWire::$routes[] = [$needle, $response];
        }

        /** @return array{code: int, body: string} a parsed vote account, as mainnet answered it */
        public static function voteAccount(string $withdrawer, string $node, string $owner = 'Vote111111111111111111111111111111111111111', string $type = 'vote'): array
        {
            return self::result([
                'data'       => [
                    'parsed'  => [
                        'info' => [
                            'authorizedWithdrawer' => $withdrawer,
                            'nodePubkey'           => $node,
                            'commission'           => 5,
                        ],
                        'type' => $type,
                    ],
                    'program' => 'vote',
                    'space'   => 3762,
                ],
                'executable' => false,
                'lamports'   => 27074400,
                'owner'      => $owner,
                'rentEpoch'  => 18446744073709551615,
            ]);
        }

        /** @return array{code: int, body: string} */
        public static function result(?array $value): array
        {
            return ['code' => 200, 'body' => (string) json_encode(['jsonrpc' => '2.0', 'result' => ['context' => ['slot' => 300000000], 'value' => $value], 'id' => 1])];
        }

        /** @return array{code: int, body: string} */
        public static function rpcError(): array
        {
            return ['code' => 200, 'body' => (string) json_encode(['jsonrpc' => '2.0', 'error' => ['code' => -32602, 'message' => 'Invalid param'], 'id' => 1])];
        }
    }
}
