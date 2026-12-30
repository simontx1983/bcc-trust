<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Announcements\AnnouncementCapabilityResolver as Caps;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Core\Announcements\AnnouncementPublicationGuard as PublicationGuard;
use BCC\Trust\Core\Announcements\AnnouncementTransition as Verb;
use BCC\Trust\Core\Announcements\AnnouncementVisibility as Vis;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\AnnouncementRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority as Authority;
use BCC\Core\PeepSo\PeepSoAddPostGuard;

/**
 * A3 — the announcement write layer.
 *
 * ── THE ORDER IS THE GUARANTEE ──────────────────────────────────────────────
 * announcements-crud-transition.md §4 fixes it, and every method here follows
 * it without exception:
 *
 *   feature switch -> schema validation -> operator authority -> transition
 *                                                            -> marker write
 *                                                            -> read-back
 *                                                            -> response
 *
 * The switch is checked by the ROUTE, before this service is reached, for the
 * same reason the reads do it there: a withdrawn surface must not resolve a
 * claim and must not write. This service additionally refuses to act on a
 * non-operator decision, so the guarantee does not rest on the route alone.
 *
 * ── ⚠⚠ WHAT MAKES A ROW PUBLIC, AND WHY FAILURE CANNOT LEAK ────────────────
 * §4.32.1 needs THREE predicates true at once: post_status='publish',
 * post_date_gmt <= now, and a publication marker that is present, non-empty,
 * dated at-or-before now, and whose user id numerically matches post_author.
 *
 * That conjunction is why every failure path here is closed by construction
 * rather than by care:
 *
 *   - transition succeeds, marker write fails  -> predicate 3 FAILS -> private
 *   - marker written, transition fails         -> predicate 1 FAILS -> private
 *   - both succeed, read-back disagrees        -> refuse, report 503
 *
 * There is no ordering of those two writes that can produce a publicly visible
 * row without a valid marker, because the marker IS one of the predicates. The
 * service still attempts a rollback on partial failure — leaving a publish row
 * that is private only by predicate 3 is correct but confusing — and then
 * ASSERTS non-visibility through the repository's own public finder before
 * returning, so the claim is measured rather than reasoned.
 *
 * ── WHAT THIS SERVICE DELIBERATELY DOES NOT DO ──────────────────────────────
 * No engagement, no scoring, no automatic report-based hiding. It emits no
 * activity row, writes no rank or score table, and never calls AutoHideService.
 * AnnouncementWriteGuaranteesTest pins all three by inventory, because the
 * cheapest way to break the no-engagement guarantee is to add a write here that
 * looks like bookkeeping.
 */
final class AnnouncementWriteService
{
    /** Bounded so a single request's writes stay predictable (§4.32.4 shape). */
    public const MAX_TITLE_LEN   = 200;
    public const MAX_BODY_LEN    = 20000;

    /**
     * §4.32.3 — "`summary` is **required and first-class**, stored in
     * `post_excerpt`, plain text, 1–300 chars. It is **never inferred from the
     * body**."
     */
    public const MAX_SUMMARY_LEN = 300;

    /** Refusal codes. The house validation code is bcc_invalid_request. */
    public const ERR_INVALID     = 'bcc_invalid_request';
    public const ERR_FORBIDDEN   = 'bcc_forbidden';
    public const ERR_NOT_FOUND   = 'bcc_not_found';
    public const ERR_CONFLICT    = 'bcc_conflict';
    public const ERR_UNAVAILABLE = 'bcc_unavailable';

    /**
     * F-307 B2 — an administrator took the notice down. 409 like the archived
     * refusal (a state conflict, not a permission failure: the operator owns
     * the row). edit() and pin(true) refuse it BEFORE any write; the matching
     * capability reason is Caps::REASON_MODERATION_HIDDEN.
     */
    public const ERR_MODERATION_HIDDEN = 'bcc_announcement_moderation_hidden';

    /**
     * F-147: audit action for an archive of a row the actor did not author —
     * the page's CURRENT operator archiving a predecessor's notice, or a site
     * administrator archiving any notice.
     */
    public const AUDIT_ARCHIVED_NOT_AUTHOR = 'announcement_archived_not_author';

    /**
     * §4.32.9 defines `summary_required` as a 400 client error, while the
     * route's own documented error line for this case is `bcc_invalid_request`.
     * Both are satisfied rather than one being chosen: the envelope code stays
     * the house `bcc_invalid_request` that every other 400 on these routes
     * uses, and this value rides along as `reason_code`, which
     * `AnnouncementWriteEndpoint::render()` already forwards for ANY error that
     * carries a reason — not only for a 403.
     */
    public const REASON_SUMMARY_REQUIRED = 'summary_required';

    private AnnouncementRepository $repo;

    public function __construct(?AnnouncementRepository $repo = null)
    {
        $this->repo = $repo ?? new AnnouncementRepository();
    }

    /**
     * Create an announcement under one of the three verbs.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision the authority decision array, passed
     *        in rather than resolved here — the discipline the capability
     *        resolver and the repository already follow. ⚠ §4.32.2 forbids
     *        current_user_can, page authorship, mirror claim rows, PeepSo
     *        membership and read models as ownership signals; taking the
     *        decision makes reaching for one of them by accident impossible.
     * @param array<string,mixed> $input title, body, at
     *
     * @return array<string,mixed>
     */
    public function create(
        int $pageId,
        array $decision,
        int $actorId,
        string $verb,
        array $input,
        ?string $nowUtc = null
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        if (!$this->isOperator($decision)) {
            return self::deny();
        }
        if (!Verb::isVerb($verb)) {
            return self::fail(
                self::ERR_INVALID,
                'status must be one of: ' . implode(', ', Verb::verbs()) . '.',
                400
            );
        }

        $title = self::plainText((string) ($input['title'] ?? ''), self::MAX_TITLE_LEN);
        if ($title === null) {
            return self::fail(
                self::ERR_INVALID,
                'title is required and must be at most ' . self::MAX_TITLE_LEN . ' characters.',
                400
            );
        }
        $body = self::text((string) ($input['body'] ?? ''), self::MAX_BODY_LEN, true);
        if ($body === null) {
            return self::fail(
                self::ERR_INVALID,
                'body must be at most ' . self::MAX_BODY_LEN . ' characters.',
                400
            );
        }

        // ⚠⚠ SUMMARY IS REQUIRED ON CREATE, and the two failure modes are
        // reported DIFFERENTLY because they are different mistakes:
        //   - absent/blank -> `reason_code: summary_required` (§4.32.9), since
        //     §4.32.3 makes the summary an authored field that is "never
        //     inferred from the body"; a blank one would render an empty
        //     one-liner on every list, rotator and feed card.
        //   - present but oversized -> the ordinary length 400, like title.
        // `self::plainText()` collapses both to null, so the blank case is tested
        // FIRST on the raw input.
        $summaryRaw = trim((string) ($input['summary'] ?? ''));
        if ($summaryRaw === '') {
            return self::fail(
                self::ERR_INVALID,
                'summary is required and must be at most ' . self::MAX_SUMMARY_LEN . ' characters.',
                400,
                self::REASON_SUMMARY_REQUIRED
            );
        }
        $summary = self::plainText($summaryRaw, self::MAX_SUMMARY_LEN);
        if ($summary === null) {
            return self::fail(
                self::ERR_INVALID,
                'summary must be at most ' . self::MAX_SUMMARY_LEN . ' characters.',
                400
            );
        }

        // ⚠ §4.32.13: `publish_at` is sent ONLY with `schedule`. Sending it
        // otherwise is 400, not silently ignored — ignoring it would accept a
        // request whose intent the server did not honour, and the caller would
        // have no way to tell that their chosen instant was discarded.
        if (!Verb::requiresInstant($verb) && trim((string) ($input['publish_at'] ?? '')) !== '') {
            return self::fail(
                self::ERR_INVALID,
                'publish_at is only accepted with status=schedule.',
                400
            );
        }

        $date = $now;
        if (Verb::requiresInstant($verb)) {
            $at = Verb::normalizeInstant((string) ($input['publish_at'] ?? ''), $now);
            if ($at === null) {
                return self::fail(
                    self::ERR_INVALID,
                    'publish_at must be a strictly future UTC instant formatted Y-m-d H:i:s.',
                    400
                );
            }
            $date = $at;
        }

        // ── transition ──────────────────────────────────────────────────────
        // ⚠ post_author is the ACTOR, because predicate 3 compares the marker's
        // user id against post_author numerically. Any other author makes the
        // row permanently unpublishable.
        // ⚠ post_password is never set: §4.32.1 records that
        // post_password_required() short-circuits to edit_post BEFORE
        // check_read_permission(), so a password is a REST bypass surface.
        // F-151: wp_slash() because wp_insert_post() unslashes its input (a
        // literal backslash in Markdown or a title was silently lost). All
        // three texts arrive here in the form PlainTextFields stores, which
        // core's kses leaves as it is; for withPlainTextColumns() see there.
        // ⚠ F-361 — pinned INSIDE withPlainTextColumns(), so that helper's
        // filter juggling still spans the write and the pin covers only the
        // write itself. Safe in either order: it reads no request input.
        // This write reaches the `wp_insert_post` action, where third-party
        // listeners run, so it must stay inside `pinOnly`. Rationale: F-361 (private tracker).
        $postId = self::withPlainTextColumns(static fn () => PeepSoAddPostGuard::pinOnly([], static fn () => wp_insert_post(wp_slash([
            'post_type'     => AnnouncementPostType::POST_TYPE,
            'post_status'   => Verb::statusFor($verb),
            'post_title'    => $title,
            // §4.32.3 — the summary's storage is `post_excerpt`, which is where
            // `AnnouncementViewService` already reads it from. Nothing new is
            // invented here; the read side has projected this field since A2.3b
            // and has had nothing to project.
            'post_excerpt'  => $summary,
            'post_content'  => $body,
            'post_author'   => $actorId,
            'post_date_gmt' => $date,
            'post_date'     => $date,
            'post_parent'   => $pageId,
            'post_password' => '',
        ]), true)));

        if (is_wp_error($postId) || !is_int($postId) || $postId <= 0) {
            return self::fail(self::ERR_UNAVAILABLE, 'The announcement could not be stored.', 503);
        }

        // ⚠ `comments_enabled` is written ONLY when the operator supplied it.
        // Absence must stay absence: `AnnouncementViewService::commentsEnabled()`
        // and `AnnouncementCommentRepository::commentsEnabled()` both read an
        // ABSENT key as ENABLED, because §4.32.7 makes discussion the default.
        // Writing a default '1' here would work, but it would also mean every
        // row carried a stored preference nobody expressed — and a later change
        // to the default would then not reach any existing announcement.
        if (array_key_exists('comments_enabled', $input)) {
            $this->storeCommentsEnabled($postId, (bool) $input['comments_enabled']);
        }

        return $this->finishPublicationWrite($pageId, $postId, $decision, $actorId, $verb, $now);
    }

    /**
     * Edit title and body, and optionally re-schedule.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function edit(
        int $pageId,
        int $announcementId,
        array $decision,
        array $input,
        ?string $nowUtc = null
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        if (!$this->isOperator($decision)) {
            return self::deny();
        }

        $row = $this->ownRowOrNull($pageId, $decision, $announcementId);
        if ($row === null) {
            return self::fail(self::ERR_NOT_FOUND, 'Not found.', 404);
        }
        if (self::isArchived($announcementId)) {
            return self::fail(self::ERR_CONFLICT, 'An archived announcement cannot be edited.', 409);
        }
        if (AnnouncementModerationService::isTakenDown($announcementId)) {
            return self::fail(self::ERR_MODERATION_HIDDEN, 'This announcement was taken down by a moderator and cannot be edited.', 409);
        }

        $update = ['ID' => $announcementId];

        if (array_key_exists('title', $input)) {
            $title = self::plainText((string) $input['title'], self::MAX_TITLE_LEN);
            if ($title === null) {
                return self::fail(
                    self::ERR_INVALID,
                    'title must be non-empty and at most ' . self::MAX_TITLE_LEN . ' characters.',
                    400
                );
            }
            $update['post_title'] = $title;
        }
        if (array_key_exists('body', $input)) {
            $body = self::text((string) $input['body'], self::MAX_BODY_LEN, true);
            if ($body === null) {
                return self::fail(
                    self::ERR_INVALID,
                    'body must be at most ' . self::MAX_BODY_LEN . ' characters.',
                    400
                );
            }
            $update['post_content'] = $body;
        }
        // ⚠ §4.32.8 says an edit "updates hydrated `title`/`summary`/`body` in
        // place", so the summary IS editable. ⚠⚠ But §4.32.4's PATCH field table
        // lists only `title`, `body` and `publish_at` — it does not mention
        // `summary`. The normative sentence and the enumeration disagree; this
        // implements the normative sentence (an operator who must author a
        // summary at create and could never correct a typo in it would be stuck)
        // and the omission is reported as a contract item rather than resolved
        // here by guesswork.
        if (array_key_exists('summary', $input)) {
            $summaryRaw = trim((string) $input['summary']);
            if ($summaryRaw === '') {
                // Omitting the field means "leave alone"; SENDING it blank is an
                // attempt to clear a required field, which is a different thing.
                return self::fail(
                    self::ERR_INVALID,
                    'summary cannot be cleared; omit the field to leave it unchanged.',
                    400,
                    self::REASON_SUMMARY_REQUIRED
                );
            }
            $summary = self::plainText($summaryRaw, self::MAX_SUMMARY_LEN);
            if ($summary === null) {
                return self::fail(
                    self::ERR_INVALID,
                    'summary must be at most ' . self::MAX_SUMMARY_LEN . ' characters.',
                    400
                );
            }
            $update['post_excerpt'] = $summary;
        }
        if (array_key_exists('publish_at', $input)) {
            // Re-scheduling only means anything while the row is still pending.
            if ((string) ($row->post_status ?? '') !== Verb::STATUS_FUTURE) {
                return self::fail(self::ERR_CONFLICT, 'Only a scheduled announcement can be re-scheduled.', 409);
            }
            $at = Verb::normalizeInstant((string) $input['publish_at'], $now);
            if ($at === null) {
                return self::fail(
                    self::ERR_INVALID,
                    'publish_at must be a strictly future UTC instant formatted Y-m-d H:i:s.',
                    400
                );
            }
            $update['post_date_gmt'] = $at;
            $update['post_date']     = $at;
        }

        if (count($update) === 1) {
            // ⚠ `comments_enabled` counts as a change even though it is not a
            // post column: an operator closing a discussion and changing nothing
            // else is a real edit, and refusing it as "nothing to change" would
            // be a false 400.
            if (!array_key_exists('comments_enabled', $input)) {
                return self::fail(
                    self::ERR_INVALID,
                    'Nothing to change: supply title, summary, body, publish_at or comments_enabled.',
                    400
                );
            }
        }

        // ⚠ Written OUTSIDE $update because it is post META, not a post column,
        // and BEFORE the wp_update_post() read-back so the response reflects it.
        // ⚠ This is deliberately allowed on ANY editable row, including a
        // draft or a scheduled one: closing comments ahead of publication is a
        // legitimate operator choice, and the capability gate already refuses
        // commenting on anything not yet public.
        if (array_key_exists('comments_enabled', $input)) {
            $this->storeCommentsEnabled($announcementId, (bool) $input['comments_enabled']);
        }

        // F-151: same slashing / plain-text-column handling as create().
        // F-361 — pinned, same reasoning as create().
        $res = self::withPlainTextColumns(
            static fn () => PeepSoAddPostGuard::pinOnly(
                [],
                static fn () => wp_update_post(wp_slash($update), true)
            )
        );
        if (is_wp_error($res)) {
            return self::fail(self::ERR_UNAVAILABLE, 'The announcement could not be updated.', 503);
        }

        return $this->readBackOrFail($pageId, $announcementId, $decision);
    }

    /**
     * Promote an existing draft to published.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     * @return array<string,mixed>
     */
    public function publish(
        int $pageId,
        int $announcementId,
        array $decision,
        int $actorId,
        ?string $nowUtc = null
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        if (!$this->isOperator($decision)) {
            return self::deny();
        }
        $row = $this->ownRowOrNull($pageId, $decision, $announcementId);
        if ($row === null) {
            return self::fail(self::ERR_NOT_FOUND, 'Not found.', 404);
        }
        if (self::isArchived($announcementId)) {
            return self::fail(self::ERR_CONFLICT, 'An archived announcement cannot be published.', 409);
        }
        if ((string) ($row->post_status ?? '') === Verb::STATUS_PUBLIC) {
            return self::fail(self::ERR_CONFLICT, 'Already published.', 409);
        }

        // F-361 — pinned. This is the operator's publish request.
        $res = PeepSoAddPostGuard::pinOnly(
            [],
            static fn () => wp_update_post([
                'ID'            => $announcementId,
                'post_status'   => Verb::STATUS_PUBLIC,
                'post_date_gmt' => $now,
                'post_date'     => $now,
            ], true)
        );
        if (is_wp_error($res)) {
            return self::fail(self::ERR_UNAVAILABLE, 'The announcement could not be published.', 503);
        }

        // ⚠⚠ THE PERMITTED RECOVERY PATH. If reconciler arm C blocked this row
        // because authority had lapsed, a fresh publish by a CURRENTLY
        // authorized operator clears the block. The clear happens only after
        // isOperator($decision) passed at the top of this method, so recovery
        // cannot be a bypass: no path clears the blocked marker without a fresh
        // operator check first.
        PublicationGuard::clearBlock($announcementId);

        return $this->finishPublicationWrite(
            $pageId,
            $announcementId,
            $decision,
            $actorId,
            Verb::VERB_PUBLISH,
            $now
        );
    }

    /**
     * Archive — one-way, keeps the permalink (§4.32.6). Not a deletion.
     *
     * ── F-147: WHO MAY ARCHIVE ──────────────────────────────────────────
     * Archive is the one write that is NOT restricted to the row's author:
     *   - the page's CURRENT resolved operator may archive any PUBLISHED
     *     notice on that page, including one a previous operator wrote.
     *     Before this, a claim hand-over left the predecessor's notices on
     *     the page with nobody able to take them down (the new operator got
     *     404 from the author-bound lookup; admins had no write at all).
     *   - a site administrator (`manage_options`, decided by the route) may
     *     archive any published notice.
     * Edit, publish and pin stay author-only. Archive is one-way and keeps
     * the permalink and public readability (§4.32.6), so the record of what
     * the predecessor said survives — it only leaves the page and the feed.
     *
     * Lookup order: the actor's OWN row first (unchanged behaviour, so the
     * operator's own draft still answers 409 "not published"), then the
     * page's published row, online page or not. `findPublishedEvenOffline()`
     * is bound to post_type + page + id + the §4.32.1 predicate of the notice
     * itself, so it can only reach a published,
     * authorised notice on THIS page — never a draft, never another page's.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     * @param bool $administrator the route's `manage_options` check; never derived here
     * @param int  $actorId       for the audit row only
     * @return array<string,mixed>
     */
    public function archive(
        int $pageId,
        int $announcementId,
        array $decision,
        ?string $nowUtc = null,
        bool $administrator = false,
        int $actorId = 0
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        $isOperator = $this->isOperator($decision);
        if (!$isOperator && !$administrator) {
            return self::deny();
        }
        // ⚠ The row is now BOUND, not merely null-checked: the state gate below
        // reads `post_status` off it.
        $row = $isOperator ? $this->ownRowOrNull($pageId, $decision, $announcementId) : null;
        $notAuthor = false;
        if ($row === null) {
            $row       = $this->publicRowOrNull($pageId, $announcementId);
            $notAuthor = $row !== null;
        }
        if ($row === null) {
            return self::fail(self::ERR_NOT_FOUND, 'Not found.', 404);
        }
        if (self::isArchived($announcementId)) {
            // ⚠ Refuse rather than re-stamp: archival is one-way, and moving the
            // timestamp would change a value a reader may already hold.
            //
            // ⚠⚠ DELIBERATELY STILL FIRST, ahead of the state gate below. This
            // is the one existing refusal on this route and its wording is
            // unchanged, so a row that is already archived answers exactly what
            // it answered before — including the legacy case of a draft archived
            // before the state gate existed, which keeps reporting
            // `Already archived.` rather than switching to the new message.
            return self::fail(self::ERR_CONFLICT, 'Already archived.', 409);
        }

        // ── ⚠⚠ ARCHIVE IS A TRANSITION ON A *PUBLISHED* NOTICE ───────────────
        //
        // §4.32.6 defines archival as one-way, not a deletion, and says the row
        // "keeps its permalink and stays publicly readable, so it remains
        // challengeable". Every one of those properties presupposes a published
        // row. Applied to a draft, scheduled or blocked notice it delivers the
        // opposite of what it promises: the row was never publicly readable, so
        // nothing is retained — and because `listForOwner()` always applies
        // `notArchivedSql()`, the row also leaves the owner list. Measured on a
        // real backend before this guard existed: an archived draft appeared on
        // NO list surface — not `?status=draft`, not any other owner status, not
        // the public archived list (the visibility predicate excludes it) —
        // while `GET …/announcements/:id` still answered 200. The row survived,
        // readable only by an id its own operator had no remaining way to
        // obtain, with no route back because archival is one-way.
        //
        // That is content stranding reached through a second door: the same
        // outcome as saving a draft that no surface lists. So this refuses
        // instead, and refuses BEFORE any write — the row's state, its archived
        // marker and its visibility are all left exactly as they were.
        //
        // ⚠ `announcement_not_published` is REUSED rather than minted. §4.32.9's
        // reason inventory is closed and a client meeting an unrecognised reason
        // takes its own refusal path, so a new code would land as a disabled
        // control with no copy. This is the same code `can_pin` already returns
        // for the same condition, so a client that renders one renders the other.
        //
        // ⚠ Not a new restriction on the published workflow: a published,
        // unarchived row reaches the write below unchanged.
        if ((string) ($row->post_status ?? '') !== Verb::STATUS_PUBLIC) {
            return self::fail(
                self::ERR_CONFLICT,
                'Only a published announcement can be archived.',
                409,
                Caps::REASON_NOT_PUBLISHED
            );
        }

        if (update_post_meta($announcementId, Vis::META_ARCHIVED_AT, $now) === false) {
            return self::fail(self::ERR_UNAVAILABLE, 'The announcement could not be archived.', 503);
        }
        if (!self::isArchived($announcementId)) {
            return self::fail(self::ERR_UNAVAILABLE, 'Archival could not be confirmed.', 503);
        }

        // F-151 — §4.32.13: archival is one-way AND unpins. Previously the pin
        // survived, the archived row kept reporting is_pinned, and pin(false)
        // refused it (archived), so the operator could not clear it.
        delete_post_meta($announcementId, AnnouncementRepository::META_PINNED_AT);

        // §4.32.8 / §4.32.13 — "archival withdraws the feed activity".
        // Fired only after archival is CONFIRMED stored, so a failed archive
        // cannot withdraw a card that is still live.
        do_action('bcc_announcement_archived', $announcementId);

        if ($notAuthor) {
            AuditLogger::log(
                self::AUDIT_ARCHIVED_NOT_AUTHOR,
                $announcementId,
                ['page_id' => $pageId, 'as' => $isOperator ? 'operator' : 'administrator'],
                'announcement',
                $actorId > 0 ? $actorId : null
            );
        }

        return ['ok' => true, 'id' => $announcementId, 'state' => 'archived'];
    }

    /**
     * Pin or unpin. §4.32.12 allows at most one pinned row per page, so pinning
     * clears any other pin first.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     * @return array<string,mixed>
     */
    public function pin(
        int $pageId,
        int $announcementId,
        array $decision,
        bool $pinned,
        ?string $nowUtc = null
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        if (!$this->isOperator($decision)) {
            return self::deny();
        }
        $row = $this->ownRowOrNull($pageId, $decision, $announcementId);
        if ($row === null) {
            return self::fail(self::ERR_NOT_FOUND, 'Not found.', 404);
        }
        // F-151: UNPIN is always allowed, archived or not — it runs before the
        // archived refusal so a row archived while pinned (before archive()
        // unpinned) can still be cleared.
        if (!$pinned) {
            delete_post_meta($announcementId, AnnouncementRepository::META_PINNED_AT);

            return ['ok' => true, 'id' => $announcementId, 'state' => 'unpinned'];
        }

        // §4.32.11 already reports can_pin false on an archived or unpublished
        // row; the writer enforces it rather than trusting the client read it.
        if (self::isArchived($announcementId)) {
            return self::fail(self::ERR_CONFLICT, 'An archived announcement cannot be pinned.', 409);
        }
        // F-307 B2 — after archival, like the capability ladder. Unpin above
        // stays allowed on a taken-down row exactly as on an archived one
        // (F-151): it only reduces what the notice could ever promote.
        if (AnnouncementModerationService::isTakenDown($announcementId)) {
            return self::fail(self::ERR_MODERATION_HIDDEN, 'This announcement was taken down by a moderator and cannot be pinned.', 409);
        }
        if ((string) ($row->post_status ?? '') !== Verb::STATUS_PUBLIC) {
            return self::fail(self::ERR_CONFLICT, 'Only a published announcement can be pinned.', 409);
        }

        // ⚠⚠ THE CRITICAL SECTION IS LOCKED, AND IT HAD TO BE. Read-then-write
        // without a lock is a race: six parallel processes pinning six rows on
        // one page left TWO pins surviving (a real run: ids 164 and 167). The
        // sequential "pin twice, find one" test cannot observe that, because it
        // never interleaves — which is exactly why it was not sufficient proof.
        //
        // ⚠ Refuse rather than queue. A waiting pin would return 200 to a
        // caller whose pin is then cleared by the request behind it; a conflict
        // is the honest answer.
        if (!$this->repo->acquirePinLock($pageId)) {
            return self::fail(self::ERR_CONFLICT, 'Another pin change is in progress for this page.', 409);
        }

        try {
            // ⚠ A read failure here REFUSES the pin rather than proceeding. An
            // errored read would come back as "nothing is pinned", and pinning
            // on that basis would produce the two-pin state this section exists
            // to prevent.
            try {
                $existing = $this->pinnedIdsFor($pageId);
            } catch (RepositoryException $e) {
                return self::fail(self::ERR_UNAVAILABLE, 'The current pin could not be read, so the pin was not applied.', 503);
            }

            foreach ($existing as $other) {
                if ($other !== $announcementId) {
                    delete_post_meta($other, AnnouncementRepository::META_PINNED_AT);
                }
            }
            if (update_post_meta($announcementId, AnnouncementRepository::META_PINNED_AT, $now) === false) {
                return self::fail(self::ERR_UNAVAILABLE, 'The announcement could not be pinned.', 503);
            }

            return ['ok' => true, 'id' => $announcementId, 'state' => 'pinned'];
        } finally {
            // ⚠ EXACTLY ONE RELEASE FOR THE ONE ACQUIRE ABOVE. GET_LOCK is
            // reentrant per session, so an unmatched pair leaks the lock for
            // the rest of the request. The `finally` covers every return path
            // including the two refusals inside the try.
            $this->repo->releasePinLock($pageId);
        }
    }

    // ── internals ───────────────────────────────────────────────────────────

    /**
     * Marker write and read-back, shared by create(publish|schedule) and publish().
     *
     * ⚠⚠ THE FAIL-CLOSED CORE. If the marker cannot be written, the row is
     * reverted to draft and non-visibility is then MEASURED through the
     * repository's own public finder before 503 is returned. The revert is a
     * courtesy; the guarantee comes from predicate 3, which an absent marker
     * fails regardless of whether the revert succeeded.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     * @return array<string,mixed>
     */
    private function finishPublicationWrite(
        int $pageId,
        int $postId,
        array $decision,
        int $actorId,
        string $verb,
        string $now
    ): array {
        if (!Verb::authorizesPublication($verb)) {
            // ⚠⚠ `draft` AND `schedule` both land here now. Neither writes the
            // publication marker: `draft` never did, and `schedule` stopped,
            // because a marker on a not-yet-public row was measured as a real
            // exposure once its due instant passed (interval probe case E).
            // `AnnouncementPublicationGuard` writes the marker at promotion,
            // after re-checking authority.
            //
            // ⚠ Still read back. The row must be confirmed stored in the state
            // asked for — the Cosmos endpoint-switch lesson — and for
            // `schedule` that confirmation is the only evidence the row really
            // is `future` rather than silently normalised by WordPress.
            return $this->readBackOrFail($pageId, $postId, $decision);
        }

        $okAt   = update_post_meta($postId, Vis::META_AUTHORIZED_AT, $now) !== false;
        $okUser = update_post_meta($postId, Vis::META_AUTHORIZED_USER_ID, (string) $actorId) !== false;

        if (!$okAt || !$okUser) {
            return $this->failClosed($pageId, $postId, 'The publication authorization could not be recorded.');
        }

        $result = $this->readBackOrFail($pageId, $postId, $decision);

        // §4.32.8 FEED PROJECTION — the DIRECT-publish half.
        //
        // ⚠⚠ WHY THE EVENT FIRES HERE AND NOT ON `transition_post_status`.
        // `publish()` calls `wp_update_post()` FIRST, so the status transition
        // has already fired by the time this method runs — and at that instant
        // the publication marker did not yet exist. A projection listening on
        // the transition alone would therefore be refused by its own authority
        // gate on every direct publish, and would log a misleading
        // "not due or not authorized" for a publish that in fact succeeded.
        // This is the first point at which BOTH the status and the marker are
        // stored, which is exactly the condition the projection requires.
        //
        // ⚠ Gated on the read-back, not on the meta writes: a row that could
        // not be confirmed stored must not be announced to the floor.
        if (($result['ok'] ?? false) === true) {
            do_action('bcc_announcement_published', $actorId, $postId);
        }

        return $result;
    }

    /**
     * Revert to draft and PROVE the row is not publicly visible.
     *
     * @return array<string,mixed>
     */
    private function failClosed(int $pageId, int $postId, string $message): array
    {
        delete_post_meta($postId, Vis::META_AUTHORIZED_AT);
        delete_post_meta($postId, Vis::META_AUTHORIZED_USER_ID);
        // ⚠ F-361 — pinned, and this one is reached from THREE request paths
        // (create / edit / publish) AND from cron. Pinning is a no-op on the
        // cron path, where there is no attacker request at all; it matters on
        // the three request paths, where the operator's own request is live.
        PeepSoAddPostGuard::pinOnly(
            [],
            static fn () => wp_update_post(['ID' => $postId, 'post_status' => Verb::STATUS_DRAFT], true)
        );

        $leaked = false;
        try {
            // Not findPublic(): it says null for any notice of an offline page.
            $leaked = $this->repo->findPublishedEvenOffline($pageId, $postId) !== null;
        } catch (RepositoryException $e) {
            // ⚠ An unreadable confirmation is not a confirmation. Treat it as a
            // possible leak so an operator is told to check, rather than
            // reporting a clean failure that cannot be substantiated.
            $leaked = true;
        }

        if ($leaked) {
            \BCC\Core\Log\Logger::error(
                '[bcc-trust] announcement write failed and the row may still be public',
                ['announcement_id' => $postId, 'page_id' => $pageId]
            );
        }

        return self::fail(self::ERR_UNAVAILABLE, $message, 503);
    }

    /**
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     * @return array<string,mixed>
     */
    private function readBackOrFail(int $pageId, int $postId, array $decision): array
    {
        // ⚠ The precedent is the Cosmos endpoint switch: "no DB error" is also
        // true for zero rows matched, so a write is not confirmed until a read
        // says the row holds the new state.
        try {
            $row = $this->repo->findForOwner($pageId, $decision, $postId);
        } catch (RepositoryException $e) {
            return self::fail(self::ERR_UNAVAILABLE, 'The write could not be confirmed.', 503);
        }
        if ($row === null) {
            return self::fail(self::ERR_UNAVAILABLE, 'The write could not be confirmed.', 503);
        }

        return ['ok' => true, 'id' => $postId, 'state' => (string) ($row->post_status ?? '')];
    }

    /**
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     */
    private function ownRowOrNull(int $pageId, array $decision, int $announcementId): ?\stdClass
    {
        try {
            return $this->repo->findForOwner($pageId, $decision, $announcementId);
        } catch (RepositoryException $e) {
            return null;
        }
    }

    /**
     * F-147: the page's published row, whoever wrote it. A read failure is a
     * 404 here exactly as in {@see self::ownRowOrNull()}. The page may be
     * offline: an administrator can still archive the notice.
     */
    private function publicRowOrNull(int $pageId, int $announcementId): ?\stdClass
    {
        try {
            return $this->repo->findPublishedEvenOffline($pageId, $announcementId);
        } catch (RepositoryException $e) {
            return null;
        }
    }

    /**
     * ⚠⚠ ASKS THE REPOSITORY. Its first version ran the query here, and
     * `arch-guardrails` rejected it with five `WPDB_OUTSIDE_REPO` violations —
     * correctly: §1 puts raw `$wpdb` in a repository and nowhere else. The
     * query now lives in `AnnouncementRepository::pinnedIdsFor()`.
     *
     * ⚠ A read failure must NOT be swallowed into an empty list here. An empty
     * list means "nothing is pinned", and the caller would then pin a second
     * row — breaking the very at-most-one invariant this supports. So the
     * RepositoryException propagates to the caller, which refuses the pin.
     *
     * @return list<int>
     * @throws RepositoryException when the read fails
     */
    private function pinnedIdsFor(int $pageId): array
    {
        return $this->repo->pinnedIdsFor($pageId);
    }

    /**
     * ⚠⚠ @phpstan-impure, and this is a correctness annotation rather than
     * a silenced finding. This reads post meta that a write immediately
     * before it may have just CHANGED — archive() stamps the key and then
     * re-reads it as its post-write confirmation. Without the marker,
     * PHPStan remembers the pre-write return value, concludes the
     * confirmation is always true, and declares the real 503 path dead
     * code. That is exactly the shape of the A2.4 defect where an early
     * return made a 503 unreachable while a test counting source shapes
     * stayed green.
     *
     * @phpstan-impure
     */
    private static function isArchived(int $announcementId): bool
    {
        $v = get_post_meta($announcementId, Vis::META_ARCHIVED_AT, true);

        return is_string($v) && trim($v) !== '';
    }

    /**
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     */
    private function isOperator(array $decision): bool
    {
        return ($decision['decision'] ?? null) === Authority::DECISION_OPERATOR;
    }

    /**
     * ⚠ Returns null for unacceptable, never a silently corrected value. The
     * request-bounds work in this codebase established the rule: a sanitizer
     * that rewrites invalid input into valid input hides the defect instead of
     * reporting it.
     */
    /**
     * Title and summary: one line of PLAIN TEXT (contract §4.32: "plain text,
     * 1–200 / 1–300 chars"). Coded first, the way articles are
     * ({@see PlainTextFields::titleToStore()}), so sanitize_text_field() finds
     * no tag and no percent code to take out. The length counts what was typed.
     *
     * ⚠ Every reader turns it back with PlainTextFields::textFromStored().
     */
    private static function plainText(string $raw, int $max, bool $allowEmpty = false): ?string
    {
        $clean = trim(sanitize_text_field(PlainTextFields::titleToStore($raw)));
        if ($clean === '' && !$allowEmpty) {
            return null;
        }
        if (mb_strlen(PlainTextFields::textFromStored($clean)) > $max) {
            return null;
        }

        return $clean;
    }

    /**
     * Run a post write with core's kses removed from post_title and
     * post_excerpt ONLY (restored afterwards, whatever happens). Safe because
     * both were already reduced to tag-free plain text by plainText().
     *
     * What plainText() returns would pass kses unchanged. This is for a title
     * or summary saved BEFORE that coding: wp_update_post() writes the whole
     * row, so an edit of another field would store its "Q&A" as "Q&amp;A".
     *
     * ⚠ The window is THIS post's column sanitisation only. kses is put back
     * on the first `wp_insert_post_data`, which wp_insert_post() fires after
     * sanitize_post() and before the row is written and before ANY action
     * (pre_post_update, transition_post_status, save_post, wp_insert_post,
     * wp_after_insert_post). So a listener that writes another post on
     * publish — bcc_announcement_published → feed/activity rows — gets core
     * kses as normal. Previously the filters stayed off for the whole call,
     * nested writes included. The `finally` is the fallback for a write that
     * returns before that filter (e.g. an empty-content refusal).
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private static function withPlainTextColumns(callable $write): mixed
    {
        $removed = [];
        foreach (['title_save_pre', 'excerpt_save_pre'] as $hook) {
            $priority = has_filter($hook, 'wp_filter_kses');
            if ($priority !== false) {
                remove_filter($hook, 'wp_filter_kses', (int) $priority);
                $removed[$hook] = (int) $priority;
            }
        }
        if ($removed === []) {
            return $write();
        }

        $restored = false;
        $restore  = static function () use (&$restored, $removed): void {
            if ($restored) {
                return;
            }
            $restored = true;
            foreach ($removed as $hook => $priority) {
                add_filter($hook, 'wp_filter_kses', $priority);
            }
        };
        $onData = static function ($data) use ($restore) {
            $restore();
            return $data;
        };

        add_filter('wp_insert_post_data', $onData, PHP_INT_MIN);
        try {
            return $write();
        } finally {
            remove_filter('wp_insert_post_data', $onData, PHP_INT_MIN);
            $restore();
        }
    }

    /**
     * Announcement BODY (Markdown source), coded like an article's text, so
     * wp_kses_post() finds no tag in it: a code sample, "5 < 6" or an address
     * between < and > stays whole. The length counts what was typed.
     *
     * ⚠ Every reader turns it back with PlainTextFields::textFromStored().
     */
    private static function text(string $raw, int $max, bool $allowEmpty = false): ?string
    {
        $clean = trim(wp_kses_post(PlainTextFields::textToStore($raw)));
        if ($clean === '' && !$allowEmpty) {
            return null;
        }
        if (mb_strlen(PlainTextFields::textFromStored($clean)) > $max) {
            return null;
        }

        return $clean;
    }

    /**
     * Store the per-announcement discussion switch.
     *
     * ⚠ An explicit `true` is stored as '1' rather than deleting the key. The
     * two are equivalent to every reader (absent and '1' both mean enabled),
     * but an operator who deliberately re-opened a discussion has expressed a
     * preference, and erasing it would make that indistinguishable from never
     * having chosen.
     */
    private function storeCommentsEnabled(int $postId, bool $enabled): void
    {
        update_post_meta($postId, Vis::META_COMMENTS_ENABLED, $enabled ? '1' : '0');
    }

    /** @return array<string,mixed> */
    private static function deny(): array
    {
        // ⚠⚠ 403 WITH THE GENERIC REASON — reconciled to §4.32.2, which is the
        // canonical rule and which this slice originally contradicted.
        //
        // The first version returned 404 on the argument that a 403 would tell
        // a prober which pages have an announcements surface. §4.32.2 settles
        // it the other way and explains why: "Every ownership denial — no
        // claim, a claim held by somebody else, or competing claims — presents
        // on the wire as `bcc_forbidden` with `reason_code: not_claimer` and
        // nothing else." The disclosure concern is answered by the reason being
        // GENERIC, not by the status code; the surface itself is already public
        // (the read list is unauthenticated and the routes appear in
        // `/wp-json/`). The owner read route has always answered 403 this way,
        // so the writes were the outlier.
        //
        // ⚠ The finer internal reason (`claim_absent`, `claim_ambiguous`,
        // `not_claimer`, `auth_required`) is still NEVER serialised — a
        // distinguishable `claim_ambiguous` would reveal which validators are
        // contested, and a distinguishable `claim_absent` which are unclaimed.
        //
        // ⚠ This is ONLY for ownership failure. Feature-off stays 404 (§4.32.10)
        // and a genuinely missing row stays 404, so the three cases remain
        // distinguishable to a legitimate operator without leaking to anyone
        // else.
        return [
            'ok'      => false,
            'code'    => self::ERR_FORBIDDEN,
            'message' => 'Not permitted.',
            'status'  => 403,
            'reason'  => Authority::PUBLIC_REASON,
        ];
    }

    /** @return array<string,mixed> */
    private static function fail(
        string $code,
        string $message,
        int $status,
        ?string $reason = null
    ): array {
        $out = ['ok' => false, 'code' => $code, 'message' => $message, 'status' => $status];

        // ⚠⚠ Only set when supplied. `render()` keys off the PRESENCE of
        // `reason` to decide whether to emit a `reason_code` block at all, so a
        // null written here would turn every 400 into one carrying
        // `reason_code: null` — a wire change to errors that have no reason.
        //
        // ⚠ This parameter is also why the signature had to change at all:
        // PHP SILENTLY IGNORES a surplus argument to a user-defined method, so
        // the four-argument `fail(..., REASON_SUMMARY_REQUIRED)` calls added
        // above would have passed `php -l`, passed PHPStan, and dropped the
        // reason on the floor. That exact trap is recorded in this project.
        if ($reason !== null) {
            $out['reason'] = $reason;
        }

        return $out;
    }
}
