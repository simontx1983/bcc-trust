<?php

declare(strict_types=1);

/**
 * Doubles for {@see \BCC\Trust\Onchain\Services\EvmOwnerSecondSource}.
 *
 * Built on the REAL transport stack (enumeration-real-transport-stubs:
 * ApiRetry and the breaker are production code). Only the wire is scripted;
 * this file adds wp_remote_post on the same wire and records each request's
 * body and arguments, so a test can prove what is sent and how.
 */

require_once __DIR__ . '/enumeration-real-transport-stubs.php';

if (!function_exists('wp_remote_post')) {
    /** @param array<string, mixed> $args */
    function wp_remote_post(string $url, array $args = [])
    {
        \BccEvmWire::$requests[] = [$url, $args];
        \BccEvmWire::$elapsed   += \BccEvmWire::$secondsPerRequest;

        return \BccWire::next($url);
    }
}

/** One endpoint's scripted answers to the eth_chainId + owner() batch. */
final class BccEvmWire
{
    /** @var list<array{0: string, 1: array<string, mixed>}> [url, args] per POST */
    public static array $requests = [];

    /** Read by evm-owner-clock-stubs.php only: how long one request takes, and the time gone by. */
    public static int $secondsPerRequest = 0;
    public static int $elapsed           = 0;

    public static function reset(): void
    {
        self::$requests          = [];
        self::$secondsPerRequest = 0;
        self::$elapsed           = 0;
        \BccWire::reset();
    }

    /** @return array{code: int, body: string} */
    public static function batch(mixed ...$entries): array
    {
        return ['code' => 200, 'body' => (string) json_encode($entries)];
    }

    /** @return array{jsonrpc: string, id: mixed, result: mixed} */
    public static function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array{jsonrpc: string, id: int, error: array{code: int, message: string}} */
    public static function error(int $id): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => 3, 'message' => 'execution reverted']];
    }

    public static function word(string $address): string
    {
        return '0x' . str_repeat('0', 24) . substr($address, 2);
    }
}
