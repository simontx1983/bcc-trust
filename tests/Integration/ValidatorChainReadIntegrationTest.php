<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Services\ValidatorChainReadService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The chain of each validator page, on the real tables: one read, or two when a page has no wallet link. */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ValidatorChainReadService::class)]
final class ValidatorChainReadIntegrationTest extends TestCase
{
    private const LINKED  = 7721;
    private const MINTED  = 7722;
    private const TWO     = 7723;
    private const NO_ROW  = 7724;
    private const CHAIN_A = 7791;
    private const CHAIN_B = 7792;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        self::clean();
        foreach ([self::CHAIN_A => 'Aardvark Chain', self::CHAIN_B => 'Badger Chain'] as $id => $name) {
            self::assertNotFalse($wpdb->insert(ChainRepository::table(), [
                'id' => $id, 'slug' => 'chain-read-' . $id, 'name' => $name, 'chain_type' => 'cosmos', 'is_active' => 1,
            ]), $wpdb->last_error);
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        self::clean();
    }

    private static function clean(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_onchain_validators WHERE chain_id IN (7791, 7792)");
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_wallet_links WHERE chain_id IN (7791, 7792)");
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id BETWEEN 7721 AND 7724");
        $wpdb->query('DELETE FROM `' . ChainRepository::table() . '` WHERE id IN (7791, 7792)');
    }

    private function validator(int $chain, ?int $linkedPage): int
    {
        global $wpdb;
        $link = null;
        if ($linkedPage !== null) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
                'user_id' => 611, 'post_id' => $linkedPage, 'wallet_address' => 'chain1read' . uniqid(), 'chain_id' => $chain,
                'wallet_type' => 'validator', 'verified_at' => gmdate('Y-m-d H:i:s'),
            ]), $wpdb->last_error);
            $link = (int) $wpdb->insert_id;
        }
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => $link, 'operator_address' => 'chainvaloper1read' . uniqid(), 'chain_id' => $chain,
            'moniker' => 'Acme', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]), $wpdb->last_error);

        return (int) $wpdb->insert_id;
    }

    private function seed(): void
    {
        $this->validator(self::CHAIN_B, self::LINKED);
        // As ValidatorPageMinter binds a page: post meta, no wallet link.
        update_post_meta(self::MINTED, '_bcc_onchain_validator_id', (string) $this->validator(self::CHAIN_A, null));
        $this->validator(self::CHAIN_B, self::TWO);
        $this->validator(self::CHAIN_A, self::TWO);
    }

    public function testEachPageNamesTheChainItsCardListsFirst(): void
    {
        $this->seed();

        self::assertSame(
            [self::LINKED => 'Badger Chain', self::MINTED => 'Aardvark Chain', self::TWO => 'Aardvark Chain'],
            (new ValidatorChainReadService())->chainNamesForPages([self::LINKED, self::MINTED, self::TWO, self::NO_ROW])
        );
        self::assertSame([], (new ValidatorChainReadService())->chainNamesForPages([]));
    }

    /** Never one read per page. */
    public function testTheReadsDoNotGrowWithThePages(): void
    {
        global $wpdb;
        $this->seed();
        $count = static function (array $pages) use ($wpdb): int {
            $wpdb->resetQueryCount();
            (new ValidatorChainReadService())->chainNamesForPages($pages);
            return $wpdb->queryCount;
        };

        self::assertSame(1, $count([self::LINKED]));
        self::assertSame(1, $count([self::LINKED, self::TWO]));
        self::assertSame(2, $count([self::LINKED, self::MINTED, self::TWO, self::NO_ROW]));
    }

    /** A failed read is no name, never an error for the results around it. */
    public function testAFailedReadGivesNoNames(): void
    {
        global $wpdb;
        $this->seed();
        $wpdb->failQueriesMatching = '/bcc_onchain_validators/';

        $names = (new ValidatorChainReadService())->chainNamesForPages([self::LINKED, self::MINTED]);

        self::assertSame(2, $wpdb->injectedFailures);
        self::assertSame([], $names);
    }
}
