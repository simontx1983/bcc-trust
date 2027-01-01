<?php
/**
 * DigestService — §I1 weekly email digest.
 *
 * Cron-driven re-engagement loop. Every week, walks users who have
 * `bcc_notif_pref_email_digest = 1` and emails them a plain-text
 * summary of their unread BCC notifications from the past 7 days.
 *
 * Design choices:
 *   - **Plain text only.** No HTML template. Emails get to the inbox
 *     more reliably + easier to debug. V2 may bring HTML once we have
 *     the volume to justify a template pipeline.
 *   - **Cursor by timestamp for CONTENT; a ledger for DELIVERY.** Each
 *     run looks at the trailing 7 days of unread rows, so a user who
 *     logs in and reads everything between digests gets nothing the
 *     next week — which is the right outcome. What that cursor cannot
 *     answer is "has this member already been mailed for this window",
 *     and the unread rows are still unread after a send, so a retried
 *     or overlapping run would compose the very same email again.
 *     F-618 added {@see \BCC\Trust\Core\Repositories\DigestSendLedgerRepository}
 *     — one row per (member, weekly slot), claimed before the send —
 *     so delivery is at most once per member per window. One digest per
 *     member per week however it was sent: a manual run counts as that
 *     week's for the members it reached (owner decision, 2026-12-02).
 *     ⚠ That rule needs TWO guards, not one. The window key alone
 *     only holds when the manual run comes AFTER the slot; a manual
 *     run before it claims the previous bucket, and the scheduled run
 *     opens a new one and mails the member again. So the run also
 *     skips anyone mailed within
 *     {@see DigestSendLedgerRepository::MIN_RESEND_INTERVAL_SECONDS},
 *     which holds in both orders, and the per-window PK stays as the
 *     backstop that survives a crash mid-run.
 *   - **One run at a time.** The cron tick and both admin doors take the
 *     same advisory lock, so an overlapping run sends nothing instead of
 *     a second copy of everything.
 *   - **One-click unsubscribe.** Every email carries a signed URL
 *     that flips `email_digest = false` without a login. Token =
 *     HMAC-SHA256(uid|exp, wp_salt('auth')); 90-day expiry.
 *   - **Fail-soft.** A wp_mail() failure for one user logs but does
 *     not abort the cron. The next run sees the same unread rows.
 *   - **Bounded per-user volume.** Each digest tops out at a max-items
 *     cap (default 25) + a "+N more" footer. Power users with hundreds
 *     of unread rows get a digestible summary, not a wall of text.
 *   - **Admin-controlled (Email Digest page).** On/off, weekday + hour,
 *     lookback window and max items live in {@see DigestSettings}; every
 *     run is recorded there (last 8). Suspended and PeepSo-banned members
 *     are skipped. Only `email_digest = 1` members ever receive it —
 *     consent is never inferred (PeepSo's own digest flag is NOT read).
 *   - **One-click unsubscribe in the mail client too.** Every email carries
 *     `List-Unsubscribe` + `List-Unsubscribe-Post` (RFC 8058) pointing at
 *     the same signed URL, which accepts POST as well as GET.
 *
 * Frontend origin: pulls from FrontendRedirect::firstOrigin() so the
 * email links land on the headless Next.js host. Falls back to
 * home_url() when BCC_FRONTEND_ORIGIN is unconfigured (dev convenience).
 *
 * @package BCC\Trust\Core\Services
 * @since V1.5 (§I1 email digest)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\DigestSendLedgerRepository;
use BCC\Trust\Core\Repositories\NotificationRepository;
use BCC\Trust\Core\Support\DigestSettings;
use BCC\Trust\Core\Support\FrontendRedirect;
use BCC\Trust\Core\Support\NotificationPrefs;
use BCC\Trust\Onchain\Repositories\ClaimRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class DigestService
{
    /** HMAC over uid|exp, valid for 90 days. */
    private const UNSUBSCRIBE_TTL_SECONDS = 7_776_000;

    /** Opt-in ids read per page (keyset-paged; no silent upper cap). */
    private const OPT_IN_PAGE = 500;

    /** Hard stop on pages per run — 500 × 400 = 200k members. */
    private const MAX_PAGES = 400;

    public const RESULT_SENT         = 'sent';
    public const RESULT_NO_UNREAD    = 'no_unread';
    public const RESULT_NO_EMAIL     = 'no_email';
    public const RESULT_FAILED       = 'failed';
    /** F-618: this member was already mailed for this digest window. */
    public const RESULT_ALREADY_SENT = 'already_sent';
    /**
     * Not mailed by rule: suspended or banned when the page was read, or
     * no longer opted in when this member's turn came. One counter, the
     * "Skipped" column on the admin page.
     */
    private const RESULT_EXCLUDED = 'excluded';

    /**
     * F-618 run lock, shared by the cron tick and both admin doors.
     *
     * Session-scoped (`GET_LOCK`) on purpose: a worker killed mid-run
     * frees it when its connection drops, and the send ledger is what
     * makes the next run safe to resume. A lock that outlived the request
     * would need a TTL and would strand the job on a crash.
     */
    public const RUN_LOCK = 'bcc_trust_weekly_digest';

    public const TRIGGER_CRON   = 'cron';
    public const TRIGGER_MANUAL = 'manual';

    public function __construct(
        private readonly NotificationRepository $notificationRepo
    ) {
    }

    /**
     * Cron entry point — invoked by the `bcc_trust_weekly_digest` hook, and
     * by the admin "Run now" actions with TRIGGER_MANUAL.
     *
     * Returns the count of emails sent so callers (e.g. an admin
     * manual-trigger button) can display "Sent N emails." Every run that
     * gets past the on/off check AND wins the run lock is recorded in
     * {@see DigestSettings::runs()}.
     *
     * F-618: returns 0 without sending or recording anything when another
     * run already holds {@see self::RUN_LOCK}. That is not an error — the
     * run in progress is doing the work — so callers should report it as
     * "already running", never as a failure.
     */
    public function sendWeeklyDigest(string $trigger = self::TRIGGER_CRON): int
    {
        $run = (string) current_action(); // before anything else: see withhold()

        // ⚠ Belt and braces: DigestScheduler unschedules the hook when the
        // digest is switched off, but a stray event (or an older scheduler)
        // must still not mail anyone. A manual run is an explicit admin act.
        if ($trigger === self::TRIGGER_CRON && !DigestSettings::isEnabled()) {
            return 0;
        }

        // F-618: one run at a time, across the cron tick and both admin
        // doors. Non-blocking deliberately — once the run in progress has
        // claimed each member's window a queued second run would mail
        // nobody, so waiting would only hold a worker open for nothing.
        if (!AdvisoryLock::acquire(self::RUN_LOCK, 0)) {
            Logger::warning('[DigestService] a run is already in progress; this one sent nothing', [
                'trigger' => $trigger,
            ]);
            CronHealthSnapshot::withhold($run);
            return 0;
        }

        try {
            return $this->runDigest($trigger);
        } finally {
            // EXACTLY ONE RELEASE PER ACQUIRE: GET_LOCK is reentrant per DB
            // session, so an unmatched pair leaks the lock for the rest of
            // the request.
            AdvisoryLock::release(self::RUN_LOCK);
        }
    }

    /**
     * The run itself, always under the lock {@see sendWeeklyDigest()} holds.
     */
    private function runDigest(string $trigger): int
    {
        $settings = DigestSettings::get();
        $started  = time();
        $since    = gmdate('Y-m-d H:i:s', $started - ($settings['window_days'] * DAY_IN_SECONDS));
        // The weekly slot this run belongs to — resolved ONCE, so every
        // member in the run is judged against the same window even if the
        // run straddles the next slot.
        $windowStart = DigestSettings::currentWindowStart($started);

        $counts = [
            'opted_in'                => 0,
            self::RESULT_EXCLUDED     => 0,
            self::RESULT_SENT         => 0,
            self::RESULT_NO_UNREAD    => 0,
            self::RESULT_NO_EMAIL     => 0,
            self::RESULT_FAILED       => 0,
            self::RESULT_ALREADY_SENT => 0,
        ];

        // F-618 item 5: nobody gets a second digest inside this many
        // seconds, whichever door sent the first one. Resolved once, from
        // the run's own start, so every page of the run judges members
        // against the same floor.
        $resendFloor = gmdate(
            'Y-m-d H:i:s',
            $started - DigestSendLedgerRepository::MIN_RESEND_INTERVAL_SECONDS
        );

        $after = 0;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $ids = NotificationPrefs::findEmailDigestOptIns(self::OPT_IN_PAGE, $after);
            if ($ids === []) {
                break;
            }

            // ONE read per page, not one per member.
            $mailed = DigestSendLedgerRepository::mailedSince($ids, $resendFloor);
            if ($mailed === null) {
                // Undecidable: skip the whole page rather than risk a
                // second email each. Logged once per page, not per member.
                Logger::warning('[DigestService] send ledger could not report recent sends; skipping this page', [
                    'trigger'      => $trigger,
                    'page'         => $page,
                    'members'      => count($ids),
                    'resend_floor' => $resendFloor,
                ]);
            }

            foreach ($ids as $userId) {
                $after = max($after, $userId);
                $counts['opted_in']++;

                // Before the standing checks: this costs nothing (the page
                // is already read) and a member who had this week's digest
                // needs no further lookups.
                //
                // ⚠⚠ THE TWO OUTCOMES ARE NOT THE SAME, AND BOTH SEND
                // NOTHING. "Already had it" is the feature working; an
                // undecidable ledger is a fault that needs an operator, and
                // Failed is the column they look at — the same rule the
                // per-member claim below states. Counting an unreadable page
                // as "already had it" made a broken ledger (a missing table
                // reaches THIS call first, since it is the run's first ledger
                // read) report Sent 0 / Already had it N / Failed 0, which is
                // indistinguishable from a quiet week with nothing to send.
                if ($mailed === null) {
                    $counts[self::RESULT_FAILED]++;
                    continue;
                }
                if (isset($mailed[$userId])) {
                    $counts[self::RESULT_ALREADY_SENT]++;
                    continue;
                }

                if (self::isExcluded($userId)) {
                    $counts[self::RESULT_EXCLUDED]++;
                    continue;
                }
                try {
                    $result = $this->dispatchToUser($userId, $since, $settings['max_items'], false, $windowStart);
                } catch (\Throwable $e) {
                    Logger::warning('[DigestService] dispatch failed', [
                        'user_id' => $userId,
                        'error'   => $e->getMessage(),
                    ]);
                    $result = self::RESULT_FAILED;
                }
                $counts[$result]++;
            }
            if (count($ids) < self::OPT_IN_PAGE) {
                break;
            }
        }

        DigestSettings::recordRun([
            'started_at'  => $started,
            'finished_at' => time(),
            'trigger'     => $trigger === self::TRIGGER_MANUAL ? self::TRIGGER_MANUAL : self::TRIGGER_CRON,
            'opted_in'    => $counts['opted_in'],
            'excluded'    => $counts[self::RESULT_EXCLUDED],
            'sent'        => $counts[self::RESULT_SENT],
            'no_unread'   => $counts[self::RESULT_NO_UNREAD],
            'no_email'    => $counts[self::RESULT_NO_EMAIL],
            'failed'       => $counts[self::RESULT_FAILED],
            'already_sent' => $counts[self::RESULT_ALREADY_SENT],
        ]);

        return $counts[self::RESULT_SENT];
    }

    /**
     * The digest $userId would receive right now — for the admin preview of
     * the admin's OWN digest. Null when there is nothing to send. Never
     * sends; ignores the opt-in (it shows content, it does not mail).
     *
     * @return array{subject: string, body: string, count: int}|null
     */
    public function previewFor(int $userId): ?array
    {
        $settings = DigestSettings::get();
        $since    = gmdate('Y-m-d H:i:s', time() - ($settings['window_days'] * DAY_IN_SECONDS));
        $message  = $this->compose($userId, $since, $settings['max_items']);

        return $message === null ? null : [
            'subject' => $message['subject'],
            'body'    => $message['body'],
            'count'   => $message['count'],
        ];
    }

    /**
     * Send $userId their own digest, marked [TEST]. Admin "send test to me"
     * only — the caller passes the CURRENT admin's id. Ignores the opt-in
     * and the on/off switch; mails nobody else.
     *
     * @return self::RESULT_* constant
     */
    public function sendTestTo(int $userId): string
    {
        $settings = DigestSettings::get();
        $since    = gmdate('Y-m-d H:i:s', time() - ($settings['window_days'] * DAY_IN_SECONDS));

        return $this->dispatchToUser($userId, $since, $settings['max_items'], true);
    }

    /**
     * Suspended (BCC) or banned (PeepSo) members get no digest (user
     * decision 2026-11-11). Reuses the canonical checks — the same two
     * `AnnouncementViewerStanding` reads. An unreadable state EXCLUDES:
     * for a mailer, not sending is the safe failure.
     */
    private static function isExcluded(int $userId): bool
    {
        try {
            if (class_exists('\BCC\Core\Permissions\Permissions')
                && !\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)
            ) {
                return true;
            }
            if (class_exists('PeepSoUser')
                && \PeepSoUser::get_instance($userId)->get_user_role() === 'ban'
            ) {
                return true;
            }
        } catch (\Throwable $e) {
            Logger::warning('[DigestService] standing lookup failed; skipping member', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            return true;
        }
        return false;
    }

    /**
     * get_userdata() answered nothing: is the account gone, or could it not
     * be read? The second is a fault, so it counts as FAILED like every other
     * read here that did not run, and never as "no email".
     */
    private static function accountIsGone(int $userId): bool
    {
        try {
            if (!ClaimRepository::accountExistsStrict($userId)) {
                return true;
            }
        } catch (\Throwable) {
            // The strict read did not run either.
        }
        Logger::warning('[DigestService] member could not be read; skipping member', [
            'user_id' => $userId,
        ]);

        return false;
    }

    /**
     * Build + send the digest for a single user.
     *
     * @param string $windowStart F-618 digest window (UTC) this send belongs
     *                            to. Required for a real send; a test send
     *                            ignores it. An empty value on a real send
     *                            fails the claim and therefore sends
     *                            nothing, which is the safe direction for a
     *                            caller that forgot to pass it.
     * @return self::RESULT_* constant
     */
    private function dispatchToUser(
        int $userId,
        string $sinceMysql,
        int $maxItems,
        bool $test = false,
        string $windowStart = ''
    ): string {
        $user = get_userdata($userId);
        if (!$user instanceof \WP_User) {
            return self::accountIsGone($userId) ? self::RESULT_NO_EMAIL : self::RESULT_FAILED;
        }
        // A wallet sign-up's stand-in address is no inbox: such a member has
        // no email, and keeps this window for the day they add one.
        $email = (string) $user->user_email;
        if (!AccountRecoveryService::isUsableEmail($email)) {
            return self::RESULT_NO_EMAIL;
        }

        $message = $this->compose($userId, $sinceMysql, $maxItems, $user);
        if ($message === null) {
            if (!$test) {
                return self::RESULT_NO_UNREAD;
            }
            // A test with nothing unread still proves delivery.
            $unsubscribeUrl = $this->buildUnsubscribeUrl($userId);
            $message = [
                'subject' => 'Your weekly Floor digest — 0 notifications',
                'body'    => self::emptyTestBody() . self::unsubscribeFooter($unsubscribeUrl),
                'count'   => 0,
                'unsub'   => $unsubscribeUrl,
            ];
        }

        // The opt-in is read again here, per member, because the page of
        // ids was read once and a run can take a long time to reach this
        // member. It comes BEFORE the window claim below on purpose: a
        // member who is no longer opted in must not spend their window, or
        // opting back in the same week would find it already used.
        if (!$test) {
            $optIn = NotificationPrefs::isEmailDigestEnabledOrUnknown($userId);
            if ($optIn === null) {
                // F-649: undecidable, so do not send — and not as the
                // member's own choice. Counted as FAILED, as the ledger
                // below is: a preference that cannot be read needs an
                // operator, and Failed is the column they look at. The
                // window is not spent, so the next run can still mail them.
                Logger::warning('[DigestService] opt-in could not be read; skipping member', [
                    'user_id' => $userId,
                ]);
                return self::RESULT_FAILED;
            }
            if ($optIn === false) {
                return self::RESULT_EXCLUDED;
            }
        }

        // F-618: claim this member's window AFTER composing, never before.
        // A member with nothing unread must stay eligible for the rest of
        // the window — claiming up front would mark them as sent and skip
        // them when notifications do arrive. A TEST send claims nothing: it
        // must always deliver, and must not spend the admin's own window.
        if (!$test) {
            $claim = DigestSendLedgerRepository::claimOrUnknown($userId, $windowStart);
            if ($claim === false) {
                return self::RESULT_ALREADY_SENT;
            }
            if ($claim === null) {
                // Undecidable, so do not send. Counted as FAILED rather
                // than hidden: a ledger that cannot answer needs an
                // operator, and Failed is the column they look at.
                Logger::warning('[DigestService] send ledger could not decide; skipping member', [
                    'user_id'      => $userId,
                    'window_start' => $windowStart,
                ]);
                return self::RESULT_FAILED;
            }
        }

        $subject = $test ? '[TEST] ' . $message['subject'] : $message['subject'];
        $sent    = wp_mail($email, $subject, $message['body'], self::headers($message['unsub']));
        if (!$sent) {
            // Hand the claim back, or this failure would silently become a
            // permanent drop for the rest of the window instead of the
            // fail-soft retry this class documents.
            if (!$test) {
                DigestSendLedgerRepository::release($userId, $windowStart);
            }
            Logger::warning('[DigestService] wp_mail returned false', [
                'user_id' => $userId,
            ]);
            return self::RESULT_FAILED;
        }
        return self::RESULT_SENT;
    }

    /**
     * @return array{subject: string, body: string, count: int, unsub: string}|null
     */
    private function compose(int $userId, string $sinceMysql, int $maxItems, ?\WP_User $user = null): ?array
    {
        $rows = $this->notificationRepo->findUnreadSince(
            $userId,
            $sinceMysql,
            $maxItems + 1 // +1 sentinel to detect "more" overflow
        );
        if ($rows === []) {
            return null;
        }

        $user = $user ?? get_userdata($userId);
        if (!$user instanceof \WP_User) {
            return null;
        }

        $hasOverflow = count($rows) > $maxItems;
        if ($hasOverflow) {
            // Drop the sentinel — we'll surface "+N more" in the footer.
            array_pop($rows);
        }

        $handle = \BCC\Trust\Core\Support\PublicIdentity::handle($userId, get_user_meta($userId, 'bcc_handle', true));

        $unsub = $this->buildUnsubscribeUrl($userId);

        return [
            'subject' => sprintf(
                'Your weekly Floor digest — %d %s',
                count($rows),
                count($rows) === 1 ? 'notification' : 'notifications'
            ),
            'body'    => $this->composeBody($handle, $rows, $hasOverflow, $maxItems, $unsub),
            'count'   => count($rows),
            'unsub'   => $unsub,
        ];
    }

    /**
     * RFC 2369 / RFC 8058 one-click unsubscribe headers. The URL is the same
     * signed link the body carries; DigestUnsubscribeEndpoint accepts the
     * mail client's POST as well as a click's GET.
     *
     * @return list<string>
     */
    public static function headers(string $unsubscribeUrl): array
    {
        return [
            'Content-Type: text/plain; charset=UTF-8',
            'List-Unsubscribe: <' . $unsubscribeUrl . '>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
        ];
    }

    private static function emptyTestBody(): string
    {
        return "This is a test of the weekly Floor digest.\n\n"
            . "You have no unread notifications in the digest window, so a real\n"
            . "digest would not be sent to you this week.\n";
    }

    private static function unsubscribeFooter(string $unsubscribeUrl): string
    {
        return "\n---\nDon't want these emails? Unsubscribe (one click): " . $unsubscribeUrl . "\n";
    }

    /**
     * Compose the plain-text body. Format:
     *
     *   Hey @handle,
     *
     *   Here's what happened on the Floor this past week:
     *
     *   - <message>
     *   - <message>
     *   ... +N more
     *
     *   See it all: <link>
     *
     *   ---
     *   Don't want these emails? Unsubscribe: <signed URL>
     *
     * @param list<object> $rows
     */
    private function composeBody(string $handle, array $rows, bool $hasOverflow, int $maxItems, string $unsubUrl): string
    {
        $lines   = [];
        $handles = [];
        foreach ($rows as $row) {
            $message = isset($row->not_message) ? (string) $row->not_message : '';
            if ($message === '') {
                continue;
            }
            // F-578: a reply on a card page's review speaks as the page, as
            // the bell list shows it: the page's voice, no person.
            $type       = isset($row->not_type) ? (string) $row->not_type : '';
            $externalId = isset($row->not_external_id) ? (int) $row->not_external_id : 0;
            if (NotificationViewService::speaksAsPage($type, $externalId)) {
                $lines[] = '- ' . wp_strip_all_tags(NotificationViewService::pageVoiceReplyMessage($externalId));
                continue;
            }
            // F-412: the actor by their current @handle, as the bell names them.
            $fromId  = isset($row->not_from_user_id) ? (int) $row->not_from_user_id : 0;
            $handles[$fromId] ??= NotificationViewService::actorHandle($fromId);
            $message = NotificationViewService::withCurrentActorHandle($message, $handles[$fromId]);
            $lines[] = '- ' . wp_strip_all_tags($message);
        }

        $bullets = implode("\n", $lines);

        $floorUrl = FrontendRedirect::defaultReturn('/notifications');

        $overflowNote = $hasOverflow
            ? "\n\n…and more, capped at " . $maxItems . " for the digest."
            : '';

        return sprintf(
            "Hey @%s,\n\n"
            . "Here's what happened on the Floor this past week:\n\n"
            . "%s%s\n\n"
            . "See it all: %s\n",
            $handle,
            $bullets,
            $overflowNote,
            $floorUrl
        ) . self::unsubscribeFooter($unsubUrl);
    }

    /**
     * Build a signed unsubscribe URL. The DigestUnsubscribeEndpoint
     * verifies + flips email_digest = false on click.
     */
    private function buildUnsubscribeUrl(int $userId): string
    {
        $exp   = time() + self::UNSUBSCRIBE_TTL_SECONDS;
        $payload = $userId . '|' . $exp;
        $sig   = hash_hmac('sha256', $payload, wp_salt('auth'));

        $params = [
            'uid' => $userId,
            'exp' => $exp,
            'sig' => $sig,
        ];

        // Land directly on the WP REST endpoint — it returns an HTML
        // confirmation page so the user doesn't need a frontend round-trip.
        return add_query_arg($params, rest_url('bcc/v1/digest/unsubscribe'));
    }

    /**
     * Verify a signed unsubscribe token. Returns the user id on
     * success, 0 on any failure (bad sig, expired, malformed).
     */
    public static function verifyUnsubscribeToken(int $userId, int $exp, string $sig): int
    {
        if ($userId <= 0 || $exp <= 0 || $sig === '') {
            return 0;
        }
        if (time() > $exp) {
            return 0; // expired
        }
        $expected = hash_hmac('sha256', $userId . '|' . $exp, wp_salt('auth'));
        if (!hash_equals($expected, $sig)) {
            return 0;
        }
        return $userId;
    }
}
