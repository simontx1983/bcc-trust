<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which stored Solana validator takes which entry of the validator list.
 *
 * THE RULE: "the same validator" is the same VOTE ACCOUNT with a credit
 * history that goes on ({@see VoteCreditHistory}). Never the name, and not
 * the identity address: a validator may change that one at any time.
 *
 * A stored row (identity I, vote account V), against a clean, complete list:
 *
 *   V under I                      its ordinary figures
 *   V under another identity       waits for staff; its own figures go on,
 *                                  without the other identity's name
 *   V's history is not the stored  takes nothing, checked with two services.
 *                                  A suspicion is over when a list shows the
 *                                  stored one again; once both services have
 *                                  confirmed it, only when both show it. They
 *                                  are asked whenever the list doesn't say
 *                                  the opposite
 *   V gone, I names nothing        it has left the list
 *   V gone or unknown, I names     held, staff decide; a row nothing hangs on
 *     one other account              (no page, claim or wallet) takes it
 *   V gone or unknown, I names     held; the row takes from neither
 *     several
 *
 * Any other list only refreshes rows of the first line, and nothing is
 * concluded from it.
 *
 * An entry that belongs to no row is a new validator, unless a row already
 * has its vote account or its identity, or its identity names several. One
 * whose identity another validator had before is held back for staff.
 *
 * THE BRAKE: when more than one listed validator in ten (and at least
 * BRAKE_MIN) would be stopped in the same run, the list or its format is at
 * fault, not the validators. No case is opened then and nobody is added; a
 * case that is open goes on, suspicions are still kept and those rows take
 * nothing. Only what THIS list says counts, so the brake is off with the
 * first good one. A row without a stored vote account never counts: that
 * value is missing here, not in the list.
 *
 * Pure: no database, no clock, no network. The caller stores the result.
 *
 * @phpstan-type SolanaState array{vote_account: string|null, epoch: int|null, credits: int|null, case_kind: string|null, case_state: string|null, seen_identity: string|null, seen_vote: string|null, case_since: string|null, unclear_since: string|null, checked_at: string|null, keep_name: bool}
 * @phpstan-type SolanaRow array{id: int, operator_address: string, vote_account: string|null, last_indexed_at: string|null, state: SolanaState}
 */
final class SolanaRowDecision
{
    /** The same vote account names another identity: staff can confirm it. */
    public const NEW_IDENTITY = 'new_identity';

    /** The same, but another validator has that identity too. */
    public const IDENTITY_TAKEN = 'identity_taken';

    /** The credit history is not the stored one. */
    public const HISTORY = 'history';

    /** The stored vote account is gone and the identity names another. */
    public const OTHER_VOTE = 'other_vote';

    /** The stored vote account is gone or unknown and the identity names several. */
    public const NAMES_MANY = 'names_many';

    /** No vote account was ever stored and the identity names one. */
    public const NO_VOTE = 'no_vote';

    /** Not of a stored row: a new entry under an identity another validator had before. */
    public const FORMER_ADDRESS = 'former_address';

    public const WAITING   = 'waiting';
    public const SUSPECTED = 'suspected';
    public const HELD      = 'held';

    /** The states in which a row takes nothing and can't be claimed. */
    public const BLOCKED = [self::SUSPECTED, self::HELD];

    public const BRAKE_MIN = 10;

    public const EMPTY_STATE = [
        'vote_account' => null, 'epoch' => null, 'credits' => null,
        'case_kind' => null, 'case_state' => null, 'seen_identity' => null, 'seen_vote' => null,
        'case_since' => null, 'unclear_since' => null, 'checked_at' => null, 'keep_name' => false,
    ];

    /** @var list<array<string, mixed>> what the repository may write, by stored address */
    public array $writes = [];

    /** @var list<array<string, mixed>> new entries that are not added by themselves */
    public array $heldBack = [];

    /** @var array<int, SolanaState> validator id => its new state, only where it changed */
    public array $states = [];

    /** @var array<int, array{vote: string, identity: string, suspected: bool, checked: string}> rows to ask two services about, suspicions first, then the longest not asked */
    public array $ask = [];

    public bool $brake = false;

    /** The epoch most listed accounts are in: earlier ones are finished. */
    public int $newestEpoch = 0;

    /** Listed accounts whose credit history could not be read. */
    public int $unreadable = 0;

    /** @var array<string, array<string, mixed>> vote account => its entry */
    private array $byVote = [];

    /** @var array<string, list<array<string, mixed>>> identity => its entries */
    private array $byNode = [];

    /** @var array<string, list<SolanaRow>> */
    private array $rowsByVote = [];

    /** @var array<string, true> */
    private array $storedNodes = [];

    /** @var array<int, SolanaState> rows with a new case, dropped again when the brake is on */
    private array $newCases = [];

    private int $stopped = 0;

    /**
     * @param list<array<string, mixed>> $entries   fetch_all_validators(), with `own_vote_account`, `epoch_credits`, `name_published`
     * @param list<SolanaRow>            $rows      every stored row of the chain
     * @param array<int, true>           $protected ids of rows with a page, a claim or a linked wallet
     * @param bool                       $clean     a complete list against a verified baseline
     * @param bool                       $addNew    may unknown validators be added
     * @param string                     $now       UTC, `Y-m-d H:i:s`: the run's instant
     * @param array<string, mixed>       $former    listed identities that a stored validator had before
     */
    public function __construct(array $entries, array $rows, private readonly array $protected, bool $clean, bool $addNew, private readonly string $now, private readonly array $former = [])
    {
        foreach ($entries as $entry) {
            $vote = self::text($entry, 'own_vote_account');
            if ($vote !== '') {
                $this->byVote[$vote] = $entry;
            }
            $this->byNode[self::text($entry, 'operator_address')][] = $entry;
        }
        foreach ($rows as $row) {
            $this->storedNodes[$row['operator_address']] = true;
            if ($row['vote_account'] !== null) {
                $this->rowsByVote[$row['vote_account']][] = $row;
            }
        }
        $this->newestEpoch = $this->commonNewestEpoch($entries);

        foreach ($rows as $row) {
            $clean ? $this->decide($row) : $this->refreshOnly($row);
        }

        $this->brake = $this->stopped >= self::BRAKE_MIN && $this->stopped * 10 > count($entries);
        if ($this->brake) {
            $this->ask = [];
        } else {
            $this->states = array_replace($this->states, $this->newCases);
            uasort($this->ask, static fn (array $a, array $b): int => [$b['suspected'], $a['checked']] <=> [$a['suspected'], $b['checked']]);
        }

        // A list that may be wrong adds nobody: a page is made for a new row.
        if ($addNew && !$this->brake) {
            $this->addNew($entries);
        }
    }

    /**
     * The rows that share a vote account (from before this rule): one of them
     * takes its entry, the others are left alone.
     *
     * @param array<string, mixed> $entry
     */
    private function takesEntry(int $id, string $vote, array $entry): bool
    {
        $rows = $this->rowsByVote[$vote];
        usort($rows, static function (array $a, array $b) use ($entry): int {
            $listed = self::text($entry, 'operator_address');

            return [$b['operator_address'] === $listed, (string) $b['last_indexed_at'], $a['id']]
                <=> [$a['operator_address'] === $listed, (string) $a['last_indexed_at'], $b['id']];
        });

        return $rows[0]['id'] === $id;
    }

    /** @param SolanaRow $row */
    private function decide(array $row): void
    {
        $vote    = $row['vote_account'];
        $state   = $row['state'];
        $entry   = $vote !== null ? ($this->byVote[$vote] ?? null) : null;
        $history = $state['case_kind'] === self::HISTORY; // never closed from the list alone
        $stopped = in_array($state['case_state'], self::BLOCKED, true);

        if ($vote !== null && $entry !== null) {
            if (!$this->takesEntry($row['id'], $vote, $entry)) {
                return;
            }
            $this->decideListed($row, $vote, $entry, $history, $stopped);

            return;
        }

        $named = $this->byNode[$row['operator_address']] ?? [];
        if ($history || $named === []) {
            if (!$stopped) {
                $this->close($row); // left the list
            }

            return;
        }
        $loose = !isset($this->protected[$row['id']]);
        if (count($named) > 1) {
            if (!$loose || $vote === null) {
                $this->hold($row, self::NAMES_MANY, null);
            }

            return;
        }
        $other = self::text($named[0], 'own_vote_account');
        if ($other === '') {
            return; // unreadable: nothing is concluded
        }
        if (!$loose) {
            $this->hold($row, $vote === null ? self::NO_VOTE : self::OTHER_VOTE, $other);
        } elseif (!isset($this->rowsByVote[$other])) {
            $this->takeAccount($row, $named[0], $other);
        }
    }

    /**
     * @param SolanaRow            $row
     * @param array<string, mixed> $entry
     */
    private function decideListed(array $row, string $vote, array $entry, bool $history, bool $stopped): void
    {
        $id      = $row['id'];
        $state   = $row['state'];
        $credits = VoteCreditHistory::from($entry['epoch_credits'] ?? null);
        $verdict = self::compare($credits, $state, $vote);
        $node    = self::text($entry, 'operator_address');
        $same    = $node === $row['operator_address'];
        $goesOn  = $verdict === VoteCreditHistory::GOES_ON;
        $ask     = ['vote' => $vote, 'identity' => $node, 'suspected' => false, 'checked' => (string) $state['checked_at']];

        // A suspicion is over when the list shows the stored total again. What
        // two services confirmed (held) ends only when both of them say so.
        if ($goesOn && $state['case_state'] === self::SUSPECTED) {
            $history = false;
        }
        if ($history || $verdict === VoteCreditHistory::SUSPICIOUS) {
            if ($same && !isset($this->protected[$id])) {
                $this->takeAccount($row, $entry, $vote);

                return;
            }
            $next = $history ? $state : self::opened($state, self::HISTORY, self::SUSPECTED, $node, $vote, $this->now);
            $next['seen_identity'] = $node;
            $this->put($row, $next);
            if ($next['case_state'] === self::SUSPECTED) {
                $this->stopped += $verdict === VoteCreditHistory::SUSPICIOUS ? 1 : 0;
                $this->ask[$id] = ['suspected' => true] + $ask;
            } elseif ($verdict !== VoteCreditHistory::SUSPICIOUS) {
                $this->ask[$id] = $ask; // also when the stored epoch has left the list
            }

            return;
        }

        $stored = $state['vote_account'] === $vote && $state['epoch'] !== null;
        if ($stopped && !$goesOn) {
            if ($stored) {
                $this->ask[$id] = $ask; // the services still have older epochs
            }

            return; // a hold ends only when the stored account is back AND proven
        }

        $next = $state;
        $case = null;
        $next['unclear_since'] = $goesOn ? null : ($state['unclear_since'] ?? $this->now);
        if ($same) {
            $next = self::closed($next);
            $this->write($row, $entry, $vote, false);
        } else {
            $taken = isset($this->storedNodes[$node]) || count($this->byNode[$node]) > 1;
            $case  = $taken ? self::IDENTITY_TAKEN : self::NEW_IDENTITY;
            if ($goesOn) {
                $this->write($row, $entry, $vote, true);
            }
        }
        if ($goesOn || ($same && !$stored)) {
            $next = self::withHistory($next, $vote, $credits->lastFinished($this->newestEpoch));
        }
        if ($case !== null) {
            $open = self::opened($next, $case, self::WAITING, $node, $vote, $this->now);
            if ([$state['case_kind'], $state['seen_identity'], $state['seen_vote']] === [$case, $node, $vote]) {
                $next = $open; // the same case as before: it goes on under the brake too
            } else {
                $this->newCases[$id] = $open;
            }
        }
        $this->put($row, $next);
        if (!$goesOn && $stored) {
            $this->ask[$id] = $ask;
        }
    }

    /**
     * A list that is not clean: only a row whose identity and vote account
     * are both unchanged takes its figures. Nothing is concluded or stored.
     *
     * @param SolanaRow $row
     */
    private function refreshOnly(array $row): void
    {
        $vote  = $row['vote_account'];
        $entry = $vote !== null ? ($this->byVote[$vote] ?? null) : null;
        if ($vote === null || $entry === null
            || self::text($entry, 'operator_address') !== $row['operator_address']
            || in_array($row['state']['case_state'], self::BLOCKED, true)
            || self::compare(VoteCreditHistory::from($entry['epoch_credits'] ?? null), $row['state'], $vote) === VoteCreditHistory::SUSPICIOUS
        ) {
            return;
        }
        $this->write($row, $entry, $vote, false);
    }

    /** @param list<array<string, mixed>> $entries */
    private function addNew(array $entries): void
    {
        foreach ($entries as $entry) {
            $vote = self::text($entry, 'own_vote_account');
            $node = self::text($entry, 'operator_address');
            if ($vote === '' || isset($this->rowsByVote[$vote]) || isset($this->storedNodes[$node]) || count($this->byNode[$node]) > 1) {
                continue;
            }
            if (isset($this->former[$node])) {
                $this->heldBack[] = $entry;
                continue;
            }
            $this->writes[] = self::forStorage($entry, $node, $vote);
        }
    }

    /**
     * @param SolanaRow            $row
     * @param array<string, mixed> $entry
     */
    private function write(array $row, array $entry, string $vote, bool $othersName): void
    {
        $data = self::forStorage($entry, $row['operator_address'], $vote);
        if ($othersName || ($row['state']['keep_name'] && ($entry['name_published'] ?? false) !== true)) {
            $data['keep_stored_name'] = true;
        }
        $this->writes[] = $data;
    }

    /**
     * A row nothing hangs on takes the account its identity names now.
     *
     * @param SolanaRow            $row
     * @param array<string, mixed> $entry
     */
    private function takeAccount(array $row, array $entry, string $vote): void
    {
        $this->write($row, $entry, $vote, false);
        $this->writes[count($this->writes) - 1]['accept_vote_account'] = true;

        $history = VoteCreditHistory::from($entry['epoch_credits'] ?? null);
        $this->put($row, self::withHistory(
            array_replace(self::EMPTY_STATE, ['vote_account' => $vote]),
            $vote,
            $history->lastFinished($this->newestEpoch)
        ));
    }

    /** @param SolanaRow $row */
    private function hold(array $row, string $kind, ?string $seenVote): void
    {
        $state = $row['state'];
        $next  = self::opened($state, $kind, self::HELD, $row['operator_address'], $seenVote, $this->now);
        if ($state['case_state'] === self::HELD) {
            $this->put($row, $next);

            return;
        }
        $this->stopped += $row['vote_account'] !== null ? 1 : 0;
        $this->newCases[$row['id']] = $next;
    }

    /** @param SolanaRow $row */
    private function close(array $row): void
    {
        $this->put($row, array_replace(self::closed($row['state']), ['unclear_since' => null]));
    }

    /**
     * @param SolanaRow   $row
     * @param SolanaState $next
     */
    private function put(array $row, array $next): void
    {
        if ($next !== $row['state']) {
            $this->states[$row['id']] = $next;
        }
    }

    /**
     * @param SolanaState $state
     * @return SolanaState
     */
    public static function closed(array $state): array
    {
        foreach (['case_kind', 'case_state', 'seen_identity', 'seen_vote', 'case_since'] as $column) {
            $state[$column] = null;
        }

        return $state;
    }

    /**
     * @param SolanaState             $state
     * @param array{0: int, 1: int}|null $finished
     * @return SolanaState
     */
    public static function withHistory(array $state, string $vote, ?array $finished): array
    {
        if ($finished === null || ($state['vote_account'] === $vote && $state['epoch'] !== null && $state['epoch'] >= $finished[0])) {
            return $state;
        }
        $state['vote_account'] = $vote;
        [$state['epoch'], $state['credits']] = $finished;

        return $state;
    }

    /**
     * Does the history in an answer belong to the account stored in $state?
     *
     * @param SolanaState $state
     */
    public static function compare(VoteCreditHistory $history, array $state, string $vote): string
    {
        return $state['vote_account'] === $vote
            ? $history->against($state['epoch'], $state['credits'])
            : VoteCreditHistory::CANNOT_TELL;
    }

    /**
     * @param SolanaState $state
     * @return SolanaState
     */
    private static function opened(array $state, string $kind, string $as, string $identity, ?string $vote, string $now): array
    {
        $same = $state['case_kind'] === $kind && $state['seen_identity'] === $identity && $state['seen_vote'] === $vote;

        return array_replace($state, [
            'case_kind'     => $kind,
            'case_state'    => $as,
            'seen_identity' => $identity,
            'seen_vote'     => $vote,
            'case_since'    => $same ? $state['case_since'] : $now,
            'checked_at'    => $now,
        ]);
    }

    /**
     * The entry as the repository takes it: under the stored address, with its
     * own vote account.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function forStorage(array $entry, string $address, string $vote): array
    {
        unset($entry['own_vote_account'], $entry['epoch_credits'], $entry['name_published']);

        return ['operator_address' => $address, 'vote_account' => $vote] + $entry;
    }

    /**
     * The newest epoch most accounts show. One wrong entry can't make a
     * running epoch look finished, and accounts that have stopped voting
     * don't hold it back.
     *
     * @param list<array<string, mixed>> $entries
     */
    private function commonNewestEpoch(array $entries): int
    {
        $seen = [];
        foreach ($entries as $entry) {
            $history = VoteCreditHistory::from($entry['epoch_credits'] ?? null);
            if (!$history->isReadable()) {
                ++$this->unreadable;
            }
            $epoch = $history->newestEpoch();
            if ($epoch !== null) {
                $seen[$epoch] = ($seen[$epoch] ?? 0) + 1;
            }
        }
        ksort($seen);
        arsort($seen); // stable: of two equally common epochs, the earlier

        return (int) (array_key_first($seen) ?? 0);
    }

    /** @param array<string, mixed> $entry */
    private static function text(array $entry, string $key): string
    {
        return is_string($entry[$key] ?? null) ? $entry[$key] : '';
    }
}
