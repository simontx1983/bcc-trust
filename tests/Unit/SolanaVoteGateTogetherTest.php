<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\SolanaVoteGate;
use BCC\Trust\Onchain\Support\SolanaRowDecision;
use BCC\Trust\Onchain\Support\VoteCreditHistory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Only two services that say the same decide anything. */
#[CoversClass(SolanaVoteGate::class)]
final class SolanaVoteGateTogetherTest extends TestCase
{
    private const STORED = [[1127, 600, 500], [1128, 700, 600]];
    private const OTHER  = [[1128, 40, 0]];

    /** @return array<string, array{0: list<mixed>, 1: string}> */
    public static function answers(): array
    {
        return [
            'both show the stored one' => [[self::STORED, self::STORED], VoteCreditHistory::GOES_ON],
            'both show another one'    => [[self::OTHER, self::OTHER], VoteCreditHistory::SUSPICIOUS],
            'they disagree'            => [[self::STORED, self::OTHER], VoteCreditHistory::CANNOT_TELL],
            'one can not be read'      => [[self::STORED, null], VoteCreditHistory::CANNOT_TELL],
            'only one answered'        => [[self::STORED], VoteCreditHistory::CANNOT_TELL],
            'only one, and another one' => [[self::OTHER], VoteCreditHistory::CANNOT_TELL],
            'nobody answered'          => [[], VoteCreditHistory::CANNOT_TELL],
        ];
    }

    /** @param list<mixed> $histories */
    #[DataProvider('answers')]
    public function testTwoServicesDecideTogether(array $histories, string $verdict): void
    {
        $state = array_replace(SolanaRowDecision::EMPTY_STATE, ['vote_account' => 'V', 'epoch' => 1128, 'credits' => 700]);

        self::assertSame($verdict, SolanaVoteGate::together($histories, $state, 'V'));
    }
}
