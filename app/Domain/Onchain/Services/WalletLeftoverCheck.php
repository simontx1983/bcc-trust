<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSo;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\WalletLeftoverRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A daily look for what removed wallets left behind.
 *
 * {@see WalletRemovalCleanup} finishes one removal and is the normal way.
 * This finds what it can't: removals from before it existed, a job WordPress
 * lost, one that gave up, and a row written by a check that was still running.
 *
 * It looks at a small portion a day and remembers the place, part by part:
 *   link_data  rows under a link id that no longer exists
 *   points     points for a wallet the member doesn't have
 *   claims     verified claims proven by a wallet the member doesn't have
 *   quest      connect_wallet completed, and no verified wallet
 *   bonus      pages whose stored on-chain bonus is not the one that comes
 *              out today
 *
 * ⚠ IT ONLY COUNTS. The repairs run only where wp-config.php says
 * BCC_WALLET_LEFTOVERS_REPAIR = true, and nothing sets it. Claims, and pages
 * nobody owns, are counted even then: what happens to them is for a person.
 */
final class WalletLeftoverCheck
{
    /** Rows looked at per part and day. A page costs a few reads of its own. */
    private const PORTION = ['link_data' => 200, 'points' => 500, 'claims' => 500, 'quest' => 500, 'bonus' => 50];

    /** No new part or page is started this many seconds after the run began. */
    private const RUN_SECONDS = 10;

    /** Per part: the last id looked at and the counts of this round so far. */
    private const PLACE_OPTION = 'bcc_trust_wallet_leftover_place';

    private const LOCK = 'bcc_wallet_leftover_check';

    /** Hooked to: bcc_onchain_daily_refresh. Never throws. */
    public static function run(): void
    {
        if (!AdvisoryLock::acquire(self::LOCK, 0)) {
            return; // Another run is at it.
        }

        try {
            if (!WalletLeftoverRepository::anyLinkOrThrow()) {
                Logger::warning('[bcc-onchain] wallet leftovers: no wallet links at all, nothing looked at');
                return;
            }
            self::look(microtime(true) + self::RUN_SECONDS);
        } catch (\Throwable $e) {
            Logger::error('[bcc-onchain] wallet leftovers: the look did not run', ['error' => $e->getMessage()]);
        } finally {
            AdvisoryLock::release(self::LOCK);
        }
    }

    private static function look(float $stopAt): void
    {
        $repair = defined('BCC_WALLET_LEFTOVERS_REPAIR') && BCC_WALLET_LEFTOVERS_REPAIR === true;
        $places = get_option(self::PLACE_OPTION, []);
        $places = is_array($places) ? $places : [];

        foreach (self::PORTION as $part => $portion) {
            if (microtime(true) >= $stopAt) {
                break;
            }

            $place = $places[$part] ?? ['after' => 0, 'counts' => []];
            try {
                $end = $part === 'bonus'
                    ? self::lookAtPages($place, $portion, $stopAt, $repair)
                    : self::lookAtRows($part, $place, $portion, $repair);
            } catch (\Throwable $e) {
                // This part starts at the same place tomorrow.
                Logger::error('[bcc-onchain] wallet leftovers: a part failed', ['part' => $part, 'error' => $e->getMessage()]);
                continue;
            }

            // Always one line: a look that finds nothing must be visible too.
            Logger::info('[bcc-onchain] wallet leftovers', ['part' => $part, 'round_complete' => $end, 'repair' => $repair] + $place['counts']);

            // Saved per part, so a run that is cut off loses only one.
            $places[$part] = $end ? ['after' => 0, 'counts' => []] : $place;
            update_option(self::PLACE_OPTION, $places, false);
        }
    }

    /**
     * @param 'link_data'|'points'|'claims'|'quest' $part
     * @param array{after: int, counts: array<string, int>} $place moved on
     * @return bool true when this was the end of the table
     */
    private static function lookAtRows(string $part, array &$place, int $portion, bool $repair): bool
    {
        $rows = match ($part) {
            'link_data' => WalletLeftoverRepository::linkIdsAfterOrThrow($place['after'], $portion),
            'points'    => WalletLeftoverRepository::pointsAfterOrThrow($place['after'], $portion),
            'claims'    => WalletLeftoverRepository::claimsAfterOrThrow($place['after'], $portion),
            'quest'     => WalletLeftoverRepository::questsAfterOrThrow($place['after'], $portion),
        };

        foreach ($rows as $row) {
            $place['after'] = $row['id'];
            self::count($place, 'seen');
            if (!$row['left']) {
                continue;
            }
            self::count($place, 'left');
            if ($repair && $part !== 'claims') {
                self::attempt($part, $row['id'], static function () use ($part, $row): void {
                    match ($part) {
                        'link_data' => WalletRemovalCleanup::removeDeadLinkData($row['id']),
                        'points'    => SignalRepository::deleteUnlinkedRow($row['id'], $row['user_id']),
                        'quest'     => WalletRemovalCleanup::settleQuest($row['user_id']),
                    };
                });
            }
        }

        return count($rows) < $portion;
    }

    /**
     * Compare the stored bonus with the one that comes out now. A difference
     * is not always a leftover: a page that is due for its daily refresh can
     * be off too. `too_high` is the part that gives somebody too much.
     *
     * @param array{after: int, counts: array<string, int>} $place moved on
     * @return bool true when this was the end of the table
     */
    private static function lookAtPages(array &$place, int $portion, float $stopAt, bool $repair): bool
    {
        $pages = WalletLeftoverRepository::bonusPagesAfterOrThrow($place['after'], $portion);

        foreach ($pages as $pageId => $stored) {
            if (microtime(true) >= $stopAt) {
                return false;
            }

            $place['after'] = $pageId;
            self::count($place, 'seen');
            self::attempt('bonus', $pageId, static function () use (&$place, $pageId, $stored, $repair): void {
                $ownerId = (int) PeepSo::get_page_owner($pageId);
                if ($ownerId <= 0) {
                    // Also what a failed owner read looks like, so never repaired.
                    self::count($place, 'without_owner');
                    return;
                }

                $now = round(BonusService::computeBonus($pageId, $ownerId), 2);
                if (abs($stored - $now) < 0.005) {
                    return;
                }
                self::count($place, $stored > $now ? 'too_high' : 'too_low');
                if ($repair) {
                    BonusService::recomputeAndApply($pageId, $ownerId);
                }
            });
        }

        return count($pages) < $portion;
    }

    /** One row's failure is logged and must not stop the rows behind it. */
    private static function attempt(string $part, int $id, \Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            Logger::error('[bcc-onchain] wallet leftovers: one row failed', ['part' => $part, 'id' => $id, 'error' => $e->getMessage()]);
        }
    }

    /** @param array{after: int, counts: array<string, int>} $place */
    private static function count(array &$place, string $what): void
    {
        $place['counts'][$what] = ($place['counts'][$what] ?? 0) + 1;
    }
}
