<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use BCC\Trust\Tests\Support\PageListCardHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `onchain_signals.chain`: the chain the figures belong to.
 *
 * `jailed_count` is a lockout mark on a Cosmos-type chain and slash points on
 * THORChain, and a claimed page has no `claim_target` to read the chain from.
 * Built through the list entry point, because that is the card that carried
 * no chain at all.
 */
#[Group('unit')]
#[CoversClass(CardViewService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CardSignalsChainTest extends TestCase
{
    use PageListCardHarness;

    private const PAGE_ID = 8301;

    protected function setUp(): void
    {
        parent::setUp();
        // First, so its option store answers the status projection's reads.
        require_once dirname(__DIR__) . '/Stubs/breaker-real-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/card-cover-wiring-stubs.php';

        \BccBreakerStore::reset();
        ValidatorStatusProjection::reset();
        update_option('bcc_onchain_last_success_3', time() - 60, false);
        $GLOBALS['__bcc_ccw'] = ['covers' => []];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_ccw']);
        parent::tearDown();
    }

    public function testAListCardNamesTheChainOfItsFigures(): void
    {
        $signals = $this->signals([self::row('thorchain', 'THORChain', '40')]);

        self::assertSame(['slug' => 'thorchain', 'name' => 'THORChain'], $signals['chain']);
        self::assertSame(40, $signals['jailed_count'], 'and the figures are still there');
    }

    /** The figures come from the first row, so the chain must too. */
    public function testOnAPageWithSeveralChainsItIsTheChainTheFiguresCameFrom(): void
    {
        $signals = $this->signals([
            self::row('cosmos', 'Cosmos Hub', '1'),
            self::row('thorchain', 'THORChain', '40'),
        ]);

        self::assertSame(1, $signals['jailed_count']);
        self::assertSame('cosmos', $signals['chain']['slug']);
    }

    public function testAChainWithoutASlugIsNotNamed(): void
    {
        self::assertNull($this->signals([self::row('', 'Nameless', '0')])['chain']);
    }

    /** The name comes from the same first row; without one, from the page or the address. */
    public function testTheCardIsNamedByTheRowOfItsFigures(): void
    {
        $named          = self::row('cosmos', 'Cosmos Hub', '0');
        $named->moniker = 'Chorus One';
        $other          = self::row('thorchain', 'THORChain', '0');
        $other->moniker = 'Another Name';
        self::assertSame('Chorus One', $this->pageListCard(self::PAGE_ID, [$named, $other])['name']);

        $named->moniker = '';
        $title          = $this->pageListCard(self::PAGE_ID)['name'];
        self::assertSame($title, $this->pageListCard(self::PAGE_ID, [$named, $other])['name']);

        $named->operator_address = $title;
        self::assertSame(
            'Unnamed validator Acme V...ator',
            $this->pageListCard(self::PAGE_ID, [$named, $other])['name'],
            'a title that is only the address is no name'
        );
    }

    /** The address behind the figures is never part of the block. */
    public function testOnlyTheSlugAndTheNameAreSent(): void
    {
        $signals = $this->signals([self::row('cosmos', 'Cosmos Hub', '0')]);

        self::assertSame(['slug', 'name'], array_keys($signals['chain']));
        self::assertStringNotContainsString('operator-address', (string) json_encode($signals));
    }

    /**
     * @param list<object> $rows
     * @return array<string, mixed>
     */
    private function signals(array $rows): array
    {
        $signals = $this->pageListCard(self::PAGE_ID, $rows)['onchain_signals'];
        self::assertIsArray($signals);

        return $signals;
    }

    private static function row(string $slug, string $name, string $jailedCount): object
    {
        return (object) [
            'validator_id'         => '7',
            'chain_slug'           => $slug,
            'chain_name'           => $name,
            'operator_address'     => 'operator-address',
            'status'               => 'inactive',
            'uptime_30d'           => null,
            'uptime_at'            => null,
            'uptime_window_blocks' => null,
            'uptime_missed_blocks' => null,
            'commission_rate'      => '5.00',
            'voting_power_rank'    => null,
            'total_stake'          => null,
            'self_stake'           => null,
            'delegator_count'      => null,
            'jailed_count'         => $jailedCount,
            'fetched_at'           => '2026-12-16 12:00:00',
            'logo_url'             => null,
            'moniker'              => 'Validator One',
            'chain_id'             => '3',
            'chain_type'           => 'cosmos',
            'native_token'         => null,
            'last_indexed_at'      => '2026-12-16 12:00:00',
            'vote_account'         => null,
        ];
    }
}
