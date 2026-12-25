<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One administrator's pasted list of collections, and where each line stands.
 *
 * Kept in ONE user-meta entry of that administrator, so nobody else can read
 * it or move it on. It is working state, not a record: the collections and the
 * audit rows hold what happened. Deleted when the list is discarded, ignored
 * after a day. Not a transient, because those live in the shared cache and can
 * disappear in the middle of a list.
 *
 * It asks no provider and creates nothing. Callers hold the administrator's
 * list lock around load, change and save.
 *
 * @phpstan-import-type ChainRow from \BCC\Trust\Onchain\Repositories\ChainRepository
 * @phpstan-import-type ReviewedCollection from \BCC\Trust\Onchain\Services\ReviewedCollectionService
 * @phpstan-type ListLine array{
 *     chain: int, chain_name: string, family: string, contract: string, state: string,
 *     seen: ReviewedCollection|null, typed: string, same: bool, picked: bool, left: bool
 * }
 */
final class CollectionListRun
{
    /** About five minutes with the page open, and what a person can still compare honestly. */
    public const MAX_LINES = 50;

    /**
     * Unanswered lines in a row before the rest of that chain is left alone.
     *
     * One on Cosmos, where a line that gets no answer is three separate
     * requests; two elsewhere, where it is one. The requests of an unanswered
     * line times this number stay below OnchainCircuitBreaker::FAILURE_THRESHOLD.
     */
    public const STOP_AFTER = ['cosmos' => 1, 'evm' => 2, 'solana' => 2];

    public const TTL = 86400;

    public const META_KEY = '_bcc_nftd_list';

    // Refused while reading the pasted text. No outside call was made.
    public const UNKNOWN_CHAIN = 'unknown_chain';
    public const CHAIN_OFF     = 'chain_off';
    public const BAD_ADDRESS   = 'bad_address';
    public const OTHER_CHAIN   = 'other_chain';
    public const TWICE         = 'twice';

    // Looking up.
    public const WAITING         = 'waiting';
    public const ASKING          = 'asking';
    public const READY           = 'ready';
    public const NEEDS_NAME      = 'needs_name';
    public const EXISTS          = 'exists';
    public const HIDDEN          = 'hidden';
    public const NOT_NFT         = 'not_nft';
    public const UNSUPPORTED     = 'unsupported';
    public const COLLISION       = 'collision';
    public const NO_ANSWER       = 'no_answer';
    public const NO_ANSWER_CHAIN = 'no_answer_chain';
    public const NOT_CHECKED     = 'not_checked';
    public const SAVE_FAILED     = 'save_failed';
    public const CHANGED         = 'changed';

    // Creating.
    public const CHOSEN        = 'chosen';
    public const CREATING      = 'creating';
    public const CREATED       = 'created';
    public const CREATE_FAILED = 'create_failed';
    public const PENDING       = 'pending';

    /** Lines a person may send again. */
    public const RETRY_LOOKUP = [
        self::NO_ANSWER, self::NO_ANSWER_CHAIN, self::NOT_CHECKED, self::SAVE_FAILED, self::CHANGED,
    ];

    /** The same, once the line was ticked. */
    public const RETRY_CREATE = [self::CREATE_FAILED, self::PENDING];

    /** Lines that still ask for a decision or for work. */
    private const OPEN = [
        self::WAITING, self::ASKING, self::READY, self::NEEDS_NAME,
        self::CHOSEN, self::CREATING, self::CREATE_FAILED, self::PENDING,
    ];

    /** How much of a line that could not be read is shown back. */
    private const MAX_SHOWN = 120;

    /**
     * @param array<int, ListLine> $lines
     * @param array<int, int>      $misses unanswered lines in a row, by chain
     */
    private function __construct(
        private int $userId,
        private string $id,
        private int $startedAt,
        private array $lines,
        private array $misses
    ) {
    }

    /**
     * Read pasted text. Pure: no outside call, nothing saved.
     *
     * One line is a chain, then a contract, apart by spaces, a comma, a
     * semicolon or a tab. The chain may have spaces in its name.
     *
     * @param list<ChainRow> $chains every chain, usable or not
     * @return list<ListLine>|null null when there are more than MAX_LINES lines
     */
    public static function parse(string $raw, array $chains): ?array
    {
        $usable = [];
        $known  = [];
        foreach ($chains as $chain) {
            foreach ([$chain->name, $chain->slug] as $label) {
                $key = self::fold((string) $label);
                $known[$key] = $chain;
                if (self::takesCollections($chain)) {
                    $usable[$key] = $chain;
                }
            }
        }

        // Invisible characters come along when a list is copied from a page or a sheet.
        $raw   = preg_replace('/\p{Cf}+/u', '', $raw) ?? '';
        $texts = array_values(array_filter(
            array_map('trim', preg_split('/\R/u', $raw) ?: []),
            static fn (string $text): bool => $text !== ''
        ));
        if (count($texts) > self::MAX_LINES) {
            return null;
        }

        $lines = [];
        $seen  = [];
        foreach ($texts as $text) {
            $parts    = preg_split('/[\s,;|]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $contract = count($parts) > 1 ? (string) array_pop($parts) : '';
            $label    = rtrim(implode(' ', $parts), ':');
            $chain    = $usable[self::fold($label)] ?? $known[self::fold($label)] ?? null;

            $line = [
                'chain'      => $chain === null ? 0 : (int) $chain->id,
                'chain_name' => $chain === null ? '' : (string) $chain->name,
                'family'     => $chain === null ? '' : (string) $chain->chain_type,
                'contract'   => mb_substr($chain === null ? $text : $contract, 0, self::MAX_SHOWN, 'UTF-8'),
                'state'      => self::WAITING,
                'seen'       => null,
                'typed'      => '',
                'same'       => false,
                'picked'     => false,
                'left'       => false,
            ];

            if ($chain === null) {
                $line['state'] = self::UNKNOWN_CHAIN;
            } elseif (!self::takesCollections($chain)) {
                $line['state'] = self::CHAIN_OFF;
            } else {
                $identity = NftCollectionIdentifier::canonicalize($line['family'], $contract);
                if (!$identity->isAccepted()) {
                    $line['state'] = self::BAD_ADDRESS;
                } else {
                    $line['contract'] = $identity->canonical();
                    $key = $line['chain'] . '|' . $line['contract'];
                    if (self::belongsToAnotherChain($chain, $line['contract'])) {
                        $line['state'] = self::OTHER_CHAIN;
                    } elseif (isset($seen[$key])) {
                        $line['state'] = self::TWICE;
                    }
                    $seen[$key] = true;
                }
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * May this chain take a collection from an administrator? The same three
     * answers the intake service asks for, plus a check that exists for it.
     *
     * @param ChainRow $chain
     */
    public static function takesCollections(object $chain): bool
    {
        return (int) $chain->is_active === 1
            && NftChainCapability::bccNftSupportState($chain) === true
            && NftChainCapability::manualDiscoveryState($chain) === true
            && NftChainCapability::canTakeManualIntake($chain);
    }

    /**
     * A Cosmos address carries its chain's prefix, and the form check accepts
     * any prefix. Comparing it here saves the calls to a chain that can't know it.
     *
     * @param ChainRow $chain
     */
    private static function belongsToAnotherChain(object $chain, string $contract): bool
    {
        $prefix = strtolower(trim((string) ($chain->bech32_prefix ?? '')));
        if ((string) $chain->chain_type !== 'cosmos' || $prefix === '') {
            return false;
        }

        return substr($contract, 0, (int) strrpos($contract, '1')) !== $prefix;
    }

    /**
     * Save a new list.
     *
     * @param list<ListLine> $lines
     * @return self|null null when it could not be saved
     */
    public static function start(int $userId, array $lines): ?self
    {
        $run = new self($userId, bin2hex(random_bytes(8)), time(), $lines, []);

        return $run->save() ? $run : null;
    }

    /** The administrator's list, or null when there is none or it is a day old. */
    public static function load(int $userId): ?self
    {
        $stored = $userId > 0 ? get_user_meta($userId, self::META_KEY, true) : null;
        if (!is_array($stored)
            || !is_string($stored['id'] ?? null) || !is_int($stored['at'] ?? null)
            || !is_array($stored['lines'] ?? null) || $stored['lines'] === []
            || !is_array($stored['misses'] ?? null)
            || $stored['at'] < time() - self::TTL) {
            return null;
        }

        /** @var array<int, ListLine> $lines */
        $lines = $stored['lines'];
        /** @var array<int, int> $misses */
        $misses = $stored['misses'];

        return new self($userId, $stored['id'], $stored['at'], $lines, $misses);
    }

    public static function discard(int $userId): void
    {
        delete_user_meta($userId, self::META_KEY);
    }

    public function save(): bool
    {
        $data = [
            'id'     => $this->id,
            'at'     => $this->startedAt,
            'lines'  => $this->lines,
            'misses' => $this->misses,
        ];

        // update_user_meta() unslashes what it is given, and answers false both
        // for a failed write and for an unchanged value.
        return update_user_meta($this->userId, self::META_KEY, wp_slash($data)) !== false
            || get_user_meta($this->userId, self::META_KEY, true) === $data;
    }

    public function id(): string
    {
        return $this->id;
    }

    /** @return array<int, ListLine> */
    public function lines(): array
    {
        return $this->lines;
    }

    /** @return ListLine|null */
    public function line(int $index): ?array
    {
        return $this->lines[$index] ?? null;
    }

    /** @param array<string, mixed> $changes */
    public function update(int $index, array $changes): void
    {
        /** @var ListLine $line */
        $line = array_merge($this->lines[$index], $changes);
        $this->lines[$index] = $line;
    }

    /** The next line to work on by itself, or null when the list waits for a person. */
    public function next(): ?int
    {
        foreach ($this->lines as $index => $line) {
            if ($line['state'] === self::WAITING || $line['state'] === self::CHOSEN) {
                return $index;
            }
        }

        return null;
    }

    /** Nothing left to decide: a new list may take its place. */
    public function isSettled(): bool
    {
        foreach ($this->lines as $line) {
            if (in_array($line['state'], self::OPEN, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A line left "in progress" belongs to a request that never came back.
     * Nothing was learned about it, so it can be tried again.
     */
    public function recover(): void
    {
        foreach ($this->lines as $index => $line) {
            if ($line['state'] === self::ASKING) {
                $this->update($index, ['state' => self::NO_ANSWER]);
                $this->missed($line['chain'], $line['family']);
            } elseif ($line['state'] === self::CREATING) {
                $this->update($index, ['state' => self::CREATE_FAILED]);
            }
        }
    }

    /** The chain answered: its lines that were left alone may be asked again. */
    public function answered(int $chainId): void
    {
        unset($this->misses[$chainId]);
        $this->move($chainId, self::NOT_CHECKED, self::WAITING);
    }

    /**
     * No answer. After {@see self::STOP_AFTER} in a row, or at once on a chain
     * that can't be asked at all, the rest of that chain is left alone. The
     * breaker closes a chain for every reader, members included; a list must
     * stop before that. A family without a number stops at the first line.
     */
    public function missed(int $chainId, string $family, bool $closed = false): void
    {
        $limit = self::STOP_AFTER[$family] ?? 1;

        $this->misses[$chainId] = $closed ? $limit : ($this->misses[$chainId] ?? 0) + 1;
        if ($this->misses[$chainId] >= $limit) {
            $this->move($chainId, self::WAITING, self::NOT_CHECKED);
        }
    }

    private function move(int $chainId, string $from, string $to): void
    {
        foreach ($this->lines as $index => $line) {
            if ($line['chain'] === $chainId && $line['state'] === $from) {
                $this->update($index, ['state' => $to]);
            }
        }
    }

    /**
     * Does this line carry a name that another collection has too: a verified
     * one, or another line of this list? Copies usually take the name.
     */
    public function hasTwinName(int $index): bool
    {
        $line = $this->lines[$index] ?? null;
        if ($line === null || $line['seen'] === null) {
            return false;
        }
        if ($line['same']) {
            return true;
        }

        $name = self::fold($line['seen']['name']);
        foreach ($this->lines as $other => $candidate) {
            if ($other !== $index && $name !== '' && $candidate['seen'] !== null
                && $candidate['seen']['id'] !== $line['seen']['id']
                && self::fold($candidate['seen']['name']) === $name) {
                return true;
            }
        }

        return false;
    }

    /** Is this line ticked when the page is drawn? Never again once a person left it out. */
    public function startsTicked(int $index): bool
    {
        $line = $this->lines[$index];

        return $line['state'] === self::READY && !$line['left'] && !$this->hasTwinName($index);
    }

    /**
     * What the administrator looked at on this line. Sent back with the tick, so
     * a tick on an old page never confirms something else.
     */
    public function mark(int $index): string
    {
        return substr(hash('sha256', (string) wp_json_encode($this->lines[$index]['seen'] ?? null)), 0, 16);
    }

    private static function fold(string $text): string
    {
        return mb_strtolower(trim($text), 'UTF-8');
    }
}
