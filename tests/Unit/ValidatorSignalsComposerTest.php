<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
use BCC\Trust\Onchain\Support\ValidatorSignalsComposer;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The one builder of a validator's `onchain_signals`: the card and the
 * operator dashboard both call it. Driven through the real status projection
 * over the breaker stubs' option store, like ValidatorHiddenRowFiguresTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ValidatorSignalsComposer::class)]
final class ValidatorSignalsComposerTest extends TestCase
{
    private const CHAIN = 5;
    private const R0 = '2026-11-24 16:00:00'; // newest clean run
    private const R1 = '2026-11-24 12:00:00'; // the unseen cutoff once R0..R2 are recorded
    private const R2 = '2026-11-24 08:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
        \BccBreakerStore::reset();
        ValidatorStatusProjection::reset();
        update_option('bcc_onchain_last_success_' . self::CHAIN, time() - 60, false);
        ValidatorIndexCleanRuns::record(self::CHAIN, self::R2);
        ValidatorIndexCleanRuns::record(self::CHAIN, self::R1);
        ValidatorIndexCleanRuns::record(self::CHAIN, self::R0);
    }

    /** @param array<string, mixed> $over */
    private static function row(array $over = []): object
    {
        return (object) ($over + [
            'status' => 'active', 'uptime_30d' => '99.50', 'commission_rate' => '5.00', 'voting_power_rank' => '3',
            'total_stake' => '1000.00000000', 'self_stake' => '10.00000000', 'delegator_count' => '12', 'jailed_count' => '0',
            'fetched_at' => '2026-08-01 00:00:00', 'chain_id' => (string) self::CHAIN, 'last_indexed_at' => self::R0,
            // A chain whose stored percentage is served as it is; cosmos() below is the measured kind.
            'chain_type' => 'near', 'uptime_at' => null, 'uptime_window_blocks' => null, 'uptime_missed_blocks' => null,
            'chain_slug' => 'near', 'chain_name' => 'NEAR',
        ]);
    }

    /** @return array<string, mixed> a Cosmos row measured an hour ago */
    private static function cosmos(): array
    {
        return [
            'chain_type' => 'cosmos', 'uptime_at' => gmdate('Y-m-d H:i:s', time() - 3600),
            'uptime_window_blocks' => '10000', 'uptime_missed_blocks' => '50',
        ];
    }

    /** ⭐ Which signing figure the card and the dashboard may show. */
    public function testTheSigningFigureFollowsTheServedRule(): void
    {
        $figure = static function (array $over): array {
            $s = ValidatorSignalsComposer::compose(self::row($over));

            return [$s['uptime_30d'], $s['uptime_window_blocks'], $s['uptime_missed_blocks']];
        };

        self::assertSame([0.995, 10000, 50], $figure(self::cosmos()));
        self::assertSame([null, null, null], $figure(['chain_type' => 'cosmos']), 'never measured over a window');
        self::assertSame([null, null, null], $figure(['last_indexed_at' => self::R2] + self::cosmos()), 'a row the runs left out');
        self::assertSame([null, null, null], $figure(['chain_type' => null]), 'a chain type nobody can name');
        self::assertSame([0.995, null, null], $figure([]), 'another chain: the percentage, no block counts');
    }

    public function testAListedRowShowsItsFiguresWithRatiosAndAnIsoDate(): void
    {
        self::assertSame([
            'status'            => 'active',
            'listed_without_work' => false,
            'uptime_30d'        => 0.995,
            'uptime_window_blocks' => null,
            'uptime_missed_blocks' => null,
            'commission_rate'   => 0.05,
            'voting_power_rank' => 3,
            'total_stake'       => '1000.00000000',
            'self_stake'        => '10.00000000',
            'delegator_count'   => 12,
            'jailed_count'      => 0,
            'last_fetched_at'   => '2026-08-01T00:00:00Z',
        ], ValidatorSignalsComposer::compose(self::row()));
    }

    /** ⭐ A stopped network has no current figures, however fresh its row looks. */
    public function testAStoppedNetworksRowSendsNoFigures(): void
    {
        foreach ([['chain_slug' => 'kujira'], ['operator_address' => 'starsvaloper1abc']] as $stopped) {
            $s = ValidatorSignalsComposer::compose(self::row($stopped));

            self::assertSame('unknown', $s['status']);
            foreach (['uptime_30d', 'commission_rate', 'voting_power_rank', 'total_stake', 'self_stake', 'delegator_count'] as $figure) {
                self::assertNull($s[$figure], $figure);
            }
            self::assertSame(0, $s['jailed_count'], 'past jailings are history, not a current figure');
        }
    }

    /** ⭐ A stale chain reads `unknown` and its commission, rank, stake and delegators are withheld. */
    public function testAStaleChainHidesTheStoredRow(): void
    {
        update_option('bcc_onchain_last_success_' . self::CHAIN, time() - ValidatorStatusProjection::STALE_AFTER - 1, false);
        ValidatorStatusProjection::reset();

        $s = ValidatorSignalsComposer::compose(self::row());

        self::assertSame('unknown', $s['status']);
        self::assertNull($s['voting_power_rank']);
        self::assertNull($s['total_stake']);
        self::assertNull($s['self_stake']);
        self::assertNull($s['delegator_count']);
        self::assertNull($s['uptime_30d'], 'a hidden row shows no signing figure on any chain');
        self::assertNull($s['commission_rate'], 'the last commission read may have changed since');
        self::assertSame(0, $s['jailed_count']);

        update_option('bcc_onchain_last_success_' . self::CHAIN, time() - 60, false);
        ValidatorStatusProjection::reset();
        self::assertSame(0.05, ValidatorSignalsComposer::compose(self::row())['commission_rate'], 'back once the chain answers');
    }

    /** ⭐ A stored `active` that the last two clean runs did not return is shown as `unknown`. */
    public function testAnActiveRowTheLastRunsLeftOutIsHidden(): void
    {
        $s = ValidatorSignalsComposer::compose(self::row(['last_indexed_at' => self::R2]));

        self::assertSame('unknown', $s['status']);
        self::assertNull($s['commission_rate']);
        self::assertNull($s['voting_power_rank']);
        self::assertNull($s['total_stake']);
        self::assertNull($s['delegator_count']);

        $again = ValidatorSignalsComposer::compose(self::row(['last_indexed_at' => self::R1]));
        self::assertSame(['active', 0.05], [$again['status'], $again['commission_rate']], 'back once a run returns it');
    }

    public function testAStoredJailedOrInactiveRowKeepsItsStakeAndCommissionAndHasNoRank(): void
    {
        foreach (['jailed', 'inactive'] as $status) {
            $s = ValidatorSignalsComposer::compose(self::row(['status' => $status, 'last_indexed_at' => self::R2]));
            self::assertSame($status, $s['status']);
            self::assertNull($s['voting_power_rank'], 'only the active set is ranked');
            self::assertNotNull($s['total_stake']);
            self::assertSame(0.05, $s['commission_rate']);
        }
    }

    /** NEAR stores `inactive` for two reasons; only one of them is "still listed, but no work". */
    public function testOnlyAnInactiveNearRowTheNewestRunReturnedIsListedWithoutWork(): void
    {
        $ago  = static fn (int $seconds): string => gmdate('Y-m-d H:i:s', time() - $seconds);
        $now  = $ago(60);
        $flag = static fn (array $over): bool => ValidatorSignalsComposer::compose(self::row($over + ['status' => 'inactive', 'last_indexed_at' => $now]))['listed_without_work'];

        self::assertFalse($flag(['last_indexed_at' => self::R0]), 'the newest clean run is too long ago');
        $late = $ago(ValidatorStatusProjection::LISTING_IS_CURRENT + 60);
        ValidatorIndexCleanRuns::record(self::CHAIN, $late);
        self::assertFalse($flag(['last_indexed_at' => $late]), 'a run was missed since');
        $inTime = $ago(ValidatorStatusProjection::LISTING_IS_CURRENT - 60);
        ValidatorIndexCleanRuns::record(self::CHAIN, $inTime);
        self::assertTrue($flag(['last_indexed_at' => $inTime]));

        ValidatorIndexCleanRuns::record(self::CHAIN, $now);
        self::assertTrue($flag([]));
        self::assertFalse($flag(['last_indexed_at' => $inTime]), 'the newest run left it out');
        self::assertFalse($flag(['last_indexed_at' => null]), 'no run ever returned it');
        self::assertFalse($flag(['chain_type' => 'solana']), 'another chain');
        self::assertFalse($flag(['chain_type' => null]), 'a chain type nobody can name');
        self::assertFalse($flag(['chain_id' => '6']), 'a chain without a clean run');
        self::assertFalse($flag(['status' => 'active']));
        self::assertFalse($flag(['status' => 'unknown']));

        update_option('bcc_onchain_last_success_6', time() - 60, false);
        ValidatorStatusProjection::reset();
        self::assertFalse($flag(['chain_id' => '6']), 'a current chain without a clean run');

        update_option('bcc_onchain_last_success_' . self::CHAIN, time() - ValidatorStatusProjection::STALE_AFTER - 1, false);
        ValidatorStatusProjection::reset();
        self::assertFalse($flag([]), 'a chain that stopped answering');
    }

    public function testAStoredUnknownOnACurrentChainIsNotHidden(): void
    {
        $s = ValidatorSignalsComposer::compose(self::row(['status' => 'unknown', 'last_indexed_at' => null]));

        self::assertSame('unknown', $s['status']);
        self::assertSame(3, $s['voting_power_rank'], 'not hidden: the figures stay');
        self::assertSame(0.05, $s['commission_rate']);
    }

    public function testNullFiguresStayNullAndABlankDateIsNull(): void
    {
        $s = ValidatorSignalsComposer::compose(self::row([
            'uptime_30d' => null, 'commission_rate' => null, 'voting_power_rank' => null, 'total_stake' => null,
            'self_stake' => null, 'delegator_count' => null, 'jailed_count' => null, 'fetched_at' => '0000-00-00 00:00:00',
        ]));

        self::assertSame([
            'status' => 'active', 'listed_without_work' => false,
            'uptime_30d' => null, 'uptime_window_blocks' => null, 'uptime_missed_blocks' => null,
            'commission_rate' => null, 'voting_power_rank' => null,
            'total_stake' => null, 'self_stake' => null, 'delegator_count' => null, 'jailed_count' => null, 'last_fetched_at' => null,
        ], $s);
        self::assertNull(ValidatorSignalsComposer::iso8601(null));
        self::assertNull(ValidatorSignalsComposer::iso8601(''));
        self::assertNull(ValidatorSignalsComposer::iso8601('not a date'));
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: bool}> */
    public static function parityRows(): iterable
    {
        yield 'listed active' => [[], false];
        yield 'unlisted active' => [['last_indexed_at' => self::R2], false];
        yield 'jailed' => [['status' => 'jailed', 'last_indexed_at' => self::R2], false];
        yield 'listed without work' => [['status' => 'inactive'], false];
        yield 'nulls' => [['uptime_30d' => null, 'delegator_count' => null, 'fetched_at' => ''], false];
        yield 'stale chain' => [[], true];
        yield 'measured cosmos' => [self::cosmos(), false];
        yield 'unmeasured cosmos' => [['chain_type' => 'cosmos'], false];
    }

    /**
     * ⭐ The card and the composer answer the same figures for the same row:
     * the thing that stops a second copy of the F-584 / F-635 rules from drifting.
     *
     * @param array<string, mixed> $over
     */
    #[DataProvider('parityRows')]
    public function testTheCardProducesExactlyTheComposersAnswer(array $over, bool $stale): void
    {
        if ($stale) {
            update_option('bcc_onchain_last_success_' . self::CHAIN, time() - ValidatorStatusProjection::STALE_AFTER - 1, false);
            ValidatorStatusProjection::reset();
        }
        $row    = self::row($over);
        $method = new \ReflectionMethod(CardViewService::class, 'resolveOnchainSignals');
        $method->setAccessible(true);

        // The card adds the chain the row belongs to, and nothing else.
        self::assertSame(
            ValidatorSignalsComposer::compose($row) + ['chain' => ['slug' => 'near', 'name' => 'NEAR']],
            $method->invoke(null, 'validator', 9, [$row])
        );
    }

    public function testTheCardKeepsNoSecondCopyOfTheProjectionRules(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Services/CardViewService.php');

        self::assertStringContainsString('ValidatorSignalsComposer::compose(', $src);
        self::assertStringNotContainsString('hidesStoredRow', $src);
        self::assertStringNotContainsString('formatIso8601', $src);
    }
}
