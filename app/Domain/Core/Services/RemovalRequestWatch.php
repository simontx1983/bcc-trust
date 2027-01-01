<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Http\SafeHttpClient;
use BCC\Core\Log\Logger;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Core\Support\RemovalRequestSettings;
use BCC\Trust\Core\Support\RequestPeople;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Every five minutes: does a removal request wait, and does somebody know?
 *
 * It rings for a new request, again every AGAIN seconds until somebody has
 * it, day and night. Then it is quiet, until one person asks the other one to
 * close it, or less than LEFT hours are left: from there it rings every AGAIN
 * seconds until the request is closed. Several requests ring as one, and new
 * ones at most every PAUSE seconds.
 *
 * Then it tells a monitor outside this server "ok", or "error" when a request
 * has waited too long or is over its time, no alert went out, nothing could be
 * read, or the form is switched on but closed because a person is missing. The
 * monitor rings by itself when it hears nothing. It learns nothing about a
 * request. Its address is the setting `BCC_REQUEST_WATCH_URL` in wp-config.php;
 * without it nothing is sent. The address holds a key, so it stays out of
 * every log.
 *
 * Every Monday a test request goes the same way, and somebody has to take it.
 */
final class RemovalRequestWatch
{
    /** Recurring: in cron-hooks.php and CronService::ownedJobs(). */
    public const HOOK    = 'bcc_trust_removal_request_watch';
    public const SETTING = 'BCC_REQUEST_WATCH_URL';

    /** The kind, and the outcome, of Monday's request. The form doesn't take it. */
    public const TEST = 'test';

    public const AGAIN = 4 * 3600;
    public const PAUSE = 1800;

    /** Hours. */
    private const LEFT = 24;

    /** In UTC: morning in Texas. */
    private const TEST_HOUR = 15;

    public function __construct(
        private readonly RemovalRequestRepository $requests,
        private readonly RemovalRequestAlerts $alerts
    ) {
    }

    /** The recurring job. Nothing happens while nobody is named to answer. */
    public static function run(): void
    {
        if (RequestPeople::ids() !== []) {
            self::tell((new self(new RemovalRequestRepository(), new RemovalRequestAlerts()))->look(time()));
        }
    }

    /** @return bool whether all is well */
    public function look(int $now): bool
    {
        $tested = $this->addTest($now);
        try {
            $state = $this->requests->toRing(RemovalRequestDesk::HOURS - self::LEFT, self::at($now), self::at($now - RemovalRequestDesk::HOURS * 3600));
            $rang  = $state['last_rung'] === null ? 0 : (int) strtotime($state['last_rung'] . ' UTC');

            // An alert that didn't go out is tried again in five minutes.
            $heard = true;
            if ($state['waiting'] > 0 && $rang <= $now - ($state['unrung'] > 0 ? self::PAUSE : self::AGAIN)) {
                $heard = $this->alerts->ring($state['late'] > 0 ? RemovalRequestAlerts::LATE : RemovalRequestAlerts::WAITING);
                if ($heard) {
                    $this->requests->markRung($state['last_id'], self::at($now));
                }
            }

            // Switched on, but closed for want of people: nobody can send a request.
            $closed = RemovalRequestSettings::isSwitchedOn() && !RequestPeople::areEnough();

            return !$closed && $tested && $heard && ($state['oldest'] === null || $state['oldest'] > self::at($now - self::AGAIN));
        } catch (RepositoryException | RepositoryReadFailure) {
            Logger::error('[bcc-trust] the waiting removal requests could not be checked');

            return false;
        }
    }

    /** @return bool false when it could not be saved. The real ones ring all the same. */
    private function addTest(int $now): bool
    {
        if (!RemovalRequestSettings::isOpen() || gmdate('N', $now) !== '1' || (int) gmdate('G', $now) < self::TEST_HOUR) {
            return true;
        }
        try {
            $this->requests->add([
                // The same key all day, so it is one row however often this runs. The form takes no key like it.
                'client_key'  => 'test-' . gmdate('Ymd', $now),
                'number'      => 'TEST-' . gmdate('md', $now),
                'kind'        => self::TEST,
                'details'     => ['place' => 'This is a test. Press "I have it".', 'words' => '', 'contact' => '', 'name' => ''],
                'good_faith'  => false,
                'received_at' => self::at($now),
            ]);
        } catch (RepositoryException) {
            Logger::error('[bcc-trust] the weekly test request could not be saved');

            return false;
        }

        return true;
    }

    private static function tell(bool $well): void
    {
        $address = defined(self::SETTING) ? constant(self::SETTING) : '';
        if (!is_string($address) || $address === '') {
            return;
        }
        $answer = SafeHttpClient::get(add_query_arg('status', $well ? 'ok' : 'error', $address), ['timeout' => 5]);
        if (is_wp_error($answer) || (int) wp_remote_retrieve_response_code($answer) >= 300) {
            Logger::warning('[bcc-trust] the monitor of the removal requests was not reached');
        }
    }

    private static function at(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }
}
