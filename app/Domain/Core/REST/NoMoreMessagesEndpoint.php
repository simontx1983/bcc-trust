<?php

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Services\NoMoreMessagesService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\RawRestResponse;
use BCC\Trust\Core\Support\SiteRequestSignature;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The server part of the page "Do not contact me again".
 *
 *   POST /bcc/v1/no-more-messages            save a code. Only our website's
 *                                            server may call it (signed); the
 *                                            button and a mail program's one
 *                                            press both go through the website.
 *   GET  /bcc/v1/no-more-messages/list       the owner's list, behind a key
 *                                            that opens nothing else.
 *
 * Both do their own check in the handler: neither has anything to do with a
 * member being signed in.
 */
final class NoMoreMessagesEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    /** wp-config.php constant with the key for the list. */
    private const LIST_KEY_CONSTANT = 'BCC_NO_MORE_MESSAGES_LIST_KEY';
    private const LIST_KEY_HEADER   = 'x-bcc-list-key';
    /** A shorter key opens nothing. */
    private const LIST_KEY_MIN_LENGTH = 32;

    private const LIST_CACHE_CONTROL = 'no-store, private';

    public static function register(): void
    {
        $instance = new self(new NoMoreMessagesService());

        register_rest_route(self::ROUTE_NAMESPACE, '/no-more-messages', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$instance, 'save'],
            'permission_callback' => '__return_true', // signature, checked in save()
        ]);
        register_rest_route(self::ROUTE_NAMESPACE, '/no-more-messages/list', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$instance, 'list'],
            'permission_callback' => '__return_true', // key, checked in list()
        ]);
    }

    public function __construct(private readonly NoMoreMessagesService $service)
    {
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function save(WP_REST_Request $request): WP_REST_Response
    {
        if (!SiteRequestSignature::isConfigured()) {
            Logger::error('[NoMoreMessages] BCC_OAUTH_BRIDGE_SECRET not configured; nothing can be saved');
            return self::noStore(ApiResponse::error('bcc_unavailable', 'Not available.', 503));
        }
        if (!SiteRequestSignature::isValid(SiteRequestSignature::NO_MORE_MESSAGES, $request)) {
            return self::noStore(ApiResponse::error('bcc_unauthorized', 'Not allowed.', 401));
        }

        $body = json_decode($request->get_body(), true);
        $code = is_array($body) ? ($body['code'] ?? null) : null;
        if (!is_string($code) || !NoMoreMessagesService::isCode($code)) {
            return self::noStore(ApiResponse::error('bcc_invalid_request', 'Not a code.', 400));
        }
        $network = is_array($body) ? ($body['network'] ?? null) : null;
        $network = is_string($network) && preg_match('/^[0-9a-f]{64}$/D', $network) === 1 ? $network : '';

        return self::noStore(match ($this->service->save($code, $network)) {
            NoMoreMessagesService::SAVED   => ApiResponse::ok(['saved' => true]),
            NoMoreMessagesService::LIMITED => ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429),
            default                        => ApiResponse::error('bcc_unavailable', 'Not saved.', 503),
        });
    }

    /**
     * Answers exactly `{ "items": [...], "next": "" }`, without our envelope:
     * the program that reads it was given this shape.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function list(WP_REST_Request $request): WP_REST_Response
    {
        if (!self::hasListKey($request)) {
            return RawRestResponse::make('', 401, 'text/plain; charset=UTF-8', self::LIST_CACHE_CONTROL);
        }

        $after = $request->get_param('after') ?? '';
        if (!is_string($after) || preg_match('/^[0-9]{0,18}$/D', $after) !== 1) {
            return self::noStore(ApiResponse::error('bcc_invalid_request', 'Not a place in the list.', 400));
        }

        try {
            $page = $this->service->page((int) $after);
        } catch (\Throwable $e) {
            Logger::error('[NoMoreMessages] the list could not be read', ['error' => $e::class]);
            return self::noStore(ApiResponse::error('bcc_unavailable', 'The list could not be read.', 503));
        }

        return RawRestResponse::make(
            (string) wp_json_encode($page),
            200,
            'application/json; charset=UTF-8',
            self::LIST_CACHE_CONTROL
        );
    }

    /**
     * No key set on the server, or one that is too short: nobody gets in.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private static function hasListKey(WP_REST_Request $request): bool
    {
        $key = defined(self::LIST_KEY_CONSTANT) ? constant(self::LIST_KEY_CONSTANT) : null;

        return is_string($key)
            && strlen($key) >= self::LIST_KEY_MIN_LENGTH
            && hash_equals($key, (string) $request->get_header(self::LIST_KEY_HEADER));
    }

    private static function noStore(WP_REST_Response $response): WP_REST_Response
    {
        $response->header('Cache-Control', 'no-store, private');

        return $response;
    }
}
