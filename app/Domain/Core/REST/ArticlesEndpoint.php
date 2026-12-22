<?php
/**
 * ArticlesEndpoint — every member's articles in one list, newest first.
 *
 *   GET /bcc/v1/articles   public
 *
 * Which articles a reader gets is decided in
 * {@see \BCC\Trust\Core\Services\Feed\FeedRankingService::getArticles()},
 * the one brain every feed uses. Articles come as summaries, as on any feed;
 * the text is on the article's own page (`GET /feed/{id}`).
 *
 * ⚠ `private` for everyone, signed-out readers included: the answer depends
 * on who asks, and an article that staff hide or an author withdraws should
 * leave quickly. The website shares its own signed-out copy.
 *
 * @package BCC\Trust\Core\REST
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\FeedUnavailable;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class ArticlesEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';
    private const MAX_LIMIT       = 20;

    public static function register(): void
    {
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/articles',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'index'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'cursor' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'limit' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => self::MAX_LIMIT,
                        'minimum'           => 1,
                        'maximum'           => self::MAX_LIMIT,
                        // Not absint: it would read -5 as 5. What isn't a
                        // number becomes 0, which index() refuses.
                        'sanitize_callback' => static fn (mixed $value): int => is_scalar($value) ? (int) $value : 0,
                    ],
                ],
            ]
        );
    }

    public function index(WP_REST_Request $request): WP_REST_Response
    {
        // The bounds in the schema don't bind once a sanitize_callback is set,
        // so they are checked here: refused, never clamped.
        $limit = $request->get_param('limit');
        $limit = $limit === null ? self::MAX_LIMIT : (int) $limit;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            return ApiResponse::error('bcc_invalid_request', 'limit must be between 1 and ' . self::MAX_LIMIT . '.', 400);
        }

        $cursor = $request->get_param('cursor');
        $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
        if ($cursor !== null && !self::isCursor($cursor)) {
            return ApiResponse::error('bcc_invalid_request', 'Unknown cursor.', 400);
        }

        try {
            $payload = Plugin::instance()->feedRankingService()->getArticles(get_current_user_id(), $cursor, $limit);
        } catch (ActivityReadFailedException) {
            return FeedUnavailable::response();
        }

        $response = ApiResponse::ok($payload);
        $response->header('Cache-Control', 'private, max-age=15');
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    /**
     * Is this a cursor bcc-core's feed read would use? It treats any other as
     * "from the start", which would serve the first page under every made-up
     * address. The accepted form is ActivityFeedService's: base64url JSON
     * `{"t":"<ISO UTC>","id":<activity id>}`.
     */
    private static function isCursor(string $cursor): bool
    {
        $json = strlen($cursor) <= 200 ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
        $data = $json === false ? null : json_decode($json, true);

        return is_array($data)
            && is_string($data['t'] ?? null)
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $data['t']) === 1
            && strtotime($data['t']) !== false
            && is_int($data['id'] ?? null)
            && $data['id'] > 0;
    }
}
