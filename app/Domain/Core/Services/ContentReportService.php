<?php
/**
 * Content Report Service — §K1 Phase B write side.
 *
 * Owns the validate → throttle → insert → §A3 emit pipeline for
 * `POST /me/reports`. Phase C subscribers (auto-hide threshold,
 * admin-queue notifier) attach to the same `bcc_content_reported`
 * event.
 *
 * The reasons are REASON_CODES below, for the route, the queue's filter and
 * the website's picker. For those of UrgentReportReasons::STAFF_FIRST an
 * earlier report by the same member about the same thing takes the new
 * reason and is filed again; for every other reason it stays as it is.
 *
 * The "other" code requires a non-empty comment; the rest accept
 * an optional comment up to COMMENT_MAX_LENGTH.
 *
 * V1 target kinds:
 *   feed_item — peepso_activities.act_id (the canonical post identifier
 *               the FeedItem.external_id surfaces is module-specific;
 *               the act_id is what the moderator queue + threshold
 *               counter need). A comment is reported this way too, by its
 *               own act_id: hiding, undo and the reports counted against
 *               an author all go by that number.
 *
 * Self-report rejection: the endpoint resolves the target post's
 * author and rejects when reporter == author. No "report your own
 * post" path; that's a metric, not a moderation signal.
 *
 * @package BCC\Trust\Core\Services
 * @since V1 (2026-04, §K1 Phase B)
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\AnnouncementRepository;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\UrgentReportReasons;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentReportService
{
    /** Optional free-text. Capped server-side; UI mirrors. */
    public const COMMENT_MAX_LENGTH = 500;

    /** §K1 reason taxonomy — must stay in lockstep with the frontend picker. */
    public const REASON_CODES = [
        'spam',
        'harassment',
        'hate',
        'violence',
        'misinformation',
        'under_18',
        'intimate_picture',
        'child_abuse',
        'other',
    ];

    /** Reasons that REQUIRE a comment (otherwise 'other' is meaningless). */
    private const REASONS_REQUIRING_COMMENT = ['other'];

    /** V1 target kinds — currently only feed items. */
    public const KIND_FEED_ITEM    = 'feed_item';
    public const KIND_ANNOUNCEMENT = 'announcement';

    /**
     * ⚠⚠ `announcement` IS A SECOND TARGET KIND, NOT A SECOND ROUTE.
     *
     * §4.32.11 advertises `can_report` on a notice, and until now no route
     * accepted that kind and no notice field carried an id a client could send
     * — so the capability promised something it could not deliver. Measured on
     * staging: `can_report: allowed` on a published notice, `target_kind`
     * enum of `feed_item` only, and zero activity/feed/module fields on the
     * view-model.
     *
     * ⚠ The client sends the NOTICE's own id — the only id it legitimately
     * holds — and the server resolves the page, the public-readability
     * predicate and the author itself. Nothing about the author or the feed
     * activity is taken from the browser. The alternative considered and
     * rejected was exposing the feed activity id on the notice row: that would
     * widen what a public notice discloses, and it would make the
     * author/activity relationship a browser-supplied claim.
     */
    public const TARGET_KINDS = [self::KIND_FEED_ITEM, self::KIND_ANNOUNCEMENT];

    /**
     * @param FeedItemReportVisibility|null $visibility Injected by tests; in
     *        production it is built lazily from the plugin's own
     *        GroupsService + HiddenActivityRepository on the first feed_item
     *        report (no Plugin.php wiring change).
     * @param CommentService|null $comments The same, for a report on a comment.
     */
    public function __construct(
        private readonly ContentReportRepository $repo,
        private ?FeedItemReportVisibility $visibility = null,
        private ?CommentService $comments = null
    ) {
    }

    /**
     * Validate + persist a single report. Idempotent: a duplicate report
     * from the same user against the same target returns ok=true with
     * status='existing' (UNIQUE constraint catches it; no row inserted).
     *
     * @return array{
     *   ok: true,
     *   report_id: int,
     *   status: 'created'|'existing'
     * }|array{error: string, message: string}
     */
    public function fileReport(
        int $reporterUserId,
        string $targetKind,
        int $targetId,
        string $reasonCode,
        string $comment
    ): array {
        if ($reporterUserId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }

        // §M suspension-gate parity — participation writes opt out of
        // the suspension admin-bypass (Permissions::is_not_suspended
        // ($id, false)): a suspended member, admin included, cannot
        // seed the moderation queue. Mirrors PostsService /
        // CommentService's inline gates.
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($reporterUserId, false)) {
            return ['error' => 'bcc_forbidden', 'message' => 'Your account is suspended.'];
        }

        if (!in_array($targetKind, self::TARGET_KINDS, true)) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Unsupported target kind.'];
        }
        if ($targetId <= 0) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Target id is required.'];
        }
        if (!in_array($reasonCode, self::REASON_CODES, true)) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Unknown reason code.'];
        }

        $comment = trim($comment);
        if (mb_strlen($comment) > self::COMMENT_MAX_LENGTH) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf('Comment caps at %d characters.', self::COMMENT_MAX_LENGTH),
            ];
        }
        if (in_array($reasonCode, self::REASONS_REQUIRING_COMMENT, true) && $comment === '') {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Tell us what happened — a short note is required for "other".',
            ];
        }

        // Throttle — reuse the FLAG limits (same posture: 5 per 5 min).
        // Per-reporter, not per (reporter, target), so spinning up many
        // small reports against different targets still hits the gate.
        //
        // ⚠ Runs BEFORE target resolution (F-73 review L1): the resolve step
        // answers "visible / not found", so throttling only after it would
        // let a reporter probe ids for closed or secret posts for free.
        $burstKey = "content_report:{$reporterUserId}:burst";
        if (!Throttle::allow($burstKey, BCC_TRUST_RATE_LIMIT_FLAG, BCC_TRUST_RATE_WINDOW_FLAG)) {
            Logger::info('[ContentReportService] report burst seatbelt fired', [
                'user_id' => $reporterUserId,
            ]);
            return [
                'error'   => 'bcc_rate_limited',
                'message' => 'Too many reports. Wait a moment before filing another.',
            ];
        }

        // §K1 self-report rejection, dispatched per kind — the extension this
        // method's own comment asked for ("when more target kinds land …
        // extend this dispatch with their resolvers").
        //
        // ⚠⚠ THE ANNOUNCEMENT ARM ALSO DECIDES REPORTABILITY, and it must:
        // a notice is reportable exactly when it is PUBLICLY READABLE, so the
        // same resolution that finds the author is what proves the target may
        // be reported at all. Splitting those into two passes would invite a
        // later edit that authorises one and forgets the other.
        if ($targetKind === self::KIND_ANNOUNCEMENT) {
            $resolved = $this->resolveAnnouncementTarget($reporterUserId, $targetId);
            if (isset($resolved['error'])) {
                return $resolved;
            }
            $authorId = (int) $resolved['author_id'];
        } else {
            // F-73 — the feed arm now decides reportability too: a member
            // can report exactly what they can see (FeedItemReportVisibility).
            $resolved = $this->resolveFeedItemTarget($reporterUserId, $targetId);
            if (isset($resolved['error'])) {
                return $resolved;
            }
            $authorId = (int) $resolved['author_id'];
        }

        if ($authorId > 0 && $authorId === $reporterUserId) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => isset($resolved['comment']) ? "You can't report your own comment." : "You can't report your own post.",
            ];
        }

        // Idempotent insert. The UNIQUE on (reporter, target_kind, target_id)
        // catches duplicates; create() returns 0 in that case.
        $reportId = $this->repo->create(
            $reporterUserId,
            $targetKind,
            $targetId,
            $reasonCode,
            $comment
        );

        if ($reportId === 0 && UrgentReportReasons::isStaffFirst($reasonCode)) {
            $reportId = $this->repo->refile($reporterUserId, $targetKind, $targetId, $reasonCode, $comment);
            if ($reportId === null) {
                return [
                    'error'   => 'bcc_unavailable',
                    'message' => 'Could not file the report. Try again.',
                ];
            }
        }

        if ($reportId === 0) {
            // Two paths land here:
            //   - duplicate (UNIQUE blocked the insert)
            //   - genuine wpdb error (insert returned false for other reasons)
            // Distinguish via the exists check — if the row is present, the
            // user already reported this target; treat as ok=true / existing.
            if ($this->repo->exists($reporterUserId, $targetKind, $targetId)) {
                return [
                    'ok'        => true,
                    'report_id' => 0,
                    'status'    => 'existing',
                ];
            }

            return [
                'error'   => 'bcc_unavailable',
                'message' => 'Could not file the report. Try again.',
            ];
        }

        // §A3 event bus — Phase C's auto-hide threshold + admin-queue
        // notifier subscribe here. Subscribers run async via WP-cron
        // queue per the §A3 contract; the originating request returns
        // immediately.
        do_action('bcc_content_reported', $reporterUserId, $targetKind, $targetId, $reportId, $reasonCode);

        // The number only: who reported what, and why, stands in the queue.
        Logger::info('[ContentReportService] report filed', ['report_id' => $reportId]);

        return [
            'ok'        => true,
            'report_id' => $reportId,
            'status'    => 'created',
        ];
    }

    /**
     * Resolve a feed_item report target: is it reportable BY THIS
     * REPORTER, and whose is it.
     *
     * ⚠ REPORTABILITY IS VISIBILITY (F-73): an activity is reportable
     * exactly when the reporter can see it in a feed —
     * {@see FeedItemReportVisibility::canSee()}. A missing id, an
     * unpublished or moderation-hidden post, and a closed/secret group post
     * the reporter cannot see ALL answer the same `bcc_not_found` "Not
     * found." envelope, so a refusal never confirms that a post exists.
     * (Before, any act_id was accepted — a missing one with author 0.)
     *
     * A comment is no feed item, so canSee() refuses it, and must: other
     * routes rely on that. Its own rule is the thread's
     * ({@see CommentService::reportableAuthorId()}).
     *
     * @return array{author_id: int, comment?: true}|array{error: string, message: string}
     */
    private function resolveFeedItemTarget(int $reporterUserId, int $actId): array
    {
        $row = $actId > 0 ? PeepSoActivityRepository::getById($actId) : null;
        if ($row !== null && $this->visibility()->canSee($reporterUserId, $row)) {
            return ['author_id' => (int) ($row->act_user_id ?? 0)];
        }
        $commentAuthor = $row !== null ? $this->comments()->reportableAuthorId($actId, $reporterUserId) : null;

        return $commentAuthor !== null
            ? ['author_id' => $commentAuthor, 'comment' => true]
            : ['error' => 'bcc_not_found', 'message' => 'Not found.'];
    }

    private function comments(): CommentService
    {
        return $this->comments ??= \BCC\Trust\Core\Plugin::instance()->commentService();
    }

    private function visibility(): FeedItemReportVisibility
    {
        return $this->visibility ??= new FeedItemReportVisibility(
            \BCC\Trust\Core\Plugin::instance()->groupsService(),
            \BCC\Trust\Core\Plugin::instance()->hiddenActivityRepository()
        );
    }

    /**
     * Resolve an announcement report target: is it reportable, and whose is it.
     *
     * ⚠⚠ REPORTABILITY IS PUBLIC READABILITY, and it is decided by
     * {@see AnnouncementRepository::findPublic()} — the same predicate the
     * detail route uses — NOT by `post_status`. A `publish` row missing its
     * publication-authorization marker reads as `published` on the owner list
     * yet is not publicly readable, and it must not be reportable either.
     *
     * ⚠ ARCHIVED NOTICES REMAIN REPORTABLE. §4.32.6 keeps an archived notice
     * at its canonical permalink precisely so it stays challengeable, and
     * `findPublic()` deliberately does not filter archival. A reporting path
     * that dropped archived rows would remove the challenge exactly when the
     * operator had closed the discussion — the opposite of the intent.
     *
     * ⚠ The PAGE is resolved from `post_parent`, server-side. The client never
     * sends a page id, an author id or an activity id, so no
     * author/activity relationship is taken on the browser's word.
     *
     * ⚠ "Not reportable" answers `bcc_not_found` for a missing row, a draft, a
     * scheduled row, a blocked row and an unauthorised `publish` row
     * IDENTICALLY — the same non-disclosure the detail route gives. A distinct
     * error for "exists but you may not report it" would confirm a draft's
     * existence to anyone who guessed its id.
     *
     * ⚠ A read failure is `bcc_unavailable`, never "not found": failing closed
     * on an unreadable database must not look like a row that does not exist.
     *
     * ⚠ SECRET PAGES: a notice on a page the REPORTER may not see
     * ({@see PageAccess}: its author, then admins, then members and invitees)
     * is the same "Not found." as an id that does not exist, as on the detail
     * route and the comment routes. Without it, sequential ids told a member
     * that a secret page's notice exists, and filed reports about content
     * they cannot read. It is decided BEFORE the readability read, because a
     * missing id never reaches that read either: a failing database must not
     * answer 503 for a hidden notice where a missing one gets 404. The
     * reporter is the only extra input, and it is the authenticated caller,
     * not anything the request names.
     *
     * @return array{author_id: int}|array{error: string, message: string}
     */
    private function resolveAnnouncementTarget(int $reporterUserId, int $announcementId): array
    {
        $post = get_post($announcementId);
        if (!$post instanceof \WP_Post
            || $post->post_type !== AnnouncementPostType::POST_TYPE
            || !PageAccess::viewerMaySeeId((int) $post->post_parent, $reporterUserId)
        ) {
            return ['error' => 'bcc_not_found', 'message' => 'Not found.'];
        }

        try {
            $row = (new AnnouncementRepository())->findPublic(
                (int) $post->post_parent,
                $announcementId
            );
        } catch (RepositoryException) {
            return ['error' => 'bcc_unavailable', 'message' => 'Could not file the report. Try again.'];
        }

        if ($row === null) {
            return ['error' => 'bcc_not_found', 'message' => 'Not found.'];
        }

        return ['author_id' => (int) $post->post_author];
    }}
