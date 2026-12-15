<?php
/**
 * The three announcement capability scopes — api-contract-v1.md §4.32.11 —
 * as one pure decision, consumed by every announcement response.
 *
 * ── WHAT THIS CLASS IS FOR ───────────────────────────────────────────────
 * §4.32.11 splits capabilities into scopes that are deliberately distinct
 * TYPES rather than one optional bag:
 *
 *   (a) the feature gate            `Card.announcements` — presence IS the gate
 *   (b) owner-level, per PAGE       `can_create` · `can_manage`
 *   (c) row-level, per ANNOUNCEMENT `can_edit` · `can_pin` · `can_archive` ·
 *       `can_publish`
 *                                   `can_manage_comments` · `can_comment`
 *   (d) administrator, per ROUTE    `can_inspect_drafts` · `can_inspect_removed`
 *                                   `can_restore_comment`
 *
 * Each has its own producer below, and the types do not mix. The contract
 * puts two locks on that separation and both are structural here, not
 * commentary:
 *
 *   - `can_comment` MUST NEVER appear in the owner scope. A page-level
 *     "may comment" would authorize commenting on EVERY announcement,
 *     including archived ones and ones not yet published.
 *     {@see self::forOwnerScope()} cannot emit it: it has no row to decide
 *     it from.
 *   - `can_manage` AUTHORIZES NO ROW MUTATION. It opens the management
 *     surface and nothing more. {@see self::forRow()} re-derives every row
 *     capability from that row's own state, so an archived, draft or
 *     scheduled row cannot inherit permission from the page.
 *
 * ── ⚠⚠ THERE IS NO PUBLIC-RESPONSE PRODUCER, AND THAT IS THE POINT ───────
 * The public list and the rotator carry **no** `capabilities`, for any
 * viewer, INCLUDING the resolved operator. That is not enforced by a
 * conditional in this class — it is enforced by the ABSENCE of a method
 * that would produce them. A public serializer has nothing to call.
 *
 * A conditional would have been the obvious design and it is the wrong
 * one: a conditional can be inverted by a later edit, mis-ordered, or
 * reached with the wrong argument, and the failure mode is a private state
 * on a cacheable public response. Nothing can accidentally emit a shape
 * that has no producer.
 *
 * ── ⚠⚠ IT CONSUMES AN OWNERSHIP DECISION; IT NEVER RESOLVES ONE ──────────
 * Every producer takes the ARRAY returned by
 * {@see \BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority::decide()},
 * never a page id, never a user id, never a boolean.
 *
 * That is deliberate and it is the security property, not an ergonomic
 * choice:
 *
 *   - A `bool $isOperator` parameter would let any caller assert
 *     ownership. §4.32.2 forbids `post_author`, mirror claim rows, page
 *     metadata, PeepSo membership and denormalized read models as
 *     authorization inputs — and a boolean accepts all five without a
 *     trace.
 *   - A `(int $pageId, int $viewerId)` signature would make this class
 *     resolve ownership itself, giving the codebase a FIFTH answer to a
 *     question that already had four divergent ones. #319 exists precisely
 *     to collapse those.
 *   - Taking the decision array means the only way to get `true` out of
 *     here is to have obtained it from the single authority. The shape is
 *     also unforgeable in practice: PHPStan level 8 types the parameter,
 *     and a hand-built array with a literal operator decision is exactly
 *     as visible in review as a call to the authority would be.
 *
 * Consequence worth stating: this class is **pure**. No WordPress, no
 * PeepSo, no DB, no option read, no clock. The entire capability matrix is
 * unit-testable with no bootstrap, which is why the suite can be
 * exhaustive rather than representative.
 *
 * ── WHAT IT DELIBERATELY DOES NOT DECIDE ─────────────────────────────────
 * `can_comment` depends on things ownership says nothing about —
 * authentication, member standing, suspension, fraud lock. Those arrive as
 * a {@see self::forRow()} `$viewer` array, computed by the caller from the
 * existing standing services. This class owns the ORDER in which those
 * reasons are reported (§4.32.11's closed inventory) and nothing else:
 * inventing a standing check here would be a second implementation of
 * member standing.
 *
 * ⚠ **Reportability is now DECIDED, and this class changed accordingly.**
 * An earlier revision deliberately emitted no reporting capability,
 * because §4.32.15 carried reporting as an open proposal. §4.32.16 settled
 * it: announcements **are** reportable, through the moderation workflow
 * that already exists. So `can_report` is a row capability like the
 * others, and {@see self::REPORTABILITY_UNDECIDED} is now `false` rather
 * than deleted — a reader comparing revisions should be able to see the
 * flip was deliberate instead of finding the guard simply gone.
 *
 * Three things reporting is NOT, each stated because the natural
 * implementation gets one of them wrong:
 *
 *   - **Not a reaction.** Reactions and reporting were decided separately
 *     and in opposite directions. A reaction is approval; a report is an
 *     escalation. Neither answer follows from the other.
 *   - **Not an ownership question.** The operator is neither privileged
 *     nor forbidden, and the generic ownership reason must never be a
 *     report-gate denial.
 *   - **Not scoring, and not a hide.** No reputation, trust or fraud
 *     signal, and no automatic hiding. This class cannot cause either —
 *     it only describes a control — but the auto-hide exclusion that
 *     §4.32.16 requires lives in
 *     {@see \BCC\Trust\Core\Announcements\AnnouncementModerationPolicy}.
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Announcements;

use BCC\Trust\Core\Support\Permission;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\PagePowerContext;
use BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type Entry from \BCC\Trust\Core\Support\Permission
 */
final class AnnouncementCapabilityResolver
{
    // ── Row read-states this resolver understands (§4.32.13) ────────────

    public const STATUS_DRAFT     = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_BLOCKED   = 'blocked';

    /**
     * Capability reason codes (§4.32.11). These are CAPABILITY reasons —
     * why a control is disabled on a SUCCESSFUL read — not error codes.
     * §4.32.9 describes a rejected request. The spelling overlap is
     * intentional so the disabled control and the eventual 403 give the
     * same account.
     */
    public const REASON_ARCHIVED          = 'announcement_archived';
    public const REASON_NOT_PUBLISHED     = 'announcement_not_published';

    /**
     * ⚠⚠ THE ONE NEW REASON CODE IN THIS CHANGE, and it is unavoidable: no
     * existing code in §4.32.9 describes "this row is already live".
     * `announcement_not_published` is its exact opposite and
     * `announcement_archived` is a different, permanent condition.
     *
     * ⚠ It is added to the contract in the same batch, because §4.32.9's
     * inventory is closed and a client meeting an unrecognised reason takes its
     * own refusal path — an undocumented code would land as a disabled control
     * with no copy. The frontend handoff names it explicitly for that reason.
     */
    public const REASON_ALREADY_PUBLISHED = 'announcement_already_published';

    /**
     * F-307 B2 — an administrator took the notice down. Denies `can_edit` and
     * `can_pin` with NO unlock hint: the operator cannot undo a moderator's
     * takedown, so a hint would promise a path that does not exist.
     * `can_archive` is deliberately untouched (the owner may still archive).
     */
    public const REASON_MODERATION_HIDDEN = 'announcement_moderation_hidden';
    public const REASON_UNAVAILABLE       = 'announcement_unavailable';
    public const REASON_COMMENTS_DISABLED = 'comments_disabled';
    public const REASON_AUTH_REQUIRED     = 'auth_required';
    public const REASON_SUSPENDED         = 'suspended';
    public const REASON_FRAUD_LOCKED      = 'fraud_locked';
    public const REASON_FEATURE_DISABLED  = 'feature_disabled';

    /**
     * F-469: the viewer's standing could not be READ (`standing_known` is
     * false). Retryable: the comment POST answers 503 `bcc_unavailable` with
     * it, and the denial carries a hint saying so. Deliberately not
     * `suspended`, which a member below Neutral gets: a member whose tier
     * merely failed to load must not be told their account is suspended.
     */
    public const REASON_STANDING_UNREADABLE = 'unavailable';

    /** The standing-unreadable hint, shared by the capability and the POST. */
    public const STANDING_UNREADABLE_HINT = 'Your standing could not be checked right now. Please try again.';

    /**
     * ⚠ The one capability reason that is neither a standing fact nor an
     * availability fact. The report endpoint is idempotent per
     * (reporter, target), so a second report is ACCEPTED and changes
     * nothing — a client rendering the control as still-available would
     * invite an action with no effect.
     *
     * ⚠⚠ It is therefore VIEWER-DEPENDENT, which is a further reason
     * `can_report` cannot appear on a cacheable public response
     * (§4.32.11).
     */
    public const REASON_ALREADY_REPORTED  = 'already_reported';

    /**
     * The viewer wrote the thing they are asking to report.
     *
     * ⚠⚠ THIS CLOSES A DEAD CONTROL THAT WAS ALWAYS DEAD ON THE OWNER
     * SURFACE. `AnnouncementRepository`'s owner reads bind
     * `p.post_author = <resolved operator>`, so EVERY row an operator sees
     * on the owner list or as owner-detail was authored by that operator —
     * and `ContentReportService::fileReport()` refuses a self-report with
     * `400 "You can't report your own post."` So before this rung,
     * `can_report` was `allowed` on every row of the one surface where it
     * could never succeed.
     *
     * ⚠ It is the ROUTE's rung, in the route's position: `fileReport()`
     * checks suspension first, then validates, then resolves the target's
     * author and compares. So this sits after `suspended` / `fraud_locked`
     * and before `already_reported`, which is the throttle/duplicate rung
     * the route reaches afterwards.
     */
    public const REASON_OWN_CONTENT       = 'own_content';

    /**
     * The one wire reason for every ownership refusal, whatever the
     * underlying cause (§4.32.2). Re-exported from the authority rather
     * than re-declared so the two cannot drift: a second literal is how a
     * `claim_ambiguous` finds its way back onto the wire.
     */
    public const REASON_NOT_CLAIMER = ValidatorPageOperatorAuthority::PUBLIC_REASON;

    /**
     * The closed inventory of comment-gate denial reasons (§4.32.11).
     * Published as a constant so a test can assert the set, and so a new
     * reason cannot be introduced without appearing here — the frontend
     * keys distinct copy off each value and closes the composer on an
     * unrecognised one.
     *
     * @var list<string>
     */
    public const CAN_COMMENT_REASONS = [
        self::REASON_AUTH_REQUIRED,
        self::REASON_COMMENTS_DISABLED,
        self::REASON_ARCHIVED,
        self::REASON_UNAVAILABLE,
        self::REASON_SUSPENDED,
        self::REASON_FRAUD_LOCKED,
        self::REASON_FEATURE_DISABLED,
        self::REASON_STANDING_UNREADABLE,
    ];

    /**
     * The closed inventory of report-gate denial reasons (§4.32.16).
     *
     * ⚠ `announcement_archived` is deliberately ABSENT. An archived
     * announcement keeps its permalink and its public record (§4.32.6), so
     * it stays reportable. Archival closes authoring and commenting; it
     * does not retroactively make a notice unchallengeable.
     *
     * ⚠ The generic ownership reason is absent too. Reporting is not an
     * ownership question — and the operator is neither privileged nor
     * forbidden here.
     *
     * @var list<string>
     */
    public const CAN_REPORT_REASONS = [
        self::REASON_AUTH_REQUIRED,
        self::REASON_UNAVAILABLE,
        self::REASON_SUSPENDED,
        self::REASON_FRAUD_LOCKED,
        self::REASON_FEATURE_DISABLED,
        self::REASON_ALREADY_REPORTED,
        // ⚠ Added with the reporting route (§4.32.4). A client that has no
        // copy for it renders a DENIED capability, which hides the control —
        // the correct outcome here, so an un-updated client degrades to the
        // behaviour this rung exists to produce rather than to a wrong one.
        self::REASON_OWN_CONTENT,
    ];

    /**
     * ⚠ WAS the marker for an open product decision, and is now `false`
     * because §4.32.16 DECIDED it: announcements are reportable through the
     * existing moderation workflow.
     *
     * Kept rather than deleted, and kept as a constant rather than a
     * comment, because the test that used to assert "no reportability
     * capability has appeared" now asserts the opposite — and a reader
     * comparing the two revisions should be able to see that the flip was
     * deliberate rather than find the guard simply gone.
     */
    public const REPORTABILITY_UNDECIDED = false;

    // ── (b) Owner-level, per page ────────────────────────────────────────

    /**
     * `Card.announcements` — the whole block, or `null`.
     *
     * Returning `null` is the feature-OFF answer and it is NOT the same as
     * returning the block with everything denied. §4.32.11: presence of
     * the block is the gate, so an emitted-but-denied block would make the
     * client mount the surface and issue requests that are all going to
     * 404. The caller omits the key entirely on `null`.
     *
     * ⚠ The two entries are page-scoped and authorize nothing on any row.
     * The comment gate is structurally absent — there is no row here to
     * decide it from.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     *        as returned by ValidatorPageOperatorAuthority::decide()
     * @param bool $featureEnabled the `bcc_announcements_enabled` option
     * @param PagePowerContext|null $context fresh context for this invocation's viewer/page
     *
     * @return array{capabilities: array{can_create: Entry, can_manage: Entry}}|null
     */
    public static function forOwnerScope(array $decision, bool $featureEnabled, ?PagePowerContext $context = null): ?array
    {
        if (!$featureEnabled) {
            return null;
        }

        // Legacy callers omit context. An evaluated null is a denied current
        // read and must never fall back to an earlier ownership decision.
        $isOperator = (func_num_args() === 2 || $context !== null) && self::isOperator($decision, $context);
        if (!$isOperator && $context?->may(PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS) !== true) {
            // The block is still emitted without management power: the feature
            // is on, so the public bar and tab must render. Only the owner
            // affordances are denied, and with the generic reason.
            $denied = Permission::deny(self::REASON_NOT_CLAIMER);
            return ['capabilities' => ['can_create' => $denied, 'can_manage' => $denied]];
        }

        return [
            'capabilities' => [
                'can_create' => Permission::allow(),
                'can_manage' => Permission::allow(),
            ],
        ];
    }

    // ── (c) Row-level, per announcement ──────────────────────────────────

    /**
     * The five row capabilities for one announcement.
     *
     * Emitted only by announcement-scoped responses — detail, owner-list
     * rows, and (for the comment gate) the comments page. Never by a
     * public list, which has no producer at all.
     *
     * `$row` is the announcement's own state, already read from storage:
     *   - `status`            one of the four §4.32.13 READ states
     *   - `is_archived`       bool
     *   - `comments_enabled`  bool
     *   - `author_user_id`    int   (the self-report rung, and — F-147 — the
     *                                 author-only rung of edit / pin / publish)
     *   - `moderation_hidden` bool  (F-307 B2: an administrator took it down;
     *                                 closes edit and pin, not archive)
     *
     * `$viewer` is the viewer's standing, computed by the caller from the
     * existing services — this class performs no standing check:
     *   - `authenticated`  bool
     *   - `suspended`      bool
     *   - `fraud_locked`   bool
     *   - `good_standing`  bool  (member standing for commenting)
     *   - `standing_known` bool  (F-469: false when the standing could not
     *                              be read; commenting answers `unavailable`)
     *   - `user_id`        int   (for the report gate's self-report rung)
     *
     * ⚠ `author_user_id` and `user_id` are capability INPUTS and must never
     * reach the wire: §4.32.2 forbids `post_author` on an announcement
     * payload, and the whole point of the ownership-reason discipline is
     * that a response never discloses who the operator is. The view service
     * passes the author into this array and NOT into the view-model.
     *
     * Missing keys fail closed: an absent `authenticated` reads as not
     * authenticated, an absent `is_archived` reads as archived. A partial
     * array is a caller bug, and the safe interpretation of a caller bug
     * is the most restrictive one.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     * @param array<string, mixed> $row
     * @param array<string, mixed> $viewer
     *
     * @return array{
     *     can_edit: Entry, can_pin: Entry, can_archive: Entry, can_publish: Entry,
     *     can_manage_comments: Entry, can_comment: Entry, can_report: Entry
     * }
     */
    public static function forRow(
        array $decision,
        array $row,
        array $viewer,
        bool $featureEnabled,
        ?PagePowerContext $context = null
    ): array {
        // Context belongs to this invocation's viewer/page. A supplied live
        // context supersedes an earlier ownership decision, never extends it.
        $sameContext = $context !== null && $context->actorId > 0 && $context->pageId > 0
            && self::id($viewer, 'user_id') === $context->actorId
            && self::id($row, 'page_id') === $context->pageId;
        $isOperator = (func_num_args() === 4 || $sameContext) && self::isOperator($decision, $context);
        $teamMayPublish = $sameContext && $context->may(PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS);
        $archived   = self::flag($row, 'is_archived', true);   // absent ⇒ archived
        $published  = self::status($row) === self::STATUS_PUBLISHED;
        // F-307 B2: absent ⇒ taken down, the restrictive reading like every
        // other row flag. It only ever narrows edit and pin.
        $takenDown  = self::flag($row, 'moderation_hidden', true);

        // ⚠⚠ F-147: EDIT, PIN AND PUBLISH ARE AUTHOR-ONLY; ARCHIVE IS NOT.
        // After a claim hand-over the current operator sees the previous
        // operator's notices on the detail read. Archive is open to them
        // (AnnouncementWriteService::archive() falls back to the page's public
        // row), but edit, pin and publish still resolve the row through the
        // author-bound findForOwner() and answer 404 — so those three must
        // not advertise a control the route refuses.
        //
        // Authorship only narrows an existing operator/delegated grant. It
        // never supplies authority; an absent author or context fails closed.
        $isAuthor = $context === null
            ? $isOperator && self::authoredByOperator($decision, $row)
            : ($isOperator || $teamMayPublish) && self::id($row, 'author_user_id') === $context->actorId;

        return [
            'can_edit'            => self::edit($isAuthor, $archived, $takenDown, $featureEnabled),
            'can_pin'             => self::pin($isAuthor, $archived, $published, $takenDown, $featureEnabled),
            // ⚠⚠ NARROWED WITH THE ROUTE, and it has to be. The archive route
            // refuses any non-published row (§4.32.6), so leaving this as a
            // plain owner action would hand a client a permitted capability for
            // a request that answers 409 — a control that draws, clicks and
            // fails. Every dead control found in this feature hid a second
            // defect behind it, so the capability and the route move together.
            //
            // The ladder is `pin()`'s, reused rather than copied: both answer
            // the same question — may this operator act on a PUBLISHED, live
            // row — and both return `announcement_not_published` for the same
            // condition, so a client renders them identically.
            'can_archive'         => self::publishedOwnerAction(
                $isOperator || ($teamMayPublish && $isAuthor),
                $archived,
                $published,
                $featureEnabled
            ),
            // ⚠ STAYS TRUE ON AN ARCHIVED ROW. §4.32.7 keeps an archived
            // discussion visible and read-only while operator moderation
            // remains available — a closed discussion nobody can clean up
            // is worse than a closed discussion.
            // ⚠⚠ `can_publish` IS NOT DERIVED FROM `can_edit`, and must never be.
            // They diverge on the two states that matter most: a PUBLISHED row
            // is editable and cannot be published again, and an ARCHIVED row is
            // neither. A client inferring publication permission from `can_edit`
            // would draw Publish on a live notice and get `409 Already
            // published.` — and would be guessing at an authorization answer the
            // server already knows.
            //
            // The rungs below are the publish ROUTE's own rungs, in its order.
            // `AnnouncementWriteService::publish()` refuses, in sequence:
            // a non-operator (403 via a FRESH authority resolution), a row that
            // is not the operator's own (404), an archived row
            // (409 "An archived announcement cannot be published."), and a row
            // already published (409 "Already published."). Everything else —
            // draft, scheduled, and blocked as the permitted recovery path —
            // proceeds. This capability answers the same question the route
            // answers, so the two cannot disagree about a row.
            'can_publish'         => self::publish($isAuthor, $archived, $published, $featureEnabled),
            'can_manage_comments' => self::manageComments($isOperator || $teamMayPublish, $featureEnabled),
            'can_comment'         => self::comment($row, $viewer, $archived, $published, $featureEnabled),
            // ⚠ NOT gated on $archived. §4.32.6 keeps an archived
            // announcement publicly readable at its permalink, so it stays
            // challengeable. The report gate is the only row capability
            // that survives archival alongside moderation.
            'can_report'          => self::report($row, $viewer, $published, $featureEnabled),
        ];
    }

    /**
     * The comment gate alone, for the comments response.
     *
     * §4.32.11: the gate travels on the COMMENTS response, not on the
     * announcement, and is returned on **every page** so an archive that
     * happens mid-scroll is reflected rather than the value page 1 was
     * built with. Returning a one-key map rather than the full five keeps
     * the comments response from carrying owner affordances it has no
     * surface for.
     *
     * @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision
     * @param array<string, mixed> $row
     * @param array<string, mixed> $viewer
     *
     * @return array{can_comment: Entry}
     */
    public static function forCommentsResponse(
        array $decision,
        array $row,
        array $viewer,
        bool $featureEnabled
    ): array {
        $full = self::forRow($decision, $row, $viewer, $featureEnabled);
        return ['can_comment' => $full['can_comment']];
    }

    // ── (d) Administrator — a separate object, never merged ──────────────

    /**
     * Administrator rights (§4.32.2): inspection, comment restoration and —
     * F-147, user decision 2026-11-11 — archiving any published notice
     * (`can_archive_any`). An administrator may not create, edit, schedule,
     * publish or pin, and may not act as the operator.
     *
     * ⚠ This is a THIRD object, never merged into the owner or row scopes.
     * An administrator who is independently the resolved operator gets
     * operator rights through {@see self::forOwnerScope()} and
     * {@see self::forRow()} in the normal way — never through an override
     * here. So `forRow()` deliberately takes no "is administrator" flag:
     * there is no code path by which being an administrator raises a row
     * capability.
     *
     * @return array{
     *     can_inspect_drafts: Entry, can_inspect_removed: Entry,
     *     can_restore_comment: Entry, can_archive_any: Entry
     * }
     */
    public static function forAdministrator(bool $isAdministrator, bool $featureEnabled): array
    {
        if (!$featureEnabled || !$isAdministrator) {
            $reason = $featureEnabled ? self::REASON_NOT_CLAIMER : self::REASON_FEATURE_DISABLED;
            $denied = Permission::deny($reason);
            return [
                'can_inspect_drafts'  => $denied,
                'can_inspect_removed' => $denied,
                'can_restore_comment' => $denied,
                'can_archive_any'     => $denied,
            ];
        }

        return [
            'can_inspect_drafts'  => Permission::allow(),
            'can_inspect_removed' => Permission::allow(),
            'can_restore_comment' => Permission::allow(),
            'can_archive_any'     => Permission::allow(),
        ];
    }

    // ── internals ────────────────────────────────────────────────────────

    /**
     * ⚠ Reads the decision ARRAY, and only the one shape the authority
     * emits. A supplied live context instead supplies the current role;
     * an earlier decision cannot promote a current team member to owner.
     *
     * @param array<string, mixed> $decision
     */
    private static function isOperator(array $decision, ?PagePowerContext $context = null): bool
    {
        if ($context !== null) {
            return PageClaimRolePolicy::isOwnerRole($context->role)
                && $context->ownerUserId === $context->actorId;
        }
        return ($decision['decision'] ?? null) === ValidatorPageOperatorAuthority::DECISION_OPERATOR;
    }

    /**
     * The ladder for an owner action that needs no publication rung — which,
     * since the archive route began refusing unpublished rows, is `can_edit`
     * alone.
     *
     * ⚠ This docblock read "Edit and archive share a ladder exactly, so they
     * share a producer" and that stopped being true: archive moved to
     * {@see self::publishedOwnerAction()} alongside pin. Corrected here rather
     * than left as a comment describing a sharing that no longer happens —
     * the original point still stands, it just now applies to the OTHER pair.
     *
     * @return Entry
     */
    private static function ownerAction(bool $isOperator, bool $archived, bool $featureEnabled): array
    {
        if (!$featureEnabled) {
            return Permission::deny(self::REASON_FEATURE_DISABLED);
        }
        if (!$isOperator) {
            return Permission::deny(self::REASON_NOT_CLAIMER);
        }
        if ($archived) {
            // No unlock hint: archive is one-way (§4.32.6), so there is no
            // action the operator could take to re-enable this. A hint
            // here would promise a path that does not exist.
            return Permission::deny(self::REASON_ARCHIVED);
        }
        return Permission::allow();
    }

    /**
     * Pin carries one rung the others do not: an unpublished row cannot be
     * pinned, because pinning promotes a row on the public validator page
     * and a draft has nothing to promote.
     *
     * ⚠ Archived is checked BEFORE published. An archived announcement was
     * published once and is automatically unpinned (§4.32.6); reporting it
     * as not-published would be false, and would send the client the one
     * reason that implies "publish it and try again".
     *
     * @return Entry
     */
    private static function pin(
        bool $isOperator,
        bool $archived,
        bool $published,
        bool $takenDown,
        bool $featureEnabled
    ): array {
        // F-307 B2: the takedown rung sits right after archival — after the
        // feature / ownership / archival rungs (reused from ownerAction(), not
        // re-typed) and BEFORE publication. Like archival it is a condition
        // the operator cannot fix, so it outranks the one they can.
        $base = self::ownerAction($isOperator, $archived, $featureEnabled);
        if ($base['allowed'] !== true) {
            return $base;
        }
        if ($takenDown) {
            return Permission::deny(self::REASON_MODERATION_HIDDEN);
        }

        // Delegates: `can_pin` and `can_archive` are the same ladder past the
        // takedown rung (archive is NOT closed by a takedown), and §11 forbids
        // a parallel implementation of logic that already exists. Kept as a
        // named method because the capability it answers is named, and
        // because its callers and tests address it by name.
        return self::publishedOwnerAction($isOperator, $archived, $published, $featureEnabled);
    }

    /**
     * `can_edit` — {@see self::ownerAction()} plus the F-307 B2 takedown rung,
     * placed after archival (both are conditions the operator cannot undo;
     * archival is checked first because it is permanent). No unlock hint.
     *
     * @return Entry
     */
    private static function edit(
        bool $isOperator,
        bool $archived,
        bool $takenDown,
        bool $featureEnabled
    ): array {
        $base = self::ownerAction($isOperator, $archived, $featureEnabled);
        if ($base['allowed'] !== true || !$takenDown) {
            return $base;
        }

        return Permission::deny(self::REASON_MODERATION_HIDDEN);
    }

    /**
     * `can_publish` — may this operator move this row to published NOW.
     *
     * ⚠ The inverse of {@see self::publishedOwnerAction()} on its last rung: pin
     * and archive need a row that IS published, publish needs one that is NOT.
     * Written as its own ladder rather than a negation, because the reason codes
     * differ and a negated producer would have to invent one.
     *
     * ⚠⚠ A blocked row is PUBLISHABLE, deliberately. §4.32.17's arm C forces a
     * row back to draft when operator authority lapsed at publication time, and
     * `publish()` clears that marker — but only after its own operator check
     * passes, so the recovery is not a bypass. A capability that refused blocked
     * rows would hide the one route back from a state the operator did not
     * choose. Since `status()` reports `blocked` and not `published`, the
     * `!$published` rung admits it without a special case.
     *
     * ⚠ `announcement_archived` on an archived row, with no unlock hint:
     * archival is one-way, so there is no action that would re-enable this.
     * And `announcement_not_published` would be exactly the wrong code here —
     * it describes the condition that PERMITS publishing.
     *
     * @return Entry
     */
    private static function publish(
        bool $isOperator,
        bool $archived,
        bool $published,
        bool $featureEnabled
    ): array {
        if (!$featureEnabled) {
            return Permission::deny(self::REASON_FEATURE_DISABLED);
        }
        if (!$isOperator) {
            return Permission::deny(self::REASON_NOT_CLAIMER);
        }
        if ($archived) {
            return Permission::deny(self::REASON_ARCHIVED);
        }
        if ($published) {
            // Already live. `announcement_archived` is not it and
            // `announcement_not_published` is its opposite, so this is the one
            // rung in the row block that needs a code of its own.
            return Permission::deny(self::REASON_ALREADY_PUBLISHED);
        }
        return Permission::allow();
    }

    /**
     * The ladder for an owner action that requires a PUBLISHED, unarchived row.
     *
     * Order is load-bearing and is the same order the routes apply: the feature
     * switch first (an off feature is not an ownership question), then
     * ownership, then archival, then publication. Reversing the last two would
     * report `announcement_not_published` for an archived draft, naming the
     * condition the operator cannot fix instead of the one that is permanent.
     *
     * @return Entry
     */
    private static function publishedOwnerAction(
        bool $isOperator,
        bool $archived,
        bool $published,
        bool $featureEnabled
    ): array {
        if (!$featureEnabled) {
            return Permission::deny(self::REASON_FEATURE_DISABLED);
        }
        if (!$isOperator) {
            return Permission::deny(self::REASON_NOT_CLAIMER);
        }
        // ⚠ The next two rungs are ORDER-SENSITIVE and their order is pinned by
        // M3 of scripts/tests/announcement-capability-mutation-controls.sh,
        // which swaps them and requires a named test to die. The comment sits
        // ABOVE the block rather than inside it for that reason: M3 anchors on
        // the exact statement sequence, and a comment between `if ($archived)`
        // and its `return` silently breaks the control — reported `broken`,
        // which is a control that tests nothing. It did exactly that once.
        //
        // Archival outranks publication because archival cannot be undone
        // (§4.32.6) while publication can; naming the fixable condition on a
        // row that is permanently closed would promise a path that is gone.
        // No unlock hint on the archived rung, for the same reason.
        if ($archived) {
            return Permission::deny(self::REASON_ARCHIVED);
        }
        if (!$published) {
            return Permission::deny(self::REASON_NOT_PUBLISHED);
        }
        return Permission::allow();
    }

    /**
     * Moderation survives archival — the one row capability that does.
     *
     * @return Entry
     */
    private static function manageComments(bool $isOperator, bool $featureEnabled): array
    {
        if (!$featureEnabled) {
            return Permission::deny(self::REASON_FEATURE_DISABLED);
        }
        if (!$isOperator) {
            return Permission::deny(self::REASON_NOT_CLAIMER);
        }
        return Permission::allow();
    }

    /**
     * The comment gate. Reasons are reported in a FIXED order, because two
     * conditions can hold at once and the client renders distinct copy per
     * reason — so which one wins is contract, not an implementation
     * detail.
     *
     * Order, most structural first:
     *   1. feature off       — nothing about this surface exists
     *   2. not available     — not published/due, so there is no discussion
     *   3. archived          — the discussion exists and is read-only
     *   4. comments disabled — the operator switched this one off
     *   5. auth required     — a signed-in viewer could comment
     *   6. suspended         — this viewer specifically may not
     *   7. fraud locked      — likewise
     *   8. standing          — likewise, reported as `suspended` (see below)
     *
     * ⚠ Ownership is NOT a rung. An operator is not privileged here, and
     * the generic ownership reason must never appear as a comment-gate
     * reason: it is not in §4.32.11's closed inventory, and emitting it
     * would tell an ordinary member that commenting is an ownership
     * question. Members comment; operators are members too.
     *
     * ⚠ Rungs 2 and 3 come BEFORE the viewer rungs on purpose. They are
     * facts about the announcement and are identical for every viewer, so
     * reporting them first keeps an anonymous reader from learning
     * anything viewer-specific — and keeps the reason stable across
     * viewers for a cacheable surface.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $viewer
     *
     * @return Entry
     */
    private static function comment(
        array $row,
        array $viewer,
        bool $archived,
        bool $published,
        bool $featureEnabled
    ): array {
        if (!$featureEnabled) {
            return Permission::deny(self::REASON_FEATURE_DISABLED);
        }
        if (!$published) {
            return Permission::deny(self::REASON_UNAVAILABLE);
        }
        if ($archived) {
            return Permission::deny(self::REASON_ARCHIVED);
        }
        if (!self::flag($row, 'comments_enabled', false)) {
            return Permission::deny(self::REASON_COMMENTS_DISABLED);
        }
        if (!self::flag($viewer, 'authenticated', false)) {
            return Permission::deny(
                self::REASON_AUTH_REQUIRED,
                'Sign in to join the discussion.'
            );
        }
        if (self::flag($viewer, 'suspended', true)) {
            return Permission::deny(self::REASON_SUSPENDED);
        }
        if (self::flag($viewer, 'fraud_locked', true)) {
            return Permission::deny(self::REASON_FRAUD_LOCKED);
        }
        if (!self::flag($viewer, 'standing_known', false)) {
            // F-469: the standing could not be READ. Its own retryable reason
            // (added to §4.32.11's closed inventory) with a hint the frontend
            // renders, so a member whose tier failed to load is not told
            // their account is suspended. Below the two known facts above, so
            // a suspension still reads as one.
            return Permission::deny(self::REASON_STANDING_UNREADABLE, self::STANDING_UNREADABLE_HINT);
        }
        if (!self::flag($viewer, 'good_standing', false)) {
            // ⚠ Reported as `suspended`, not as a new code. §4.32.11's
            // inventory has no "below Neutral" entry. The frontend closes the
            // composer on an unrecognised reason and shows the server hint
            // (or its generic fallback), so a new code would need copy the
            // frontend doesn't have yet. Standing and suspension present
            // identically to a member: "you may not post right now".
            return Permission::deny(self::REASON_SUSPENDED);
        }
        return Permission::allow();
    }

    /**
     * The report gate (§4.32.16).
     *
     * Fixed order, same discipline as the comment gate:
     *   1. feature off       — nothing about this surface exists
     *   2. not available     — not published/due, so there is nothing public
     *                          to escalate; a draft is only visible to its
     *                          own author
     *   3. auth required     — a signed-in viewer could report
     *   4. suspended         — this viewer specifically may not
     *   5. fraud locked      — likewise
     *   6. already reported  — accepted, but would change nothing
     *
     * ⚠⚠ ARCHIVED IS NOT A RUNG, and that is the difference from
     * {@see self::comment()}. An archived announcement keeps its permalink
     * and its public record, so it remains reportable — archival closes
     * authoring and commenting, it does not make a published notice
     * unchallengeable.
     *
     * ⚠ OWNERSHIP IS NOT A RUNG EITHER, in both directions. The operator is
     * not privileged, and the generic ownership reason must never appear
     * here — but the operator is not FORBIDDEN from reporting their own
     * announcement either. That is a strange act, not an unsafe one, and a
     * server that special-cased it would be making a product judgement the
     * contract did not ask for.
     *
     * ⚠ `good_standing` is NOT a rung. Commenting asks for standing because
     * it writes public prose; reporting writes nothing public and is how a
     * member in poor standing escalates something genuinely wrong. Gating it
     * on standing would silence exactly the reporters least able to be heard
     * another way. Suspension and fraud lock still close it, because those
     * are abuse states rather than reputation ones.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $viewer
     *
     * @return Entry
     */
    private static function report(
        array $row,
        array $viewer,
        bool $published,
        bool $featureEnabled
    ): array {
        if (!$featureEnabled) {
            return Permission::deny(self::REASON_FEATURE_DISABLED);
        }
        if (!$published) {
            return Permission::deny(self::REASON_UNAVAILABLE);
        }
        if (!self::flag($viewer, 'authenticated', false)) {
            return Permission::deny(
                self::REASON_AUTH_REQUIRED,
                'Sign in to report this announcement.'
            );
        }
        if (self::flag($viewer, 'suspended', true)) {
            return Permission::deny(self::REASON_SUSPENDED);
        }
        if (self::flag($viewer, 'fraud_locked', true)) {
            return Permission::deny(self::REASON_FRAUD_LOCKED);
        }

        // ⚠⚠ THE SELF-REPORT RUNG — the one that made this capability honest.
        // `ContentReportService::fileReport()` refuses a self-report, and the
        // owner reads bind `post_author` to the resolved operator, so without
        // this every owner-surface row advertised a report the server would
        // reject.
        //
        // ⚠ BOTH ids must be POSITIVE for the match to count. A zero author
        // (an unreadable `post_author`) must not collide with a zero viewer
        // (anonymous) and deny a stranger the report control — and an
        // anonymous viewer is already denied by the `authenticated` rung
        // above, so the only effect of a loose comparison would be a wrong
        // reason on a row nobody can report anyway.
        $authorId = self::id($row, 'author_user_id');
        $viewerId = self::id($viewer, 'user_id');
        if ($authorId > 0 && $authorId === $viewerId) {
            return Permission::deny(self::REASON_OWN_CONTENT);
        }

        if (self::flag($viewer, 'already_reported', false)) {
            return Permission::deny(self::REASON_ALREADY_REPORTED);
        }
        return Permission::allow();
    }

    /**
     * Read a boolean that may be absent, mistyped, or arrive from a cache
     * or a decoded payload.
     *
     * `$absent` is the value a MISSING or non-boolean key takes, and every
     * caller passes the restrictive one: `is_archived` absent means
     * archived, `comments_enabled` absent means closed, `authenticated`
     * absent means anonymous. ⚠ Strict boolean comparison, never truthy —
     * the string "false", the string "0" and the empty array are each
     * truthy or castable in a direction someone will find surprising.
     *
     * @param array<string, mixed> $source
     */
    private static function flag(array $source, string $key, bool $absent): bool
    {
        $value = $source[$key] ?? null;
        if (!is_bool($value)) {
            return $absent;
        }
        return $value;
    }

    /**
     * The row's READ state. An unrecognised or missing status is NOT
     * published — a row whose state this class has not been taught is a
     * row whose publication cannot be vouched for.
     *
     * ⚠ `blocked` deliberately lands here as "not published", which is
     * what it is: §4.32.13 defines it as a row forced to `publish`
     * WITHOUT a valid publication-authorization marker and moved to a
     * non-public state. Treating it as published would hand the client
     * capabilities over exactly the row the reconciler flagged.
     *
     * @param array<string, mixed> $row
     */
    private static function status(array $row): string
    {
        $status = $row['status'] ?? null;
        if (!is_string($status)) {
            return self::STATUS_DRAFT;
        }
        return in_array($status, [
            self::STATUS_DRAFT,
            self::STATUS_SCHEDULED,
            self::STATUS_PUBLISHED,
            self::STATUS_BLOCKED,
        ], true) ? $status : self::STATUS_DRAFT;
    }

    /**
     * F-147: the resolved operator wrote this row. Both ids must be positive
     * — a zero author (unreadable `post_author`) never matches.
     *
     * @param array<string, mixed> $decision
     * @param array<string, mixed> $row
     */
    private static function authoredByOperator(array $decision, array $row): bool
    {
        $operatorId = self::id($decision, 'operator_user_id');
        $authorId   = self::id($row, 'author_user_id');

        return $operatorId > 0 && $authorId === $operatorId;
    }

    /**
     * A non-negative id from a capability input array.
     *
     * ⚠ ABSENT, NULL, NON-NUMERIC AND NEGATIVE ALL READ AS 0, and 0 never
     * matches — see the rung. This is the one place in the class where the
     * fail-closed default is permissive, and it is deliberate: the
     * restrictive reading of an unreadable author id would be to deny every
     * viewer the report control on that row, which would suppress the
     * challenge §4.32.6 exists to preserve. Denying a report is not the safe
     * direction; refusing to disclose is, and that is the route's job.
     *
     * ⚠ Accepts a numeric STRING because `post_author` comes back from MySQL
     * as one.
     *
     * @param array<string, mixed> $source
     */
    private static function id(array $source, string $key): int
    {
        $value = $source[$key] ?? null;

        if (!is_int($value) && !(is_string($value) && $value !== '' && ctype_digit($value))) {
            return 0;
        }

        $id = (int) $value;

        return $id > 0 ? $id : 0;
    }}
