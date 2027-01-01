<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorPageTitleRepository as Titles;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Keeps the title of an UNCLAIMED validator page in step with the validator's
 * stored name.
 *
 * ValidatorPageMinter writes the title once. The card has shown the current
 * name since then (ValidatorDisplayName::shown()), but search matches and
 * shows the title, and so do bells, review posts and lists. A page created
 * before its validator's name was read stayed findable by address only.
 *
 * ── WHICH TITLES ARE OURS TO CHANGE ─────────────────────────────────────
 * Never a claimed page's. On an unclaimed page, a title that is one of:
 *   - the operator address, the present or a former one, in full or in a
 *     fetcher's shortened form;
 *   - the last title this class wrote;
 *   - the title of a page nobody has saved since it was created. The name a
 *     validator had before an earlier rename is stored nowhere, so "never
 *     saved since" is what says the title is still the creation-time one.
 * Any other title was written by a person and stays.
 *
 * One case reaches claimed pages too: {@see followAddress()}, when the
 * validator itself has a new address.
 *
 * The web address is never touched.
 *
 * ── UNDO ────────────────────────────────────────────────────────────────
 * The title before the first change is saved in post meta. {@see undo()} puts
 * it back wherever the title is still the one written here. Set STOP_OPTION
 * first, or the next index run follows the names again.
 *
 * @phpstan-type SyncResult array{updated: int, from_address: int, claimed: int, edited: int, left: int, failed: int, stopped: bool, complete: bool}
 */
final class ValidatorPageTitleSync
{
    /**
     * Set to anything but an empty, false or zero value, this stops the sync.
     * A stop switch errs towards stopping: 'off' and 'false' stop it too.
     */
    public const STOP_OPTION = 'bcc_validator_title_sync_stopped';

    /** Titles written per run; the rest follow in later runs. */
    public const MAX_PER_RUN = 200;

    /** A run gives up writing after this many failed writes. */
    private const MAX_FAILED = 5;

    /** Batches read per run: far more pages than exist, so only a loop guard. */
    private const MAX_BATCHES = 60;

    public static function isStopped(): bool
    {
        return !in_array(get_option(self::STOP_OPTION, false), [false, null, 0, '', '0'], true);
    }

    /**
     * Follow the stored names, at most MAX_PER_RUN titles, and log one line.
     * A dry run ignores the limit and writes nothing: `updated` is then every
     * title that would change.
     *
     * @return SyncResult
     */
    public static function run(bool $dryRun = false): array
    {
        $result = ['updated' => 0, 'from_address' => 0, 'claimed' => 0, 'edited' => 0, 'left' => 0, 'failed' => 0, 'stopped' => false, 'complete' => false];

        if (!$dryRun && self::isStopped()) {
            $result['stopped'] = true;
            Logger::info('[Validator page titles] stopped by option ' . self::STOP_OPTION);

            return $result;
        }

        $after = 0;
        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $rows = Titles::pagesAfter($after, Titles::PAGE_MAX);
            if ($rows === null) {
                Logger::error('[Validator page titles] could not read the pages; the rest wait for the next run');
                break;
            }
            foreach ($rows as $row) {
                if ($row['page_id'] === $after) {
                    continue; // a second meta row of the same page
                }
                $after = $row['page_id'];
                self::follow($row, $dryRun, $result);
            }
            if (count($rows) < Titles::PAGE_MAX) {
                $result['complete'] = true;
                break;
            }
        }

        if (!$dryRun) {
            Logger::info(sprintf(
                '[Validator page titles] updated %d (%d were an address), skipped as claimed %d, skipped as edited %d, left %d, failed %d%s',
                $result['updated'],
                $result['from_address'],
                $result['claimed'],
                $result['edited'],
                $result['left'],
                $result['failed'],
                $result['complete'] ? '' : ' (not every page was read)'
            ));
        }

        return $result;
    }

    /**
     * Put back the titles saved before the first change, wherever the title is
     * still the one this class wrote. Claimed since or not: the title is ours.
     *
     * @return array{restored: int, kept: int, failed: int, complete: bool} `kept` = the title was changed by someone since
     */
    public static function undo(bool $dryRun = false): array
    {
        $result = ['restored' => 0, 'kept' => 0, 'failed' => 0, 'complete' => false];
        $after  = 0;
        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $rows = Titles::savedAfter($after, Titles::PAGE_MAX);
            if ($rows === null) {
                break;
            }
            foreach ($rows as $row) {
                if ($row['page_id'] === $after) {
                    continue;
                }
                $after = $row['page_id'];
                $saved = self::decodeSaved($row['saved']);
                if ($saved === null || $saved['last'] !== $row['title']) {
                    $result['kept']++;
                    continue;
                }
                $done = $dryRun ? true : Titles::compareAndSetTitle($after, $saved['last'], $saved['first'], true);
                $result[$done === true ? 'restored' : ($done === false ? 'kept' : 'failed')]++;
                if ($done === true && !$dryRun) {
                    delete_post_meta($after, Titles::SAVED_META);
                    clean_post_cache($after);
                }
            }
            if (count($rows) < Titles::PAGE_MAX) {
                $result['complete'] = true;
                break;
            }
        }

        return $result;
    }

    /**
     * The title this page should have, or null when it already has it or the
     * stored name gives no better one.
     */
    public static function wantedTitle(string $title, string $moniker, string $operatorAddress): ?string
    {
        $name = sanitize_text_field($moniker);
        if ($name === '' || $name === $title) {
            return null;
        }
        // One address form is no better than another.
        if (self::isAddressForm($name, $operatorAddress) && self::isAddressForm($title, $operatorAddress)) {
            return null;
        }

        return $name;
    }

    /**
     * Is $text the operator address, in full or as a fetcher shortens it when
     * a chain gives no name (first 6 or 8 characters, `...`, last 4)? The same
     * forms as PageDiscoveryRepository::unnamedMonikerSql().
     */
    public static function isAddressForm(string $text, string $operatorAddress): bool
    {
        return $text !== '' && $operatorAddress !== '' && in_array($text, self::addressForms($operatorAddress), true);
    }

    /** @return array{string, string, string} in full, 6 + 4 characters, 8 + 4 characters */
    private static function addressForms(string $address): array
    {
        $tail = '...' . substr($address, -4);

        return [$address, substr($address, 0, 6) . $tail, substr($address, 0, 8) . $tail];
    }

    /**
     * The validator's address changed from $from to $to. A page whose title is
     * exactly a form of $from gets the same form of $to, with an owner or
     * without: such a title is no name anybody chose. Any other title stays,
     * and so does the page's web address.
     *
     * Runs in the caller's transaction. The caller clears the post cache of
     * the returned pages once that is committed.
     *
     * @return list<int> the pages with a new title
     * @throws \RuntimeException when the pages could not be read or a title not be written
     */
    public static function followAddress(int $validatorId, string $from, string $to): array
    {
        $changed = [];
        $new     = self::addressForms($to);
        foreach (ClaimRepository::boundPagesFor('validator', $validatorId) as $pageId) {
            foreach (self::addressForms($from) as $i => $old) {
                $written = Titles::compareAndSetTitle($pageId, $old, $new[$i], true);
                if ($written === null) {
                    throw new \RuntimeException('The page title could not be written; the address was not changed.');
                }
                if ($written) {
                    $changed[] = $pageId;
                    break;
                }
            }
        }

        return $changed;
    }

    /**
     * @param array{page_id: int, title: string, untouched: bool, claimed: bool, moniker: string, operator_address: string, former_addresses: list<string>, saved: string|null} $row
     * @param SyncResult $result
     */
    private static function follow(array $row, bool $dryRun, array &$result): void
    {
        $wanted = self::wantedTitle($row['title'], $row['moniker'], $row['operator_address']);
        if ($wanted === null) {
            return;
        }
        if ($row['claimed']) {
            $result['claimed']++;
            return;
        }

        $saved       = $row['saved'] === null ? null : self::decodeSaved($row['saved']);
        $fromAddress = false;
        foreach ([$row['operator_address'], ...$row['former_addresses']] as $address) {
            $fromAddress = $fromAddress || self::isAddressForm($row['title'], $address);
        }
        if (!$fromAddress && !$row['untouched'] && ($saved['last'] ?? null) !== $row['title']) {
            $result['edited']++;
            return;
        }

        if (!$dryRun) {
            if ($result['updated'] >= self::MAX_PER_RUN || $result['failed'] >= self::MAX_FAILED) {
                $result['left']++;
                return;
            }
            $written = self::write($row['page_id'], $row['title'], $wanted, $saved['first'] ?? $row['title']);
            if ($written !== true) {
                $result[$written === false ? 'left' : 'failed']++;
                return;
            }
        }

        $result['updated']++;
        $result['from_address'] += $fromAddress ? 1 : 0;
    }

    /**
     * Save the first title, then write the new one. In that order: a title is
     * never changed without the way back stored. A saved row whose title was
     * then not written does nothing, because undo asks for an exact match.
     */
    private static function write(int $pageId, string $from, string $to, string $first): ?bool
    {
        $saved = wp_json_encode(['first' => $first, 'last' => $to]);
        if (!is_string($saved)) {
            return null;
        }
        // False also means "same value already stored", so read it back.
        update_post_meta($pageId, Titles::SAVED_META, wp_slash($saved));
        if (get_post_meta($pageId, Titles::SAVED_META, true) !== $saved) {
            return null;
        }

        $written = Titles::compareAndSetTitle($pageId, $from, $to);
        if ($written === true) {
            clean_post_cache($pageId);
        }

        return $written;
    }

    /** @return array{first: string, last: string}|null */
    private static function decodeSaved(string $json): ?array
    {
        $saved = json_decode($json, true);

        return is_array($saved) && is_string($saved['first'] ?? null) && is_string($saved['last'] ?? null)
            ? ['first' => $saved['first'], 'last' => $saved['last']]
            : null;
    }
}
