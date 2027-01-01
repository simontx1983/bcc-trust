<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Support\VoteCreditHistory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Is this still the vote account whose credit history was stored? */
#[CoversClass(VoteCreditHistory::class)]
final class VoteCreditHistoryTest extends TestCase
{
    /** The entry Solana wrote at its consensus change, as json_decode() gives it. */
    private const MARKER = [1.8446744073709552e19, 1.8446744073709552e19, 1.8446744073709552e19];

    private const LIST = [[1125, 500, 400], [1126, 620, 500], [1127, 700, 620], [1128, 790, 700], [1129, 850, 790]];

    /** @return array<string, array{0: mixed, 1: int|null, 2: int|null, 3: string}> */
    public static function comparisons(): array
    {
        $named = array_map(static fn (array $e): array => ['epoch' => $e[0], 'credits' => (string) $e[1], 'previousCredits' => (string) $e[2]], self::LIST);
        $max   = '18446744073709551615';

        return [
            'the stored epoch with its total'                 => [self::LIST, 1127, 700, VoteCreditHistory::GOES_ON],
            'the account answer, totals as text'              => [$named, 1127, 700, VoteCreditHistory::GOES_ON],
            'the stored epoch with another total'             => [self::LIST, 1127, 701, VoteCreditHistory::SUSPICIOUS],
            'gone, and the history shows its beginning'       => [[[1128, 90, 0], [1129, 150, 90]], 1127, 700, VoteCreditHistory::SUSPICIOUS],
            'gone, and older epochs were dropped'             => [self::LIST, 1100, 300, VoteCreditHistory::CANNOT_TELL],
            'an empty history'                                => [[], 1127, 700, VoteCreditHistory::SUSPICIOUS],
            'an answer older than what is stored'             => [self::LIST, 1130, 900, VoteCreditHistory::CANNOT_TELL],
            'an older answer of a young account'              => [[[1128, 90, 0]], 1130, 900, VoteCreditHistory::CANNOT_TELL],
            'nothing stored'                                  => [self::LIST, null, null, VoteCreditHistory::CANNOT_TELL],
            'the field is missing'                            => [null, 1127, 700, VoteCreditHistory::CANNOT_TELL],
            'the field holds something else'                  => ['x', 1127, 700, VoteCreditHistory::CANNOT_TELL],
            'an entry in another form'                        => [[[1127, 'a', 0]], 1127, 700, VoteCreditHistory::CANNOT_TELL],
            'a negative total'                                => [[[1127, -1, 0]], 1127, 700, VoteCreditHistory::CANNOT_TELL],
            'the marker in the middle'                        => [[[1126, 620, 500], self::MARKER, [1127, 700, 620]], 1127, 700, VoteCreditHistory::GOES_ON],
            'the marker first, then another history'            => [[self::MARKER, [1128, 90, 0]], 1127, 700, VoteCreditHistory::SUSPICIOUS],
            'the marker as text'                              => [[['epoch' => $max, 'credits' => $max, 'previousCredits' => $max], ['epoch' => 1127, 'credits' => '700', 'previousCredits' => '620']], 1127, 700, VoteCreditHistory::GOES_ON],
            'only the marker is not an empty history'         => [[self::MARKER], 1127, 700, VoteCreditHistory::CANNOT_TELL],
        ];
    }

    #[DataProvider('comparisons')]
    public function testItComparesWithWhatWasStored(mixed $raw, ?int $epoch, ?int $credits, string $verdict): void
    {
        self::assertSame($verdict, VoteCreditHistory::from($raw)->against($epoch, $credits));
    }

    public function testTheLastFinishedEpochIsBeforeTheNewestAndEarnedSomething(): void
    {
        self::assertSame([1128, 790], VoteCreditHistory::from(self::LIST)->lastFinished(1129));
        self::assertSame([1129, 850], VoteCreditHistory::from(self::LIST)->lastFinished(1130));
        // 1128 earned nothing: its entry will be given a later number.
        self::assertSame([1127, 700], VoteCreditHistory::from([[1127, 700, 620], [1128, 700, 700], [1129, 750, 700]])->lastFinished(1129));
        self::assertNull(VoteCreditHistory::from([[1129, 60, 0]])->lastFinished(1129), 'a first epoch that is still running');
        self::assertNull(VoteCreditHistory::from([])->lastFinished(1129));
        self::assertNull(VoteCreditHistory::from(null)->lastFinished(1129));
    }

    public function testWhatEntriesGivesReadsBackAsTheSameHistory(): void
    {
        foreach ([self::LIST, [], null] as $raw) {
            $entries = VoteCreditHistory::from($raw)->entries();
            self::assertSame($entries, VoteCreditHistory::from($entries)->entries());
        }
        self::assertSame(1125, VoteCreditHistory::from(self::LIST)->oldestEpoch());
        self::assertNull(VoteCreditHistory::from([])->oldestEpoch());
        self::assertNull(VoteCreditHistory::from(null)->oldestEpoch());
    }
}
