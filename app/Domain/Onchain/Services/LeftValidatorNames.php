<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Onchain\Fetchers\SolanaFetcher;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorNameRepository as Names;
use BCC\Trust\Onchain\Support\SolanaValidatorNames;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Names for Solana validators that are no longer on the chain's list.
 *
 * The index run names the validators on the list. A name stays published on
 * the chain after its validator has left, and the daily read already holds
 * every published name, so this makes NO request of its own.
 *
 * ── TWO VALIDATORS WITH ONE NAME ────────────────────────────────────────
 * Common here: an operator who changes the validator's key leaves the old
 * validator behind and runs a new one under the same name. The one on the list
 * keeps its name as it is; the one that left gets its short address behind it.
 * What counts as the same name is SolanaValidatorNames::resolve()'s rule.
 *
 * ── A STORED NAME IS NEVER LOST ─────────────────────────────────────────
 * Only a name that is published now is written. No name, a refused one, two
 * info accounts, or no read at all: what is stored stays.
 */
final class LeftValidatorNames
{
    /** Names written per run; the rest follow in later runs. */
    public const MAX_PER_RUN = 300;

    /** A run gives up writing after this many failed writes. */
    private const MAX_FAILED = 5;

    public static function run(): void
    {
        foreach (ChainRepository::getActive('solana') as $chain) {
            self::runForChain((int) $chain->id);
        }
    }

    private static function runForChain(int $chainId): void
    {
        $published = SolanaFetcher::publishedNames($chainId);
        // Left = off the list in the last clean runs, as the page's status judges it.
        $listedSince = ValidatorStatusProjection::unseenCutoff($chainId);
        if ($published === [] || $listedSince === null) {
            return;
        }

        $rows = Names::forChain($chainId, $listedSince);

        // Every validator's name, also those that are not written below, so
        // that a shared name is seen.
        $names = [];
        foreach ($rows as $row) {
            $address         = $row['operator_address'];
            $names[$address] = $published[$address] ?? (string) $row['moniker'];
        }
        $wanted = SolanaValidatorNames::resolve($names, array_keys($names))['monikers'];

        $written = 0;
        $left    = 0;
        $failed  = 0;
        foreach ($rows as $row) {
            $address = $row['operator_address'];
            $name    = $wanted[$address] ?? null;
            if ($row['listed'] || !isset($published[$address]) || $name === null || $name === $row['moniker']) {
                continue;
            }
            if ($written >= self::MAX_PER_RUN || $failed >= self::MAX_FAILED) {
                $left++;
                continue;
            }
            $done = Names::compareAndSet($row['id'], $row['moniker'], $name);
            if ($done === null) {
                $failed++;
            } elseif ($done) {
                $written++;
            } else {
                $left++;
            }
        }

        if ($written > 0) {
            ValidatorPageFacts::bumpGeneration();
        }
        if ($written + $left + $failed > 0) {
            Logger::info(sprintf('[Solana names] no longer listed: named %d, left for a later run %d, failed %d', $written, $left, $failed));
        }
    }
}
