<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Core\Services\HallsService;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which stored signing figure a member is shown.
 *
 * A Cosmos figure is "signed X% of N blocks, M missed". It is served only when
 * it was measured over the chain's own window (window, missed count and read
 * time stored), recently, for a row that reads `active` and is not hidden. A
 * row written before the window was read carries none of the three, so the
 * old assumed-window figure is never shown.
 */
final class ValidatorServedUptimeTest extends TestCase
{
    private const NONE = ['percent' => null, 'window_blocks' => null, 'missed_blocks' => null];

    /** @param array<string, mixed> $over */
    private static function row(array $over = []): object
    {
        return (object) ($over + [
            'status'               => 'active',
            'uptime_30d'           => '99.90',
            'uptime_at'            => gmdate('Y-m-d H:i:s', time() - 3600),
            'uptime_window_blocks' => '80000',
            'uptime_missed_blocks' => '80',
        ]);
    }

    public function testAMeasuredCosmosFigureIsServedWithItsBlocks(): void
    {
        self::assertSame(
            ['percent' => 99.9, 'window_blocks' => 80000, 'missed_blocks' => 80],
            ValidatorStatusProjection::servedUptime(self::row(), 'cosmos', false)
        );
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function notServed(): array
    {
        return [
            'written before the window was read' => [['uptime_at' => null, 'uptime_window_blocks' => null, 'uptime_missed_blocks' => null], false],
            'no window'                          => [['uptime_window_blocks' => null], false],
            'no missed count'                    => [['uptime_missed_blocks' => null], false],
            'no read time'                       => [['uptime_at' => null], false],
            'read too long ago'                  => [['uptime_at' => gmdate('Y-m-d H:i:s', time() - ValidatorStatusProjection::STALE_AFTER - 60)], false],
            'not active'                         => [['status' => 'inactive'], false],
            'jailed'                             => [['status' => 'jailed'], false],
            'hidden row'                         => [[], true],
            'no figure'                          => [['uptime_30d' => null], false],
        ];
    }

    /** @param array<string, mixed> $over */
    #[DataProvider('notServed')]
    public function testOtherwiseACosmosRowServesNothing(array $over, bool $hidden): void
    {
        self::assertSame(self::NONE, ValidatorStatusProjection::servedUptime(self::row($over), 'cosmos', $hidden));
    }

    /** NEAR measures the current epoch: its figure is unchanged and carries no block counts. */
    public function testAnotherChainTypeKeepsItsStoredFigureWithoutBlockCounts(): void
    {
        $row = self::row(['uptime_at' => null, 'uptime_window_blocks' => null, 'uptime_missed_blocks' => null]);

        self::assertSame(
            ['percent' => 99.9, 'window_blocks' => null, 'missed_blocks' => null],
            ValidatorStatusProjection::servedUptime($row, 'near', false)
        );
    }

    /** A hidden row's figure is as old as its status, whatever the chain. */
    public function testAHiddenRowOfAnotherChainTypeServesNothing(): void
    {
        self::assertSame(self::NONE, ValidatorStatusProjection::servedUptime(self::row(), 'near', true));
    }

    /** The Hall preview applies the same rule. */
    public function testTheHallPreviewHidesAnUnmeasuredCosmosFigure(): void
    {
        $measured   = self::row(['id' => '1', 'moniker' => 'Measured']);
        $unmeasured = self::row(['id' => '2', 'moniker' => 'Old', 'uptime_at' => null, 'uptime_window_blocks' => null]);

        $out = HallsService::previewFromRows([$measured, $unmeasured], [], 'cosmos')['validators'];

        self::assertSame(['99.90', null], [$out[0]['uptime_30d'], $out[1]['uptime_30d']]);
    }
}
