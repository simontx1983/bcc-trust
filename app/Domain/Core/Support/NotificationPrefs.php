<?php
/**
 * NotificationPrefs — central reader/writer for §I1 notification toggles.
 *
 * Two surfaces controlled by these flags:
 *
 *   - bell_<type>     — gate per-event in NotificationDispatcher::dispatch.
 *                       When false, the dispatcher skips writing to
 *                       peepso_notifications for that event type. Default
 *                       true (V1 baseline: all bell events on).
 *   - email_digest    — opt in to the weekly email digest cron. Default
 *                       false (§I1: "off by default, opt-in").
 *
 * Storage mirrors PrivacySettings:
 *   - One wp_usermeta row per flag, namespaced `bcc_notif_pref_*`
 *   - Stored as "1" / "0" strings (FILTER_VALIDATE_BOOLEAN-clean)
 *   - Missing rows fall back to per-flag default
 *
 * Why per-key rather than a single JSON blob: matches the existing
 * PrivacySettings idiom, supports atomic single-flag writes (the
 * unsubscribe endpoint flips just `email_digest` without touching
 * bell), and keeps wpdb queries trivial.
 *
 * @package BCC\Trust\Core\Support
 * @since V1.5 (§I1 notification preferences)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Core\Repositories\UserMetaRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class NotificationPrefs
{
    /**
     * §I1 bell event types — must match NotificationType::ALL.
     * Listed here explicitly so the schema doesn't drift if
     * NotificationType gains internal-only types later.
     *
     * @var list<string>
     */
    public const BELL_TYPES = [
        NotificationType::REACTION,
        NotificationType::REVIEW,
        NotificationType::CARD_WATCHED,
        NotificationType::RANK_UP,
        // RANK_DEMOTED + HOLDER_COMMUNITY_LIVE were dispatched but
        // missing here (registration drift) — backfilled in Rank
        // Phase 8; NotificationTypeRegistrationTest now pins
        // BELL_TYPES == NotificationType::ALL.
        NotificationType::RANK_DEMOTED,
        // Rank Phase 8 recovery + misconduct notices (bell-only).
        NotificationType::RANK_RECOVERY_STARTED,
        NotificationType::RANK_RECOVERY_REMINDER,
        NotificationType::RANK_DECAY_WARNING,
        NotificationType::RANK_FINDING_ISSUED,
        NotificationType::RANK_APPEAL_OUTCOME,
        NotificationType::RANK_FINDING_REVERSED,
        NotificationType::WELCOME,
        NotificationType::MENTION,
        NotificationType::HALL_POST,
        NotificationType::COMMENT_RECEIVED,
        NotificationType::ATTESTATION_VOUCH_RECEIVED,
        NotificationType::ATTESTATION_STAND_BEHIND_RECEIVED,
        NotificationType::ATTESTATION_REVOKED,
        NotificationType::ATTESTATION_REAFFIRMED,
        NotificationType::DIVERGENCE_STATE_WARNING,
        NotificationType::HOLDER_COMMUNITY_LIVE,
        NotificationType::DELEGATOR_GROUP_REMOVED,
        NotificationType::CONTENT_AUTO_HIDDEN,
        NotificationType::CLAIM_BADGE_REMOVED,
        NotificationType::GROUP_JOIN_REQUESTED,
        NotificationType::GROUP_JOIN_APPROVED,
        NotificationType::GROUP_INVITED,
        NotificationType::ANNOUNCEMENT_HIDDEN,
        NotificationType::ANNOUNCEMENT_RESTORED,
        NotificationType::VALIDATOR_OWNER_LINKED,
        NotificationType::VALIDATOR_OWNER_REVOKED,
        NotificationType::VALIDATOR_OWNER_LINK_CANCELLED,
        NotificationType::VALIDATOR_OWNERSHIP_GRANTED,
        NotificationType::VALIDATOR_OWNERSHIP_REMOVED,
        NotificationType::COMMUNITY_OWNER_APPOINTED,
        NotificationType::VALIDATOR_TEAM_INVITED,
        NotificationType::VALIDATOR_TEAM_ENDED,
        NotificationType::REVIEW_REPLY,
        NotificationType::CONTENT_REPORT_FILED,
        NotificationType::PROFILE_POST,
    ];

    /**
     * V2 Phase 1 push event types — intentionally narrower than the
     * bell taxonomy (per the locked plan: "bell shows everything;
     * push is 'you really need to know'"). Identifiers are short
     * forms since they're scoped to the `push.events` sub-object;
     * the dispatcher maps them to the underlying source hooks.
     *
     * @var list<string>
     */
    public const PUSH_TYPES = [
        'review',
        'dispute_outcome',
        'mention',
        'hall_post',
        'comment_received',
        'attestation_vouch_received',
        'attestation_stand_behind_received',
        'attestation_revoked',
        'attestation_reaffirmed',
        'divergence_state_warning',
        'holder_community_live',
    ];

    /** wp_usermeta key prefix. Renaming requires a migration. */
    private const META_PREFIX = 'bcc_notif_pref_';

    /**
     * Per-flag defaults.
     *   - email_digest off (§I1 V1 baseline: opt-in)
     *   - all bell events on (§I1 V1 baseline)
     *   - push master OFF until the user explicitly enables it (a
     *     browser permission prompt fires; no silent dispatch)
     *   - all push events ON when push is first enabled (P1.C3 —
     *     anti-noise carries the load via debounce + aggregation)
     */
    private const DEFAULTS = [
        'email_digest'                                       => false,
        'bell_bcc_reaction'                                  => true,
        'bell_bcc_review'                                    => true,
        'bell_bcc_card_watched'                              => true,
        'bell_bcc_rank_up'                                   => true,
        'bell_bcc_rank_demoted'                              => true,
        'bell_bcc_rank_recovery_started'                     => true,
        'bell_bcc_rank_recovery_reminder'                    => true,
        'bell_bcc_rank_decay_warning'                        => true,
        'bell_bcc_rank_finding_issued'                       => true,
        'bell_bcc_rank_appeal_outcome'                       => true,
        'bell_bcc_rank_finding_reversed'                     => true,
        'bell_bcc_welcome'                                   => true,
        'bell_bcc_mention'                                   => true,
        'bell_bcc_hall_post'                                 => true,
        'bell_bcc_comment_received'                          => true,
        'bell_bcc_attestation_vouch_received'                => true,
        'bell_bcc_attestation_stand_behind_received'         => true,
        'bell_bcc_attestation_revoked'                       => true,
        'bell_bcc_attestation_reaffirmed'                    => true,
        'bell_bcc_divergence_state_warning'                  => true,
        'bell_bcc_holder_community_live'                     => true,
        'bell_bcc_delegator_group_removed'                   => true,
        'bell_bcc_content_auto_hidden'                       => true,
        'bell_bcc_claim_badge_removed'                       => true,
        'bell_bcc_group_join_requested'                      => true,
        'bell_bcc_group_join_approved'                       => true,
        'bell_bcc_group_invited'                             => true,
        'bell_bcc_announcement_hidden'                       => true,
        'bell_bcc_announcement_restored'                     => true,
        'bell_bcc_validator_owner_linked'                    => true,
        'bell_bcc_validator_owner_revoked'                   => true,
        'bell_bcc_validator_owner_link_cancelled'            => true,
        'bell_bcc_validator_ownership_granted'               => true,
        'bell_bcc_validator_ownership_removed'               => true,
        'bell_bcc_community_owner_appointed'                 => true,
        'bell_bcc_validator_team_invited'                    => true,
        'bell_bcc_validator_team_ended'                      => true,
        'bell_bcc_review_reply'                              => true,
        'bell_bcc_content_report_filed'                      => true,
        'bell_bcc_profile_post'                              => true,
        'push_master'                                        => false,
        'push_event_review'                                  => true,
        'push_event_dispute_outcome'                         => true,
        'push_event_mention'                                 => true,
        'push_event_hall_post'                               => true,
        'push_event_comment_received'                        => true,
        'push_event_attestation_vouch_received'              => true,
        'push_event_attestation_stand_behind_received'       => true,
        'push_event_attestation_revoked'                     => true,
        'push_event_attestation_reaffirmed'                  => true,
        'push_event_divergence_state_warning'                => true,
        'push_event_holder_community_live'                   => true,
    ];

    /**
     * Read every flag for the GET /me/notification-prefs response shape.
     *
     * `push_available` is a server-side capability flag — true when
     * BCC_PUSH_VAPID_PUBLIC_KEY is configured. Frontends should gate
     * the "Enable push" CTA on it so users on instances without VAPID
     * keys don't see an enable-then-fail flow on cold start. Additive
     * field; older clients ignore it and fall through to the existing
     * browser-support check.
     *
     * @return array{
     *   email_digest: bool,
     *   bell: array<string, bool>,
     *   push: array{enabled: bool, events: array<string, bool>},
     *   push_available: bool
     * }
     */
    public static function readAll(int $userId): array
    {
        $keys = ['email_digest', 'push_master'];
        foreach (self::BELL_TYPES as $type) {
            $keys[] = 'bell_' . $type;
        }
        foreach (self::PUSH_TYPES as $type) {
            $keys[] = 'push_event_' . $type;
        }
        // ONE batched guarded read (F-489), chunked by core's MAX_KEYS, in
        // place of one read per flag.
        $flags = self::flags($userId, $keys);

        $bell = [];
        foreach (self::BELL_TYPES as $type) {
            $bell[$type] = $flags['bell_' . $type] ?? false;
        }
        $pushEvents = [];
        foreach (self::PUSH_TYPES as $type) {
            $pushEvents[$type] = $flags['push_event_' . $type] ?? false;
        }
        return [
            'email_digest'   => $flags['email_digest'] ?? false,
            'bell'           => $bell,
            'push'           => [
                'enabled' => $flags['push_master'] ?? false,
                'events'  => $pushEvents,
            ],
            'push_available' => self::pushAvailable(),
        ];
    }

    /**
     * Server-side push capability check — true when VAPID keys are
     * configured via the BCC_PUSH_VAPID_PUBLIC_KEY constant in
     * wp-config.php. Mirrors MyPushSubscriptionEndpoint::vapidPublicKey()
     * without exposing the key value itself.
     *
     * Public so future call sites (e.g. an admin dashboard banner)
     * can probe the same signal without re-implementing the check.
     */
    public static function pushAvailable(): bool
    {
        if (!defined('BCC_PUSH_VAPID_PUBLIC_KEY')) {
            return false;
        }
        $value = constant('BCC_PUSH_VAPID_PUBLIC_KEY');
        return is_string($value) && $value !== '';
    }

    /**
     * Bell-pref gate used by NotificationDispatcher::dispatch. Returns
     * true when the user wants this event type in their bell. Defaults
     * to true on missing meta (§I1 V1 baseline).
     */
    public static function isBellEnabled(int $userId, string $eventType): bool
    {
        if ($userId <= 0) {
            return true; // fail-open for system-side dispatch (no recipient context)
        }
        if (!in_array($eventType, self::BELL_TYPES, true)) {
            // Unknown type — write through. Future event types should
            // be added to BELL_TYPES before their dispatcher subscribes.
            return true;
        }
        return self::flag($userId, 'bell_' . $eventType);
    }

    /**
     * Email-digest opt-in gate used by the weekly cron: true, false, or
     * null when the preference could not be read (F-649). The cron tells
     * the two apart — an unreadable preference is counted as Failed, never
     * as the member's own choice — so there is no bool wrapper here.
     */
    public static function isEmailDigestEnabledOrUnknown(int $userId): ?bool
    {
        if ($userId <= 0) {
            return false;
        }
        return \BCC\Trust\Core\Plugin::instance()
            ->notificationRepository()
            ->hasUserMetaFlag($userId, self::META_PREFIX . 'email_digest', true);
    }

    /**
     * Push-pref gate used by the V2 Phase 1 PushDispatcher::enqueue.
     * Returns true only when BOTH (master ON) AND (per-event ON). An
     * unknown event type fails closed so a runaway dispatcher subscriber
     * can never trigger a push for an event the user couldn't toggle.
     */
    public static function isPushEnabled(int $userId, string $eventType): bool
    {
        if ($userId <= 0) {
            return false;
        }
        if (!in_array($eventType, self::PUSH_TYPES, true)) {
            return false;
        }
        if (!self::flag($userId, 'push_master')) {
            return false;
        }
        return self::flag($userId, 'push_event_' . $eventType);
    }

    /**
     * Master-toggle gate. Used by the subscription-registration endpoint
     * to refuse new device registrations when the user has push disabled
     * at the account level.
     */
    public static function isPushMasterEnabled(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        return self::flag($userId, 'push_master');
    }

    /**
     * Atomic single-flag setter for the master toggle. Used by the
     * subscription-registration endpoint to flip push_master = true on
     * first successful subscribe, and by the master-disable path to
     * flip it back to false alongside the subscription teardown.
     */
    public static function setPushMaster(int $userId, bool $enabled): void
    {
        if ($userId <= 0) {
            return;
        }
        self::writeFlag($userId, 'push_master', $enabled);
    }

    /**
     * Write a partial set of flags. Accepts the nested shape
     * `{email_digest, bell: {...}, push: {enabled, events: {...}}}` —
     * unknown keys silently dropped.
     *
     * @param array{
     *   email_digest?: bool,
     *   bell?: array<string, bool>,
     *   push?: array{enabled?: bool, events?: array<string, bool>}
     * } $partial
     */
    public static function writePartial(int $userId, array $partial): void
    {
        if ($userId <= 0) {
            return;
        }

        if (array_key_exists('email_digest', $partial)) {
            self::writeFlag($userId, 'email_digest', (bool) $partial['email_digest']);
        }

        if (isset($partial['bell']) && is_array($partial['bell'])) {
            foreach ($partial['bell'] as $type => $value) {
                if (!is_string($type) || !in_array($type, self::BELL_TYPES, true)) {
                    continue;
                }
                self::writeFlag($userId, 'bell_' . $type, (bool) $value);
            }
        }

        if (isset($partial['push']) && is_array($partial['push'])) {
            $push = $partial['push'];
            if (array_key_exists('enabled', $push)) {
                self::writeFlag($userId, 'push_master', (bool) $push['enabled']);
            }
            if (isset($push['events']) && is_array($push['events'])) {
                foreach ($push['events'] as $type => $value) {
                    if (!is_string($type) || !in_array($type, self::PUSH_TYPES, true)) {
                        continue;
                    }
                    self::writeFlag($userId, 'push_event_' . $type, (bool) $value);
                }
            }
        }
    }

    /**
     * Atomic single-flag setter. Used by the unsubscribe endpoint to
     * flip just `email_digest` without round-tripping through the full
     * partial-write surface.
     */
    public static function setEmailDigest(int $userId, bool $enabled): bool
    {
        if ($userId <= 0) {
            return false;
        }

        // WordPress returns false both for a failed write and an identical
        // value. Confirm the persisted state, including duplicate rows.
        // "Not saved" (false) and "could not read" (null) both mean not
        // confirmed: the caller answers 503 and the write is idempotent.
        $metaKey = self::META_PREFIX . 'email_digest';
        update_user_meta($userId, $metaKey, $enabled ? '1' : '0');
        return \BCC\Trust\Core\Plugin::instance()
            ->notificationRepository()
            ->hasUserMetaFlag($userId, $metaKey, $enabled) === true;
    }

    /**
     * @return list<int> wp_user IDs with email_digest = true. Used by
     *   the weekly digest cron to enumerate recipients without scanning
     *   the full users table.
     */
    public static function findEmailDigestOptIns(int $limit = 5000, int $afterUserId = 0): array
    {
        $key = self::META_PREFIX . 'email_digest';

        return \BCC\Trust\Core\Plugin::instance()
            ->notificationRepository()
            ->findUserIdsByMetaFlag($key, $limit, $afterUserId);
    }

    /** Opted-in member count, for the admin Email Digest page; null if unreadable. */
    public static function countEmailDigestOptIns(): ?int
    {
        return \BCC\Trust\Core\Plugin::instance()
            ->notificationRepository()
            ->countUsersByMetaFlag(self::META_PREFIX . 'email_digest');
    }

    /**
     * Per-flag default lookup (used by readAll + flag()).
     */
    private static function defaultFor(string $key): bool
    {
        return self::DEFAULTS[$key] ?? false;
    }

    /**
     * Read one flag, applying the per-flag default when no meta row exists.
     * F-489: a flag that cannot be READ is false (no bell, no push, no
     * digest), never its "on" default. {@see flags()}
     */
    private static function flag(int $userId, string $key): bool
    {
        return self::flags($userId, [$key])[$key] ?? false;
    }

    /**
     * Read several flags in as few guarded reads as possible: one
     * UserMetaRepository call per MAX_KEYS keys (bcc-core's ProbesReads,
     * never get_user_meta()), so readAll() is a handful of queries, not one
     * per flag. An absent row applies the per-flag default; a stored row
     * holds "1" / "0" (the first row when a key is duplicated, as
     * get_user_meta(..., true) answered).
     *
     * UNKNOWN (a chunk that cannot be trusted) is CLOSED for the keys in it:
     * false, whatever the default, so a bell, a push or a digest is never
     * sent on a preference nobody could read. Nothing is written.
     *
     * @param  list<string> $keys
     * @return array<string, bool>
     */
    private static function flags(int $userId, array $keys): array
    {
        $out = [];
        if ($userId <= 0) {
            foreach ($keys as $key) {
                $out[$key] = self::defaultFor($key);
            }
            return $out;
        }

        foreach (array_chunk($keys, UserMetaRepository::MAX_KEYS) as $chunk) {
            $metaKeys = array_map(static fn (string $key): string => self::META_PREFIX . $key, $chunk);
            $values   = UserMetaRepository::firstValuesOrUnknown([$userId], $metaKeys);
            foreach ($chunk as $key) {
                if ($values === null) {
                    $out[$key] = false;
                    continue;
                }
                $raw       = $values[$userId][self::META_PREFIX . $key] ?? '';
                $out[$key] = $raw === '' ? self::defaultFor($key) : filter_var($raw, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $out;
    }

    private static function writeFlag(int $userId, string $key, bool $value): void
    {
        update_user_meta($userId, self::META_PREFIX . $key, $value ? '1' : '0');
    }
}
