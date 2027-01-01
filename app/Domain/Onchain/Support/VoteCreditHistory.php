<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The credit history of one Solana vote account, as a node answers it
 * (`epochCredits`), and the one question asked of it: is this still the
 * account whose history BCC stored?
 *
 * A credit total only ever goes up and a finished epoch never changes, so a
 * stored epoch with the same total proves that the history goes on.
 *
 * Two shapes are read: `getVoteAccounts` gives `[epoch, total, total before]`
 * (five entries), `getAccountInfo` gives the same three by name, the totals
 * as text (up to 64 entries).
 *
 * A number that doesn't fit a PHP integer is not an epoch or a total: Solana
 * wrote one entry of such numbers as a marker when its consensus changed.
 * That entry is skipped. A field that is missing, or that holds anything
 * else, is unreadable: nothing is concluded from it.
 */
final class VoteCreditHistory
{
    /** The stored epoch is there with the same total: the same account. */
    public const GOES_ON = 'goes_on';

    /** What is there can't be the history that was stored. */
    public const SUSPICIOUS = 'suspicious';

    /** Nothing can be concluded. Never treated as "goes on". */
    public const CANNOT_TELL = 'cannot_tell';

    /** @param list<array{0: int, 1: int, 2: int}>|null $entries oldest first; null = unreadable */
    private function __construct(private readonly ?array $entries)
    {
    }

    /** @param mixed $raw the `epochCredits` value, or null when the answer has none */
    public static function from(mixed $raw): self
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return new self(null);
        }

        $entries = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                return new self(null);
            }
            $three = [
                $entry[0] ?? $entry['epoch'] ?? null,
                $entry[1] ?? $entry['credits'] ?? null,
                $entry[2] ?? $entry['previousCredits'] ?? null,
            ];
            $numbers = array_map(self::whole(...), $three);
            if (in_array(false, $numbers, true)) {
                return new self(null);
            }
            if (!in_array(null, $numbers, true)) {
                /** @var array{0: int, 1: int, 2: int} $numbers */
                $entries[] = $numbers;
            }
        }
        if ($entries === [] && $raw !== []) {
            return new self(null); // only markers: not the same as "no history"
        }
        usort($entries, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return new self($entries);
    }

    /** Compare with the finished epoch and total that were stored. */
    public function against(?int $epoch, ?int $credits): string
    {
        if ($this->entries === null || $epoch === null || $credits === null) {
            return self::CANNOT_TELL;
        }
        if ($this->entries === []) {
            return self::SUSPICIOUS;
        }
        foreach ($this->entries as [$at, $total]) {
            if ($at === $epoch) {
                return $total === $credits ? self::GOES_ON : self::SUSPICIOUS;
            }
        }
        if ($this->entries[count($this->entries) - 1][0] < $epoch) {
            return self::CANNOT_TELL; // the answer is older than what is stored
        }

        // Older epochs are dropped from the front. A history that still shows
        // its beginning has dropped none, so the stored epoch was never in it.
        return $this->entries[0][2] === 0 ? self::SUSPICIOUS : self::CANNOT_TELL;
    }

    /**
     * The last epoch before $newestEpoch in which the account earned
     * something, and its total. An epoch without credits is left out: its
     * entry is given the number of a later epoch instead of staying.
     *
     * @return array{0: int, 1: int}|null
     */
    public function lastFinished(int $newestEpoch): ?array
    {
        foreach (array_reverse($this->entries ?? []) as [$epoch, $total, $before]) {
            if ($epoch < $newestEpoch && $total > $before) {
                return [$epoch, $total];
            }
        }

        return null;
    }

    public function newestEpoch(): ?int
    {
        return $this->entries === null || $this->entries === [] ? null : $this->entries[count($this->entries) - 1][0];
    }

    public function oldestEpoch(): ?int
    {
        return $this->entries[0][0] ?? null;
    }

    public function isReadable(): bool
    {
        return $this->entries !== null;
    }

    /** @return list<array{0: int, 1: int, 2: int}>|null what from() reads back as the same history */
    public function entries(): ?array
    {
        return $this->entries;
    }

    /** An integer; null for a number too big to be one; false for anything else. */
    private static function whole(mixed $value): int|false|null
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : false;
        }
        if (is_float($value)) {
            return $value >= (float) PHP_INT_MAX ? null : false; // json_decode() of a bigger number
        }
        if (!is_string($value) || !ctype_digit($value)) {
            return false;
        }
        $digits = ltrim($value, '0');
        $max    = (string) PHP_INT_MAX;

        return strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)
            ? null
            : (int) $digits;
    }
}
