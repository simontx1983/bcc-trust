<?php
/**
 * MyProfilePrefsEndpoint — handles /bcc/v1/me/profile-prefs.
 *
 * Two routes for the Preferences sub-tab on /settings/profile (V2 Phase 2.5):
 *
 *   GET   /me/profile-prefs   — read current values (with defaults applied)
 *   PATCH /me/profile-prefs   — partial update; missing keys untouched
 *
 * Body shape (PATCH) — every field optional:
 *   {
 *     "profile_visibility":     "public" | "members" | "friends" | "private",
 *     "post_visibility":        "members" | "private",
 *     "hide_birthday_year":     bool,
 *     "hide_online":            bool,
 *     "hide_from_search":       bool,
 *     "default_post_audience":  "public" | "members" | "friends" | "private",
 *     "show_groups_on_profile": bool,
 *     "show_about_on_profile":         bool,
 *     "show_verifications_on_profile": bool,
 *     "show_operator_on_profile":      bool,
 *     "show_blogs_on_profile":         bool,
 *     "show_reviews_on_profile":       bool,
 *     "show_disputes_on_profile":      bool,
 *     "hidden_hall_ids":        int[],
 *     "mentor_opt_in":          bool
 *   }
 *
 * Storage:
 *   - profile_visibility     → `peepso_users.usr_profile_acc` column (custom
 *                               PeepSo table). Read via
 *                               `PeepSoUser::get_profile_accessibility()`,
 *                               write via `update_peepso_user(['usr_profile_acc'])`.
 *                               This is the column PeepSo's own user-search
 *                               joins against, so writing through here keeps
 *                               search and feed gating coherent.
 *                               ⚠ "friends" is 30, which is
 *                               `PeepSoFriendsPlugin::ACCESS_FRIENDS` —
 *                               defined and enforced by the peepso-friends
 *                               plugin, not by PeepSo core. The value is
 *                               ENFORCED on BCC's own read surfaces by
 *                               {@see \BCC\Trust\Core\Support\ProfileAccess},
 *                               which delegates to
 *                               `PeepSoUser::is_accessible_static()`.
 *   - post_visibility        → `peepso_profile_post_acc` user_meta. Read via
 *                               `PeepSoUser::get_profile_post_accessibility()`,
 *                               write directly with `update_user_meta`. PeepSo
 *                               strips PUBLIC from this option's UI (you can't
 *                               let the world post on your wall), so we
 *                               restrict the wire vocabulary to MEMBERS /
 *                               PRIVATE — same as PeepSo's `access-profile-post`
 *                               select.
 *   - hide_birthday_year     → `peepso_hide_birthday_year` user_meta, bool
 *                               stored as "1"/"0".
 *   - hide_online            → `peepso_hide_online_status` user_meta, "1"/"0".
 *                               PeepSo's online-presence indicators (profile
 *                               page, member widgets) treat "1" as "hide the
 *                               green dot for this user".
 *   - hide_from_search       → `peepso_is_hide_profile_from_user_listing`
 *                               user_meta, "1"/"0". PeepSo's user-search
 *                               joins on this key — "1" excludes the user
 *                               from the directory and member search results
 *                               (direct profile links still work). READ as
 *                               search applies it (F-519): any row on, plus
 *                               the legacy opt-out until the F-257 fold is
 *                               done; see PrivacySettings::flag().
 *   - default_post_audience  → `peepso_last_used_post_privacy` user_meta, int
 *                               10/20/40 matching PeepSo::ACCESS_*. Read by
 *                               PeepSo's posting UI to default the audience
 *                               picker on new wall posts. Note that PeepSo
 *                               itself overwrites this on every post — this
 *                               setting lets the user manually nudge the
 *                               default forward.
 *   - show_groups_on_profile → `bcc_show_groups_on_profile` user_meta,
 *                             "1"/"0". ⚠ ABSENT MEANS ON (F-270): the
 *                             default preserves today's behaviour, so an
 *                             untouched account keeps listing its groups.
 *                             ⚠ It governs only the TOGGLEABLE part of the
 *                             policy. Secret groups are never shown to
 *                             non-members, and holder/delegator groups are
 *                             shown to signed-in viewers only, whatever
 *                             this says — see ProfileGroupVisibility.
 *   - show_<section>_on_profile *(F-341)* → the profile SECTION switches.
 *                             All default ON (absent user_meta = shown), so
 *                             nothing changes until a member opts out.
 *                             THREE storage conventions, deliberately:
 *                               · about / verifications / operator / blogs →
 *                                 new `bcc_show_*_on_profile` user_meta;
 *                               · HALLS → `show_groups_on_profile`, F-270's
 *                                 field. ⚠ It keeps that name rather than
 *                                 becoming `show_halls_on_profile`: renaming
 *                                 a live field breaks clients for no gain.
 *                                 A deliberate exception to the pattern.
 *                               · reviews / disputes → INVERTED views of the
 *                                 §K2 `reviews_hidden` / `disputes_hidden`
 *                                 flags, which remain the ONLY storage.
 *                                 `show_* = true` means `*_hidden = false`.
 *                                 One source of truth, no migration, and
 *                                 /me/privacy keeps writing the same rows.
 *                             ⚠ §K2's own ROUTE behaviour is UNCHANGED by
 *                             F-341: /reviews and /disputes answer exactly
 *                             as they did. Only the new sections follow the
 *                             documented-empty rule.
 *   - hidden_hall_ids        *(F-341 PR 3)* → `bcc_hidden_hall_ids`
 *                             user_meta, a LIST of group ids. Individual
 *                             Halls the owner has hidden while the Halls
 *                             SECTION itself stays shown. Absent or empty
 *                             means nothing is hidden.
 *                             ⚠ The two controls are INDEPENDENT, and
 *                             not in the direction a reader expects: with
 *                             `show_groups_on_profile` OFF, other viewers
 *                             see ONLY halls (they are kept so the
 *                             home-Hall chip survives), so the hidden ones
 *                             are the only choice still doing any work.
 *                             This list therefore applies in BOTH states.
 *                             ⚠ HALLS ONLY, by ratified decision. Other
 *                             group types follow the section switch. The
 *                             stored ids are plain group ids, so widening
 *                             is a one-line change — but it is a decision,
 *                             not a drift, because the field name would
 *                             then be misleading.
 *                             ⚠⚠ Over HIDDEN_HALL_IDS_MAX ids is a 422,
 *                             NEVER a truncation. See the write path.
 *   - mentor_opt_in          → `bcc_mentor_opt_in` user_meta, "1"/"0"
 *                               (Rank Phase 7 §21.4, via
 *                               MentorListingService). Opting in needs NO
 *                               eligibility — a non-Veteran may pre-opt-in;
 *                               the LISTING composes opt-in AND the live
 *                               list_as_mentor capability. The GET response
 *                               therefore also carries the READ-ONLY pair
 *                               `mentor_listed` (actively listed right now)
 *                               and `mentor_eligibility_reason` (stable
 *                               resolver deny slug, null while eligible) so
 *                               the frontend can explain a paused listing.
 *
 * Auth: required. Self-only.
 *
 * Cache: `no-store`.
 *
 * @package BCC\Trust\Core\REST
 * @since V2 Phase 2.5 (Preferences sub-tab)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Repositories\DbWriteCheck;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\StrictBoolParam;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class MyProfilePrefsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    /** PeepSo access constants — duplicated as ints to keep the file phpstan-clean
     *  even when PeepSo isn't loaded. Verified against peepso.php:70-72.
     *
     * ⚠ `friends` (30) does NOT come from peepso.php. It is
     * `PeepSoFriendsPlugin::ACCESS_FRIENDS`, defined in the peepso-friends
     * plugin, which is also what ENFORCES it — both through PeepSo's
     * `peepso_user_is_accessible` filter and through a raw clause its
     * `pre_user_query` appends to user search. Writing 30 here is
     * therefore only meaningful while that plugin is active; when it is
     * absent, `is_accessible_static` leaves 30 at deny, which is the
     * fail-closed direction. See {@see \BCC\Trust\Core\Support\ProfileAccess}.
     *
     * The level was previously unreachable through this API: a member
     * could not set "friends" at all, only through PeepSo's own profile
     * UI, even though every other surface already understood it.
     *
     * @var array<string, int>
     */
    private const PROFILE_VISIBILITY_TOKENS = [
        'public'  => 10,
        'members' => 20,
        'friends' => 30,
        'private' => 40,
    ];

    /**
     * `default_post_audience` (`peepso_last_used_post_privacy`).
     *
     * §F-169 added `friends` (30). It is still a SEPARATE map from the
     * profile-visibility one above, deliberately: they happen to hold the
     * same four entries now, but they are two public enums on two fields
     * and sharing a constant is how a future change to one silently
     * widens the other. That is exactly what the previous note warned
     * about, and the warning holds in the other direction too.
     *
     * ⚠⚠ WHY 30 HAD TO BE ADDED, rather than left out as "unused": PeepSo's
     * own posting UI can store 30, and this map is the read path as well as
     * the write path. With no entry for it, a stored 30 was reported as
     * `members`, so a settings form that GETs and then PATCHes — which is
     * what a settings form does — wrote 20 back and SILENTLY LOOSENED the
     * user's default from friends to members. Omitting a token from a
     * round-trip map is not neutral.
     *
     * ⚠ What `friends` means for a post TODAY: with peepso-friends removed
     * from production, `act_access = 30` resolves to the author only (the
     * §F-02 ladder's friends rung against an empty friend list). So this
     * now round-trips the user's choice faithfully, and that choice
     * currently means "only me" in practice. Reporting it honestly is
     * still right — the alternative was changing it without being asked —
     * but the copy shown beside this control is a product question, not
     * something this map can answer.
     *
     * @var array<string, int>
     */
    private const POST_AUDIENCE_TOKENS = [
        'public'  => 10,
        'members' => 20,
        'friends' => 30,
        'private' => 40,
    ];

    /**
     * Subset for `peepso_profile_post_acc` — PUBLIC is intentionally
     * absent (matches PeepSo's `access-profile-post` UI which strips it).
     *
     * @var array<string, int>
     */
    private const POST_VISIBILITY_TOKENS = [
        'members' => 20,
        'private' => 40,
    ];

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/profile-prefs',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'get'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/profile-prefs',
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [$instance, 'patch'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function get(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // ⚠ F-610: refuse rather than report a hide list we could not read.
        // Retryable, and it is the whole payload rather than one field,
        // because this is a settings FORM: showing the other fields beside a
        // silently-empty hide list is how an owner concludes they un-hid
        // something they did not.
        $hiddenHallIds = ProfileAccess::hiddenHallIdsOrUnknown($userId);
        if ($hiddenHallIds === null) {
            return ApiResponse::error(
                'bcc_unavailable',
                'Your profile preferences could not be read. Try again.',
                503
            );
        }

        $resp = ApiResponse::ok(self::readAll($userId, $hiddenHallIds));
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function patch(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $userId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        // ⚠ ALL VALIDATION BEFORE ANY WRITE (F-97). Phase 1 validates EVERY
        // present field and the one precondition a write can fail on
        // (PeepSo, for profile_visibility) before anything is written, so a
        // 422 or 503 writes nothing. This used to validate-and-write field by
        // field, so a 422 on a later field (e.g. a bad default_post_audience)
        // returned an error while earlier fields, including
        // profile_visibility, which feeds search and feed gating, were
        // already saved: a "failed" request that had partly succeeded.
        //
        // 📌 NOT a transaction: a WRITE that fails after validation passed
        // (a DB error in update_user_meta or the PeepSo row update) stops
        // Phase 2 and answers 500 with `data.saved` listing what already
        // persisted. Earlier writes are not rolled back.

        // ── Phase 1: validate, collecting the planned writes ─────────────
        $profileAcc = null; // ?int
        $profileVis = $request->get_param('profile_visibility');
        if ($profileVis !== null) {
            if (!is_string($profileVis) || !isset(self::PROFILE_VISIBILITY_TOKENS[$profileVis])) {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    '`profile_visibility` must be one of: public, members, friends, private.',
                    422
                );
            }
            if (!class_exists('\\PeepSoUser')) {
                return self::peepsoUnavailable();
            }
            $profileAcc = self::PROFILE_VISIBILITY_TOKENS[$profileVis];
        }

        /** @var array<string, string> $meta user_meta key => value to write */
        $meta = [];

        $postVis = $request->get_param('post_visibility');
        if ($postVis !== null) {
            if (!is_string($postVis) || !isset(self::POST_VISIBILITY_TOKENS[$postVis])) {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    '`post_visibility` must be one of: members, private.',
                    422
                );
            }
            $meta['peepso_profile_post_acc'] = (string) self::POST_VISIBILITY_TOKENS[$postVis];
        }

        $defaultAudience = $request->get_param('default_post_audience');
        if ($defaultAudience !== null) {
            if (!is_string($defaultAudience) || !isset(self::POST_AUDIENCE_TOKENS[$defaultAudience])) {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    '`default_post_audience` must be one of: public, members, friends, private.',
                    422
                );
            }
            $meta['peepso_last_used_post_privacy'] = (string) self::POST_AUDIENCE_TOKENS[$defaultAudience];
        }

        // Boolean flags (F-294): a value that is not a boolean is a 422,
        // checked here in the validation phase, before anything is written.
        // A bare FILTER_VALIDATE_BOOLEAN read "maybe" (or a typo) as false
        // and silently switched the setting OFF with a 200.
        foreach ([
            'hide_birthday_year'     => 'peepso_hide_birthday_year',
            'hide_online'            => 'peepso_hide_online_status',
            'hide_from_search'       => 'peepso_is_hide_profile_from_user_listing',
            'show_groups_on_profile' => ProfileAccess::META_SHOW_GROUPS,
            // F-341 section switches with their own storage. Halls is the
            // line above (F-270's key); reviews/disputes are handled after
            // this loop, because their storage is a §K2 HIDE flag.
            'show_about_on_profile'         => 'bcc_show_about_on_profile',
            'show_verifications_on_profile' => 'bcc_show_verifications_on_profile',
            'show_operator_on_profile'      => 'bcc_show_operator_on_profile',
            'show_blogs_on_profile'         => 'bcc_show_blogs_on_profile',
        ] as $param => $metaKey) {
            $raw = $request->get_param($param);
            if ($raw !== null) {
                $bool = StrictBoolParam::parse($raw);
                if ($bool === null) {
                    return self::notABoolean($param);
                }
                $meta[$metaKey] = $bool ? '1' : '0';
            }
        }

        // F-341 — the two section switches whose storage is a §K2 HIDE
        // flag. Collected here and written below through
        // PrivacySettings::writePartial, the SAME writer /me/privacy uses,
        // so these rows have one storage and one write path.
        //
        // ⚠ INVERTED: `show_reviews_on_profile = false` means
        // `reviews_hidden = true`. The inversion lives here and in the
        // contract and nowhere else — a second place that flipped it would
        // silently disagree with /me/privacy.
        $privacyFlags = [];
        foreach ([
            'show_reviews_on_profile'  => 'reviews_hidden',
            'show_disputes_on_profile' => 'disputes_hidden',
        ] as $param => $flag) {
            $rawFlag = $request->get_param($param);
            if ($rawFlag !== null) {
                $bool = StrictBoolParam::parse($rawFlag);
                if ($bool === null) {
                    return self::notABoolean($param);
                }
                $privacyFlags[$flag] = !$bool;
            }
        }

        // F-341 PR 3 — hidden_hall_ids. A LIST field, so it can ride
        // neither the boolean loop above nor the string-valued $meta map.
        //
        // ⚠ null and [] are DIFFERENT and must stay so: null means the
        // field was absent (leave the stored list alone), [] means "hide
        // nothing" — the only way a member un-hides their last Hall.
        // Collapsing them would make clearing the list impossible, which
        // is the un-fixable direction for a privacy control.
        $hiddenHalls = null;
        $rawHalls    = $request->get_param('hidden_hall_ids');
        if ($rawHalls !== null) {
            if (!is_array($rawHalls) || !array_is_list($rawHalls)) {
                return self::badHallIds('`hidden_hall_ids` must be an array of group ids.');
            }

            // ⚠⚠ REFUSED, NEVER TRUNCATED, and that is the whole point
            // of the cap living here. This is a DENY list: dropping the
            // entries past the ceiling would silently UN-HIDE exactly the
            // Halls the member asked to hide, and the member would be told
            // it saved.
            //
            // ⛔ Do not copy either neighbouring pattern:
            //   · AuthSupport::recordTrustedLoginNetwork() array_slice()s
            //     its list — safe there because it is SERVER-generated and
            //     dropping a trusted network only asks for a second factor
            //     again, the fail-closed direction;
            //   · the PER_PAGE_MAX family CLAMPS instead of refusing — safe
            //     because they bound a READ, where a smaller answer is a
            //     smaller answer and nothing is lost.
            // Both are the opposite shape to this one.
            if (count($rawHalls) > ProfileAccess::HIDDEN_HALL_IDS_MAX) {
                return self::badHallIds(sprintf(
                    '`hidden_hall_ids` accepts at most %d ids.',
                    ProfileAccess::HIDDEN_HALL_IDS_MAX
                ));
            }

            // ⚠ The WRITE path REFUSES a malformed id; the READER
            // ({@see ProfileAccess::hiddenHallIdsOrUnknown()}) SKIPS one. The
            // asymmetry is deliberate: a client sending junk has a bug and
            // should hear about it, while a corrupt stored row must not
            // blank a member's profile. Silently dropping an id here would
            // also make the GET that follows disagree with what was sent.
            $seen = [];
            foreach ($rawHalls as $id) {
                if (!is_int($id) && !(is_string($id) && $id !== '' && ctype_digit($id))) {
                    return self::badHallIds(
                        '`hidden_hall_ids` must contain positive integer group ids.'
                    );
                }
                // The (int) cast is DEFENCE, not behaviour: PHP coerces a
                // numeric-string array key to int by itself, so storing via
                // $seen[] normalises '12' to 12 whether or not this casts.
                // Mutating it away changes no answer and PHPStan still infers
                // list<int> through it, so no test and no type check can hold
                // it. Kept because the list is a PUBLIC wire field and the
                // guarantee should not rest on a language coercion.
                $value = (int) $id;
                if ($value <= 0) {
                    return self::badHallIds(
                        '`hidden_hall_ids` must contain positive integer group ids.'
                    );
                }
                $seen[$value] = true;
            }
            // Deduped before storage so a GET round-trips exactly what was
            // stored. A settings form GETs and then PATCHes; a list that
            // came back shorter than it went in would look like data loss.
            //
            // ⚠ NOT checked against the member's actual Hall membership,
            // deliberately. This is a deny list, so an id the member does
            // not belong to matches nothing and discloses nothing. A
            // membership check would cost a query on every PATCH and would
            // break hiding a Hall before joining it, or re-hiding one
            // after a leave and rejoin.
            $hiddenHalls = array_keys($seen);
        }

        // mentor_opt_in → bcc_mentor_opt_in (Rank Phase 7 §21.4). No
        // eligibility check on the WRITE: listing composes opt-in AND the
        // live capability at read time.
        $mentorOptIn = $request->get_param('mentor_opt_in');
        $mentorValue = $mentorOptIn !== null ? StrictBoolParam::parse($mentorOptIn) : null;
        if ($mentorOptIn !== null && $mentorValue === null) {
            return self::notABoolean('mentor_opt_in');
        }

        if ($profileAcc === null
            && $meta === []
            && $privacyFlags === []
            && $hiddenHalls === null
            && $mentorValue === null
        ) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'No profile preferences provided.',
                422
            );
        }

        // ⚠⚠ THE HIDE-LIST READ IS A PHASE-1 PRECONDITION (F-97). The
        // response echoes the whole settings form, so a hide list that
        // cannot be read has to refuse -- but refusing from the ECHO, where
        // this check used to sit, answered 503 after Phase 2 had already
        // committed. The member was told "Couldn't save" about a change that
        // WAS saved, and a member who then discards believes nothing
        // changed. Reading it here keeps the rule stated at the top of this
        // method: a 422 or 503 writes nothing.
        //
        // It is the LAST validation, after the "nothing provided" 422, so an
        // empty request still hears that it sent nothing.
        $hiddenHallIds = ProfileAccess::hiddenHallIdsOrUnknown($userId);
        if ($hiddenHallIds === null) {
            return ApiResponse::error(
                'bcc_unavailable',
                'Your profile preferences could not be read. Try again.',
                503
            );
        }

        // ── Phase 2: every field validated; write them ───────────────────
        // Each write is CHECKED (#449 review, M1) through DbWriteCheck: the
        // database's last error is cleared before it and read after it. The return value cannot be
        // used, because update_user_meta() also returns false when the value
        // is unchanged. The first failed write stops the sequence and the
        // request answers 500 with `data.saved`, the fields that DID persist,
        // so the client never reports "saved" for a partial write.
        /** @var list<string> $saved request field names already persisted */
        $saved = [];

        if ($profileAcc !== null) {
            $err       = null;
            $accBefore = null;
            $ok        = self::checkedWrite(static function () use ($userId, $profileAcc, &$err, &$accBefore): void {
                $err = self::writeProfileAccessibility($userId, $profileAcc, $accBefore);
            });
            if ($err instanceof WP_REST_Response) {
                return $err;
            }
            if (!$ok) {
                return self::writeFailed($userId, 'profile_visibility', $saved);
            }
            $saved[] = 'profile_visibility';
            // A saved CHANGE only (a settings form resends the same value):
            // caches that hold this member's posts react, e.g. the shared
            // anon hot feed drops its pages (F-02; FeedRankingService).
            if ($accBefore !== $profileAcc) {
                do_action('bcc_profile_visibility_changed', $userId, $profileAcc);
            }
        }
        // ⚠ BEFORE the writes: the listing-visible fields in this loop
        // are written DIRECTLY (and the opt-out through its own writer),
        // so they never reach PrivacySettings::writePartial's change
        // detection. Captured here so each purge key is covered by
        // exactly one mechanism. {@see LISTING_VISIBLE_META}
        $listingBefore = self::readListingVisibleBefore($userId, $meta);

        foreach ($meta as $metaKey => $value) {
            $field = self::META_FIELDS[$metaKey];
            // F-519: hide_from_search goes through its one writer, which also
            // writes the legacy opt-out '0' when it is switched off, and
            // checks each of its writes on its own.
            $ok = $metaKey === PrivacySettings::HIDE_FROM_LISTING_META
                ? PrivacySettings::writeSearchOptOut($userId, $value === '1')
                : self::checkedWrite(static fn () => update_user_meta($userId, $metaKey, $value));
            if (!$ok) {
                return self::writeFailed($userId, $field, $saved);
            }
            $saved[] = $field;
        }

        // Only the listing-visible fields that actually MOVED. A settings
        // form resends every value, so firing on a mere save would purge
        // the members tag every time anybody touched any preference.
        $listingChanged = self::listingVisibleChanged($meta, $listingBefore);
        if ($listingChanged !== []) {
            do_action('bcc_member_listing_fields_changed', $userId, $listingChanged);
        }

        foreach ($privacyFlags as $flag => $hidden) {
            // One flag per call, so `saved`/`failed` can name the REQUEST
            // field that failed — the v1.108 partial-failure contract.
            $ok = self::checkedWrite(static function () use ($userId, $flag, $hidden): void {
                PrivacySettings::writePartial($userId, [$flag => $hidden]);
            });
            $field = $flag === 'reviews_hidden'
                ? 'show_reviews_on_profile'
                : 'show_disputes_on_profile';
            if (!$ok) {
                return self::writeFailed($userId, $field, $saved);
            }
            $saved[] = $field;
        }
        if ($hiddenHalls !== null) {
            // Stored as an array of ints. ⚠ The whole validated list is
            // written; nothing here trims it. The ceiling was enforced
            // above, by refusing.
            $ok = self::checkedWrite(static fn () => update_user_meta(
                $userId,
                ProfileAccess::META_HIDDEN_HALL_IDS,
                $hiddenHalls
            ));
            if (!$ok) {
                return self::writeFailed($userId, 'hidden_hall_ids', $saved);
            }
            $saved[] = 'hidden_hall_ids';
        }
        if ($mentorValue !== null) {
            $ok = self::checkedWrite(static function () use ($userId, $mentorValue): void {
                \BCC\Trust\Core\Plugin::instance()->mentorListingService()->setOptIn($userId, $mentorValue);
            });
            if (!$ok) {
                return self::writeFailed($userId, 'mentor_opt_in', $saved);
            }
        }

        // ⚠⚠ NOT A SECOND READ. The hide list was proved readable in
        // Phase 1; re-reading it here would put the 503 back after the
        // writes, which is the whole defect this fixes. The echo uses the
        // list this request STORED when it stored one -- exactly the
        // validated value, and update_metadata() writes every row for the
        // key, so a later GET's UNION reads back the same list -- and the
        // Phase-1 read otherwise.
        $resp = ApiResponse::ok(self::readAll($userId, $hiddenHalls ?? $hiddenHallIds));
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    // ──────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────

    /** F-294: the 422 for a switch whose value is not a boolean. */
    private static function notABoolean(string $param): WP_REST_Response
    {
        return ApiResponse::error(
            'bcc_invalid_request',
            sprintf('`%s` must be true or false.', $param),
            422
        );
    }

    /**
     * @return array{
     *   profile_visibility: string,
     *   post_visibility: string,
     *   hide_birthday_year: bool,
     *   hide_online: bool,
     *   hide_from_search: bool,
     *   default_post_audience: string,
     *   show_groups_on_profile: bool,
     *   show_about_on_profile: bool,
     *   show_verifications_on_profile: bool,
     *   show_operator_on_profile: bool,
     *   show_blogs_on_profile: bool,
     *   show_reviews_on_profile: bool,
     *   show_disputes_on_profile: bool,
     *   hidden_hall_ids: list<int>,
     *   mentor_opt_in: bool,
     *   mentor_listed: bool,
     *   mentor_eligibility_reason: string|null,
     *   handle_next_change_at: string|null
     * }
     *
     * @param list<int> $hiddenHallIds already read, and vouched for, by the
     *                                 caller (F-610) -- see `hidden_hall_ids`
     *                                 below for why it is not read here
     */
    private static function readAll(int $userId, array $hiddenHallIds): array
    {
        // §21.4 mentor listing state — opt-in flag + live-composed
        // listing verdict (never materialized; a tier/rank/recovery
        // change pauses the listing on the next read with no sweep).
        $mentor = \BCC\Trust\Core\Plugin::instance()->mentorListingService()->listingFor($userId);

        return [
            'profile_visibility'    => self::tokenForAcc(
                self::readProfileAccessibility($userId),
                self::PROFILE_VISIBILITY_TOKENS,
                'public' // matches PeepSo schema default
            ),
            'post_visibility'       => self::tokenForAcc(
                self::readPostAccessibility($userId),
                self::POST_VISIBILITY_TOKENS,
                'members' // safest default — anyone logged in can post
            ),
            'hide_birthday_year'    => self::flag($userId, 'peepso_hide_birthday_year', false),
            'hide_online'           => self::flag($userId, 'peepso_hide_online_status', false),
            // F-519: the SAME reader as /me/privacy `discovery_optout`, its
            // alias, so the switch shows what search does: any row that
            // reads as on, and the legacy opt-out until the F-257 fold is
            // done. Unreadable reads as on (hidden), as /me/privacy does.
            'hide_from_search'      => PrivacySettings::flag($userId, 'discovery_optout'),
            // ⚠ POST_AUDIENCE_TOKENS, matching this field's WRITE path.
            // Read and write stay pinned to the SAME map, so a client can
            // never GET a token here that the write path would refuse.
            //
            // §F-169 fixed what the previous note recorded: a stored 30
            // was reported as 'members', so a GET-then-PATCH round trip
            // wrote 20 back and loosened friends to members. 30 now has a
            // token, so the round trip preserves it.
            //
            // ⚠ The 'members' fallback below is for a value with NO token
            // at all — an unparseable or out-of-range meta value, which
            // this column can hold since PeepSo does not validate it. It
            // is no longer reachable for 30.
            'default_post_audience' => self::tokenForAcc(
                self::readLastUsedPostPrivacy($userId),
                self::POST_AUDIENCE_TOKENS,
                'members' // PeepSo's safest default for posts
            ),
            // ⚠ default TRUE, unlike every other flag here — see the
            // header note and ProfileAccess::showsGroupsOnProfile().
            //
            // Read through the SAME reader the profile gate uses, like
            // `hide_from_search` and `hidden_hall_ids` above, so the
            // switch cannot show a state that differs from the one being
            // enforced. The gate itself cannot serve this field: it
            // answers true for the owner by construction, and the owner
            // is who is asking here — so this takes the UNGATED reader
            // and applies the owner's own answer.
            //
            // ⚠ Unreadable reports OFF, matching what the gate is doing
            // to their profile at that moment. Reporting ON would tell a
            // member their groups are listed while they are withheld.
            'show_groups_on_profile'    => ProfileAccess::showsGroupsOnProfileOrUnknown($userId) ?? false,
            // F-341 — all default ON. ⚠ The last two are INVERTED reads of
            // §K2 flags, not their own storage; see the header.
            // ⚠⚠ F-610: through the SAME reader the section gates use, with
            // an unreadable read reporting OFF. These four used self::flag()
            // -- get_user_meta, first row, absent OR unreadable meaning ON --
            // while their gates have been fail-closed since #887. So a failed
            // read told the owner "shown" at the moment their own profile was
            // hiding the section. Same fix and same direction as
            // show_groups_on_profile below.
            'show_about_on_profile'         => ProfileAccess::showFlagOrUnknown($userId, 'bcc_show_about_on_profile') ?? false,
            'show_verifications_on_profile' => ProfileAccess::showFlagOrUnknown($userId, 'bcc_show_verifications_on_profile') ?? false,
            'show_operator_on_profile'      => ProfileAccess::showFlagOrUnknown($userId, 'bcc_show_operator_on_profile') ?? false,
            'show_blogs_on_profile'         => ProfileAccess::showFlagOrUnknown($userId, 'bcc_show_blogs_on_profile') ?? false,
            'show_reviews_on_profile'       => !PrivacySettings::flag($userId, 'reviews_hidden'),
            'show_disputes_on_profile'      => !PrivacySettings::flag($userId, 'disputes_hidden'),
            // F-341 PR 3 — read through the SAME reader the gate uses, so
            // a client can never be shown a list that differs from the one
            // actually being enforced on its profile.
            //
            // ⚠⚠ F-610: passed IN, already read, because an unreadable list
            // has no honest value for this field. A bool can report its
            // strict side; a DENY LIST cannot be enumerated at all, and []
            // would tell the owner nothing is hidden at the very moment every
            // hidden Hall is being withheld. Both callers refuse with 503
            // instead, so this is always a list the reader vouched for.
            'hidden_hall_ids'               => $hiddenHallIds,
            'mentor_opt_in'             => $mentor['opted_in'],
            'mentor_listed'             => $mentor['listed'],
            'mentor_eligibility_reason' => $mentor['reason'],
            // F-333: read-only. When the owner may next change their
            // handle (ISO-8601 UTC), or null when they can change it now,
            // so the handle form can say so before a submit.
            'handle_next_change_at'     => \BCC\Trust\Core\Plugin::instance()->handleService()->nextChangeAt($userId),
        ];
    }

    /**
     * Read peepso_last_used_post_privacy as int. Returns 0 when unset
     * (no prior post) — readAll() then falls through to the "members"
     * fallback in tokenForAcc().
     */
    private static function readLastUsedPostPrivacy(int $userId): int
    {
        $raw = get_user_meta($userId, 'peepso_last_used_post_privacy', true);
        if (!is_numeric($raw)) {
            return 0;
        }
        return (int) $raw;
    }

    private static function readProfileAccessibility(int $userId): int
    {
        if (!class_exists('\\PeepSoUser')) {
            return 10; // PeepSo schema default = ACCESS_PUBLIC
        }
        $value = \PeepSoUser::get_instance($userId)->get_profile_accessibility();
        return is_numeric($value) ? (int) $value : 10;
    }

    private static function readPostAccessibility(int $userId): int
    {
        if (!class_exists('\\PeepSoUser')) {
            return 20;
        }
        $value = \PeepSoUser::get_instance($userId)->get_profile_post_accessibility();
        return is_numeric($value) ? (int) $value : 20;
    }

    /** user_meta key → the PATCH field that writes it (for `data.saved`). */
    private const META_FIELDS = [
        'peepso_profile_post_acc'                  => 'post_visibility',
        'peepso_last_used_post_privacy'            => 'default_post_audience',
        'peepso_hide_birthday_year'                => 'hide_birthday_year',
        'peepso_hide_online_status'                => 'hide_online',
        'peepso_is_hide_profile_from_user_listing' => 'hide_from_search',
        ProfileAccess::META_SHOW_GROUPS            => 'show_groups_on_profile',
        'bcc_show_about_on_profile'                => 'show_about_on_profile',
        'bcc_show_verifications_on_profile'        => 'show_verifications_on_profile',
        'bcc_show_operator_on_profile'             => 'show_operator_on_profile',
        'bcc_show_blogs_on_profile'                => 'show_blogs_on_profile',
    ];

    /**
     * The meta keys this endpoint writes DIRECTLY that a cached member
     * LISTING renders, mapped to the key name the cache layer uses.
     *
     * ⚠ Only these two. Everything else in `$meta` changes the profile
     * payload, not a member card, and the §K2 flags are covered by
     * `PrivacySettings::writePartial`. One key, one mechanism — so
     * adding a key here means checking it is not already covered there.
     *
     * The opt-out is reported under its PUBLIC name,
     * `discovery_optout`, rather than the `hide_from_search` request
     * field, so the cache layer keeps one vocabulary
     * ({@see EdgeCache::MEMBER_LISTING_KEYS}).
     *
     * @var array<string, string>
     */
    private const LISTING_VISIBLE_META = [
        'bcc_show_about_on_profile'                => 'show_about_on_profile',
        PrivacySettings::HIDE_FROM_LISTING_META     => 'discovery_optout',
    ];

    /**
     * The stored state of each listing-visible key this save will write,
     * read through THE SAME READER that enforces it.
     *
     * `null` means the before-state could not be trusted, and
     * {@see listingVisibleChanged()} then treats every such key as
     * changed — over-purging costs a cache miss, under-purging serves a
     * stale listing to everyone for the rest of its TTL.
     *
     * ⚠⚠ NEITHER READ IS HAND-ROLLED, and that is the point. Each key
     * already has an owner that defines its semantics, so this asks that
     * owner rather than keeping a second copy of the defaults:
     *
     *   - the F-341 show flag → `ProfileAccess::showFlagOrUnknown()`,
     *     which is what the profile gate itself uses (absent or '' is ON,
     *     the permissive default; an unrecognised value hides);
     *   - the opt-out → `PrivacySettings::flagOrUnknown()` under its
     *     public name, which answers AS SEARCH APPLIES IT — including
     *     the legacy key, while the fold migration still has it read
     *     ({@see PrivacySettings::searchOptOut()}).
     *
     * This replaced an inline read that re-derived both defaults and took
     * the FIRST meta row per key. Two consequences, in order of how much
     * they matter:
     *
     *   1. The defaults are no longer defined twice. A second copy cannot
     *      drift from the gate it is supposed to agree with, because
     *      there is no second copy.
     *   2. Duplicate rows for one key now read the same way here as
     *      everywhere else — STRICTEST wins, not first. First-row could
     *      answer "shown" where the gate answers "hidden", and a save
     *      that moved the gate's answer would then look unchanged and
     *      purge nothing. Reachable only through a direct
     *      `add_user_meta()`, so this is agreement rather than a bug
     *      being fixed.
     *
     * ⚠ Not a free read, but close to it: both readers go through
     * `UserMetaRepository::valuesOrUnknown()`, which memoizes per (user,
     * key), and this endpoint ALREADY reads the About flag through
     * `ProfileAccess` when it builds the response. One read serves both.
     *
     * @param  array<string, string> $meta
     * @return array<string, bool>|null
     */
    private static function readListingVisibleBefore(int $userId, array $meta): ?array
    {
        $keys = array_values(array_intersect(
            array_keys(self::LISTING_VISIBLE_META),
            array_keys($meta)
        ));
        if ($keys === []) {
            return [];
        }

        $before = [];
        foreach ($keys as $key) {
            // Both answer in the SAME polarity as the value being written:
            // the show flag is true-means-SHOWN and is written '1' to show;
            // the opt-out is true-means-HIDDEN and is written '1' to hide.
            $state = $key === PrivacySettings::HIDE_FROM_LISTING_META
                ? PrivacySettings::flagOrUnknown($userId, 'discovery_optout')
                : ProfileAccess::showFlagOrUnknown($userId, $key);

            if ($state === null) {
                return null;
            }

            $before[$key] = $state;
        }

        return $before;
    }

    /**
     * Which listing-visible keys this save actually moved, under the
     * cache layer's names.
     *
     * @param  array<string, string>    $meta
     * @param  array<string, bool>|null $before
     * @return list<string>
     */
    private static function listingVisibleChanged(array $meta, ?array $before): array
    {
        $changed = [];
        foreach (self::LISTING_VISIBLE_META as $metaKey => $publicKey) {
            if (!array_key_exists($metaKey, $meta)) {
                continue;
            }
            if ($before === null) {
                $changed[] = $publicKey;
                continue;
            }
            if (($before[$metaKey] ?? null) !== ($meta[$metaKey] === '1')) {
                $changed[] = $publicKey;
            }
        }

        return $changed;
    }

    /**
     * Run one write and report whether the database accepted it, via
     * {@see DbWriteCheck} ($wpdb stays in the Repositories layer, §1).
     *
     * The write's return value is ignored: update_user_meta() answers false
     * for an UNCHANGED value as well as for a failure, so "false" is not an
     * error signal. ⚠ Last-resort check: a write lost on wpdb's `! ready`
     * early return leaves last_error empty and counts as saved. See
     * DbWriteCheck for why a write through a WordPress API cannot do better.
     */
    private static function checkedWrite(callable $write): bool
    {
        return DbWriteCheck::run($write);
    }

    /** @param list<string> $saved */
    private static function writeFailed(int $userId, string $field, array $saved): WP_REST_Response
    {
        \BCC\Core\Log\Logger::error('[MyProfilePrefs] preference write failed; stopped', [
            'user_id' => $userId,
            'field'   => $field,
            'saved'   => $saved,
            'error'   => DbWriteCheck::lastError(),
        ]);

        return ApiResponse::error(
            'bcc_internal_error',
            'Some of your preferences could not be saved. Please try again.',
            500,
            ['saved' => $saved, 'failed' => $field]
        );
    }

    /**
     * One 422 shape for every `hidden_hall_ids` rejection, so a refusal
     * cannot drift between the four places that can raise it.
     */
    private static function badHallIds(string $message): WP_REST_Response
    {
        return ApiResponse::error('bcc_invalid_request', $message, 422);
    }

    private static function peepsoUnavailable(): WP_REST_Response
    {
        return ApiResponse::error(
            'bcc_peepso_unavailable',
            'Profile preferences require PeepSo. The administrator should activate the PeepSo plugin.',
            503
        );
    }

    /** @param int|null $before set to the stored level before this write */
    private static function writeProfileAccessibility(int $userId, int $accInt, ?int &$before = null): ?WP_REST_Response
    {
        if (!class_exists('\\PeepSoUser')) {
            return self::peepsoUnavailable();
        }
        $user = \PeepSoUser::get_instance($userId);
        $row = $user->get_peepso_user();
        $before = isset($row['usr_profile_acc']) ? (int) $row['usr_profile_acc'] : null;
        $row['usr_profile_acc'] = $accInt;
        $user->update_peepso_user($row);

        return null;
    }

    /**
     * @param array<string, int> $tokenMap
     */
    private static function tokenForAcc(int $acc, array $tokenMap, string $fallback): string
    {
        foreach ($tokenMap as $token => $intValue) {
            if ($intValue === $acc) {
                return $token;
            }
        }
        return $fallback;
    }

    private static function flag(int $userId, string $key, bool $default): bool
    {
        $raw = get_user_meta($userId, $key, true);
        if (!is_string($raw) || $raw === '') {
            return $default;
        }
        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }
}
