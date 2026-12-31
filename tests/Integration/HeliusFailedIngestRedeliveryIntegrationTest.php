<?php

declare(strict_types=1);

namespace {
    if (!function_exists('do_action')) {
        function do_action(string $hook, ...$args): void
        {
        }
    }
    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @param array<mixed> $json */
            public function __construct(private string $authorization, private array $json)
            {
            }

            public function get_header(string $name): string
            {
                return $name === 'authorization' ? $this->authorization : '';
            }

            /** @return array<mixed> */
            public function get_json_params(): array
            {
                return $this->json;
            }
        }
    }
    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            public function __construct(public mixed $data = null, private int $status = 200)
            {
            }

            public function header(string $name, string $value): void
            {
            }

            public function get_status(): int
            {
                return $this->status;
            }
        }
    }
}

namespace BCC\Trust\Tests\Integration {

    use BCC\Trust\Onchain\Repositories\ChainRepository;
    use BCC\Trust\Onchain\Repositories\HeliusSeenSignaturesRepository;
    use BCC\Trust\Onchain\Repositories\NftHoldingsRepository;
    use BCC\Trust\Onchain\REST\HeliusWebhookEndpoint;
    use BCC\Trust\Onchain\Services\HeliusDeliveryLog;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * One Solana delivery from the request to the table: real endpoint,
     * fetcher, indexer, repositories and database.
     *
     * Helius sends a delivery again when it is not answered with a 200, and
     * may send one twice anyway. So a delivery whose holdings write failed is
     * refused as a whole and taken when it comes back, and one that was taken
     * changes nothing the second time.
     */
    #[Group('integration')]
    #[Group('mariadb')]
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class HeliusFailedIngestRedeliveryIntegrationTest extends TestCase
    {
        private const SECRET = 'test-helius-secret';
        private const WALLET = 'Egez6QLbs5fSLi6H2cgw22uDva7EWhnk4BSqGk7HcRxq';
        private const MINT_A = 'FursjsPvEDmMgMr2jbR9foRAxQ2JsSSeByE6k1PPsdaQ';
        private const MINT_B = 'So11111111111111111111111111111111111111112';

        private int $link = 0;

        protected function setUp(): void
        {
            parent::setUp();
            defined('BCC_HELIUS_WEBHOOK_SECRET') || define('BCC_HELIUS_WEBHOOK_SECRET', self::SECRET);

            $wpdb = $GLOBALS['wpdb'];
            $wpdb->clearFaultInjection();
            require_once dirname(__DIR__, 2) . '/includes/database/schema-helius-seen-signatures.php';
            bcc_onchain_create_helius_seen_signatures_table();
            foreach ([HeliusSeenSignaturesRepository::table(), NftHoldingsRepository::table(), $wpdb->prefix . 'bcc_wallet_links'] as $table) {
                self::assertNotFalse($wpdb->query("TRUNCATE TABLE `{$table}`"), $wpdb->last_error);
            }

            $chain = ChainRepository::getBySlug('solana');
            self::assertNotNull($chain, 'the seeded chains include Solana');
            $wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
                'user_id' => 1, 'post_id' => 0, 'wallet_address' => self::WALLET, 'chain_id' => (int) $chain->id,
                'wallet_type' => 'user', 'verified_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->link = (int) $wpdb->insert_id;
        }

        protected function tearDown(): void
        {
            $GLOBALS['wpdb']->clearFaultInjection();
            parent::tearDown();
        }

        /** @return array<string, mixed> */
        private static function transfer(string $signature, string $mint, int $slot, bool $in): array
        {
            return [
                'signature'      => $signature,
                'slot'           => $slot,
                'timestamp'      => 1767225600 + $slot,
                'tokenTransfers' => [[
                    'mint'            => $mint,
                    'tokenAmount'     => 1,
                    'fromUserAccount' => $in ? 'Other111111111111111111111111111111111111111' : self::WALLET,
                    'toUserAccount'   => $in ? self::WALLET : 'Other111111111111111111111111111111111111111',
                ]],
            ];
        }

        /** @param list<array<string, mixed>> $transactions */
        private static function deliver(array $transactions): int
        {
            return HeliusWebhookEndpoint::handle(new \WP_REST_Request(self::SECRET, $transactions))->get_status();
        }

        /** @return array<string, array{0: int, 1: int}> mint => [balance, block] */
        private function holdings(): array
        {
            $out = [];
            foreach ($GLOBALS['wpdb']->get_results('SELECT token_id, balance, last_seen_block FROM `' . NftHoldingsRepository::table() . '` WHERE wallet_link_id = ' . $this->link . ' ORDER BY id') as $r) {
                $out[(string) $r->token_id] = [(int) $r->balance, (int) $r->last_seen_block];
            }

            return $out;
        }

        private static function lastOutcome(): string
        {
            return HeliusDeliveryLog::recent(1)[0]['outcome'] ?? '';
        }

        public function testAFailedWriteIsRefusedWholeAndTakenWhenItComesBack(): void
        {
            // A and B come in, A leaves again; one signature is in twice.
            $delivery = [
                self::transfer('sig-in-a', self::MINT_A, 100, true),
                self::transfer('sig-in-b', self::MINT_B, 101, true),
                self::transfer('sig-in-b', self::MINT_B, 101, true),
                self::transfer('sig-out-a', self::MINT_A, 102, false),
            ];
            $expected = [self::MINT_B => [1, 101], self::MINT_A => [0, 102]];

            // The LAST of the batch's writes fails, after the others ran.
            $wpdb = $GLOBALS['wpdb'];
            $wpdb->failQueriesMatching = '/INSERT INTO \S*nft_holdings.*, 0, balance\)/s';
            self::assertSame(503, self::deliver($delivery));
            self::assertSame(1, $wpdb->injectedFailures);
            $wpdb->clearFaultInjection();
            self::assertSame([], $this->holdings(), 'nothing of a refused delivery is kept');
            self::assertSame('ingest_failed', self::lastOutcome());

            self::assertSame(200, self::deliver($delivery), 'it is not mistaken for a repeat');
            self::assertEquals($expected, $this->holdings());
            self::assertSame('processed', self::lastOutcome());

            self::assertSame(200, self::deliver($delivery), 'the same delivery a second time');
            self::assertEquals($expected, $this->holdings(), 'changes nothing');
        }

        /** Even if the memory of a signature is gone, repeating it adds nothing. */
        public function testARepeatedDeliveryAddsNothingWithoutTheSignatureListEither(): void
        {
            $delivery = [self::transfer('sig-in-a', self::MINT_A, 100, true)];
            self::assertSame(200, self::deliver($delivery));
            $GLOBALS['wpdb']->query('TRUNCATE TABLE `' . HeliusSeenSignaturesRepository::table() . '`');

            self::assertSame(200, self::deliver($delivery));
            self::assertSame([self::MINT_A => [1, 100]], $this->holdings());
        }

        /**
         * A transfer that can never be stored is answered 200 on the first
         * try, and what came with it is stored: it is never asked for again.
         */
        public function testATransferThatCanNeverBeStoredIsNotAskedForAgain(): void
        {
            $bad                              = self::transfer('sig-bad', self::MINT_A, 100, true);
            $bad['timestamp']                 = 253402300800; // year 10000: not a DATETIME
            $noMint                           = self::transfer('sig-bad-mint', str_repeat('A', 300), 100, true);

            self::assertSame(200, self::deliver([$bad, $noMint, self::transfer('sig-in-b', self::MINT_B, 101, true)]));
            self::assertSame([self::MINT_B => [1, 101]], $this->holdings());
        }
    }
}
