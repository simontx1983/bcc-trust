<?php
/**
 * MeBadgesEndpoint — coalesced per-viewer badge payload.
 *
 *   GET /wp-json/bcc/v1/me/badges?open_threads=12,47
 *
 * One endpoint replaces three previously-uncached polling endpoints
 * (/me/messages/unread-count + /me/notifications/unread-count +
 * /me/conversations/{id}/messages polled every 5s). The frontend's
 * `useBadges` hook drives both header badges AND tells open
 * conversation views when their thread has moved forward, so the
 * conversation-detail query only fires when `latest_message_id`
 * advances.
 *
 * Cache posture:
 *   - Cache-Control: private, max-age=10 (per-viewer browser-side
 *     dedupe; safe because the payload is user-specific)
 *   - Server-side: BadgesService caches the composed payload for 30s
 *     via the §5 generation-counter pattern, invalidated on bell-row
 *     creation, mark-read, DM send, and DM view.
 *
 * The answer also carries the viewer's pending celebration, the same object
 * as GET /me/celebrations/pending, so the website needs no second poll. It is
 * read on every request, outside the cached counts, and an answer that holds
 * one is `no-store`: once a celebration is consumed, no cache can hand it out
 * again.
 *
 * And `me` (ViewerCardService): the viewer's own picture, name, handle, tier
 * and rank, so the header and the side menu need no profile read. It too is
 * built on every request, so a new picture or name is in the next answer;
 * null when it could not be built, and the counts are answered either way.
 *
 * Auth: required. Anonymous → 401 envelope.
 *
 * @package BCC\Trust\Core\REST
 * @since v2 (2026-05, polling-coalesce)
 */

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\BadgesService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\CelebrationStash;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class MeBadgesEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';
    private const ROUTE_PATH      = '/me/badges';

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            self::ROUTE_PATH,
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'get'],
                'permission_callback' => '__return_true',
                'args' => [
                    'open_threads' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );
    }

    public function get(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = (int) get_current_user_id();
        if ($viewerId <= 0) {
            $resp = ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
            $resp->header('Cache-Control', 'private, no-store');
            return $resp;
        }

        $openThreads = self::parseOpenThreads((string) ($request->get_param('open_threads') ?? ''));

        try {
            $payload = Plugin::instance()->badgesService()->getBadges($viewerId, $openThreads);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            // F-296: the unread count's block read failed. Never show a
            // count that includes rows a block hides; nothing was cached.
            $resp = ApiResponse::error('bcc_unavailable', 'Badges are temporarily unavailable.', 503);
            $resp->header('Cache-Control', 'private, no-store');
            return $resp;
        }

        $payload['celebration'] = self::pendingCelebration($viewerId);
        $payload['me']          = self::me($viewerId);

        $resp = ApiResponse::ok($payload);
        // Browser-side dedupe so a tab that fires two badge requests
        // within 10s (e.g. visibility change + interval tick) gets one
        // network hit. The server-side 30s cache catches the rest.
        $resp->header('Cache-Control', 'private, max-age=10');
        // Per-viewer body: key the stored copy on the credential too.
        $resp->header('Vary', 'Authorization, Cookie');
        if ($payload['celebration'] !== null) {
            // Shown once, so an answer holding one is never kept.
            $resp->header('Cache-Control', 'private, no-store');
        }
        return $resp;
    }

    /**
     * The pending celebration, or null when there is none or it could not be
     * read. It stays stashed until it is consumed, so the next poll asks
     * again; the counts are answered either way.
     *
     * @return array{id: string, kind: string, label: string, icon: string}|null
     */
    private static function pendingCelebration(int $viewerId): ?array
    {
        try {
            return CelebrationStash::peek($viewerId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[MeBadgesEndpoint] pending celebration unreadable; badges answered without it', [
                'error_class' => get_class($e),
            ]);

            return null;
        }
    }

    /**
     * @return array{user_id: int, handle: string, display_name: string, avatar_url: string, reputation_tier: string|null, reputation_tier_label: string|null, rank_label: string|null}|null
     */
    private static function me(int $viewerId): ?array
    {
        try {
            return Plugin::instance()->viewerCardService()->forPoll($viewerId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[MeBadgesEndpoint] viewer card unreadable; badges answered without it', [
                'error_class' => get_class($e),
            ]);

            return null;
        }
    }

    /**
     * Parse the `open_threads` query param into a bounded list of ints.
     * Format: comma-separated decimal integers; non-numeric tokens are
     * dropped silently. Server-side cap enforced by BadgesService.
     *
     * @return list<int>
     */
    private static function parseOpenThreads(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        $tokens = explode(',', $raw);
        $out = [];
        foreach ($tokens as $tok) {
            $tok = trim($tok);
            if ($tok === '' || !ctype_digit($tok)) {
                continue;
            }
            $i = (int) $tok;
            if ($i > 0) {
                $out[] = $i;
            }
            if (count($out) >= BadgesService::OPEN_THREADS_MAX) {
                break;
            }
        }
        return $out;
    }
}
