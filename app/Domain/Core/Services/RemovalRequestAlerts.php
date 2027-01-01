<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Cron\AsyncDispatcher;
use BCC\Core\Log\Logger;
use BCC\Core\Mail\BccMailer;
use BCC\Core\Security\Throttle;
use BCC\Core\Support\FrontendOriginConfig;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Support\RequestPeople;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * An alert to everybody who answers removal requests: an email, and a push to
 * each of their devices. Both are sent whatever they chose for other
 * notifications.
 *
 * It says that something waits and nothing about it.
 */
final class RemovalRequestAlerts
{
    public const WAITING = 'An urgent request is waiting. Open the staff page.';
    public const LATE    = 'An urgent request has less than 24 hours left. Open the staff page.';
    public const LIMIT   = 'The server blocks no more pictures by itself this hour. Open the staff page.';

    /** Rings for LIMIT, in the background. */
    public const HOOK = 'bcc_trust_removal_request_limit';

    private const PAGE          = '/admin/requests';
    private const FAILURE_EVENT = 'removal_request_email_send_failed';

    /** Once an hour, as often as the server starts blocking again. */
    public static function queueLimit(): void
    {
        if (Throttle::allow('removal_limit_alert', 1, HOUR_IN_SECONDS, 'removal_limit_alert:all', countDenied: false) && !AsyncDispatcher::enqueueAsync(self::HOOK, [], RemovalRequestMailer::GROUP)) {
            Logger::error('[bcc-trust] the alert about the limit of blocked pictures was not queued');
        }
    }

    /** The background job. */
    public static function ringLimit(): void
    {
        (new self())->ring(self::LIMIT);
    }

    /** @return bool whether at least one email went out */
    public function ring(string $sentence): bool
    {
        $link = FrontendOriginConfig::canonical();
        $html = '<!doctype html><html lang="en"><body style="font-family:sans-serif;font-size:15px;line-height:1.5"><p>' . esc_html($sentence) . '</p>'
            . ($link === null ? '' : '<p><a href="' . esc_url($link . self::PAGE) . '">Open the staff page</a></p>')
            . '</body></html>';
        $sent   = false;
        $people = RequestPeople::ids();
        foreach ($people as $userId) {
            $user = get_userdata($userId);
            if ($user !== false && BccMailer::send($user->user_email, 'An urgent request is waiting', $html, self::FAILURE_EVENT)) {
                $sent = true;
            }
        }
        // While no mail goes out this runs every five minutes, and a push is enough every half hour.
        if (!$sent && !Throttle::allow('removal_push', 1, RemovalRequestWatch::PAUSE, 'removal_push:' . md5($sentence), countDenied: false)) {
            return false;
        }
        // After every mail: a push can take long.
        foreach ($people as $userId) {
            try {
                (new PushDispatcher(new PushSubscriptionRepository()))->sendNow($userId, 'removal_request', ['title' => 'Blue Collar Crypto', 'body' => $sentence, 'url' => self::PAGE]);
            } catch (\Throwable $e) {
                Logger::warning('[bcc-trust] an urgent push was not sent', ['user_id' => $userId, 'error' => $e::class]);
            }
        }

        return $sent;
    }
}
