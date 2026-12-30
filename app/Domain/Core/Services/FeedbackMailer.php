<?php
/**
 * The mail to the team for each feedback message.
 *
 * The background job carries only the entry's number and reads the row when it
 * runs. So a message whose member deleted the account meanwhile finds nothing
 * and sends nothing, and no text lies in the job queue.
 *
 * - The address is a setting of the staff page. Without one, nothing is sent.
 * - No name, handle, number or address of the member is in the mail.
 * - At most PER_DAY mails in 24 hours. What is left, or failed, is queued again
 *   once a day, for RETRY_DAYS. After that it stands only in the staff list.
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Cron\AsyncDispatcher;
use BCC\Core\Log\Logger;
use BCC\Core\Mail\BccMailer;
use BCC\Trust\Core\Admin\FeedbackPage;
use BCC\Trust\Core\Repositories\FeedbackRepository;
use BCC\Trust\Core\Support\FeedbackContext;
use BCC\Trust\Core\Support\FeedbackKind;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class FeedbackMailer
{
    /** One-shot hook with the entry's number. In cron-hooks.php `cleanup_only`. */
    public const HOOK  = 'bcc_feedback_mail';
    public const GROUP = 'bcc-feedback';

    /** wp_options row with the team's address. Not autoloaded. */
    public const ADDRESS_OPTION = 'bcc_feedback_mail_to';

    public const PER_DAY    = 50;
    public const RETRY_DAYS = 3;
    /** Mails one daily run queues at most. */
    public const RETRY_BATCH = 20;

    private const FAILURE_EVENT = 'feedback_email_send_failed';

    public function __construct(private readonly FeedbackRepository $feedback)
    {
    }

    public static function address(): string
    {
        $address = get_option(self::ADDRESS_OPTION, '');

        return is_string($address) ? $address : '';
    }

    /** Never throws: the message is saved, and the daily job looks again. */
    public function queue(int $id): void
    {
        if (self::address() === '') {
            return;
        }
        if (!AsyncDispatcher::enqueueAsync(self::HOOK, [$id], self::GROUP)) {
            Logger::warning('[bcc-trust] the mail for a feedback message was not queued', ['feedback_id' => $id]);
        }
    }

    /** The background job. */
    public static function run(int $id): void
    {
        (new self(new FeedbackRepository()))->send($id);
    }

    /** Part of the daily clean-up hook: queues mails that failed or did not fit. The clean-ups behind it never wait for a mail server. */
    public static function runDaily(): void
    {
        (new self(new FeedbackRepository()))->retry();
    }

    /** @return bool whether a mail went out */
    public function send(int $id): bool
    {
        $to = self::address();
        if ($to === '') {
            return false;
        }

        try {
            $entry = $this->feedback->findToMail($id);
            if ($entry === null || $this->feedback->countMailedSince(self::utc(time() - DAY_IN_SECONDS)) >= self::PER_DAY) {
                return false;
            }
        } catch (RepositoryReadFailure) {
            return false; // logged by the read; the daily job looks again
        }

        // Taken before sending, so two workers never send the same one.
        $at = self::utc(time());
        if (!$this->feedback->takeForMail($id, $at)) {
            return false;
        }
        if (!BccMailer::send($to, 'New feedback: ' . FeedbackKind::label($entry->kind), self::html($entry), self::FAILURE_EVENT)) {
            $this->feedback->giveBackMail($id, $at);

            return false;
        }

        return true;
    }

    public function retry(): void
    {
        if (self::address() === '') {
            return;
        }
        try {
            $ids = $this->feedback->idsNotMailedSince(self::utc(time() - self::RETRY_DAYS * DAY_IN_SECONDS), self::RETRY_BATCH);
        } catch (RepositoryReadFailure) {
            return;
        }
        foreach ($ids as $id) {
            $this->queue($id);
        }
    }

    private static function utc(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    /** @param object{id: numeric-string, kind: string, message: string, follow_up: string|null, page_kind: string, page_path: string|null} $entry */
    private static function html(#[\SensitiveParameter] object $entry): string
    {
        $page = FeedbackContext::pageLabel($entry->page_kind) . ($entry->page_path === null ? '' : ': ' . $entry->page_path);
        $rows = [
            'Kind'    => FeedbackKind::label($entry->kind),
            'Page'    => $page,
            'Message' => $entry->message,
        ];
        if ($entry->follow_up !== null) {
            $rows['Second answer'] = $entry->follow_up;
        }

        $html = '';
        foreach ($rows as $name => $value) {
            $html .= '<p><strong>' . esc_html($name) . '</strong><br>' . nl2br(esc_html(self::unlinked($value)), false) . '</p>';
        }

        return '<!doctype html><html lang="en"><body style="font-family:sans-serif;font-size:15px;line-height:1.5">'
            . $html
            . '<p>Entry ' . (int) $entry->id . ' · <a href="' . esc_url(admin_url('admin.php?page=' . FeedbackPage::PAGE_SLUG)) . '">Open the staff list</a></p>'
            . '</body></html>';
    }

    /**
     * Mail programs turn what looks like an address into a link. An invisible
     * mark after the dot, the colon or the @ keeps a member's text plain text.
     */
    private static function unlinked(#[\SensitiveParameter] string $text): string
    {
        return (string) preg_replace('~(?<=\w)[.:@](?=[\w/])~u', "$0\u{200C}", $text);
    }
}
