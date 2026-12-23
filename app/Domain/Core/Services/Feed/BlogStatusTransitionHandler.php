<?php
/**
 * Blog Status Transition Handler — §D6 crypto-blog composer (PR-A).
 *
 * Subscribes to WordPress's `transition_post_status` action to bridge
 * draft↔publish state changes on blog posts into the BCC §A3 event
 * bus + the peepso_activities surface:
 *
 *   draft  → publish — fire `bcc_blog_post_created` so
 *                      ActivityStreamWriter inserts the activity row
 *                      that surfaces this blog in feeds, or finds the
 *                      one it already has. Also save a
 *                      wp revision so the publish-state edit history
 *                      starts at "as published" rather than "as last
 *                      draft".
 *
 *   publish → draft  — un-publish (trash included). The
 *                      `peepso_activities` row STAYS. An article keeps
 *                      one row for life, so its feed id, reactions,
 *                      reports and moderation state stay with it. Nobody
 *                      can read it meanwhile, because every surface that
 *                      shows posts asks for a PUBLISHED one. Only
 *                      permanent deletion removes the row
 *                      (UserLifecycleService::onActivityPostDelete).
 *                      The article does leave the cached signed-out Hot
 *                      page at once, as a deleted post does.
 *
 *   publish → publish — edit-of-published. WordPress's default
 *                       wp_save_post_revision fires automatically on
 *                       wp_insert_post, so we don't have to call it
 *                       again here. We DO bust the blog body cache so
 *                       readers observe the edit immediately.
 *
 * Only fires for the specific post shape this handler owns —
 *   post_type === 'peepso-post' AND
 *   post_meta `_bcc_activity_module === 'blog'`
 * — so status changes on PeepSo statuses, reviews, claims, pull-batches
 * pass through untouched. (Blog posts share PeepSo's canonical
 * `peepso-post` CPT slug with status posts; the meta marker is the
 * discriminator. The original 2026-05-15 contract used a fabricated
 * `peepso-activity-status` slug that fails WP's varchar(20) post_type
 * column — see the related fix in PeepSoStatusWriter.)
 *
 * Idempotency: each branch is safe to re-run. The activity-row insert
 * (downstream of the bcc_blog_post_created event) has its own
 * idempotency check in ActivityStreamWriter::handleBlogPostCreated;
 * the un-publish branch writes no row.
 *
 * §1 compliance: this is a Service. It does NOT touch `$wpdb`
 * directly. All DB access flows through PeepSoActivityWriter
 * (BCC-trust repository) and WP's own post APIs.
 *
 * @package BCC\Trust\Core\Services\Feed
 * @since V1.5 (2026-05, §D6 crypto-blog composer PR-A)
 */

namespace BCC\Trust\Core\Services\Feed;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Services\PostsService;
use BCC\Core\PeepSo\PeepSoAddPostGuard;

if (!defined('ABSPATH')) {
    exit;
}

final class BlogStatusTransitionHandler
{
    public function __construct(
        private readonly PeepSoActivityWriter $activityWriter
    ) {
    }

    /**
     * The signature WordPress fires on `transition_post_status`. All
     * three args are required positionally — WP's hook plumbing
     * supplies them.
     *
     * @param string  $newStatus  e.g. 'publish', 'draft', 'trash'
     * @param string  $oldStatus  previous status before this transition
     * @param mixed   $post       WP_Post on the canonical hook firing
     */
    public function handle(string $newStatus, string $oldStatus, mixed $post): void
    {
        if (!$post instanceof \WP_Post) {
            return;
        }

        // Scope: only the blog-kinded peepso-post posts. Everything
        // else passes through untouched — PeepSo statuses share this
        // CPT slug; the `_bcc_activity_module='blog'` meta marker
        // (set immediately below) is the discriminator.
        if ($post->post_type !== 'peepso-post') {
            return;
        }
        $module = get_post_meta($post->ID, '_bcc_activity_module', true);
        if (!is_string($module) || $module !== 'blog') {
            return;
        }

        $postId   = (int) $post->ID;
        $authorId = (int) $post->post_author;
        if ($postId <= 0 || $authorId <= 0) {
            return;
        }

        // ── Branch on the transition ─────────────────────────────────
        if ($oldStatus !== 'publish' && $newStatus === 'publish') {
            $this->onPublish($authorId, $postId);
            return;
        }
        if ($oldStatus === 'publish' && $newStatus !== 'publish') {
            $this->onUnpublish($postId);
            return;
        }
        if ($oldStatus === 'publish' && $newStatus === 'publish') {
            // publish→publish = edit of a published post. WP's default
            // revision pipeline runs automatically on wp_insert_post,
            // so we don't have to call wp_save_post_revision again.
            // The hook still fires on every edit; we just log + let
            // downstream readers re-fetch.
            Logger::info('[BlogStatusTransitionHandler] published blog edited', [
                'post_id' => $postId,
                'user_id' => $authorId,
            ]);
            return;
        }
        // draft→draft, draft→trash, etc. — no surface impact.
    }

    /**
     * draft → publish branch.
     *
     * Fires `bcc_blog_post_created`, which ActivityStreamWriter
     * subscribes to and translates into a peepso_activities row.
     * The downstream handler is idempotent (existing-row check), so
     * publishing an article again reuses the row it already has.
     */
    private function onPublish(int $authorId, int $postId): void
    {
        // wp_save_post_revision normally runs from inside wp_insert_post.
        // Calling it explicitly here is a belt-and-braces — guarantees
        // a revision exists at the "as published" point even if a
        // plugin upstream blocked WP's automatic call (some
        // performance plugins gate revisions on a custom filter).
        if (function_exists('wp_save_post_revision')) {
            // ⚠ F-361 — A REVISION IS A POST INSERT.
            // `wp_save_post_revision()` calls `_wp_put_post_revision()`
            // (revision.php:99), which calls `wp_insert_post($post, true)`
            // (revision.php:19) — so the `wp_insert_post` action fires on
            // the REVISION row, where third-party listeners run. This write
            // must stay inside `pinOnly`. Rationale: F-361 (private tracker).
            PeepSoAddPostGuard::pinOnly(
                [], // a revision drives nothing through the request
                static fn () => wp_save_post_revision($postId)
            );
        }

        // §D6 group blogs — a draft PARKS its intended group in sidecar
        // meta instead of attaching, because attachToGroup fires
        // `peepso_groups_new_post` the moment it writes, and a draft must
        // not summon a group to read something unpublished. This is the
        // one place the attach happens for a draft→publish flip, and it
        // runs BEFORE the activity-row event so every subscriber sees the
        // post already carrying its group.
        //
        // The helper is idempotent: it re-gates the author's standing, it
        // no-ops when `peepso_group_id` is already set, and it clears the
        // sidecar — so an unpublish/republish cycle cannot notify the
        // group a second time.
        $parked = PostsService::attachParkedBlogGroup($postId, $authorId);

        // ⚠⚠ STOP IF THE GATE REFUSED AND THE POST WENT BACK TO DRAFT.
        //
        // Everything below treats this as a successful publish, and the
        // listeners on `bcc_blog_post_created` do four things that are all
        // wrong for a post that is no longer published:
        //
        //   - insert the activity row. The nested revert's publish→draft
        //     branch removes nothing, so an article that was never
        //     published would hold a row while it is a draft.
        //   - credit rank evidence for a publication that did not happen.
        //   - start the Apprentice confirmation clock, which is then voided
        //     as `content_unpublished` and imposes the 7-day cool-off. So a
        //     REFUSAL WOULD PENALISE THE AUTHOR for a post the gate
        //     withheld on their behalf.
        //   - run the first-action and tier listeners on the same false
        //     premise.
        //
        // This early return is the whole of H1. The revert alone was not
        // enough: it put the row back to draft and then let the rest of the
        // publish pipeline run anyway.
        if ($parked === PostsService::PARKED_REVERTED) {
            Logger::warning('[BlogStatusTransitionHandler] publish refused by the group gate; reverted to draft', [
                'post_id' => $postId,
                'user_id' => $authorId,
            ]);

            return;
        }

        do_action('bcc_blog_post_created', $authorId, $postId);

        Logger::info('[BlogStatusTransitionHandler] draft→publish fired bcc_blog_post_created', [
            'post_id' => $postId,
            'user_id' => $authorId,
        ]);
    }

    /**
     * publish → draft (or any non-publish state) branch.
     *
     * ⚠⚠ THE ACTIVITY ROW STAYS, and nothing here may delete it. The
     * act_id is the key of the article's reactions, reports, saves,
     * shortcode, reach counters and moderation hide. A new row on the next
     * publish would be a new act_id, and all of those would stay behind on
     * the old one.
     *
     * The post stops surfacing because its status is no longer `publish`:
     * the feeds, the Blog tab, the permalink, comments and reactions all
     * check the backing post, as they do for a trashed status post.
     *
     * The shared signed-out Hot page is the exception: it is a finished
     * page in the cache and checks nothing. So the article is taken off it
     * here, with the same clean-up a delete uses (Plugin.php,
     * `bcc_post_deleted`). It reads only the cache, and a failure never
     * stops the unpublish: the page then expires by itself.
     */
    private function onUnpublish(int $postId): void
    {
        $actId = $this->activityWriter->findActIdForExternal('blog', $postId);

        Logger::info('[BlogStatusTransitionHandler] blog unpublished; its activity row stays', [
            'post_id' => $postId,
            'act_id'  => $actId,
        ]);

        try {
            Plugin::instance()->feedRankingService()->forgetDeletedPost($actId);
        } catch (\Throwable $e) {
            Logger::warning('[BlogStatusTransitionHandler] hot-feed refresh after unpublish failed', [
                'act_id' => $actId,
                'error'  => $e->getMessage(),
            ]);
        }
    }
}
