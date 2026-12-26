<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Support\ValidatorSignalsComposer;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use PHPUnit\Framework\TestCase;

/**
 * The signing figure's columns, against the REAL table.
 *
 * `uptime_window_blocks`, `uptime_missed_blocks` and `uptime_at` are written
 * together with the figure when the fetcher measured it, all four are cleared
 * when there is nothing to measure, and an enrichment that learned nothing (or
 * an index sweep) leaves them alone. The same holds through the wallet-link
 * seed (upsert()).
 */
final class ValidatorUptimeWindowIntegrationTest extends TestCase
{
    private const ADDR = 'cosmosvaloper1uptimetest000000000000000000000';

    private int $chainId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb']->clearFaultInjection();
        $chainId = ChainRepository::resolveIdAnyState('solana');
        self::assertIsInt($chainId, 'the chain registry must be seeded');
        $this->chainId = $chainId;
        $this->purge();
        unset($GLOBALS['__bcc_test_object_cache']['bcc_onchain_validators']['counts_by_chain']);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        $GLOBALS['wpdb']->query("DELETE FROM `" . ValidatorRepository::table() . "` WHERE operator_address = '" . self::ADDR . "'");
        $GLOBALS['wpdb']->query("DELETE FROM `" . WalletRepository::table() . "` WHERE wallet_address = 'uptimewallet'");
    }

    /** @return array<string, mixed> */
    private function indexed(float $stake = 100.0): array
    {
        return [
            'operator_address'  => self::ADDR,
            'chain_id'          => $this->chainId,
            'moniker'           => 'Uptime',
            'status'            => 'active',
            'commission_rate'   => 5.0,
            'total_stake'       => $stake,
            'jailed_count'      => 0,
            'voting_power_rank' => 1,
        ];
    }

    /** @return array<string, mixed> */
    private function measured(float $percent = 99.87, int $window = 80000, int $missed = 104): array
    {
        return [
            'operator_address'     => self::ADDR,
            'chain_id'             => $this->chainId,
            'uptime_30d'           => $percent,
            'uptime_window_blocks' => $window,
            'uptime_missed_blocks' => $missed,
            'uptime_read'          => true,
        ];
    }

    /** @return list<?string> figure, window, missed */
    private function figure(): array
    {
        return [
            $this->stored('uptime_30d'),
            $this->stored('uptime_window_blocks'),
            $this->stored('uptime_missed_blocks'),
        ];
    }

    private function stored(string $col): ?string
    {
        $wpdb = $GLOBALS['wpdb'];
        $v    = $wpdb->get_var($wpdb->prepare(
            'SELECT ' . $col . ' FROM `' . ValidatorRepository::table() . '` WHERE chain_id = %d AND operator_address = %s LIMIT 1',
            $this->chainId,
            self::ADDR
        ));
        self::assertSame('', (string) $wpdb->last_error);
        return $v === null ? null : (string) $v;
    }

    private function set(string $assignments): void
    {
        $GLOBALS['wpdb']->query(
            'UPDATE `' . ValidatorRepository::table() . '` SET ' . $assignments
            . " WHERE operator_address = '" . self::ADDR . "'"
        );
    }

    public function testAMeasuredFigureIsStoredWithItsBlocksAndItsClock(): void
    {
        ValidatorRepository::bulkUpsert([$this->indexed()], 3600);

        self::assertTrue(ValidatorRepository::enrichByOperator($this->measured(), 3600));

        self::assertSame(['99.87', '80000', '104'], $this->figure());
        self::assertLessThan(60, time() - (int) strtotime((string) $this->stored('uptime_at') . ' UTC'));
    }

    public function testAnEnrichmentThatLearnedNothingAndAnIndexSweepLeaveIt(): void
    {
        ValidatorRepository::bulkUpsert([$this->indexed()], 3600);
        ValidatorRepository::enrichByOperator($this->measured(), 3600);
        $old = gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS);
        $this->set("uptime_at = '{$old}', fetched_at = '{$old}'");

        self::assertTrue(ValidatorRepository::enrichByOperator(
            ['operator_address' => self::ADDR, 'chain_id' => $this->chainId, 'status' => 'active'],
            3600
        ));
        ValidatorRepository::bulkUpsert([$this->indexed(200.0)], 3600);

        self::assertSame(['99.87', '80000', '104'], $this->figure());
        self::assertSame($old, $this->stored('uptime_at'));
    }

    public function testNothingToMeasureClearsAllFour(): void
    {
        ValidatorRepository::bulkUpsert([$this->indexed()], 3600);
        ValidatorRepository::enrichByOperator($this->measured(), 3600);

        self::assertTrue(ValidatorRepository::enrichByOperator(
            ['operator_address' => self::ADDR, 'chain_id' => $this->chainId, 'uptime_clear' => true],
            3600
        ));

        self::assertSame([null, null, null], $this->figure());
        self::assertNull($this->stored('uptime_at'));
    }

    /** NEAR sends a percentage and no block counts: stored as before. */
    public function testAFetcherWithoutBlockCountsWritesOnlyThePercentage(): void
    {
        ValidatorRepository::bulkUpsert([$this->indexed()], 3600);

        ValidatorRepository::enrichByOperator(
            ['operator_address' => self::ADDR, 'chain_id' => $this->chainId, 'uptime_30d' => 97.5],
            3600
        );

        self::assertSame(['97.50', null, null], $this->figure());
        self::assertNull($this->stored('uptime_at'));
    }

    public function testTheWalletLinkSeedWritesAndClearsTheSameWay(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->insert(WalletRepository::table(), [
            'user_id' => 89, 'post_id' => 0, 'wallet_address' => 'uptimewallet', 'chain_id' => $this->chainId,
        ], ['%d', '%d', '%s', '%d']);
        $link = (int) $wpdb->insert_id;

        self::assertIsInt(ValidatorRepository::upsert($this->indexed() + $this->measured(100.0, 500, 0), $link));
        self::assertSame(['100.00', '500', '0'], $this->figure());
        self::assertNotNull($this->stored('uptime_at'));

        self::assertIsInt(ValidatorRepository::upsert($this->indexed() + ['uptime_clear' => true], $link));
        self::assertSame([null, null, null], $this->figure());
        self::assertNull($this->stored('uptime_at'));
    }

    public function testTheCardAndSignalQueriesCarryTheColumns(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->insert(WalletRepository::table(), [
            'user_id' => 89, 'post_id' => 990417, 'wallet_address' => 'uptimewallet', 'chain_id' => $this->chainId,
        ], ['%d', '%d', '%s', '%d']);
        ValidatorRepository::upsert($this->indexed() + $this->measured(), (int) $wpdb->insert_id);

        $signals = ValidatorRepository::findSignalsByPageId(990417);
        $card    = ValidatorRepository::findCardRowsByPageIds([990417])[990417][0] ?? null;

        self::assertSame('', (string) $wpdb->last_error);
        foreach ([$signals, $card] as $row) {
            self::assertIsObject($row);
            self::assertSame(['80000', '104'], [$row->uptime_window_blocks, $row->uptime_missed_blocks]);
            self::assertNotEmpty($row->uptime_at);
            self::assertNotEmpty($row->chain_type);
        }
    }

    /** ⭐ A verified operator's dashboard row and the public card show the same figure. */
    public function testTheCardAndTheDashboardQueriesGiveTheSameFigure(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->insert(WalletRepository::table(), [
            'user_id' => 89, 'post_id' => 990417, 'wallet_address' => 'uptimewallet', 'chain_id' => $this->chainId,
        ], ['%d', '%d', '%s', '%d']);
        $id = ValidatorRepository::upsert($this->indexed() + $this->measured(), (int) $wpdb->insert_id);
        self::assertIsInt($id);
        $wpdb->query($wpdb->prepare(
            'INSERT INTO `' . ClaimRepository::table() . "` (user_id, entity_type, entity_id, chain_id, wallet_address, claim_role, status)
             VALUES (89, 'validator', %d, %d, 'uptimewallet', 'operator', 'verified')",
            $id,
            $this->chainId
        ));
        self::assertSame('', (string) $wpdb->last_error);

        $card  = ValidatorRepository::findCardRowsByPageIds([990417])[990417][0] ?? null;
        $owned = ClaimRepository::listVerifiedValidatorPagesForUser(89, 10)[0] ?? null;
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ClaimRepository::table() . '` WHERE user_id = 89 AND entity_id = %d', $id));

        self::assertIsObject($card);
        self::assertIsObject($owned);
        // The operator's list names an unnamed validator by its page.
        self::assertObjectHasProperty('page_title', $owned);
        // A Cosmos chain type, so that the measured-window rule is the one
        // applied, on a chain that is current (a stale one hides the figure).
        $card->chain_type = $owned->chain_type = 'cosmos';
        update_option('bcc_onchain_last_success_' . $this->chainId, time() - 60, false);
        ValidatorStatusProjection::reset();
        $figure = static function (object $row): array {
            $s = ValidatorSignalsComposer::compose($row);

            return [$s['uptime_30d'], $s['uptime_window_blocks'], $s['uptime_missed_blocks']];
        };
        self::assertSame([0.9987, 80000, 104], $figure($card));
        self::assertSame($figure($card), $figure($owned));
    }

    public function testTheSchemaDeclaresTheThreeColumnsNullable(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        foreach (['uptime_at', 'uptime_window_blocks', 'uptime_missed_blocks'] as $name) {
            $col = $wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM `' . ValidatorRepository::table() . '` LIKE %s', $name));
            self::assertIsObject($col, $name);
            self::assertSame('YES', (string) $col->Null, $name);
            self::assertNull($col->Default, $name);
        }
    }
}
