<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Support\StoppedNetworks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The hand-kept list of networks that have stopped, and the three ways a row
 * is matched against it.
 */
#[CoversClass(StoppedNetworks::class)]
final class StoppedNetworksTest extends TestCase
{
    /** @return iterable<string, array{string|null, string|null}> */
    public static function operators(): iterable
    {
        yield 'Stargaze' => ['starsvaloper1abc', 'stargaze'];
        yield 'Kujira' => ['kujiravaloper1abc', 'kujira'];
        yield 'upper case' => ['KUJIRAVALOPER1ABC', 'kujira'];
        yield 'a running network' => ['cosmosvaloper1abc', null];
        yield 'the prefix later in the address' => ['cosmosvaloper1starsvaloper1', null];
        yield 'an account address, not a validator' => ['stars1abc', null];
        yield 'empty' => ['', null];
        yield 'none' => [null, null];
    }

    #[DataProvider('operators')]
    public function testAnOperatorAddressNamesItsStoppedNetwork(?string $operator, ?string $slug): void
    {
        self::assertSame($slug, StoppedNetworks::forOperator($operator)['slug'] ?? null);
    }

    public function testTheFactsSaidAboutEachNetwork(): void
    {
        self::assertSame(
            ['slug' => 'stargaze', 'name' => 'Stargaze', 'reason' => 'listed_as_shut_down', 'year' => null],
            StoppedNetworks::forOperator('starsvaloper1abc')
        );
        self::assertSame(
            ['slug' => 'kujira', 'name' => 'Kujira', 'reason' => 'stopped_by_team', 'year' => 2026],
            StoppedNetworks::forOperator('kujiravaloper1abc')
        );
    }

    public function testARowMatchesByEitherColumnItCarries(): void
    {
        self::assertTrue(StoppedNetworks::isStoppedRow((object) ['chain_slug' => 'kujira']));
        self::assertTrue(StoppedNetworks::isStoppedRow((object) ['operator_address' => 'starsvaloper1abc']));
        self::assertTrue(StoppedNetworks::isStoppedRow((object) ['chain_slug' => null, 'operator_address' => 'starsvaloper1abc']));
        self::assertFalse(StoppedNetworks::isStoppedRow((object) ['chain_slug' => 'cosmos', 'operator_address' => 'cosmosvaloper1abc']));
        self::assertFalse(StoppedNetworks::isStoppedRow((object) []));
        self::assertFalse(StoppedNetworks::isStoppedSlug(null));
    }

    /** It goes inside prepared statements: no `%` and no placeholders. */
    public function testTheSqlFormCoversBothPrefixesAndIsSafeToPrepare(): void
    {
        $sql = StoppedNetworks::stoppedSql('v.operator_address');

        self::assertSame(
            "(LEFT(v.operator_address, 13) = 'starsvaloper1' OR LEFT(v.operator_address, 14) = 'kujiravaloper1')",
            $sql
        );
        self::assertStringNotContainsString('%', $sql);
    }
}
