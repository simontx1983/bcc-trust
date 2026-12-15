<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Onchain\Services\PagePowerAccess;
use BCC\Trust\Onchain\Services\PagePowerContext;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorContentAttributionRepository as ContentAttribution;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Announcements\AnnouncementCapabilityResolver as Caps;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Core\Announcements\AnnouncementPublicationGuard as PublicationGuard;
use BCC\Trust\Core\Announcements\AnnouncementTransition as Verb;
use BCC\Trust\Core\Announcements\AnnouncementVisibility as Vis;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\AnnouncementRepository;
use BCC\Trust\Core\Security\AuditLogger;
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
/** @phpstan-import-type Attribution from ContentAttribution */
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
     * Genuine legacy owner entrypoints retain their existing signatures.
     * @param array{decision:string,reason:string|null,operator_user_id:int|null} $decision
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function create(int $pageId, array $decision, int $actorId, string $verb, array $input, ?string $nowUtc = null): array
    {
        return $this->createAction($pageId, $decision, $actorId, $verb, $input, $nowUtc);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createForMember(int $pageId, int $actorId, string $verb, array $input, ?string $nowUtc = null): array
    {
        return $this->withMemberPower($pageId, $actorId, fn (PagePowerContext $context): array =>
            $this->createAction($pageId, null, $actorId, $verb, $input, $nowUtc, $context));
    }

    /**
     * @param array{decision:string,reason:string|null,operator_user_id:int|null} $decision
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function edit(int $pageId, int $announcementId, array $decision, array $input, ?string $nowUtc = null): array
    {
        return $this->editAction($pageId, $announcementId, $decision, self::legacyActor($decision), $input, $nowUtc);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function editForMember(int $pageId, int $announcementId, int $actorId, array $input, ?string $nowUtc = null): array
    {
        return $this->withMemberPower($pageId, $actorId, fn (PagePowerContext $context): array =>
            $this->editAction($pageId, $announcementId, null, $actorId, $input, $nowUtc, $context));
    }

    /**
     * @param array{decision:string,reason:string|null,operator_user_id:int|null} $decision
     * @return array<string,mixed>
     */
    public function publish(int $pageId, int $announcementId, array $decision, int $actorId, ?string $nowUtc = null): array
    {
        return $this->publishAction($pageId, $announcementId, $decision, $actorId, $nowUtc);
    }

    /** @return array<string,mixed> */
    public function publishForMember(int $pageId, int $announcementId, int $actorId, ?string $nowUtc = null): array
    {
        return $this->withMemberPower($pageId, $actorId, fn (PagePowerContext $context): array =>
            $this->publishAction($pageId, $announcementId, null, $actorId, $nowUtc, $context));
    }

    /**
     * @param array{decision:string,reason:string|null,operator_user_id:int|null} $decision
     * @return array<string,mixed>
     */
    public function archive(int $pageId, int $announcementId, array $decision, ?string $nowUtc = null, bool $administrator = false, int $actorId = 0): array
    {
        return $this->archiveAction($pageId, $announcementId, $decision, $nowUtc, $administrator, $actorId);
    }

    /** @return array<string,mixed> */
    public function archiveForMember(int $pageId, int $announcementId, int $actorId, ?string $nowUtc = null): array
    {
        return $this->withMemberPower($pageId, $actorId, fn (PagePowerContext $context): array =>
            $this->archiveAction($pageId, $announcementId, null, $nowUtc, false, $actorId, $context));
    }

    /**
     * @param array{decision:string,reason:string|null,operator_user_id:int|null} $decision
     * @return array<string,mixed>
     */
    public function pin(int $pageId, int $announcementId, array $decision, bool $pinned, ?string $nowUtc = null): array
    {
        return $this->pinAction($pageId, $announcementId, $decision, self::legacyActor($decision), $pinned, $nowUtc);
    }

    /** @return array<string,mixed> */
    public function pinForMember(int $pageId, int $announcementId, int $actorId, bool $pinned, ?string $nowUtc = null): array
    {
        return $this->withMemberPower($pageId, $actorId, fn (PagePowerContext $context): array =>
            $this->pinAction($pageId, $announcementId, null, $actorId, $pinned, $nowUtc, $context));
    }

    /**
     * Create an announcement under one of the three verbs.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null}|null $decision the authority decision array, passed
     *        in rather than resolved here — the discipline the capability
     *        resolver and the repository already follow. ⚠ §4.32.2 forbids
     *        current_user_can, page authorship, mirror claim rows, PeepSo
     *        membership and read models as ownership signals; taking the
     *        decision makes reaching for one of them by accident impossible.
     * @param array<string,mixed> $input title, body, at
     *
     * @return array<string,mixed>
     */
    private function createAction(
        int $pageId,
        ?array $decision,
        int $actorId,
        string $verb,
        array $input,
        ?string $nowUtc = null,
        ?PagePowerContext $context = null
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        if (!$this->mayWrite($pageId, $actorId, $decision, $context)) {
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
        $body = self::text((string) ($input['body'] ?? ''), self::MAX_BODY_LEN, true, $context?->postedRole() !== null);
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
        // literal backslash in Markdown or a title was silently lost), and
        // withPlainTextColumns() because core's title/excerpt kses would turn
        // the plain-text "Q&A" back into "Q&amp;A". post_content keeps core
        // kses on purpose (other consumers render it).
        // ⚠ F-361 — pinned INSIDE withPlainTextColumns(), so that helper's
        // filter juggling still spans the write and the pin covers only the
        // write itself. Safe in either order: it reads no request input.
        // This write reaches the `wp_insert_post` action, where third-party
        // listeners run, so it must stay inside `pinOnly`. Rationale: F-361 (private tracker).
        try {
            $postId = self::withPlainTextColumns(static fn () => PeepSoAddPostGuard::pinOnly([], static fn () => wp_insert_post(wp_slash([
            'post_type'     => AnnouncementPostType::POST_TYPE,
            'post_status'   => $context?->postedRole() !== null ? 'auto-draft' : Verb::statusFor($verb),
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
        } catch (\Throwable $error) {
            if ($context !== null) {
                return self::committedUnavailable();
            }
            throw $error;
        }

        if (is_wp_error($postId) || !is_int($postId) || $postId <= 0) {
            return $context === null
                ? self::fail(self::ERR_UNAVAILABLE, 'The announcement could not be stored.', 503)
                : self::committedUnavailable();
        }

        if ($context?->postedRole() !== null) {
            try {
                $this->repo->prepareTeamAttribution($postId, $context);
                if (!Vis::authorScopeMatches($actorId, $pageId, self::savedAttribution($postId), $context)) {
                    return $this->preparationFailure($pageId, $postId, $context);
                }
            } catch (\Throwable) {
                return $this->preparationFailure($pageId, $postId, $context);
            }
        }

        // ⚠ `comments_enabled` is written ONLY when the operator supplied it.
        // Absence must stay absence: `AnnouncementViewService::commentsEnabled()`
        // and `AnnouncementCommentRepository::commentsEnabled()` both read an
        // ABSENT key as ENABLED, because §4.32.7 makes discussion the default.
        // Writing a default '1' here would work, but it would also mean every
        // row carried a stored preference nobody expressed — and a later change
        // to the default would then not reach any existing announcement.
        $commentsEnabled = array_key_exists('comments_enabled', $input) ? (bool) $input['comments_enabled'] : null;
        try {
            if (array_key_exists('comments_enabled', $input)) {
                if ($context === null) {
                    $this->storeCommentsEnabled($postId, (bool) $input['comments_enabled']);
                } else {
                    $attempted = false;
                    if (!$this->storeMemberCommentsEnabled($postId, (bool) $input['comments_enabled'], $attempted)) {
                        return self::committedUnavailable();
                    }
                }
            }
        } catch (\Throwable $error) {
            if ($context !== null) {
                return self::committedUnavailable();
            }
            throw $error;
        }

        if ($context !== null) {
            if ($context->postedRole() === null) {
                return $this->finishCurrentWrite($pageId, $postId, $actorId, $now, true, false, $commentsEnabled);
            }
            return PublicationGuard::withDeferredPublicationEvent($postId, function () use ($pageId, $postId, $actorId, $verb, $now, $commentsEnabled): array {
                try {
                    $result = PeepSoAddPostGuard::pinOnly([], static fn () => wp_update_post([
                        'ID' => $postId,
                        'post_status' => Verb::statusFor($verb),
                    ], true));
                    if (is_wp_error($result) || !is_int($result) || $result !== $postId) {
                        return self::committedUnavailable();
                    }
                    return $this->finishCurrentWrite($pageId, $postId, $actorId, $now, true, false, $commentsEnabled);
                } catch (\Throwable) {
                    return self::committedUnavailable();
                }
            });
        }

        return $this->finishPublicationWrite($pageId, $postId, $decision, $actorId, $verb, $now, $context);
    }

    /**
     * Edit title and body, and optionally re-schedule.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null}|null $decision
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function editAction(
        int $pageId,
        int $announcementId,
        ?array $decision,
        int $actorId,
        array $input,
        ?string $nowUtc = null,
        ?PagePowerContext $context = null
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        if (!$this->mayWrite($pageId, $actorId, $decision, $context)) {
            return self::deny();
        }

        $row = $this->ownRowOrNull($pageId, $decision, $announcementId, $context);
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
            $body = self::text((string) $input['body'], self::MAX_BODY_LEN, true, $context?->postedRole() !== null);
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
        $commentsEnabled = array_key_exists('comments_enabled', $input) ? (bool) $input['comments_enabled'] : null;
        $preferenceAttempted = false;
        try {
            if (array_key_exists('comments_enabled', $input)) {
                if ($context === null) {
                    $this->storeCommentsEnabled($announcementId, (bool) $input['comments_enabled']);
                } elseif (!$this->storeMemberCommentsEnabled($announcementId, (bool) $input['comments_enabled'], $preferenceAttempted)) {
                    return self::committedUnavailable();
                }
            }
        } catch (\Throwable $error) {
            if ($context !== null) {
                return $preferenceAttempted ? self::committedUnavailable()
                    : self::fail(self::ERR_UNAVAILABLE, 'Announcements are temporarily unavailable.', 503);
            }
            throw $error;
        }

        // F-151: same slashing / plain-text-column handling as create().
        // F-361 — pinned, same reasoning as create().
        $write = static fn () => self::withPlainTextColumns(
            static fn () => PeepSoAddPostGuard::pinOnly(
                [],
                static fn () => wp_update_post(wp_slash($update), true)
            )
        );
        if ($context !== null) {
            return PublicationGuard::withDeferredPublicationEvent($announcementId, function () use ($write, $pageId, $announcementId, $actorId, $now, $input, $row, $commentsEnabled): array {
                try {
                    $result = $write();
                    if (is_wp_error($result) || !is_int($result) || $result !== $announcementId) {
                        return self::committedUnavailable();
                    }
                    return $this->finishCurrentWrite(
                        $pageId,
                        $announcementId,
                        $actorId,
                        $now,
                        $row->post_status === Verb::STATUS_FUTURE,
                        array_key_exists('body', $input),
                        $commentsEnabled
                    );
                } catch (\Throwable) {
                    return self::committedUnavailable();
                }
            });
        }
        $res = $write();
        if (is_wp_error($res)) {
            return self::fail(self::ERR_UNAVAILABLE, 'The announcement could not be updated.', 503);
        }

        return $this->readBackOrFail($pageId, $announcementId, $decision, $context);
    }

    /**
     * Promote an existing draft to published.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null}|null $decision
     * @return array<string,mixed>
     */
    private function publishAction(
        int $pageId,
        int $announcementId,
        ?array $decision,
        int $actorId,
        ?string $nowUtc = null,
        ?PagePowerContext $context = null
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        if (!$this->mayWrite($pageId, $actorId, $decision, $context)) {
            return self::deny();
        }
        $row = $this->ownRowOrNull($pageId, $decision, $announcementId, $context);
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
        $write = static fn () => PeepSoAddPostGuard::pinOnly(
            [],
            static fn () => wp_update_post([
                'ID'            => $announcementId,
                'post_status'   => Verb::STATUS_PUBLIC,
                'post_date_gmt' => $now,
                'post_date'     => $now,
            ], true)
        );
        if ($context !== null) {
            return PublicationGuard::withDeferredPublicationEvent($announcementId, function () use ($write, $pageId, $announcementId, $actorId, $now): array {
                try {
                    $result = $write();
                    if (is_wp_error($result) || !is_int($result) || $result !== $announcementId) {
                        return self::committedUnavailable();
                    }
                    PublicationGuard::clearBlock($announcementId);
                    return $this->finishCurrentWrite($pageId, $announcementId, $actorId, $now, true);
                } catch (\Throwable) {
                    return self::committedUnavailable();
                }
            });
        }
        $res = $write();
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
            $now,
            $context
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
     * page's public row. `findPublic()` is bound to post_type + page + id +
     * the §4.32.1 public predicate, so it can only reach a published,
     * authorised notice on THIS page — never a draft, never another page's.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null}|null $decision
     * @param bool $administrator the route's `manage_options` check; never derived here
     * @param int  $actorId       for the audit row only
     * @return array<string,mixed>
     */
    private function archiveAction(
        int $pageId,
        int $announcementId,
        ?array $decision,
        ?string $nowUtc = null,
        bool $administrator = false,
        int $actorId = 0,
        ?PagePowerContext $context = null
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        if (!self::hasOneAuthority($decision, $context) || ($context !== null && $administrator)) {
            return self::deny();
        }
        if ($context !== null && !$this->mayWrite($pageId, $actorId, $decision, $context)) {
            return self::deny();
        }
        $isOperator = $context !== null
            ? PageClaimRolePolicy::isOwnerRole($context->role) && $context->ownerUserId === $context->actorId
            : $decision !== null && $this->isOperator($decision);
        $mayManage = $context !== null && $this->mayWrite($pageId, $actorId, $decision, $context);
        if (!$isOperator && !$administrator && !$mayManage) {
            return self::deny();
        }
        // ⚠ The row is now BOUND, not merely null-checked: the state gate below
        // reads `post_status` off it.
        $row = ($isOperator || $mayManage) ? $this->ownRowOrNull($pageId, $decision, $announcementId, $context) : null;
        $notAuthor = false;
        if ($row === null) {
            if ($context !== null && !$isOperator) {
                return self::fail(self::ERR_NOT_FOUND, 'Not found.', 404);
            }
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

        if ($context !== null) {
            return $this->memberMetadataChange($pageId, $announcementId, $row, $context, 'archive', $now, $notAuthor);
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
     * @param array{decision: string, reason: string|null, operator_user_id: int|null}|null $decision
     * @return array<string,mixed>
     */
    private function pinAction(
        int $pageId,
        int $announcementId,
        ?array $decision,
        int $actorId,
        bool $pinned,
        ?string $nowUtc = null,
        ?PagePowerContext $context = null
    ): array {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');

        if (!$this->mayWrite($pageId, $actorId, $decision, $context)) {
            return self::deny();
        }
        $row = $this->ownRowOrNull($pageId, $decision, $announcementId, $context);
        if ($row === null) {
            return self::fail(self::ERR_NOT_FOUND, 'Not found.', 404);
        }
        // F-151: UNPIN is always allowed, archived or not — it runs before the
        // archived refusal so a row archived while pinned (before archive()
        // unpinned) can still be cleared.
        if (!$pinned) {
            if ($context !== null) {
                return $this->memberMetadataChange($pageId, $announcementId, $row, $context, 'unpin', $now);
            }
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

        if ($context !== null) {
            return $this->memberMetadataChange($pageId, $announcementId, $row, $context, 'pin', $now);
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
     * Called only with the member wrapper's internal, page-locked context.
     * Pin state is serialized with legacy pin writers too; every uncertainty
     * after the first possible metadata change carries the saved-result flag.
     * @param 'archive'|'pin'|'unpin' $action
     * @return array<string,mixed>
     */
    private function memberMetadataChange(
        int $pageId,
        int $postId,
        \stdClass $original,
        PagePowerContext $context,
        string $action,
        string $now,
        bool $crossAuthor = false
    ): array {
        if (!$this->repo->acquirePinLock($pageId)) {
            return self::fail(self::ERR_CONFLICT, 'Another pin change is in progress for this page.', 409);
        }
        $attempted = false;
        try {
            $result = (function () use ($pageId, $postId, $original, $context, $action, $now, $crossAuthor, &$attempted): array {
                $existing = $this->pinnedIdsFor($pageId);
                $before = AnnouncementRepository::writeStateFor($postId);
                if ($action !== 'unpin' && self::hasMetadataValue($before['archived_at'])) {
                    return self::fail(self::ERR_CONFLICT, 'Already archived.', 409);
                }
                if ($action === 'pin' && self::hasMetadataValue($before['moderation_hidden_at'])) {
                    return self::fail(self::ERR_MODERATION_HIDDEN, 'This announcement was taken down by a moderator and cannot be pinned.', 409);
                }
                if ($action === 'archive') {
                    $attempted = true;
                    if (update_post_meta($postId, Vis::META_ARCHIVED_AT, $now) === false) {
                        return self::committedUnavailable();
                    }
                    delete_post_meta($postId, AnnouncementRepository::META_PINNED_AT);
                } elseif ($action === 'unpin') {
                    $attempted = true;
                    delete_post_meta($postId, AnnouncementRepository::META_PINNED_AT);
                } else {
                    foreach ($existing as $other) {
                        if ($other !== $postId) {
                            $attempted = true;
                            delete_post_meta($other, AnnouncementRepository::META_PINNED_AT);
                        }
                    }
                    $attempted = true;
                    if (update_post_meta($postId, AnnouncementRepository::META_PINNED_AT, $now) === false) {
                        return self::committedUnavailable();
                    }
                }
                $current = $this->confirmMemberMetadata($pageId, $postId, $original, $context, $action, $now, $crossAuthor);
                if ($current === null) {
                    return self::committedUnavailable();
                }
                if ($action === 'archive') {
                    do_action('bcc_announcement_archived', $postId);
                    if ($crossAuthor) {
                        AuditLogger::log(self::AUDIT_ARCHIVED_NOT_AUTHOR, $postId,
                            ['page_id' => $pageId, 'as' => 'operator'], 'announcement', $context->actorId);
                    }
                    // Delivery callbacks may run arbitrary hooks; success is
                    // confirmed again after them without sending a second event.
                    $current = $this->confirmMemberMetadata($pageId, $postId, $original, $context, $action, $now, $crossAuthor);
                    if ($current === null) {
                        return self::committedUnavailable();
                    }
                }
                return ['ok' => true, 'id' => $postId, 'state' => match ($action) {
                    'archive' => 'archived', 'pin' => 'pinned', 'unpin' => 'unpinned',
                }, 'context' => $current];
            })();
        } catch (\Throwable) {
            $result = $attempted ? self::committedUnavailable()
                : self::fail(self::ERR_UNAVAILABLE, 'Announcements are temporarily unavailable.', 503);
        } finally {
            try {
                $this->repo->releasePinLock($pageId);
            } catch (\Throwable) {
                $result = $attempted ? self::committedUnavailable()
                    : self::fail(self::ERR_UNAVAILABLE, 'Announcements are temporarily unavailable.', 503);
            }
        }
        return $result;
    }

    /**
     * No authority is inferred from saved metadata. The fresh canonical power
     * and exact original row binding must both hold before the requested state.
     * @param 'archive'|'pin'|'unpin' $action
     */
    private function confirmMemberMetadata(int $pageId, int $postId, \stdClass $original, PagePowerContext $context, string $action, string $now, bool $crossAuthor): ?PagePowerContext
    {
        $current = PagePowerAccess::requirePower($pageId, $context->actorId, PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS);
        $row = $this->repo->findWrittenAnnouncement($postId);
        if ($row === null || (int) $row->post_parent !== $pageId
            || (int) $row->post_author !== (int) $original->post_author
            || $row->post_status !== $original->post_status
        ) {
            return null;
        }
        $snapshot = self::savedAttribution($postId);
        if ($snapshot !== null && ($snapshot['actor_user_id'] !== (int) $row->post_author || $snapshot['page_id'] !== $pageId)) {
            return null;
        }
        if ($crossAuthor) {
            if (!PageClaimRolePolicy::isOwnerRole($current->role) || $current->ownerUserId !== $current->actorId) {
                return null;
            }
        } elseif (!Vis::authorScopeMatches((int) $row->post_author, $pageId, $snapshot, $current)) {
            return null;
        }
        $state = AnnouncementRepository::writeStateFor($postId);
        $inventory = $this->pinnedIdsFor($pageId);
        if ($action === 'pin') {
            if (!self::metadataMatches($state['pinned_at'], $now) || $inventory !== [$postId]
                || self::hasMetadataValue($state['archived_at']) || self::hasMetadataValue($state['moderation_hidden_at'])
            ) {
                return null;
            }
        } elseif ($state['pinned_at'] !== [] || in_array($postId, $inventory, true)
            || ($action === 'archive' && !self::metadataMatches($state['archived_at'], $now))
        ) {
            return null;
        }
        return $current;
    }

    /** @param list<string> $values */
    private static function hasMetadataValue(array $values): bool
    {
        foreach ($values as $value) {
            if (trim($value) !== '') {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $values */
    private static function metadataMatches(array $values, string $expected): bool
    {
        if ($values === []) {
            return false;
        }
        foreach ($values as $value) {
            if ($value !== $expected) {
                return false;
            }
        }
        return true;
    }

    /** @return Attribution|null */
    private static function savedAttribution(int $postId): ?array
    {
        $snapshots = AnnouncementRepository::attributionsFor([$postId]);
        if (!array_key_exists($postId, $snapshots)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Saved attribution is unavailable.');
        }
        return $snapshots[$postId];
    }

    /** @return array<string,mixed> */
    private function preparationFailure(int $pageId, int $postId, PagePowerContext $context): array
    {
        try {
            if ($this->repo->findPreparedForActor($pageId, $context, $postId) !== null) {
                return self::fail(self::ERR_UNAVAILABLE, 'The announcement could not be prepared.', 503);
            }
        } catch (\Throwable) {
            // Only a confirmed hidden preparation row permits that answer.
        }
        return self::committedUnavailable();
    }

    /**
     * Runs inside the member writer's existing page lock after a native write.
     * It reads authority again; the initial invocation context grants nothing
     * after native callbacks. Status-only changes never restamp body safety.
     * @return array<string,mixed>
     */
    private function finishCurrentWrite(int $pageId, int $postId, int $actorId, string $now, bool $emit, bool $bodyEdited = false, ?bool $commentsEnabled = null): array
    {
        try {
            $current = PagePowerAccess::requirePower($pageId, $actorId, PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS);
            $row = $this->repo->findWrittenAnnouncement($postId);
            if ($row === null || !in_array($row->post_status, [Verb::STATUS_DRAFT, Verb::STATUS_FUTURE, Verb::STATUS_PUBLIC], true)) {
                return self::committedUnavailable();
            }
            if ((int) $row->post_author !== $actorId || (int) $row->post_parent !== $pageId) {
                $this->failClosed($pageId, $postId, 'The saved announcement binding changed.');
                return self::committedUnavailable();
            }
            if (!Vis::authorScopeMatches($actorId, $pageId, self::savedAttribution($postId), $current)) {
                $this->failClosed($pageId, $postId, 'The saved announcement scope changed.');
                return self::committedUnavailable();
            }
            if ($bodyEdited && self::savedAttribution($postId) !== null) {
                ContentAttribution::restampBody($postId, $current);
            }
            if ($row->post_status === Verb::STATUS_PUBLIC) {
                update_post_meta($postId, Vis::META_AUTHORIZED_AT, $now);
                update_post_meta($postId, Vis::META_AUTHORIZED_USER_ID, (string) $actorId);
                $current = PagePowerAccess::requirePower($pageId, $actorId, PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS);
                $public = $this->repo->findPublic($pageId, $postId);
                if ($public === null
                    || !Vis::authorScopeMatches((int) $public->post_author, (int) $public->post_parent, self::savedAttribution($postId), $current)
                    || (is_string($public->archived_at) && trim($public->archived_at) !== '')
                ) {
                    $this->failClosed($pageId, $postId, 'The publication could not be confirmed.');
                    return self::committedUnavailable();
                }
                if (!self::commentsIntentMatches($postId, $commentsEnabled)) {
                    return self::committedUnavailable();
                }
                if ($emit) {
                    do_action('bcc_announcement_published', $actorId, $postId);
                    $current = PagePowerAccess::requirePower($pageId, $actorId, PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS);
                    $afterDelivery = $this->repo->findPublic($pageId, $postId);
                    if ($afterDelivery === null
                        || !Vis::authorScopeMatches((int) $afterDelivery->post_author, (int) $afterDelivery->post_parent, self::savedAttribution($postId), $current)
                        || (is_string($afterDelivery->archived_at) && trim($afterDelivery->archived_at) !== '')
                        || !self::commentsIntentMatches($postId, $commentsEnabled)
                    ) {
                        return self::committedUnavailable();
                    }
                }
            } elseif (!self::commentsIntentMatches($postId, $commentsEnabled)) {
                return self::committedUnavailable();
            }
            return ['ok' => true, 'id' => $postId, 'state' => (string) $row->post_status, 'context' => $current];
        } catch (\Throwable) {
            return self::committedUnavailable();
        }
    }

    /** @return array{ok:false,code:string,message:string,status:503,data:array{reason:'result_unavailable',committed:true}} */
    private static function committedUnavailable(): array
    {
        return [
            'ok' => false,
            'code' => self::ERR_UNAVAILABLE,
            'message' => 'The announcement result could not be confirmed. Refresh before trying again.',
            'status' => 503,
            'data' => ['reason' => 'result_unavailable', 'committed' => true],
        ];
    }

    /**
     * Marker write and read-back, shared by create(publish|schedule) and publish().
     *
     * ⚠⚠ THE FAIL-CLOSED CORE. If the marker cannot be written, the row is
     * reverted to draft and non-visibility is then MEASURED through the
     * repository's own public finder before 503 is returned. The revert is a
     * courtesy; the guarantee comes from predicate 3, which an absent marker
     * fails regardless of whether the revert succeeded.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null}|null $decision
     * @return array<string,mixed>
     */
    private function finishPublicationWrite(
        int $pageId,
        int $postId,
        ?array $decision,
        int $actorId,
        string $verb,
        string $now,
        ?PagePowerContext $context = null
    ): array {
        if (!$this->mayWrite($pageId, $actorId, $decision, $context)) {
            return self::deny();
        }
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
            return $this->readBackOrFail($pageId, $postId, $decision, $context);
        }

        $okAt   = update_post_meta($postId, Vis::META_AUTHORIZED_AT, $now) !== false;
        $okUser = update_post_meta($postId, Vis::META_AUTHORIZED_USER_ID, (string) $actorId) !== false;

        if (!$okAt || !$okUser) {
            return $this->failClosed($pageId, $postId, 'The publication authorization could not be recorded.');
        }

        $result = $this->readBackOrFail($pageId, $postId, $decision, $context);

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
            $leaked = $this->repo->findPublic($pageId, $postId) !== null;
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
     * @param array{decision: string, reason: string|null, operator_user_id: int|null}|null $decision
     * @return array<string,mixed>
     */
    private function readBackOrFail(int $pageId, int $postId, ?array $decision, ?PagePowerContext $context = null): array
    {
        // ⚠ The precedent is the Cosmos endpoint switch: "no DB error" is also
        // true for zero rows matched, so a write is not confirmed until a read
        // says the row holds the new state.
        try {
            $row = $this->ownRowOrNull($pageId, $decision, $postId, $context);
        } catch (RepositoryException|RepositoryReadFailure $e) {
            return self::fail(self::ERR_UNAVAILABLE, 'The write could not be confirmed.', 503);
        }
        if ($row === null) {
            return self::fail(self::ERR_UNAVAILABLE, 'The write could not be confirmed.', 503);
        }

        return ['ok' => true, 'id' => $postId, 'state' => (string) ($row->post_status ?? '')];
    }

    /**
     * @param array{decision: string, reason: string|null, operator_user_id: int|null}|null $decision
     */
    private function ownRowOrNull(int $pageId, ?array $decision, int $announcementId, ?PagePowerContext $context = null): ?\stdClass
    {
        if (!self::hasOneAuthority($decision, $context)) {
            return null;
        }
        if ($context !== null) {
            $row = $this->repo->findForActor($pageId, $context, $announcementId);
            if ($row === null) {
                return null;
            }
            $snapshot = self::savedAttribution($announcementId);
            return Vis::authorScopeMatches((int) $row->post_author, (int) $row->post_parent, $snapshot, $context) ? $row : null;
        }
        if ($decision === null) {
            return null;
        }
        try {
            return $this->repo->findForOwner($pageId, $decision, $announcementId);
        } catch (RepositoryException $e) {
            return null;
        }
    }

    /**
     * F-147: the page's published row, whoever wrote it. A read failure is a
     * 404 here exactly as in {@see self::ownRowOrNull()}.
     */
    private function publicRowOrNull(int $pageId, int $announcementId): ?\stdClass
    {
        try {
            return $this->repo->findPublic($pageId, $announcementId);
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
     * @param array{decision:string,reason:string|null,operator_user_id:int|null}|null $decision
     */
    private static function hasOneAuthority(?array $decision, ?PagePowerContext $context): bool
    {
        return ($decision === null) !== ($context === null);
    }

    /**
     * @param array{decision:string,reason:string|null,operator_user_id:int|null}|null $decision
     */
    private function mayWrite(int $pageId, int $actorId, ?array $decision, ?PagePowerContext $context): bool
    {
        if (!self::hasOneAuthority($decision, $context) || $pageId <= 0 || $actorId <= 0) {
            return false;
        }
        if ($context !== null) {
            return $context->actorId === $actorId && $context->pageId === $pageId
                && (!PageClaimRolePolicy::isOwnerRole($context->role) || $context->ownerUserId === $actorId)
                && $context->may(PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS);
        }
        return $decision !== null && $this->isOperator($decision) && self::legacyActor($decision) === $actorId;
    }

    /** @param array{decision:string,reason:string|null,operator_user_id:int|null} $decision */
    private static function legacyActor(array $decision): int
    {
        return (int) ($decision['operator_user_id'] ?? 0);
    }

    /**
     * @param callable(PagePowerContext):array<string,mixed> $write
     * @return array<string,mixed>
     */
    private function withMemberPower(int $pageId, int $actorId, callable $write): array
    {
        $committed = false;
        try {
            return PagePowerAccess::write($pageId, $actorId, PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS,
                static function (PagePowerContext $context) use ($write, &$committed): array {
                    try {
                        $result = $write($context);
                    } catch (RepositoryException) {
                        return self::fail(self::ERR_UNAVAILABLE, 'Announcements are temporarily unavailable.', 503);
                    }
                    $data = $result['data'] ?? null;
                    $committed = ($result['ok'] ?? false) === true
                        || (is_array($data) && ($data['committed'] ?? false) === true);
                    if (($result['ok'] ?? false) === true) {
                        if (!(($result['context'] ?? null) instanceof PagePowerContext)) {
                            $result['context'] = $context;
                        }
                    }
                    return $result;
                });
        } catch (RelationshipRefusal $e) {
            if ($committed) {
                return self::committedUnavailable();
            }
            return $e->status === 403 ? self::deny()
                : self::fail(self::ERR_UNAVAILABLE, 'Announcements are temporarily unavailable.', 503);
        } catch (RepositoryReadFailure) {
            if ($committed) {
                return self::committedUnavailable();
            }
            return self::fail(self::ERR_UNAVAILABLE, 'Announcements are temporarily unavailable.', 503);
        }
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
     * F-151: title and summary are PLAIN TEXT (contract §4.32: "plain text,
     * 1–200 / 1–300 chars"). wp_kses_post() was wrong for them: it stored
     * "Q&A" as "Q&amp;A" (shown literally, and counted against the limit) yet
     * still let tags like <b> through into a field the frontend renders as
     * text. sanitize_text_field() strips every tag and leaves entities alone;
     * the length is checked AFTER sanitizing.
     */
    private static function plainText(string $raw, int $max, bool $allowEmpty = false): ?string
    {
        $clean = trim(sanitize_text_field($raw));
        if ($clean === '' && !$allowEmpty) {
            return null;
        }
        if (mb_strlen($clean) > $max) {
            return null;
        }

        return $clean;
    }

    /**
     * Run a post write with core's kses removed from post_title and
     * post_excerpt ONLY (restored afterwards, whatever happens). Safe because
     * both were already reduced to tag-free plain text by plainText().
     * post_content keeps core kses — the body is Markdown that WP feeds,
     * PeepSo, digests and the REST raw field may render, so it stays filtered
     * (known Low: kses mangles Markdown autolinks `<https://…>` and code
     * samples containing `<…>`).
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
     * Owner Markdown keeps the existing filter. Team text uses the same
     * multiline sanitizer as delegated replies and is rendered as text.
     */
    private static function text(string $raw, int $max, bool $allowEmpty = false, bool $plain = false): ?string
    {
        $clean = trim($plain ? sanitize_textarea_field($raw) : wp_kses_post($raw));
        if ($clean === '' && !$allowEmpty) {
            return null;
        }
        if (mb_strlen($clean) > $max) {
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
    private function storeCommentsEnabled(int $postId, bool $enabled): bool
    {
        return update_post_meta($postId, Vis::META_COMMENTS_ENABLED, $enabled ? '1' : '0') !== false;
    }

    /** Confirms an explicit preference without inventing a stored default. */
    private function storeMemberCommentsEnabled(int $postId, bool $enabled, bool &$attempted): bool
    {
        $expected = $enabled ? '1' : '0';
        $before = AnnouncementRepository::writeStateFor($postId)['comments_enabled'];
        $attempted = true;
        $stored = $this->storeCommentsEnabled($postId, $enabled);
        $after = AnnouncementRepository::writeStateFor($postId)['comments_enabled'];
        return ($stored || self::metadataMatches($before, $expected)) && self::metadataMatches($after, $expected);
    }

    /**
     * Re-reads saved state: delivery hooks may change the same preference
     * between confirmations with otherwise identical arguments.
     * @phpstan-impure
     */
    private static function commentsIntentMatches(int $postId, ?bool $enabled): bool
    {
        return $enabled === null || self::metadataMatches(
            AnnouncementRepository::writeStateFor($postId)['comments_enabled'],
            $enabled ? '1' : '0'
        );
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
