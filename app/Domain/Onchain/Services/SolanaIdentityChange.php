<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Onchain\Repositories\SolanaVoteRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Support\SolanaRowDecision;
use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
use BCC\Trust\Onchain\Support\VoteCreditHistory;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Staff confirm that a Solana validator has a new identity address: its vote
 * account is the same, so the stored validator gets the new address and
 * everything that hangs on it (page, owner, team, reviews) stays.
 *
 * Staff decide nothing about the proof. The change is made only when
 *  1. the last clean run of the validator list, at most FRESH_FOR old, still
 *     showed exactly the case that was on the screen;
 *  2. two services name the new identity for the stored vote account now;
 *  3. the credit history in BOTH answers goes on from the stored one. With
 *     none stored, both must show an epoch from clearly before the day this
 *     validator was last listed with this vote account;
 *  4. nobody else has the new identity.
 * The old and the new address go into the staff log in the same transaction:
 * without the log entry there is no change.
 *
 * @phpstan-import-type SolanaState from SolanaRowDecision
 * @phpstan-import-type SolanaRow from SolanaRowDecision
 */
final class SolanaIdentityChange
{
    public const AUDIT_ACTION = 'admin_solana_identity_changed';

    /** Two runs of the four-hourly list. */
    private const FRESH_FOR = 8 * 3600;

    /** No epoch is shorter than this (about 26 hours are usual), and the epochs kept as a margin. */
    private const EPOCH_SECONDS_MIN = 20 * 3600;
    private const EPOCH_MARGIN      = 2;

    /**
     * @param string $seenIdentity the new identity address that was on the screen
     * @return 'changed'|'not_open'|'not_fresh'|'not_confirmed'|'history'|'running'|'taken'
     */
    public static function confirm(int $validatorId, string $seenIdentity): string
    {
        $row = SolanaVoteRepository::find($validatorId);
        if ($row === null || !self::isOpen($row, $seenIdentity)) {
            return 'not_open';
        }
        $validator = ValidatorRepository::getByIdWithChain($validatorId);
        if ($validator === null || !self::isFresh((int) $validator->chain_id, (string) $row['state']['checked_at'])) {
            return 'not_fresh';
        }

        $vote   = (string) $row['vote_account'];
        $answer = SolanaVoteAuthorityFetcher::fetch($vote, $seenIdentity);
        if ($answer['ok'] !== true) {
            return 'not_confirmed';
        }
        if (!self::isSameAccount($answer['histories'], $row, $vote)) {
            return 'history';
        }

        // The index run writes these rows too: never both at once.
        if (!AdvisoryLock::acquire(ChainRefreshService::INDEX_VALIDATORS_LOCK, 0)) {
            return 'running';
        }
        try {
            return TransactionManager::run(static fn (): string => self::change($validatorId, $row, $seenIdentity, $validator));
        } finally {
            AdvisoryLock::release(ChainRefreshService::INDEX_VALIDATORS_LOCK);
        }
    }

    /**
     * @param SolanaRow $proven
     * @return 'changed'|'not_open'|'taken'
     */
    private static function change(int $validatorId, array $proven, string $to, object $validator): string
    {
        $now = SolanaVoteRepository::find($validatorId, true);
        if ($now === null || !self::isOpen($now, $to)
            || $now['vote_account'] !== $proven['vote_account'] || $now['operator_address'] !== $proven['operator_address']
        ) {
            return 'not_open';
        }
        if (ValidatorRepository::idsForOperatorAddresses((int) ($validator->chain_id ?? 0), [$to]) !== []) {
            return 'taken';
        }

        $from = $now['operator_address'];
        $vote = (string) $now['vote_account'];
        if (!ValidatorRepository::changeIdentity($validatorId, $vote, $from, $to)) {
            return 'not_open';
        }
        $moniker = (string) ($validator->moniker ?? '');
        SolanaVoteRepository::save([$validatorId => array_replace(SolanaRowDecision::closed($now['state']), [
            // A name of its own stays until the new identity publishes one.
            'keep_name' => $moniker !== '' && $moniker !== substr($from, 0, 6) . '...' . substr($from, -4),
        ])]);

        $logged = AuditLogger::logChecked(self::AUDIT_ACTION, $validatorId, [
            'previous_identity' => $from,
            'new_identity'      => $to,
            'vote_account'      => $vote,
        ], 'validator');
        if ($logged === null) {
            throw new \RuntimeException('The staff log entry could not be written; the address was not changed.');
        }

        return 'changed';
    }

    /** @param SolanaRow $row */
    private static function isOpen(array $row, string $seenIdentity): bool
    {
        return $row['vote_account'] !== null
            && $row['state']['case_kind'] === SolanaRowDecision::NEW_IDENTITY
            && $row['state']['case_state'] === SolanaRowDecision::WAITING
            && $row['state']['seen_vote'] === $row['vote_account']
            && $row['state']['seen_identity'] === $seenIdentity;
    }

    private static function isFresh(int $chainId, string $seenAt): bool
    {
        return $seenAt !== ''
            && $seenAt === (ValidatorIndexCleanRuns::forChain($chainId)[0] ?? null)
            && time() - (int) strtotime($seenAt . ' UTC') <= self::FRESH_FOR;
    }

    /**
     * @param list<list<array{0: int, 1: int, 2: int}>|null> $histories
     * @param SolanaRow $row
     */
    private static function isSameAccount(array $histories, array $row, string $vote): bool
    {
        if ($row['state']['vote_account'] === $vote && $row['state']['epoch'] !== null) {
            return SolanaVoteGate::together($histories, $row['state'], $vote) === VoteCreditHistory::GOES_ON;
        }
        if ($row['last_indexed_at'] === null || count($histories) !== 2) {
            return false;
        }

        // Nothing stored. At most this many epochs have begun since that day.
        $since = intdiv(max(0, time() - (int) strtotime($row['last_indexed_at'] . ' UTC')), self::EPOCH_SECONDS_MIN) + 1;
        foreach ($histories as $entries) {
            $history = VoteCreditHistory::from($entries);
            $oldest  = $history->oldestEpoch();
            $newest  = $history->newestEpoch();
            if ($oldest === null || $newest === null || $oldest >= $newest - $since - self::EPOCH_MARGIN) {
                return false;
            }
        }

        return true;
    }
}
