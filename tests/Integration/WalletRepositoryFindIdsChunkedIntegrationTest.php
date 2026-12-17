<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * S-062: the (chain, address) → wallet_link_id batch lookup used to drop every
 * address past the first 1000 without a word, so a linked wallet that sat past
 * the cut got no link id, its transfer event was counted as skipped, and the
 * indexer moved on. The lookup now runs in chunks and never truncates, and a
 * chunk that cannot be read fails the whole call instead of returning a
 * partial map. Real MySQL / MariaDB.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(WalletRepository::class)]
final class WalletRepositoryFindIdsChunkedIntegrationTest extends TestCase
{
    private const CHAIN_ID    = 9;
    private const OTHER_CHAIN = 10;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->query('TRUNCATE TABLE `' . $wpdb->prefix . 'bcc_wallet_links`');
    }

    private function link(int $userId, string $address, int $chainId = self::CHAIN_ID): int
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id'        => $userId,
            'post_id'        => 0,
            'wallet_address' => $address,
            'chain_id'       => $chainId,
            'wallet_type'    => 'user',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
        ]);
        self::assertNotFalse($ok, 'fixture insert');
        return (int) $wpdb->insert_id;
    }

    /** @return list<string> */
    private function addresses(int $count): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = sprintf('0x%040x', $i + 1);
        }
        return $out;
    }

    public function testNoAddressesAndAnUnknownChainAreEmpty(): void
    {
        self::assertSame([], WalletRepository::findIdsByChainAddresses(self::CHAIN_ID, []));
        self::assertSame([], WalletRepository::findIdsByChainAddresses(0, ['0xabc']));
        self::assertSame([], WalletRepository::findIdsByChainAddresses(self::CHAIN_ID, ['', '']));
    }

    /** ⭐ Fails before the fix: the 1201st distinct address was cut. */
    public function testALinkedAddressPastTheOldThousandCapIsResolved(): void
    {
        $addresses = $this->addresses(1200);
        $lastId    = $this->link(801, $addresses[1199]);

        $map = WalletRepository::findIdsByChainAddresses(self::CHAIN_ID, $addresses);

        self::assertSame([$addresses[1199] => $lastId], $map);
    }

    public function testEveryLinkedAddressAcrossChunkBoundariesIsResolved(): void
    {
        $addresses = $this->addresses(1200);
        $expected  = [];
        foreach ([0, 499, 500, 999, 1000, 1199] as $i) {
            $expected[$addresses[$i]] = $this->link(810 + $i, $addresses[$i]);
        }

        $map = WalletRepository::findIdsByChainAddresses(self::CHAIN_ID, $addresses);

        self::assertSame($expected, $map);
    }

    public function testExactlyAThousandAndASingleAddressStillWork(): void
    {
        $addresses = $this->addresses(1000);
        $id        = $this->link(820, $addresses[999]);

        self::assertSame([$addresses[999] => $id], WalletRepository::findIdsByChainAddresses(self::CHAIN_ID, $addresses));
        self::assertSame([$addresses[999] => $id], WalletRepository::findIdsByChainAddresses(self::CHAIN_ID, [$addresses[999]]));
    }

    public function testCaseIsFoldedAndDuplicatesAreCollapsed(): void
    {
        $id = $this->link(830, '0xabcdef0000000000000000000000000000000001');

        $map = WalletRepository::findIdsByChainAddresses(self::CHAIN_ID, [
            '0xABCDEF0000000000000000000000000000000001',
            '0xabcdef0000000000000000000000000000000001',
        ]);

        self::assertSame(['0xabcdef0000000000000000000000000000000001' => $id], $map);
    }

    public function testAnotherChainsLinkIsNotReturned(): void
    {
        $addresses = $this->addresses(600);
        $this->link(840, $addresses[550], self::OTHER_CHAIN);

        self::assertSame([], WalletRepository::findIdsByChainAddresses(self::CHAIN_ID, $addresses));
    }

    /** ⭐ A read that cannot run is not "nothing is linked", in any chunk. */
    public function testAFailedReadThrowsInsteadOfReturningAPartialMap(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'bcc_wallet_links';
        $moved = $table . '_s062_moved';
        self::assertNotFalse($wpdb->query("RENAME TABLE `{$table}` TO `{$moved}`"));
        try {
            WalletRepository::findIdsByChainAddresses(self::CHAIN_ID, $this->addresses(1200));
            self::fail('a failed lookup must throw, not return an empty or partial map');
        } catch (RepositoryReadFailure $e) {
            self::assertSame('findIdsByChainAddresses', $e->repositoryMethod());
        } finally {
            $wpdb->query("RENAME TABLE `{$moved}` TO `{$table}`");
        }
    }
}
