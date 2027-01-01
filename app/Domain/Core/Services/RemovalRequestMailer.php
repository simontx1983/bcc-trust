<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Cron\AsyncDispatcher;
use BCC\Core\Log\Logger;
use BCC\Core\Mail\BccMailer;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Confirms a removal request to whoever left an email address.
 *
 * The mail holds the request's number and nothing that was typed. The
 * background job carries only the row's id.
 *
 * The address is not proven to belong to the person who typed it, so one
 * address gets PER_ADDRESS mails a day and all together PER_DAY. Only the
 * mails are limited, never the requests. A mail that was left out or failed is
 * not tried again: the page has shown the number.
 */
final class RemovalRequestMailer
{
    /** One-shot hook with the row's id. In cron-hooks.php `cleanup_only`. */
    public const HOOK  = 'bcc_removal_request_mail';
    public const GROUP = 'bcc-removal-requests';

    public const PER_ADDRESS = 3;
    public const PER_DAY     = 100;

    private const FAILURE_EVENT = 'removal_request_email_send_failed';

    public function __construct(private readonly RemovalRequestRepository $requests)
    {
    }

    /** Never throws: the request is saved, and the page has shown its number. */
    public function queue(int $id): void
    {
        if (!AsyncDispatcher::enqueueAsync(self::HOOK, [$id], self::GROUP)) {
            Logger::warning('[bcc-trust] the confirmation of a removal request was not queued', ['request_id' => $id]);
        }
    }

    /** The background job. */
    public static function run(int $id): void
    {
        (new self(new RemovalRequestRepository()))->send($id);
    }

    /** @return bool whether a mail went out */
    public function send(int $id): bool
    {
        try {
            $request = $this->requests->findToConfirm($id);
        } catch (RepositoryReadFailure) {
            return false; // logged by the read
        }
        if ($request === null || is_email($request['contact']) === false) {
            return false;
        }
        $address = 'removal_mail:' . wp_hash(strtolower($request['contact']));
        if (
            !Throttle::allow('removal_mail', self::PER_ADDRESS, DAY_IN_SECONDS, $address, countDenied: false)
            || !Throttle::allow('removal_mail_all', self::PER_DAY, DAY_IN_SECONDS, 'removal_mail:all', countDenied: false)
        ) {
            Logger::warning('[bcc-trust] the confirmation of a removal request was left out: daily limit', ['request_id' => $id]);

            return false;
        }

        // Taken before sending, so two workers never send the same one.
        $at = gmdate('Y-m-d H:i:s');
        if (!$this->requests->takeForMail($id, $at)) {
            return false;
        }
        if (!BccMailer::send($request['contact'], 'We have your request', self::html($request['number']), self::FAILURE_EVENT)) {
            $this->requests->giveBackMail($id, $at);

            return false;
        }

        return true;
    }

    private static function html(string $number): string
    {
        return '<!doctype html><html lang="en"><body style="font-family:sans-serif;font-size:15px;line-height:1.5">'
            . '<p>We have your request. Its number is <strong>' . esc_html($number) . '</strong>.</p>'
            . '<p>Please name this number if you write to us about it.</p>'
            . '<p>You didn’t ask us for anything? Then somebody typed your address by mistake, and you can ignore this email.</p>'
            . '</body></html>';
    }
}
