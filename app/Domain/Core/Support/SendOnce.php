<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Security\Throttle;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One press of "send" stores one text.
 *
 * The website marks each press with a `send_id`. A request that comes again
 * with the same mark and the same content gets the first one's answer, and
 * the route does not run a second time. The same text written twice on
 * purpose has two marks, so both are stored.
 *
 * Runs on `rest_dispatch_request`: after sign-in and SuspendedWriteGate,
 * before the route's own code. So a member who is signed out, suspended or
 * banned gets the refusal, not the kept answer. What a route checks itself
 * is checked once per text: a repeat stores nothing, and the member only
 * gets their own answer again. A route's own limit doesn't count a repeat
 * either, so there is one here.
 *
 * The lock comes first and the look in the cache after it, never the other
 * way round: a repeat waits for the first request, and the cache can remember
 * "not there" for the rest of a request. The database frees the lock when a
 * request dies. Nothing here relies on `wp_cache_add()` alone.
 *
 * Only a success is kept. After a refusal or a failure the next try runs.
 *
 * Why not a unique key in the table (docs/pattern-registry.md): these are
 * PeepSo's rows, and the same text twice is allowed.
 */
final class SendOnce
{
    public const FIELD = 'send_id';

    /** The routes this covers, POST only, exactly as they are registered. */
    public const ROUTES = [
        '/bcc/v1/posts',
        '/bcc/v1/posts/photo',
        '/bcc/v1/posts/gif',
        '/bcc/v1/feed/(?P<id>\d+)/quote',
        '/bcc/v1/posts/(?P<feed_id>[a-z0-9_]+)/comments',
        '/bcc/v1/me/conversations',
        '/bcc/v1/me/conversations/(?P<id>\d+)/messages',
        '/bcc/v1/validators/(?P<pageId>\d+)/announcements',
        '/bcc/v1/announcements/(?P<id>\d+)/comments',
    ];

    /** How long a repeat still gets the first answer. */
    public const KEEP_SECONDS = 600;

    /** How long a repeat waits for the first request to finish. */
    public const WAIT_SECONDS = 5;

    /** Marked requests per member and minute, repeats included. Far more than anybody writes. */
    public const MAX_PER_MINUTE = 30;

    private const CACHE_GROUP = 'bcc_trust:send_once';

    public static function register(): void
    {
        add_filter('rest_dispatch_request', [self::class, 'filter'], 10, 4);
    }

    /**
     * @param mixed $result  what an earlier filter answered, null for nothing
     * @param mixed $request
     * @param mixed $route   the route as registered
     * @param mixed $handler
     * @return mixed null lets WordPress run the route
     */
    public static function filter($result, $request, $route, $handler)
    {
        if ($result !== null
            || !$request instanceof WP_REST_Request
            || !is_array($handler)
            || !is_callable($handler['callback'] ?? null)
            || $request->get_method() !== 'POST'
            || !in_array($route, self::ROUTES, true)
            // Without a shared cache there is no place to keep an answer.
            || !wp_using_ext_object_cache()
        ) {
            return $result;
        }

        $userId = get_current_user_id();
        $sendId = $request->get_param(self::FIELD);
        // A mark of another form counts as no mark: the text is still sent.
        if ($userId <= 0 || !is_string($sendId) || preg_match('/\A[0-9a-f]{32}\z/', $sendId) !== 1) {
            return $result;
        }

        // Before the lock: a request that waits holds a database connection.
        if (!Throttle::allow("send_once:{$userId}", self::MAX_PER_MINUTE, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please try again in a moment.', 429);
        }

        $key  = self::key($userId, $sendId, $request);
        $lock = 'bcc_send:' . substr($key, 0, 40); // MySQL allows 64 characters

        if (!AdvisoryLock::acquire($lock, self::WAIT_SECONDS)) {
            return ApiResponse::error('bcc_unavailable', 'We could not complete this right now. Please try again.', 503);
        }
        try {
            $kept = wp_cache_get($key, self::CACHE_GROUP, true);
            if (is_array($kept) && isset($kept['status'], $kept['headers']) && array_key_exists('data', $kept)) {
                return new WP_REST_Response($kept['data'], $kept['status'], $kept['headers']);
            }

            // Never null, or WordPress would run the route again.
            $response = rest_ensure_response(call_user_func($handler['callback'], $request));
            if (!$response instanceof WP_Error && $response->get_status() >= 200 && $response->get_status() < 300) {
                wp_cache_set($key, [
                    'status'  => $response->get_status(),
                    'headers' => $response->get_headers(),
                    'data'    => $response->get_data(),
                ], self::CACHE_GROUP, self::KEEP_SECONDS);
            }

            return $response;
        } finally {
            AdvisoryLock::release($lock);
        }
    }

    /**
     * The member, the address, the mark and everything that was sent. The
     * member is part of it, so nobody gets somebody else's answer.
     */
    private static function key(int $userId, string $sendId, WP_REST_Request $request): string
    {
        $fields = $request->get_params();
        unset($fields[self::FIELD]);
        ksort($fields);

        return hash('sha256', serialize([
            $userId,
            strtolower($request->get_route()),
            $sendId,
            $fields,
            self::files($request->get_file_params()),
        ]));
    }

    /**
     * Each file by its content. PHP gives the same photo a new temporary
     * name in every request, so names are left out.
     *
     * @param array<mixed> $files
     * @return array<mixed>
     */
    private static function files(array $files): array
    {
        $content = [];
        foreach ($files as $field => $file) {
            $paths = is_array($file) ? (array) ($file['tmp_name'] ?? []) : [];
            array_walk_recursive($paths, static function (&$path): void {
                $path = is_string($path) && is_file($path) ? hash_file('sha256', $path) : false;
            });
            $content[$field] = $paths;
        }

        return $content;
    }
}
