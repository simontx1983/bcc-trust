<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Integration;

use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\MemberBanRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ends a PeepSo ban when its end date is reached.
 *
 * The member gets PeepSo's role "member" and the end date goes, as when PeepSo
 * lifts an ended ban itself. Only PeepSo's ban is ended: a suspension by BCC
 * stays.
 *
 * A ban that staff renew while this runs goes on: whether the end is reached
 * is part of the write ({@see MemberBanRepository::endIfRunOut()}). So two
 * runs at the same time need no lock.
 *
 * Hourly from WP-Cron, owned by CronService.
 */
final class PeepSoBanExpiry
{
    public const CRON_HOOK = 'bcc_trust_peepso_ban_expiry';

    /** Members per run; the next run takes the rest. */
    public const PER_RUN = 100;

    /** The WP-Cron entry point. */
    public static function runScheduled(): void
    {
        (new self())->run();
    }

    /** @return bool false when something could not be read, written or announced */
    public function run(): bool
    {
        $bans  = new MemberBanRepository();
        $ended = 0;
        $ok    = true;

        try {
            foreach ($bans->runOut(self::PER_RUN) as $userId) {
                if (!$bans->endIfRunOut($userId)) {
                    continue; // renewed or lifted in the meantime
                }
                $ended++;
                try {
                    PeepSoBanListener::announceRunOut($userId);
                } catch (\Throwable $e) {
                    $ok = false;
                    \BCC\Core\Log\Logger::error('[PeepSoBanExpiry] a listener failed', ['type' => get_class($e)]);
                }
            }
        } catch (RepositoryException) {
            $ok = false; // logged there; the next run goes on
        }

        if ($ended > 0) {
            \BCC\Core\Log\Logger::info('[PeepSoBanExpiry] bans ended', ['count' => $ended]);
        }

        return $ok;
    }
}
