<?php

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PostReachRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * F-324: which of the posts a client reports as seen count as a view.
 *
 * Separate from `PostAnalyticsService` on purpose: that one READS for an
 * owner, this one WRITES for a viewer.
 *
 * ── A PLAIN COUNT ────────────────────────────────────────────────────
 * ⛔ Nothing about the READER is made, kept or stored here: no code, no
 * hash, no cache key, no row (owner decision, 2027-01-01). What is written
 * is one total per post, UTC day and place. So a reader who loads a post
 * again counts again; the client sends each post once per visit, and the
 * route's throttle bounds the rest. Do not add a "same reader" check: it
 * cannot be built without the thing that is forbidden.
 *
 * ── WHAT IS NOT COUNTED ──────────────────────────────────────────────
 *   - the author's own views of their own post;
 *   - a post this viewer may not see
 *     ({@see FeedItemReportVisibility::visibleRows()}): there is no such
 *     post, it is not published, it is hidden by moderation, it belongs to a
 *     community or a page that does not show it to them, or its audience
 *     leaves them out. A check that could not run counts nothing.
 *
 * A view that cannot be counted is a lost view: no method here throws, and
 * the endpoint answers the same whatever happened inside.
 *
 * ── BOTS ─────────────────────────────────────────────────────────────
 * The client reports a post when it is actually on the screen, so a crawler
 * that does not run it never registers a view. There is deliberately no
 * user-agent list here: one wrong substring would silently drop real
 * members' views, and that looks exactly like "nobody read it".
 *
 * @package BCC_Trust
 * @subpackage Services
 * @since F-324 post analytics V1 (2026-11-12)
 */
final class PostViewRecorder
{
    /** The most different posts one request may report. */
    public const MAX_POSTS = 50;

    /**
     * Is view counting switched on? Default OFF, so that a deploy never
     * starts it. Off: nothing is counted, and no feed item carries a
     * `view_count` or asks for one. What was counted before stays stored.
     */
    public static function enabled(): bool
    {
        return (bool) get_option('bcc_post_views_enabled', false);
    }

    /**
     * Count one view of each of these posts.
     *
     * A post named twice counts once, for the first place it was named with.
     *
     * @param array<string, list<int>> $views place (PostReachRepository::SOURCES) => act ids (NOT wp_posts.ID)
     * @param int $viewerId the request's user, 0 when signed out
     * @return list<int> the act ids that were counted. ⚠ For tests only: the
     *         endpoint must not tell the client, which could otherwise ask
     *         which posts exist.
     */
    public static function record(array $views, int $viewerId): array
    {
        try {
            $sourceOf = [];
            foreach ($views as $source => $actIds) {
                foreach ($actIds as $actId) {
                    $sourceOf[$actId] ??= $source;
                }
            }
            if ($sourceOf === [] || count($sourceOf) > self::MAX_POSTS) {
                return [];
            }

            $plugin     = Plugin::instance();
            $visibility = new FeedItemReportVisibility($plugin->groupsService(), $plugin->hiddenActivityRepository());

            // An author reading their own post is not reach.
            $seen = array_filter(
                $visibility->visibleRows($viewerId, array_keys($sourceOf)),
                static fn (object $row): bool => $viewerId <= 0 || (int) ($row->act_user_id ?? 0) !== $viewerId
            );
            $counted = array_intersect_key($sourceOf, $seen);

            return PostReachRepository::incrementViews(gmdate('Y-m-d'), $counted) ? array_keys($counted) : [];
        } catch (\Throwable $e) {
            // No post and no reader in the line: only that it failed.
            \BCC\Core\Log\Logger::error('[bcc-trust] post views could not be counted', ['error' => $e->getMessage()]);

            return [];
        }
    }
}
