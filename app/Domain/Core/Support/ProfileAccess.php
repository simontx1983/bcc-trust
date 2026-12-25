<?php
/**
 * ProfileAccess — the profile-wide visibility gate for per-user reads.
 *
 * Answers one question: may the CURRENT viewer read anything about this
 * user's profile? Every per-user public REST surface asks it before
 * composing a payload, so a member who sets their profile to
 * "only me" or "friends" is actually private instead of merely
 * appearing so in a settings screen.
 *
 * Before this existed, `usr_profile_acc` was WRITTEN by
 * {@see \BCC\Trust\Core\REST\MyProfilePrefsEndpoint} and READ by nothing
 * that made an access decision — `PeepSoUser::is_accessible*` was called
 * zero times anywhere in this plugin. The setting was inert.
 *
 * ── Why this delegates instead of implementing the ladder ────────────
 *
 * PeepSo already owns the ladder, and it already encodes two rules this
 * codebase would otherwise have to restate. `PeepSoUser::is_accessible_static`
 * (peepso/classes/user.php) does, in order:
 *
 *   1. TRUE when `get_current_user_id() === $userId`  — OWNER EXEMPT
 *   2. PeepSo's own staff step (not used here, see below)
 *   3. switch: 0 and ACCESS_PUBLIC (10) → TRUE;
 *      ACCESS_MEMBERS (20) → `is_user_logged_in()`;
 *      ACCESS_PRIVATE (40) → FALSE
 *   4. `apply_filters('peepso_user_is_accessible', $ret, $acc, $userId)`
 *
 * Level 30 is deliberately absent from that switch, so `$ret` is FALSE
 * when it reaches the filter — i.e. 30 FAILS CLOSED unless something
 * grants it. What grants it is peepso-friends, which registers that
 * filter at priority 10 and returns
 * `PeepSoFriendsModel::are_friends($userId, get_current_user_id())`.
 * ⚠ 30 is `PeepSoFriendsPlugin::ACCESS_FRIENDS` — defined in
 * peepso-friends, NOT in PeepSo core, which declares only 10, 20 and 40.
 *
 * So delegating buys owner-exempt and friends-aware 30 for free, and keeps
 * this gate on the same rungs as the gates PeepSo applies on its own
 * surfaces (messages, user search, the friends list).
 *
 * ⚠ STAFF IS THE ONE THING NOT DELEGATED. Private profiles and lists are
 * open to site administrators only (`manage_options`), and
 * {@see viewerIsExemptFromVisibility()} is the one definition. Every other
 * viewer is judged on steps 1, 3 and 4.
 *
 * ── Relationship to PeepSoAlbumAccess ───────────────────────────────
 *
 * {@see PeepSoAlbumAccess} is the sibling gate for ALBUMS and it DOES
 * implement the ladder inline, over `pho_album_acc`. The two are
 * deliberately different, and both are correct for their job:
 *
 *   - Albums gate a per-ALBUM column, and a page of albums is filtered in
 *     a loop, so `canView()` takes `$isFriend` already resolved (once per
 *     request, via {@see PeepSoFriendGate}) rather than re-querying the
 *     friend graph per row.
 *   - Albums have NO admin exemption. Profiles need one.
 *   - Albums treat an unknown enum (including 0) as owner-only; PeepSo's
 *     own ladder treats 0 as public. For `usr_profile_acc` the schema
 *     default is 10, so 0 should not occur — but where it does, PeepSo's
 *     reading is the one that governs the user's other surfaces, which is
 *     the behaviour a profile gate must match.
 *
 * ⚠⚠ THE TWO GATES STACK, THEY DO NOT REPLACE EACH OTHER. An album read
 * must pass BOTH: this profile-level gate (may the viewer see this person
 * at all?) and `PeepSoAlbumAccess::canView` (may they see this particular
 * album?). A public album belonging to an "only me" profile was reachable
 * before precisely because only the second question was being asked.
 *
 * ── Fail-closed posture ─────────────────────────────────────────────
 *
 * Every uncertain path DENIES:
 *   - no PeepSo → deny. Same choice as
 *     {@see \BCC\Trust\Core\Services\Mentions\MentionPolicy}: no PeepSo
 *     means no privacy filter, so rejecting beats risking a leak.
 *   - a non-numeric stored level → deny.
 *   - a failed friend lookup → deny, and this one is PeepSo's doing
 *     rather than ours: `are_friends()` runs `$wpdb->get_var()` and
 *     returns FALSE when the result `is_null`. `get_var` yields null both
 *     for "no friendship row" and for a DB ERROR, so the two are
 *     indistinguishable — and both land on deny, which is the safe
 *     direction for a gate.
 *
 * ⚠ Note the deliberate asymmetry with
 * `MyProfilePrefsEndpoint::readProfileAccessibility()`, which returns 10
 * (public) when PeepSo is missing. That one REPORTS the owner their own
 * setting, where defaulting to the schema default is right. This one
 * DECIDES access, where the same default would be a leak.
 *
 * @package BCC\Trust\Core\Support
 * @since F-02 (profile-visibility enforcement)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Core\Repositories\UserMetaRepository;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

final class ProfileAccess
{
    /**
     * Machine-readable refusal reason, carried in `error.data.reason` so
     * the frontend can render "This profile is private" instead of a
     * generic permission error. Part of the §9 contract.
     */
    public const REASON_PRIVATE = 'profile_private';

    /**
     * user_meta key behind "Show my groups on my profile" (F-270).
     * ⚠ Absent = ON; see {@see showsGroupsOnProfile()}.
     */
    public const META_SHOW_GROUPS = 'bcc_show_groups_on_profile';

    /**
     * F-341 PR 3 — individual Halls the owner has hidden from their
     * profile while the Halls section itself stays SHOWN.
     *
     * Stored as a list of group ids. ABSENT MEANS NOTHING IS HIDDEN, the
     * same absent-means-permissive convention as every other F-341 key,
     * so no existing profile changes until its owner opts out.
     */
    public const META_HIDDEN_HALL_IDS = 'bcc_hidden_hall_ids';

    /**
     * Largest hide-list the WRITE path will store.
     *
     * ⚠⚠ ENFORCED ON WRITE, NEVER ON READ, and the asymmetry is the
     * point. For a DENY list, truncating is the unsafe direction: it
     * would silently un-hide the Halls past the cap and publish exactly
     * what the member asked to hide. So
     * {@see hiddenHallIdsOrUnknown()} returns everything stored, however
     * long, and the endpoint refuses to store more than this.
     *
     * ⚠ The same reasoning is why that reader can answer NULL (F-610). A
     * read that failed is not an empty deny list: treating it as one
     * publishes every Hall the member chose to hide, which is the exact
     * outcome this cap exists to prevent.
     *
     * Contrast {@see FILTER_VISIBLE_MAX} and the §F-02 friend-id cap,
     * which guard an ALLOW list — there, dropping entries hides more,
     * which is the harmless direction.
     */
    public const HIDDEN_HALL_IDS_MAX = 200;

    /**
     * Largest id set {@see filterVisible} will judge in one call.
     *
     * A list page is a few dozen rows, so this is a defensive bound on
     * the `IN ()` rather than a real limit. Overflow is REFUSED, not
     * truncated — see the method.
     */
    public const FILTER_VISIBLE_MAX = 500;

    /**
     * The canonical PUBLIC profile rung, as {@see canonicalProfileLevel()}
     * snaps it. Named here so a caller never compares a raw
     * `usr_profile_acc` itself — the snapping is the whole point.
     */
    public const LEVEL_PUBLIC = 10; // PeepSo::ACCESS_PUBLIC

    private const LEVEL_MEMBERS = 20; // PeepSo::ACCESS_MEMBERS

    /**
     * PeepSo `usr_role` values a LIST never shows: banned, registered but
     * not activated, 'verified', and `''` — which is what PeepSo answers
     * for a row it could not read, so it must count as unreadable rather
     * than as a role that passes.
     *
     * ⚠ ONE list, two readers: {@see hiddenOnlyByProfileLevel()} and
     * {@see publicProfileAmong()}. It was a literal inside the first
     * until the second needed the same rule; a second copy is how the
     * two would come to disagree about 'verified'.
     *
     * @var list<string>
     */
    public const ROLES_LISTS_NEVER_SHOW = ['', 'ban', 'register', 'verified'];

    /**
     * Of $userIds, the subset the CURRENT viewer may see — one query.
     *
     * For list surfaces (the member directory's rows, follower and
     * watcher lists, watching lists). Per-row `canViewProfile()` would
     * be N+1: each call reads the level AND, at level 30, asks
     * peepso-friends for a friendship, so a page of 20 could cost 40
     * queries.
     *
     * ── Why PeepSoUserSearch rather than a reimplemented ladder ──────
     *
     * Constraining `PeepSoUserSearch` with `include` makes PeepSo's own
     * privacy SQL do the work for the whole set at once — the same
     * pattern {@see \BCC\Trust\Core\Services\Mentions\MentionPolicy}
     * already uses. That keeps ONE definition of "visible", so a list
     * cannot drift from the single-profile gate or from PeepSo's own
     * surfaces.
     *
     * It filters more than the profile level, all of it privacy-positive
     * and all of it matching what PeepSo does elsewhere: banned and
     * unvalidated accounts (`usr_role`), blocks in either direction
     * (`user_blocking_enable`, pinned ON by PrivacySettings, F-295), and
     * `hide_from_search`.
     *
     * ── The two exemptions PeepSo's SQL does NOT make ───────────────
     *
     * ⚠ The profile gate exempts the OWNER and site administrators before
     * it consults the ladder. PeepSo's `pre_user_query` does NOT: its
     * `usr_profile_acc <> ACCESS_PRIVATE` clause is unconditional, so a
     * private user is absent from their own result set and admins do not
     * see them either. Left to itself that would make this helper
     * disagree with the gate on exactly those two cases, so both are
     * re-applied here:
     *   - the viewer always sees THEMSELVES;
     *   - an admin sees everyone.
     * Without that, a private member would vanish from their own
     * followers list, which reads as data loss rather than privacy.
     *
     * Order is preserved and duplicates collapse, so a caller can use
     * the result to filter its own page while keeping its sort.
     *
     * `$applySearchOptOut = false` drops ONLY the hide_from_search leg
     * ({@see PrivacySettings::ARG_IGNORE_SEARCH_OPTOUT}) for lists that are
     * not a search or the directory — group rosters, which follow profile
     * privacy (user decision). Every other leg still applies.
     *
     * @param list<int> $userIds
     * @return list<int>
     */
    public static function filterVisible(array $userIds, bool $applySearchOptOut = true): array
    {
        if ($userIds === []) {
            return [];
        }

        $unique = [];
        foreach ($userIds as $id) {
            $i = (int) $id;
            if ($i > 0) {
                $unique[$i] = true;
            }
        }
        if ($unique === []) {
            return [];
        }

        // ⚠ REFUSE an oversized set rather than truncate it. Truncating
        // would silently hide the tail of a list — a caller would get a
        // short page and no indication why, which looks like missing
        // data and is impossible to debug from the response.
        if (count($unique) > self::FILTER_VISIBLE_MAX) {
            return [];
        }

        $viewerId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        // Site administrators see everyone, as in every other gate here.
        if (self::viewerIsExemptFromVisibility()) {
            return self::inOriginalOrder($userIds, $unique);
        }

        // ⚠ Fail CLOSED when PeepSo is absent: no privacy filter means
        // no way to judge, so nothing is visible except the viewer. Same
        // posture as canViewProfile() and MentionPolicy.
        if (!class_exists('\\PeepSoUserSearch')) {
            return isset($unique[$viewerId]) ? [$viewerId] : [];
        }

        $ids  = array_keys($unique);
        // ⚠ ALWAYS A FRESH READ. WordPress keeps a user search's result until a
        // user, user meta or a role changes; the profile level and blocks are
        // in PeepSo's own tables, whose writes don't clear it. The total is not
        // used here, so it is not counted: one query per call. Ordered by
        // username because PeepSo's default order reads every member's name
        // (slow with many members); the caller's order is restored below.
        $args = [
            'include'       => $ids,
            'number'        => count($ids),
            'cache_results' => false,
            'count_total'   => false,
            'orderby'       => 'username',
            'order'         => 'ASC',
        ];
        if (!$applySearchOptOut) {
            $args[PrivacySettings::ARG_IGNORE_SEARCH_OPTOUT] = true;
        }
        $search = new \PeepSoUserSearch(
            $args,
            $viewerId > 0 ? $viewerId : null,
            ''
        );

        /** @var list<int|numeric-string> $raw */
        $raw     = $search->results;
        $allowed = [];
        foreach ($raw as $row) {
            $i = (int) $row;
            if ($i > 0) {
                $allowed[$i] = true;
            }
        }

        // Owner exemption, mirroring is_accessible_static(). PeepSo's
        // unconditional privacy clause drops a private viewer from their
        // own results, which would remove them from their own lists.
        if ($viewerId > 0 && isset($unique[$viewerId])) {
            $allowed[$viewerId] = true;
        }

        return self::inOriginalOrder($userIds, $allowed);
    }

    /**
     * @param list<int>          $original
     * @param array<int, true>   $keep
     * @return list<int>
     */
    private static function inOriginalOrder(array $original, array $keep): array
    {
        $out     = [];
        $emitted = [];
        foreach ($original as $id) {
            $i = (int) $id;
            if ($i > 0 && isset($keep[$i]) && !isset($emitted[$i])) {
                $out[]        = $i;
                $emitted[$i]  = true;
            }
        }
        return $out;
    }

    /**
     * May the current viewer read $ownerId's profile surfaces?
     *
     * ⚠ CURRENT VIEWER ONLY. PeepSo resolves the viewer internally via
     * `get_current_user_id()` (both for the owner short-circuit and
     * inside the friends filter), so this cannot answer the question on
     * behalf of some OTHER viewer. Do not add a `$viewerId` parameter
     * and pass it through — it would be silently ignored, which is the
     * failure mode that made `getUserBlog`'s viewer argument misleading.
     * A caller needing a third-party verdict must take a different route.
     */
    public static function canViewProfile(int $ownerId): bool
    {
        // ⚠ Must stay FIRST. hiddenBySuspension() passes $ownerId to
        // bcc-core, whose `$user_id = $user_id ?: get_current_user_id()`
        // would silently turn a 0 target into a check of the VIEWER — a
        // target read answering a question about the wrong person.
        if ($ownerId <= 0) {
            return false;
        }

        if (!class_exists('\\PeepSoUser')) {
            return false;
        }

        // §F-182 — suspension hiding, STACKED WITH the privacy ladder
        // below rather than folded into it. The two are different
        // questions ("did this member choose to be private" vs "has this
        // member been sanctioned"), and a member can be neither, either
        // or both; a public profile belonging to a suspended account was
        // readable before because only the first question was asked.
        //
        // ⚠ Deliberately AFTER the PeepSo guard, not before it. "PeepSo
        // is not loaded" already denies every profile unconditionally, so
        // asking about suspension first would only add work to a decision
        // that is already made — and would make this gate consult bcc-core
        // on a site that has no profiles to show.
        if (self::hiddenBySuspension($ownerId)) {
            return false;
        }

        return self::profileLevelAdmitsOrUnknown($ownerId) === true;
    }

    /**
     * Of $ownerIds, the members the CURRENT viewer may not see ONLY because
     * of the level they chose for their profile ("Members only", "Only
     * me"): who a page-attributed review reply stands in for (on the page's
     * Reviews tab, such a reply is shown as the page's response).
     *
     * Every other reason a list drops a member must be ruled out by a read
     * that ran, or the member is left out:
     *   - a block in either direction (one batched read);
     *   - suspension (the same suspensionState() canViewProfile() asks);
     *   - a PeepSo role that lists never show (banned, unvalidated).
     * The viewer themselves and site admins see every profile, so they are
     * never returned.
     *
     * ⚠ CURRENT VIEWER ONLY, as canViewProfile().
     *
     * @param list<int> $ownerIds
     * @return list<int> in input order, each once
     */
    public static function hiddenOnlyByProfileLevel(array $ownerIds): array
    {
        if (!class_exists('\\PeepSoUser') || !class_exists('\\BCC\\Core\\Permissions\\Permissions')) {
            return [];
        }
        $viewerId = (int) get_current_user_id();

        $ids = [];
        foreach ($ownerIds as $raw) {
            $id = (int) $raw;
            if ($id > 0 && $id !== $viewerId) {
                $ids[$id] = $id;
            }
        }
        if ($ids === [] || self::viewerIsExemptFromVisibility()) {
            return [];
        }

        $blocked = $viewerId > 0
            ? \BCC\Core\Repositories\PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($viewerId, array_values($ids))
            : [];
        if ($blocked === null) {
            return [];
        }

        $out = [];
        foreach ($ids as $id) {
            if (isset($blocked[$id])) {
                continue;
            }
            // false = known NOT suspended; true (suspended) and null
            // (unreadable) both leave the member out.
            if (\BCC\Core\Permissions\Permissions::suspensionState($id) !== false) {
                continue;
            }
            // (string): PeepSo answers '' for a row it cannot read, and a
            // non-string must count as unreadable too.
            $role = (string) \PeepSoUser::get_instance($id)->get_user_role();
            if (in_array($role, self::ROLES_LISTS_NEVER_SHOW, true)) {
                continue;
            }
            if (self::profileLevelAdmitsOrUnknown($id) === false) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Of $ownerIds, the members whose PROFILE LEVEL admits everyone and
     * whose PeepSo role a list may show — judged WITHOUT consulting the
     * request's user, so the answer is the same for every reader.
     *
     * ⚠⚠ THIS IS NOT "VISIBLE". It judges exactly two facts, and a caller
     * composes the rest:
     *   - the profile level is the PUBLIC rung (anything stricter is out,
     *     including "members only": a logged-out reader is not a member);
     *   - the role is not one of {@see ROLES_LISTS_NEVER_SHOW}.
     * It does NOT judge SUSPENSION, SHADOW-LIMITING, per-section F-341
     * switches or BLOCKS. A surface that needs those must read them too —
     * see FloorLedgerService::gate(), which composes all of them in
     * one place so no caller can apply half the policy.
     *
     * ⚠ WHY NOT {@see filterVisible()}: that one resolves the viewer as
     * `get_current_user_id()` and documents that a `$viewerId` parameter
     * would be silently ignored. It is therefore right for a per-request
     * list and WRONG for a payload stored in a cache every reader shares:
     * warmed by a signed-in member it would admit the friends-only and
     * members-only profiles that member may see, and then serve them to
     * logged-out readers. This reader cannot do that, because it cannot
     * see a viewer at all.
     *
     * ⚠ FAIL-CLOSED PER MEMBER. A level that cannot be read is null, never
     * a rung ({@see canonicalProfileLevelFor()}), and a null leaves the
     * member OUT. So does PeepSo being absent, which drops everyone.
     *
     * @param list<int> $ownerIds
     * @return list<int> in input order, each once
     */
    public static function publicProfileAmong(array $ownerIds): array
    {
        if (!class_exists('\\PeepSoUser')) {
            return [];
        }

        $seen = [];
        $out  = [];
        foreach ($ownerIds as $raw) {
            $id = (int) $raw;
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            // null (unreadable) and every stricter rung both leave the
            // member out. `=== LEVEL_PUBLIC`, never `<=`: a rung is an
            // enum here, and `<=` would admit a stray negative as public
            // by accident rather than by rule.
            if (self::canonicalProfileLevelFor($id) !== self::LEVEL_PUBLIC) {
                continue;
            }

            $role = (string) \PeepSoUser::get_instance($id)->get_user_role();
            if (in_array($role, self::ROLES_LISTS_NEVER_SHOW, true)) {
                continue;
            }

            $out[] = $id;
        }

        return $out;
    }

    /**
     * Does $ownerId's PROFILE LEVEL admit the current viewer? Null when the
     * level cannot be read. canViewProfile()'s privacy rung, on its own.
     *
     * Private profiles are open to site administrators only
     * ({@see viewerIsExemptFromVisibility()}); every other viewer is judged
     * on the rungs.
     */
    private static function profileLevelAdmitsOrUnknown(int $ownerId): ?bool
    {
        if (!class_exists('\\PeepSoUser')) {
            return null;
        }
        $acc = \PeepSoUser::get_instance($ownerId)->get_profile_accessibility();
        if (!is_numeric($acc)) {
            return null;
        }

        // Snapped to a canonical rung first — see
        // canonicalProfileLevel() for why a raw value cannot be trusted
        // and why the feed and this gate would otherwise disagree.
        $level = self::canonicalProfileLevel((int) $acc);

        // is_admin() without an argument, as is_accessible_static() asks it.
        if (class_exists('\\PeepSo') && \PeepSo::is_admin() && !self::viewerIsExemptFromVisibility()) {
            return self::levelAdmitsWithoutStaffStep($level, $ownerId);
        }

        return (bool) \PeepSoUser::is_accessible_static($level, $ownerId);
    }

    /**
     * PeepSo's ladder without its staff step: the owner, then the rung, then
     * the filter peepso-friends answers level 30 through.
     */
    private static function levelAdmitsWithoutStaffStep(int $level, int $ownerId): bool
    {
        $viewerId = (int) get_current_user_id();
        if ($viewerId === $ownerId) {
            return true;
        }

        $admits = $level === self::LEVEL_PUBLIC
            || ($level === self::LEVEL_MEMBERS && $viewerId > 0);

        return (bool) apply_filters('peepso_user_is_accessible', $admits, $level, $ownerId);
    }

    /**
     * The canonical profile rung for a MEMBER, or null when it cannot be
     * read.
     *
     * Wraps {@see canonicalProfileLevel()} together with the PeepSo read,
     * so callers outside this class never touch `PeepSoUser` or a raw
     * `usr_profile_acc` themselves — the snapping is the whole point, and
     * a caller comparing the raw value would disagree with the feed on the
     * stray values that snapping exists to tame (an author at 15 reads as
     * the MEMBERS rung in bcc-core's range ladder; unsnapped, a naive
     * `=== 10` check would call it non-public and a `<= 20` check would
     * call it public by accident rather than by rule).
     *
     * ⚠ NULL IS "CANNOT TELL", never a level. PeepSo absent, a
     * non-positive id, or a non-numeric column all answer null, and every
     * caller must fail CLOSED on it. Returning 40 instead would be
     * indistinguishable from a member who chose "only me".
     */
    public static function canonicalProfileLevelFor(int $ownerId): ?int
    {
        if ($ownerId <= 0 || !class_exists('\\PeepSoUser')) {
            return null;
        }

        $acc = \PeepSoUser::get_instance($ownerId)->get_profile_accessibility();
        if (!is_numeric($acc)) {
            return null;
        }

        return self::canonicalProfileLevel((int) $acc);
    }

    /**
     * Snap a raw `usr_profile_acc` to the nearest STRICTER canonical rung
     * before the ladder sees it: `<= 10` → 10, `<= 20` → 20, `<= 30` →
     * 30, anything higher → 40.
     *
     * ⚠⚠ WHY THIS EXISTS: the column is not a validated enum, and the two
     * ladders disagreed about that. PeepSo's
     * `classes/profilepreferencesajax.php` writes
     * `$data['usr_profile_acc'] = $this->_input->raw('value')` with no
     * allow-list — only an owner / `edit_users` permission check — and the
     * column is `TINYINT(1)`, so anything in -128..127 is storable.
     *
     * A stray value then behaved two ways at once. Verified against the
     * shipped feed query on MySQL 8: an author with `usr_profile_acc = 15`
     * and a post at `act_access = 10` had that post VISIBLE to any
     * signed-in member (bcc-core's range ladder reads 15 as the members
     * rung) while `PeepSoUser::is_accessible_static(15, …)` has no
     * `case 15`, fell through to the `peepso_user_is_accessible` filter
     * and — with peepso-friends gone — DENIED the profile. Posts readable,
     * profile 403.
     *
     * Snapping here makes the two agree, in the direction the stray-level
     * decision already chose for posts: a value nobody validated should
     * land on the nearest stricter rung, not make something vanish.
     *
     * ⚠ THIS LOOSENS ONE BAND. A raw 11-20 is denied outright today
     * (no matching `case`) and becomes members-visible. 21-30 → friends,
     * which with no friend graph is owner-only; 31+ → 40, denied. So only
     * 11-20 becomes more visible, and nothing that is denied at 40 today
     * stops being denied.
     *
     * ⚠ `-1` is PeepSo's `ACCESS_FORCE_PUBLIC`, and `<= 10` maps it to 10
     * — public, which is what it means. Non-numeric input never reaches
     * here: the caller refuses it before this, because a non-numeric level
     * cast to 0 would read as PUBLIC.
     */
    private static function canonicalProfileLevel(int $raw): int
    {
        if ($raw <= 10) {
            return 10;
        }
        if ($raw <= 20) {
            return 20;
        }
        if ($raw <= 30) {
            return 30;
        }

        return 40;
    }

    /**
     * "Show my groups on my profile" (F-270) — THE GATE.
     *
     * ⚠ ABSENT MEANS ON. The decision was to default to today's
     * behaviour, so a member who has never touched the setting keeps
     * their groups listed; only an explicit falsey value hides them.
     * That makes this the one profile-privacy read in this class whose
     * default is PERMISSIVE, which is why it says so loudly.
     *
     * ⚠⚠ "ABSENT" AND "I COULD NOT READ IT" ARE NOT THE SAME ANSWER,
     * and treating them alike is what this gate fixes. A `get_user_meta()`
     * answers `''` for both, so an unreadable row took the permissive
     * default and PUBLISHED the groups of a member who had opted out —
     * the setting failed in the direction that disclosed. It now reads
     * through {@see showsGroupsOnProfileOrUnknown()}, which can say null,
     * and an unreadable read HIDES for every viewer the setting applies
     * to. Same seam and same rule as the four F-341 show-flags.
     *
     * The owner and an exempt viewer are answered before the read and so
     * are never hidden from: the owner chose the setting and must see
     * what it is doing, and an admin keeps the §F-02 exemption so a
     * moderator's view cannot differ between surfaces. The exemption is
     * resolved for the VIEWER BEING SERVED, not the request's user — a
     * card list can be composed for one member while another is signed
     * in, and a fan-out build has no current user at all.
     *
     * The companion rules - secret groups never shown to non-members,
     * holder/delegator groups shown to signed-in viewers only - do NOT
     * depend on this flag and are applied regardless. Consult this only
     * through {@see ProfileGroupVisibility::filter()}, which owns all of
     * them; a surface reading this flag on its own would reimplement
     * half the policy.
     */
    public static function showsGroupsOnProfile(int $ownerId, int $viewerId): bool
    {
        if ($ownerId <= 0) {
            return false;
        }
        if ($viewerId > 0 && $viewerId === $ownerId) {
            return true;
        }
        if (self::exemptFor($viewerId)) {
            return true;
        }

        // A read that could not be trusted HIDES. The owner and the
        // exempt returned above, so this is only ever the answer given
        // to a viewer the setting actually applies to.
        return self::showsGroupsOnProfileOrUnknown($ownerId) ?? false;
    }

    /**
     * The member's OWN stored "show my groups" setting — UNGATED.
     *
     * ⚠⚠ THIS IS NOT WHAT A PROFILE PAYLOAD MAY ASK. It answers "what
     * did this member choose", with no view of who is asking, so routing
     * a viewer-facing decision through it reopens exactly the hole
     * {@see showsGroupsOnProfile()} closes. That gate is the only thing
     * entitled to decide whether a given viewer may see the groups.
     *
     * It exists for the one caller that legitimately needs the raw
     * choice: the member's own prefs form, which must show the switch as
     * STORED. The gate cannot serve it — the gate answers true for the
     * owner by construction, so a form reading the gate would show every
     * member their switch as ON whatever they had chosen.
     *
     * ⚠ null means NOT READ, and a caller must decide for itself. The
     * prefs form reports it as off, matching what the gate is doing to
     * the member's profile at that moment; reporting on would tell them
     * their groups are listed while they are being withheld.
     *
     * @return bool|null true shown, false hidden, null NOT READ
     */
    public static function showsGroupsOnProfileOrUnknown(int $ownerId): ?bool
    {
        if ($ownerId <= 0) {
            return false;
        }

        return self::showFlagOrUnknown($ownerId, self::META_SHOW_GROUPS);
    }

    /**
     * Read one `bcc_show_*` profile switch. ABSENT MEANS ON.
     *
     * ⭐ ONE reader for all five switches — F-270's groups flag and
     * F-341's four. It arrived with F-341 as a private method on
     * {@see ProfileSectionVisibility} whose docblock had to warn "it is
     * EXACTLY what F-270's showsGroupsOnProfile() already does … if this
     * is ever revisited, change BOTH or neither". That warning was the
     * duplication asking to be removed: F-270's copy was the one that
     * still failed open, and a comment is not a mechanism. The reader now
     * lives beside the meta keys it reads and the section class delegates
     * here, so the five switches cannot disagree on corrupt or
     * unreadable data because there is only one of them.
     *
     * `'1'`/`1`/`'true'` are ON. ABSENT or '' is ON — the permissive
     * default, and the case that matters, because it is every account
     * that has never opened the setting.
     *
     * ⚠ AN UNRECOGNISED VALUE HIDES, because `filter_var` without
     * NULL_ON_FAILURE answers false for it. Deliberate rather than ideal,
     * and unreachable in practice: the only writers store "1"/"0".
     *
     * ⚠⚠ AND IT MUST BE ABLE TO SAY "I DO NOT KNOW", which
     * `get_user_meta()` cannot: that answers '' both for "no row" and for
     * "the read did not happen", and here one of those means ON. So the
     * flag is read through bcc-core's
     * `UserMetaRepository::valuesOrUnknown()`, which answers null when
     * the read cannot be trusted — same memo, and the same strictest-row
     * rule `PrivacySettings::flagOrUnknown()` uses for the §K2 flags.
     *
     * @return bool|null true shown, false hidden, null NOT READ
     */
    public static function showFlagOrUnknown(int $ownerId, string $metaKey): ?bool
    {
        return self::showFlagsOrUnknown([$ownerId], $metaKey)[$ownerId] ?? null;
    }

    /**
     * {@see showFlagOrUnknown()} for a list: member id => shown. NULL when
     * any part of the read can't be trusted.
     *
     * Decided from the values each batch returns, never by asking the reader
     * again per member: its memo is bounded, so a long list would be read a
     * second time, one member per statement. bcc-core reads
     * `UserMetaRepository::CHUNK_USERS` members per statement.
     *
     * @param list<int> $ownerIds bounded by the caller
     * @return array<int, bool>|null
     */
    public static function showFlagsOrUnknown(array $ownerIds, string $metaKey): ?array
    {
        $shown = [];
        foreach (array_chunk($ownerIds, UserMetaRepository::BATCH_MAX) as $chunk) {
            $values = UserMetaRepository::valuesOrUnknown($chunk, [$metaKey]);
            if ($values === null) {
                return null;
            }
            foreach ($chunk as $id) {
                $shown[$id] = self::strictestShow($values[$id][$metaKey] ?? []);
            }
        }

        return $shown;
    }

    /**
     * Strictest row wins, in the direction that hides.
     *
     * WordPress allows several rows per (user, key); `update_user_meta()`
     * rewrites them all, so they only diverge when something called
     * `add_user_meta()` directly. `PrivacySettings::strictest()` resolves
     * its HIDE flags the same way — any ON row hides — and this is that
     * rule for a SHOW flag, which is why the comparison is inverted: any
     * row that does not say ON hides.
     *
     * An empty row is NO PREFERENCE rather than an OFF vote, so it is
     * skipped — exactly the ABSENT-MEANS-ON case.
     *
     * @param list<string> $rows
     */
    private static function strictestShow(array $rows): bool
    {
        foreach ($rows as $raw) {
            if (trim($raw) === '') {
                continue;
            }
            if (!filter_var($raw, FILTER_VALIDATE_BOOLEAN)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The §F-02 exemption, resolved for the VIEWER BEING SERVED.
     *
     * ⚠ Not `viewerIsExemptFromVisibility()` unconditionally: that reads
     * the REQUEST's user, which is only the right answer when the viewer
     * being served IS the request's user. Asked about anybody else it
     * grants the request user's exemption to a viewer who does not have
     * it -- and that direction DISCLOSES.
     *
     * One copy, shared by the GROUP and PROFILE-SECTION gates:
     * {@see ProfileGroupVisibility::viewerSeesEverything()} and
     * {@see ProfileSectionVisibility::hides()}.
     *
     * ⚠ NOT every gate in this class. `hiddenOnlyByProfileLevel()`,
     * `postVisibilityArgs()` (which carries its own documented
     * `$viewerIsExempt` override), `hiddenBySuspension()` and
     * `filterSuspendedFromListing()` still resolve the REQUEST's user.
     * That is correct where the gate is request-scoped by construction, so
     * they are deliberately left alone -- but a new per-viewer gate should
     * come here rather than copy one of them.
     */
    public static function exemptFor(int $viewerId): bool
    {
        return $viewerId === get_current_user_id()
            ? self::viewerIsExemptFromVisibility()
            : self::userIsExemptFromVisibility($viewerId);
    }

    /**
     * Read the hide-list key for a LIST of members in one statement.
     *
     * ⚠⚠ WITHOUT THIS A LIST IS N+1, and F-610 is what made it so.
     * `hiddenHallIdsOrUnknown()` reads through
     * `UserMetaRepository::valuesOrUnknown()`, which memoizes per
     * (user, key) -- but `update_meta_cache()` does NOT fill that memo, and
     * that cache is what {@see MemberSummaryPrefetcher::primeFor()} used to
     * cover this read with when it was a `get_user_meta()`. Nothing else
     * primes this key: `PrivacySettings::prime()` reads the `bcc_privacy_*`
     * keys and `ProfileSectionVisibility::prime()` the `bcc_show_*` ones.
     *
     * So every member row with a home Hall cost its own query, for any
     * signed-in non-admin viewer, on the directory, card lists, group
     * rosters and suggestions.
     *
     * This is a PRIME, not a cache of its own: the call populates
     * `UserMetaRepository`'s memo and the return value is deliberately
     * ignored. Every later `hiddenHallIdsOrUnknown()` for a primed member
     * is a memo hit.
     *
     * ⚠ An UNTRUSTED read memoizes nothing, by design, so each member
     * then reads for itself and every caller gets the fail-closed answer.
     * Slower and private, rather than fast and wrong.
     *
     * ⚠ Chunked at `BATCH_MAX`, because `valuesOrUnknown()` REFUSES more
     * than that rather than truncating -- a truncated prime would leave the
     * tail unprimed and silently N+1 again.
     *
     * @param list<int> $ownerIds
     */
    public static function primeHiddenHallIds(array $ownerIds): void
    {
        $ids = [];
        foreach ($ownerIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        if ($ids === []) {
            return;
        }

        foreach (array_chunk(array_keys($ids), UserMetaRepository::BATCH_MAX) as $chunk) {
            UserMetaRepository::valuesOrUnknown($chunk, [self::META_HIDDEN_HALL_IDS]);
        }
    }

    /**
     * F-341 PR 3 — the Halls this owner has hidden individually.
     *
     * ⚠ Returns the WHOLE stored list, never a truncated one. This is a
     * DENY list: dropping entries would re-expose Halls the member chose
     * to hide, so the bound lives on the write path
     * ({@see HIDDEN_HALL_IDS_MAX}). A list that somehow grew past the cap
     * still hides every id in it.
     *
     * ⚠ Absent, malformed or non-array meta means NOTHING is hidden, not
     * "hide everything". A corrupt row must not blank a member's profile;
     * the write path is the only thing that can hide a Hall, and it
     * validates. Same absent-means-permissive rule as the rest of F-341.
     *
     * ⚠⚠ AN UNREADABLE ROW IS A DIFFERENT ANSWER (F-610), and this is the
     * one place the permissive default must not apply. Absent means
     * "nothing hidden" because the member never hid anything; a failed
     * read means we DO NOT KNOW what they hid, and answering [] there
     * publishes every Hall on the list. So this answers null, and each
     * caller decides -- the gates hide, and the owner's own prefs form
     * refuses rather than showing a list it cannot vouch for.
     *
     * Several stored rows are UNIONED, not first-row-wins: for a deny
     * list the strict direction is to honour every id any row names.
     *
     * @return list<int>|null unique, positive; null when the read failed
     */
    public static function hiddenHallIdsOrUnknown(int $ownerId): ?array
    {
        if ($ownerId <= 0) {
            return [];
        }

        $values = UserMetaRepository::valuesOrUnknown([$ownerId], [self::META_HIDDEN_HALL_IDS]);
        if ($values === null) {
            return null;
        }

        $rows = $values[$ownerId][self::META_HIDDEN_HALL_IDS] ?? [];

        $ids = [];
        foreach ($rows as $raw) {
            foreach (self::decodeHallIdList($raw) as $value) {
                $ids[$value] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * One stored hide-list row to a list of positive ids.
     *
     * ⚠ WordPress stores an array meta value through `maybe_serialize()`,
     * and this read comes back as the RAW column text rather than through
     * `get_user_meta()`, so it has to be decoded here.
     *
     * ⚠⚠ `allowed_classes => false` is deliberate. The only writer is the
     * validated prefs path, so this is defence in depth rather than a fix --
     * but a read that can be reached from stored text should not be able to
     * instantiate anything, and `maybe_unserialize()` would.
     *
     * @return list<int>
     */
    private static function decodeHallIdList(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        /** @var mixed $decoded */
        $decoded = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $id) {
            if (!is_int($id) && !(is_string($id) && $id !== '' && ctype_digit($id))) {
                continue;
            }
            $value = (int) $id;
            if ($value > 0) {
                $out[] = $value;
            }
        }

        return $out;
    }

    /**
     * §F-02 per-post visibility arguments for ONE viewer-specific read.
     *
     * The two values bcc-core's feed reader needs, returned as a pair on
     * purpose: the friend-id list (the level-30 rung) and the enforce
     * switch are useless apart, and a surface that wired up one without
     * the other would gate silently wrong rather than fail.
     *
     * It lives HERE rather than in the feed service because there are two
     * callers (`FeedRankingService` and `BlogService`) and §11 forbids the
     * second one re-deriving it — and because the admin exemption below is
     * the other half of the same decision.
     *
     * ⚠ THE ENFORCE FLAG IS HOW AN ADMIN READ IS EXPRESSED. bcc-core's
     * repository holds no capability check by design (policy in a
     * repository would be policy in the wrong layer), so
     * `enforcePostVisibility = false` IS the exemption. Taking it through
     * {@see viewerIsExemptFromVisibility()} is what keeps the posts half
     * of F-02 agreeing with the profile half about who an admin is.
     *
     * ⚠ THE FRIEND LIST IS EMPTY IN PRODUCTION TODAY, on every call.
     * peepso-friends is not installed, so `PeepSoFriendGate` returns `[]`
     * from its `class_exists('PeepSoFriendsModel')` guard and the level-30
     * rung resolves to "the author alone". That is the same fact the
     * contract records for `default_post_audience`: `friends` honestly
     * reports a stored setting that currently behaves as "only me". Two
     * consequences worth knowing before trusting this code — level 30 is
     * NOT exercised in production, so a defect in that rung would stay
     * invisible until peepso-friends is installed; and installing it
     * would retroactively WIDEN the posts already written at level 30.
     *
     * ⚠ By default the exemption reads the CURRENT user, not `$viewerId`.
     * A request path's `$viewerId` came from the same place, so they agree.
     * A caller asking about a viewer who is NOT the request's user MUST pass
     * that viewer's own exemption as `$viewerIsExempt`
     * ({@see userIsExemptFromVisibility()}), or it gates for one identity
     * and exempts on another. `FeedRankingService::canView()` is that
     * caller: it asks about a mentionee during the AUTHOR's request, and an
     * admin author must not read a member's audience unenforced. A globally
     * cached, viewer-independent payload must not call this at all; it
     * passes `true` directly.
     *
     * @param bool|null $viewerIsExempt the viewer's exemption; null = the current user's
     * @return array{0: list<int>|null, 1: bool} [friend ids or null, enforce]
     */
    public static function postVisibilityArgs(int $viewerId, ?bool $viewerIsExempt = null): array
    {
        $friendIds = $viewerId > 0
            ? PeepSoFriendGate::viewerFriendIdList($viewerId)
            : [];

        return [
            $friendIds === [] ? null : $friendIds,
            !($viewerIsExempt ?? self::viewerIsExemptFromVisibility()),
        ];
    }

    /**
     * Is $userId exempt from §F-02 visibility filtering? The same rule as
     * {@see viewerIsExemptFromVisibility()} (`manage_options`), asked about
     * a given user instead of the request's. For a caller whose viewer is
     * not the request's user; see {@see postVisibilityArgs()}.
     */
    public static function userIsExemptFromVisibility(int $userId): bool
    {
        return $userId > 0 && user_can($userId, 'manage_options');
    }

    /**
     * Is the CURRENT viewer exempt from §F-02 visibility filtering?
     *
     * One definition, used by this class's own gates and by the services
     * that opt bcc-core's list gates in, because the exemptions have to
     * agree: a viewer who can open a hidden profile must also see its row
     * in a listing, and the reverse. Two inline `is_admin()` calls that
     * later drifted apart would produce exactly the listed-but-unopenable
     * state F-02 exists to remove.
     *
     * ⚠ "Admin" is a site administrator: `Permissions::is_admin()` =
     * `manage_options`. Profile gate, lists, member search and suspension
     * all ask this method.
     *
     * ⚠ bcc-core's list gates hold NO capability check, by design, so an
     * admin read is expressed by the CALLER passing `enforce = false`.
     * That is why this is public.
     */
    public static function viewerIsExemptFromVisibility(): bool
    {
        return class_exists('\\BCC\\Core\\Permissions\\Permissions')
            && \BCC\Core\Permissions\Permissions::is_admin();
    }

    /**
     * The single refusal shape, so all gated routes answer identically.
     *
     * 403 rather than 404 deliberately: the handle is already a public
     * lookup (the member directory and the slug resolver both expose
     * existence), so 403 discloses nothing new, and it lets the profile
     * page say "this profile is private" instead of pretending the
     * person does not exist.
     */
    public static function forbidden(): WP_REST_Response
    {
        return ApiResponse::error(
            'bcc_forbidden',
            'This profile is private.',
            403,
            ['reason' => self::REASON_PRIVATE]
        );
    }

    /**
     * §F-182 — is $ownerId's profile withheld because that account is
     * suspended?
     *
     * The decision: a suspended member's public profile is hidden from
     * others; admins excepted. Two exemptions are therefore explicit
     * here, because the suspension branch does NOT go through PeepSo and
     * so inherits none of the ladder's own exemptions:
     *
     *   1. THE MEMBER THEMSELVES. A suspension restricts what someone may
     *      DO; locking them out of reading their own profile would also
     *      hide the standing notice that tells them they are suspended.
     *   2. SITE ADMINS, who are the only people for whom a moderated
     *      account must stay reviewable.
     *
     * ── Why bcc-core and not a direct user_info read ──────────────────
     *
     * It is bcc-core's canonical suspension answer (the same one
     * OperatorProfileEndpoint, PostsService, CredibilityAtoms and the
     * dispute paths ask), it caches per user for 60s — which a read path
     * wants — and it is flushed on `bcc_user_suspension_changed`, which
     * {@see \BCC\Trust\Core\Repositories\UserInfoRepository::suspendUser}
     * fires. Reading `user_info.is_suspended` here would be a second
     * opinion that could disagree with every gate above.
     *
     * ── Why `suspensionState() === true` and NOT `is_not_suspended()` ──
     *
     * ⚠⚠ This distinction is the whole fail-open guarantee, not a style
     * preference. bcc-core #84 made the state TRI-state: true suspended,
     * false not suspended, **null UNREADABLE** (the trust engine threw
     * `SuspensionUnknownException`), and an unknown answer is never
     * cached. `is_not_suspended()` is now defined as
     * `suspensionState(...) === false`, so it answers FALSE — a deny —
     * for an unknown state. A deny here HIDES the profile, which is
     * exactly the behaviour the decision rules out.
     *
     * So the comparison must be `=== true`: only a definite "suspended"
     * hides anything, and both `false` and `null` leave the profile
     * visible. ⛔ Never `!== false`, which would hide on unknown again.
     *
     * ⚠ DEPLOY ORDER: this requires bcc-core #84 in production, since
     * `suspensionState()` does not exist before it. There is deliberately
     * no `method_exists` fallback — bcc-trust already cannot run against
     * a pre-#84 bcc-core, because the suspension-unknown path throws
     * `\BCC\Core\Contracts\SuspensionUnknownException`, a bcc-core
     * class. A fallback here would guard a window that is already closed
     * while reading as though it were open.
     *
     * ⚠ ADMIN BYPASS IS LEFT ON (the default), and that is about the
     * SUBJECT, not the viewer. `is_not_suspended()`'s bypass tests
     * whether the user being CHECKED is an admin, so with it on, a
     * suspended admin's own profile stays visible. That matches "admins
     * excepted" read in both directions, and it avoids the alternative's
     * side effect: with `$allowAdminBypass = false`, bcc-core logs
     * "Suspended admin blocked from dispute participation" every time
     * anyone opens such a profile — the wrong message, on a read path,
     * at read-path volume.
     *
     * ⚠ "Admin" here is `Permissions::is_admin()` = `manage_options`, the
     * same rule the privacy rungs use
     * ({@see viewerIsExemptFromVisibility()}).
     *
     * ⚠⚠ THIS GATE FAILS OPEN, BY DECISION. An unreadable suspension
     * state counts as "not suspended", so the profile stays visible: it
     * is a read path, and the alternative — treating unknown as
     * suspended — blacks out every profile on the site the moment the
     * state cannot be read.
     *
     * ⚠ "Unreadable" is now a REAL, OBSERVABLE state rather than
     * something indistinguishable from "no row", and the whole chain has
     * to hold for that to be true:
     *   - `UserInfoRepository::getByUserIdOrThrow()` THROWS on a failed
     *     read and does NOT cache the failure, so the next call retries.
     *     ⚠ Note it is that method, not the 5-minute-cached
     *     `getByUserId()`, that the suspension path uses — an audit that
     *     assumed the row cache applied here would be wrong. (Before
     *     that existed, `get_row()` returned null for a database error
     *     exactly as for "no row", and the null was cached as "no row"
     *     for five minutes: one blip read as NOT suspended, everywhere.)
     *   - `TrustReadService::isSuspended()` turns that into
     *     `\BCC\Core\Contracts\SuspensionUnknownException`.
     *   - bcc-core's `suspensionState()` turns THAT into `null`, and
     *     never caches it.
     * So a fault surfaces as `null` here, which this method maps to
     * VISIBLE on purpose — not by losing the information.
     */
    private static function hiddenBySuspension(int $ownerId): bool
    {
        if (get_current_user_id() === $ownerId) {
            return false;
        }

        if (!class_exists('\\BCC\\Core\\Permissions\\Permissions')) {
            // bcc-core absent: no canonical answer, and per the fail-open
            // decision an unknown state does not hide the profile.
            return false;
        }

        if (self::viewerIsExemptFromVisibility()) {
            return false;
        }

        // `=== true` so that null (UNREADABLE) leaves the profile VISIBLE.
        return \BCC\Core\Permissions\Permissions::suspensionState($ownerId) === true;
    }

    /**
     * Of $authorIds, the members whose POSTS are withheld from $viewerId
     * because they are suspended: the feeds' rule
     * ({@see \BCC\Trust\Core\Services\Feed\FeedRankingService}), for what
     * hangs off a post (its comment thread, new comments, reactions).
     *
     * The same exceptions as the profile's, {@see hiddenBySuspension()}: the
     * member themselves, and site admins. ⚠ They are $viewerId's own, never
     * the request's user.
     *
     * ⚠ FAILS OPEN, as the feeds and the profile do: a suspension that could
     * not be read withholds nothing. The repository logs the failed read.
     *
     * ONE read per call however many ids, none when there is nobody but the
     * viewer to ask about.
     *
     * @param list<int> $authorIds
     * @return list<int>
     */
    public static function suspendedAuthorsHiddenFrom(array $authorIds, int $viewerId): array
    {
        $others = array_values(array_filter(
            $authorIds,
            static fn (int $id): bool => $id > 0 && $id !== $viewerId
        ));
        if ($others === []) {
            return [];
        }

        $suspended = \BCC\Trust\Core\Plugin::instance()->userInfoRepository()->suspendedAmongOrUnknown($others);
        if ($suspended === null || $suspended === [] || self::userIsExemptFromVisibility($viewerId)) {
            return [];
        }

        return $suspended;
    }

    /**
     * §F-182 — hook the suspension exclusion into PeepSo-driven user
     * listings. Called once at plugin boot.
     *
     * Without this, {@see canViewProfile} hides a suspended member's
     * profile while the member DIRECTORY still lists them: a row the
     * viewer can see but cannot open, which is the inconsistency F-02
     * set out to remove rather than a smaller version of the fix.
     *
     * ⚠ Suspension does NOT reach PeepSo's own exclusions. PeepSo's
     * listing SQL drops banned and unvalidated accounts by `usr_role`,
     * and {@see \BCC\Trust\Core\Repositories\UserInfoRepository::suspendUser}
     * writes only `user_info.is_suspended` — it never touches
     * `usr_role`. So a suspended member is, to PeepSo, an ordinary one.
     */
    public static function registerListingFilter(): void
    {
        add_action('pre_user_query', [self::class, 'filterSuspendedFromListing'], 20, 1);
    }

    /**
     * Add the suspension exclusion to a PeepSo user query.
     *
     * ── Why a SQL clause and not an `exclude` id list ────────────────
     *
     * An id list is the obvious alternative and it is the wrong tool
     * twice over. `SuspensionRepository::getActiveSuspendedUserIds()` is
     * BOUNDED (1000, hard-capped at 5000), so past that many suspensions
     * the exclusion would silently become partial — a privacy filter that
     * stops working as the site grows, with nothing failing to say so.
     * And it reads a DIFFERENT SOURCE: the `suspensions` table's
     * `unsuspended_at IS NULL`, where this gate and every other
     * suspension gate read `user_info.is_suspended`. The two can
     * disagree, and a listing that disagreed with the profile gate would
     * reintroduce exactly the mismatch this change removes. Joining the
     * same column the gate reads keeps one source of truth and has no
     * cap.
     *
     * ── Scope ───────────────────────────────────────────────────────
     *
     * `pre_user_query` fires for EVERY `WP_User_Query`, so this narrows
     * to queries PeepSo built: `PeepSoUserSearch` always injects
     * `_peepso_user_id` into its args. wp-admin's Users screen and any
     * other plain `WP_User_Query` are untouched, which is deliberate —
     * an admin administering a suspended account must still find them.
     *
     * Exemptions mirror {@see hiddenBySuspension} so a row and its
     * profile always agree: admins see everyone, and the viewer always
     * sees themselves.
     *
     * ⚠ "Admin" is `Permissions::is_admin()` (`manage_options`), the same
     * rule the profile gate uses, and the agreement is the point: a row
     * that is listed must have a profile that opens.
     *
     * ⚠ The parameter is TYPED rather than guarded at runtime. An
     * earlier version took `$query` untyped and defended with
     * `is_object()` / `isset()`, which cost more than it bought:
     * `WP_User_Query::$query_vars` is a non-nullable array, so the
     * `isset()` arm was dead code, and narrowing the global `$wpdb` with
     * `is_object()` discarded its `wpdb` type, leaving `prepare()` an
     * undefined method on a bare `object`. WordPress core always passes
     * a `WP_User_Query` here.
     */
    public static function filterSuspendedFromListing(\WP_User_Query $query): void
    {
        if (!array_key_exists('_peepso_user_id', $query->query_vars)) {
            return;
        }
        if (self::viewerIsExemptFromVisibility()) {
            return;
        }

        // The SQL itself belongs to the repository that owns the
        // column — see listingSuspensionClause(). This method only
        // decides WHETHER to filter, and appends.
        $clause = \BCC\Trust\Core\Plugin::instance()
            ->userInfoRepository()
            ->listingSuspensionClause((int) get_current_user_id());

        // ⚠ `pre_user_query` is not guaranteed to fire once per query:
        // `WP_User_Query::prepare_query()` can run again on the same
        // object, and a second copy of the join fails the entire listing
        // with "Not unique table/alias" — a hard error, not a degraded
        // result. Detecting the alias is cheaper and more honest than
        // tracking state about queries we have already seen.
        if (str_contains($query->query_from, $clause['alias'])) {
            return;
        }

        $query->query_from  .= $clause['from'];
        $query->query_where .= $clause['where'];
    }
}
