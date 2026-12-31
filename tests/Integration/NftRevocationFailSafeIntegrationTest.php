<?php

declare(strict_types=1);

namespace {
    // bcc-core's PeepSoGroupWriter::leave() refuses to run unless PeepSo is
    // loaded, and calls do_action() afterwards. Neither exists in this
    // harness. The double below performs exactly PeepSo's member_leave(): a
    // DELETE of the (group, user) membership row — so removal, and the
    // offset shift it causes, happen in real MySQL.
    if (!function_exists('do_action')) {
        function do_action(string $hook, ...$args): void
        {
        }
    }

    if (!class_exists('PeepSoGroupUser', false)) {
        final class PeepSoGroupUser
        {
            public function __construct(private int $groupId, private int $userId)
            {
            }

            public function member_leave(): bool
            {
                $wpdb = $GLOBALS['wpdb'];

                return $wpdb->query($wpdb->prepare(
                    'DELETE FROM `' . $wpdb->prefix . 'peepso_group_members` WHERE gm_group_id = %d AND gm_user_id = %d',
                    $this->groupId,
                    $this->userId
                )) !== false;
            }
        }
    }
}

namespace BCC\Trust\Tests\Integration {

    use BCC\Core\Log\Logger;
    use BCC\Trust\Onchain\Contracts\CountsHoldingsWithCompleteness;
    use BCC\Trust\Onchain\Contracts\FetcherInterface;
    use BCC\Trust\Onchain\Factories\FetcherFactory;
    use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
    use BCC\Trust\Onchain\Repositories\ChainCheckpointRepository;
    use BCC\Trust\Onchain\Repositories\ChainRepository;
    use BCC\Trust\Onchain\Repositories\CollectionRepository;
    use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
    use BCC\Trust\Onchain\Repositories\NftHoldingsRepository;
    use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository;
    use BCC\Trust\Onchain\Repositories\WalletRepository;
    use BCC\Trust\Onchain\Services\HoldingsService;
    use BCC\Trust\Onchain\Services\MissingWalletStop;
    use BCC\Trust\Onchain\Services\NftGroupRevokeService;
    use BCC\Core\Crypto\Bech32;
    use BCC\Trust\Onchain\ValueObjects\EligibilityVerdict;
    use BCC\Trust\Onchain\ValueObjects\HoldingsCount;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    /**
     * Scripted provider. Everything else in this suite is real: the
     * repositories and their SQL, the member table and bcc-core's paging
     * query and writer, the gate identity resolver, the audit log, and the
     * sweep's cursor option.
     */
    final class RevocationScriptedFetcher implements FetcherInterface, CountsHoldingsWithCompleteness
    {
        /** @var array<string, int|null> wallet address → exact count, or null = could not answer */
        public static array $answers = [];

        /** @var list<string> wallet addresses asked about, in order */
        public static array $asked = [];

        public static int $maxRequestsPerRead = 1;

        /** Fake seconds; advanced by $secondsPerRead on every read. */
        public static float $clock = 0.0;

        public static float $secondsPerRead = 0.0;

        public function __construct(private object $chain)
        {
        }

        public static function reset(): void
        {
            self::$answers            = [];
            self::$asked              = [];
            self::$maxRequestsPerRead = 1;
            self::$clock              = 0.0;
            self::$secondsPerRead     = 0.0;
        }

        public function count_holdings_evidence(string $wallet, string $contract): ?HoldingsCount
        {
            self::$asked[] = $wallet;
            self::$clock  += self::$secondsPerRead;
            $n = self::$answers[$wallet] ?? null;

            return $n === null ? null : HoldingsCount::exact($n);
        }

        public function max_requests_per_evidence_read(): int
        {
            return self::$maxRequestsPerRead;
        }

        public function count_holdings(string $wallet, string $contract): ?int
        {
            return $this->count_holdings_evidence($wallet, $contract)?->count;
        }

        public function supports_feature(string $feature): bool
        {
            return in_array($feature, ['holdings_count', 'holdings_list'], true);
        }

        public function list_holdings(string $wallet, ?string $cursor = null): array
        {
            return ['items' => [], 'truncated' => false, 'cursor' => null, 'complete' => false, 'served_from_cache' => false];
        }

        public function fetch_validator(string $address): array { return []; }
        public function fetch_all_validators(?\BCC\Trust\Onchain\Support\ProviderOutcomeReceipt $outcome = null): array { return []; }
        public function enrich_validator(string $address, ?object $existingRow = null): array { return []; }
        public function fetch_delegations(string $delegatorAddress): array { return []; }
        public function fetch_collections(string $walletAddress, int $chainId = 0): array { return []; }
        public function fetch_top_collections(int $limit = 100): array { return []; }
        public function get_chain(): object { return $this->chain; }
        public function last_fetch_error(): ?string { return null; }
    }

    /**
     * PR 7.14 against real MySQL: a failed read is never a zero, and one
     * sweep visits every member exactly once while it removes them.
     *
     * The unit suite proves the decisions with doubles that SAY they failed.
     * This suite makes the database actually fail (`failQueriesMatching`) and
     * pages through a real `wp_peepso_group_members` with bcc-core's real
     * `listGroupMembers()` (ORDER BY role_rank, gm_joined DESC, gm_id DESC
     * LIMIT/OFFSET) while bcc-core's real `PeepSoGroupWriter::leave()` deletes
     * rows underneath it — the exact shape that made the old `$offset +=
     * count($members)` skip one member per removal.
     *
     * In the `mariadb` group: production runs MariaDB with READ-COMMITTED, and
     * paging a table while deleting from it is exactly the engine-shaped
     * behaviour that group exists to check.
     */
    #[Group('mariadb')]
    final class NftRevocationFailSafeIntegrationTest extends TestCase
    {
        private const GROUP      = 71400;
        private const OWNER      = 90000;
        private const FIRST_USER = 10000;
        private const COLLECTION = 71401;
        private const CONTRACT   = 'cosmos12gsv9tmjhhg86wg9fnd9cnju28jx3fxva9cn8dh9meketkfxxajqmg3exz';

        private const EVM_COLLECTION = 71402;
        private const EVM_CONTRACT   = '0x2222222222222222222222222222222222222222';
        private const EVM_WALLET     = '0x1111111111111111111111111111111111111111';

        /** @var array<string, string>|null */
        private static ?array $originalDrivers = null;

        protected function setUp(): void
        {
            parent::setUp();
            Logger::reset();
            RevocationScriptedFetcher::reset();
            $GLOBALS['__bcc_test_transients'] = [];
            unset($GLOBALS['__bcc_test_options']['bcc_gated_group_revoke_cursor'], $GLOBALS['__bcc_test_options']['bcc_trust_missing_wallet_stop_holders']);

            $wpdb = $GLOBALS['wpdb'];
            $wpdb->clearFaultInjection();

            // Owned by this suite: dropped and recreated so the column set is
            // exactly what bcc-core's paging query reads, whatever shape an
            // earlier suite left behind.
            $wpdb->query('DROP TABLE IF EXISTS `' . $this->members() . '`');
            $created = $wpdb->query(
                'CREATE TABLE `' . $this->members() . '` (
                    gm_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    gm_user_id BIGINT UNSIGNED NOT NULL,
                    gm_group_id BIGINT UNSIGNED NOT NULL,
                    gm_user_status VARCHAR(32) NOT NULL,
                    gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (gm_id),
                    KEY gm_user_id (gm_user_id),
                    KEY gm_group_id (gm_group_id)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );
            self::assertNotFalse($created, 'members table: ' . $wpdb->last_error);

            $this->truncateFixtures();

            // Route the cosmos driver to the scripted provider; restored in tearDown.
            $drivers = new \ReflectionProperty(FetcherFactory::class, 'drivers');
            $drivers->setAccessible(true);
            /** @var array<string, string> $current */
            $current = $drivers->getValue();
            self::$originalDrivers ??= $current;
            $drivers->setValue(null, array_merge($current, ['cosmos' => RevocationScriptedFetcher::class]));
        }

        protected function tearDown(): void
        {
            $wpdb = $GLOBALS['wpdb'];
            $wpdb->clearFaultInjection();
            $this->truncateFixtures();
            $wpdb->query('DROP TABLE IF EXISTS `' . $this->members() . '`');

            if (self::$originalDrivers !== null) {
                $drivers = new \ReflectionProperty(FetcherFactory::class, 'drivers');
                $drivers->setAccessible(true);
                $drivers->setValue(null, self::$originalDrivers);
            }
            parent::tearDown();
        }

        // ── fixtures ────────────────────────────────────────────────────

        /**
         * The production sweep with its real SURFACE_REVOKE budget, but a
         * FROZEN clock (F-338).
         *
         * The budget's other arm is 20 s of WALL CLOCK. Under PHPUnit on a
         * loaded machine a tick could stop on that deadline anywhere, so the
         * paging tests here (which are about the request budget, the cap and
         * the cursor) failed about one run in two. Freezing the clock leaves
         * the request budget, the per-tick cap and the cursor as the only
         * things that stop a tick, so every tick is reproducible. The
         * deadline itself is pinned separately, on a scripted clock, by the
         * two "runs out of time" tests below.
         */
        private static function service(): NftGroupRevokeService
        {
            return new NftGroupRevokeService(
                static fn (): \BCC\Trust\Onchain\Support\ProviderRequestBudget => HoldingsService::verificationBudget(
                    HoldingsService::SURFACE_REVOKE,
                    static fn (): float => 0.0
                )
            );
        }

        private function members(): string
        {
            return $GLOBALS['wpdb']->prefix . 'peepso_group_members';
        }

        private function truncateFixtures(): void
        {
            $wpdb = $GLOBALS['wpdb'];
            foreach ([
                WalletRepository::table(),
                CollectionRepository::table(),
                NftHoldingsRepository::table(),
                ChainCheckpointRepository::table(),
                $wpdb->postmeta,
                $wpdb->posts,
                $wpdb->prefix . 'bcc_trust_activity',
            ] as $table) {
                $wpdb->query('DELETE FROM `' . $table . '`');
            }
        }

        private function chainId(string $slug): int
        {
            $id = ChainRepository::resolveIdAnyState($slug);
            self::assertIsInt($id, "fixture chain '{$slug}' must exist");

            return $id;
        }

        private static function cosmosAddress(int $i): string
        {
            return Bech32::encode('cosmos', (string) hex2bin(str_pad(dechex($i), 40, '0', STR_PAD_LEFT)));
        }

        private function insertCollection(int $id, int $chainId, string $contract, ?string $tokenStandard = null): void
        {
            $wpdb = $GLOBALS['wpdb'];
            $ok = $wpdb->query($wpdb->prepare(
                'INSERT INTO `' . CollectionRepository::table() . '`
                    (id, chain_id, contract_address, canonical_identifier, token_standard, is_verified, source, fetched_at, expires_at)
                 VALUES (%d, %d, %s, %s, ' . ($tokenStandard === null ? 'NULL' : '%s') . ", 1, 'toplist', NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY))",
                ...($tokenStandard === null
                    ? [$id, $chainId, $contract, strtolower($contract)]
                    : [$id, $chainId, $contract, strtolower($contract), $tokenStandard])
            ));
            self::assertNotFalse($ok, 'collection fixture: ' . $wpdb->last_error);
        }

        private function insertCosmosGate(): void
        {
            $wpdb    = $GLOBALS['wpdb'];
            $chainId = $this->chainId('cosmos');
            $this->insertCollection(self::COLLECTION, $chainId, self::CONTRACT);

            $wpdb->query($wpdb->prepare(
                "INSERT INTO `{$wpdb->posts}` (ID, post_title, post_name, post_type, post_status) VALUES (%d, 'Holders', 'holders', 'peepso-group', 'publish')",
                self::GROUP
            ));
            foreach ([
                GatedGroupRepository::META_KIND       => GatedGroupRepository::KIND_HOLDERS,
                GatedGroupRepository::META_CHAIN_ID   => (string) $chainId,
                GatedGroupRepository::META_CONTRACT   => self::CONTRACT,
                GatedGroupRepository::META_MIN_BAL    => '1',
                GatedGroupRepository::META_COLLECTION => (string) self::COLLECTION,
            ] as $key => $value) {
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO `{$wpdb->postmeta}` (post_id, meta_key, meta_value) VALUES (%d, %s, %s)",
                    self::GROUP,
                    $key,
                    $value
                ));
            }
        }

        private function insertWallet(int $userId, int $chainId, string $address): int
        {
            $wpdb = $GLOBALS['wpdb'];
            $ok = $wpdb->query($wpdb->prepare(
                'INSERT INTO `' . WalletRepository::table() . "` (user_id, post_id, wallet_address, chain_id, verified_at) VALUES (%d, 0, %s, %d, NOW())",
                $userId,
                $address,
                $chainId
            ));
            self::assertNotFalse($ok, 'wallet fixture: ' . $wpdb->last_error);

            return (int) $wpdb->insert_id;
        }

        private function insertMember(int $userId, string $status, int $secondsAgo): void
        {
            $wpdb = $GLOBALS['wpdb'];
            // A FIXED anchor, not NOW(): NOW() can tick between two inserts and
            // give neighbours the same gm_joined, which reorders them.
            $wpdb->query($wpdb->prepare(
                'INSERT INTO `' . $this->members() . "` (gm_user_id, gm_group_id, gm_user_status, gm_joined)
                 VALUES (%d, %d, %s, DATE_SUB('2026-09-01 00:00:00', INTERVAL %d SECOND))",
                $userId,
                self::GROUP,
                $status,
                $secondsAgo
            ));
        }

        /**
         * A gated group with an owner and $n members, each with one linked
         * Cosmos wallet whose scripted answer is a complete zero. Member $i
         * joined $i seconds after the previous one, so the paging order is
         * member 0, 1, 2, … (gm_joined DESC).
         *
         * @return list<string> member wallet addresses, in paging order
         */
        private function seedGroup(int $n): array
        {
            $this->insertCosmosGate();
            $chainId = $this->chainId('cosmos');

            $this->insertMember(self::OWNER, 'member_owner', 100000);
            $addresses = [];
            for ($i = 0; $i < $n; $i++) {
                $userId  = self::FIRST_USER + $i;
                $address = self::cosmosAddress($userId);
                $this->insertWallet($userId, $chainId, $address);
                // Newest first: member 0 has the most recent gm_joined.
                $this->insertMember($userId, 'member', $i + 1);
                RevocationScriptedFetcher::$answers[$address] = 0;
                $addresses[] = $address;
            }

            return $addresses;
        }

        /** @return list<int> user ids still in the group, owner excluded */
        private function remainingMembers(): array
        {
            $wpdb = $GLOBALS['wpdb'];
            $ids = $wpdb->get_col($wpdb->prepare(
                'SELECT gm_user_id FROM `' . $this->members() . "` WHERE gm_group_id = %d AND gm_user_status <> 'member_owner' ORDER BY gm_user_id",
                self::GROUP
            ));

            return array_map('intval', $ids);
        }

        private function revokeAuditRows(): int
        {
            $wpdb = $GLOBALS['wpdb'];

            return (int) $wpdb->get_var(
                'SELECT COUNT(*) FROM `' . $wpdb->prefix . "bcc_trust_activity` WHERE action = 'holder_group_revoked'"
            );
        }

        private static function tableRegex(string $table): string
        {
            return '/' . preg_quote($table, '/') . '/';
        }

        // ════════════════════════════════════════════════════════════════
        // A failed read is never a zero
        // ════════════════════════════════════════════════════════════════

        public function testAFailedWalletQueryRemovesNobodyAndTheNextHealthyTickDoes(): void
        {
            $this->seedGroup(1);
            $GLOBALS['wpdb']->failQueriesMatching = self::tableRegex(WalletRepository::table());

            $stats = self::service()->sweep();

            self::assertSame([self::FIRST_USER], $this->remainingMembers(), 'a failed wallet read removed a member');
            self::assertSame(0, $stats['revoked']);
            self::assertSame(['repository_read_failed' => 1], $stats['skipped_reasons']);
            self::assertSame([], RevocationScriptedFetcher::$asked, 'nothing to ask a provider about');
            self::assertSame(0, $this->revokeAuditRows());

            // Anti-vacuity: the same member, the same complete zero, a healthy database.
            $GLOBALS['wpdb']->clearFaultInjection();
            $stats = self::service()->sweep();

            self::assertSame([], $this->remainingMembers());
            self::assertSame(1, $stats['revoked']);
            self::assertSame(1, $this->revokeAuditRows());
        }

        /**
         * No verified wallet on the community's chain is proof by itself, also
         * while its collection cannot be resolved: on the real gate resolver,
         * member list and wallet table.
         */
        public function testMembersWithoutAWalletGoWhileTheCollectionCannotBeResolved(): void
        {
            $this->seedGroup(4);
            $wpdb  = $GLOBALS['wpdb'];
            $links = WalletRepository::table();
            $chain = $this->chainId('cosmos');
            $this->unresolve();

            // 0: no wallet left. 1: one that was never verified. 2: a verified
            // one on another chain. 3: keeps theirs.
            $wpdb->query("DELETE FROM `{$links}` WHERE user_id = " . self::FIRST_USER);
            $wpdb->query("UPDATE `{$links}` SET verified_at = NULL WHERE user_id = " . (self::FIRST_USER + 1));
            $wpdb->query($wpdb->prepare("UPDATE `{$links}` SET chain_id = %d WHERE user_id = %d", $this->chainId('ethereum'), self::FIRST_USER + 2));

            $all = [self::FIRST_USER, self::FIRST_USER + 1, self::FIRST_USER + 2, self::FIRST_USER + 3];
            self::assertSame([self::FIRST_USER + 3], WalletRepository::whichHaveVerifiedOnChainOrThrow($all, $chain));
            self::assertSame([], WalletRepository::whichHaveVerifiedOnChainOrThrow([], $chain));

            // A read that did not run removes nobody.
            $wpdb->failQueriesMatching = self::tableRegex($links);
            self::assertSame(0, self::service()->sweep()['revoked']);
            self::assertSame($all, $this->remainingMembers());
            $wpdb->clearFaultInjection();

            // Nor does a collection that turns out to be on another chain.
            $collections = CollectionRepository::table();
            $wpdb->query($wpdb->prepare("UPDATE `{$collections}` SET chain_id = %d WHERE id = %d", $this->chainId('ethereum'), self::COLLECTION));
            self::assertSame(0, self::service()->sweep()['revoked']);
            $wpdb->query($wpdb->prepare("UPDATE `{$collections}` SET chain_id = %d WHERE id = %d", $chain, self::COLLECTION));

            $stats = self::service()->sweep();
            self::assertSame(3, $stats['revoked']);
            self::assertSame([self::FIRST_USER + 3], $this->remainingMembers());
            self::assertSame(3, $this->revokeAuditRows());
            self::assertSame([], RevocationScriptedFetcher::$asked);

            // The collection row gone altogether: the gate's own chain stands.
            $wpdb->query("DELETE FROM `{$collections}` WHERE id = " . self::COLLECTION);
            $wpdb->query("DELETE FROM `{$links}` WHERE user_id = " . (self::FIRST_USER + 3));
            self::assertSame(1, self::service()->sweep()['revoked']);
            self::assertSame([], $this->remainingMembers());
        }

        /** The collection row stays, without the identifier a gate needs. */
        private function unresolve(): void
        {
            $wpdb = $GLOBALS['wpdb'];
            $ok   = $wpdb->query('UPDATE `' . CollectionRepository::table() . '` SET canonical_identifier = NULL WHERE id = ' . self::COLLECTION);
            self::assertSame(1, $ok, $wpdb->last_error);
        }

        /**
         * Before many go at once for "no wallet", the whole community is
         * counted. That count must ask what the checks ask, or it lets
         * through, or holds back, the wrong people.
         */
        public function testTheCountAsksWhatTheChecksAsk(): void
        {
            $this->insertCosmosGate();
            $cosmos = $this->chainId('cosmos');
            $chain  = ChainRepository::findByIdAnyStateStrict($cosmos);
            self::assertNotNull($chain);
            $foreign = static fn (int $i, string $prefix = 'osmo'): string => Bech32::encode($prefix, (string) hex2bin(str_pad(dechex($i), 40, '0', STR_PAD_LEFT)));
            $at      = 0;
            $wallet  = [
                'none'                              => static fn (int $u) => null,
                'verified, own form'                => fn (int $u) => $this->insertWallet($u, $cosmos, self::cosmosAddress($u)),
                'never verified'                    => function (int $u) use ($cosmos): void {
                    $id = $this->insertWallet($u, $cosmos, self::cosmosAddress($u));
                    $GLOBALS['wpdb']->query('UPDATE `' . WalletRepository::table() . '` SET verified_at = NULL WHERE id = ' . $id);
                },
                'on another chain'                  => fn (int $u) => $this->insertWallet($u, $this->chainId('ethereum'), self::EVM_WALLET),
                "in another chain's form"           => fn (int $u) => $this->insertWallet($u, $cosmos, $foreign($u)),
                'the prefix of a longer name'       => fn (int $u) => $this->insertWallet($u, $cosmos, $foreign($u, 'cosmosvaloper')),
                'the right prefix in capitals'      => fn (int $u) => $this->insertWallet($u, $cosmos, strtoupper(self::cosmosAddress($u))),
                'one of each form'                  => function (int $u) use ($cosmos, $foreign): void {
                    $this->insertWallet($u, $cosmos, $foreign($u));
                    $this->insertWallet($u, $cosmos, self::cosmosAddress($u));
                },
            ];
            $without = [];
            foreach ($wallet as $why => $arrange) {
                $user = self::FIRST_USER + $at;
                $this->insertMember($user, ['member', 'member_moderator', 'member_manager', 'member_readonly'][$at % 4], ++$at);
                $arrange($user);
                if (HoldingsService::eligibilityVerdict($user, 'cosmos', self::CONTRACT, 1)->noWallet) {
                    $without[$why] = $user;
                }
            }
            self::assertSame(
                ['none', 'never verified', 'on another chain', "in another chain's form", 'the prefix of a longer name', 'the right prefix in capitals'],
                array_keys($without),
                'precondition: what the holder check calls "no wallet"'
            );

            // Nobody here can be removed by a check.
            foreach (['member_owner', 'pending_user', 'pending_admin', 'banned', 'block_invites'] as $i => $status) {
                $this->insertMember(self::OWNER + $i, $status, 500 + $i);
            }
            // A second row for the same member, and somebody else's community.
            $this->insertMember(self::FIRST_USER, 'member', 600);
            $GLOBALS['wpdb']->query('INSERT INTO `' . $this->members() . "` (gm_user_id, gm_group_id, gm_user_status) VALUES (95000, 1, 'member')");

            self::assertSame(array_values($without), WalletRepository::removableMembersWithoutWalletOrThrow(self::GROUP, $cosmos, $chain));
            self::assertSame(count($wallet), WalletRepository::countRemovableMembersOrThrow(self::GROUP));

            // With no prefix to go by, no address may be called another chain's.
            unset($without["in another chain's form"], $without['the prefix of a longer name'], $without['the right prefix in capitals']);
            $noPrefix                = clone $chain;
            $noPrefix->bech32_prefix = '';
            foreach ([null, $noPrefix] as $unknown) {
                self::assertSame(array_values($without), WalletRepository::removableMembersWithoutWalletOrThrow(self::GROUP, $cosmos, $unknown));
            }

            $GLOBALS['wpdb']->failQueriesMatching = self::tableRegex($this->members());
            foreach ([
                static fn () => WalletRepository::removableMembersWithoutWalletOrThrow(self::GROUP, $cosmos, $chain),
                static fn () => WalletRepository::countRemovableMembersOrThrow(self::GROUP),
            ] as $read) {
                try {
                    $read();
                    self::fail('a read that did not run must not look like an answer');
                } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
                }
            }
        }

        /**
         * The same count over every community at once. A community the checks
         * leave alone must not be in it: nobody ever goes from there, so it
         * would hold back all the others for good.
         */
        public function testTheWideCountHasExactlyTheCommunitiesTheChecksActOn(): void
        {
            $cosmos   = $this->chainId('cosmos');
            $ethereum = $this->chainId('ethereum');
            $off      = $this->chainId('osmosis');
            $this->insertCollection(self::COLLECTION, $cosmos, self::CONTRACT);
            $wpdb = $GLOBALS['wpdb'];
            $wpdb->query('UPDATE `' . ChainRepository::table() . "` SET is_active = 0 WHERE id = {$off}");
            try {
                $holders = static fn (int $chain, array $more = []): array => $more + [
                    GatedGroupRepository::META_KIND => GatedGroupRepository::KIND_HOLDERS,
                    GatedGroupRepository::META_CHAIN_ID => $chain,
                    GatedGroupRepository::META_CONTRACT => 'x',
                ];
                $delegators = static fn (int $chain, array $more = []): array => $more + [
                    ValidatorGroupRepository::META_KIND => ValidatorGroupRepository::KIND_DELEGATORS,
                    ValidatorGroupRepository::META_CHAIN_ID => $chain,
                    ValidatorGroupRepository::META_VALIDATOR_ID => 7,
                    ValidatorGroupRepository::META_OPERATOR => 'cosmosvaloper1x',
                ];
                $this->insertCommunity(1, $holders($cosmos));
                $this->insertCommunity(2, $holders($ethereum));
                $this->insertCommunity(3, $holders($off)); // both checks also remove on a switched-off chain
                $this->insertCommunity(4, $holders($cosmos, [GatedGroupRepository::META_COLLECTION => self::COLLECTION]));
                $this->insertCommunity(5, $holders($cosmos, [GatedGroupRepository::META_COLLECTION => 999999])); // that row is gone
                $this->insertCommunity(6, $holders($ethereum, [GatedGroupRepository::META_COLLECTION => self::COLLECTION])); // two chains
                $this->insertCommunity(7, $holders($cosmos), 'draft');
                $this->insertCommunity(8, $holders($cosmos, [GatedGroupRepository::META_CONTRACT => '']));
                $this->insertCommunity(9, $holders(999999));
                $this->insertCommunity(11, $delegators($cosmos));
                $this->insertCommunity(12, $delegators($off));
                $this->insertCommunity(13, $delegators($ethereum)); // no delegations can be read
                $this->insertCommunity(14, $delegators($cosmos), 'trash');
                $this->insertCommunity(15, $delegators($cosmos, [ValidatorGroupRepository::META_VALIDATOR_ID => 0]));
                $this->insertCommunity(16, $delegators($cosmos, [ValidatorGroupRepository::META_OPERATOR => '']));

                // In every community: its own two members (the second is staff), one
                // who is in all of them, one with a wallet everywhere, and the owner.
                $both = 95000;
                $safe = 95001;
                foreach ([$cosmos => self::cosmosAddress(1), $ethereum => self::EVM_WALLET, $off => Bech32::encode('osmo', str_repeat('a', 20))] as $chain => $address) {
                    $this->insertWallet($safe, $chain, $address);
                }
                $this->insertWallet($both, $cosmos, Bech32::encode('osmo', str_repeat('b', 20))); // another chain's form
                for ($group = 1; $group <= 16; $group++) {
                    foreach ([1000 + $group => 'member', 2000 + $group => 'member_manager', $both => 'member', $safe => 'member', self::OWNER => 'member_owner', 3000 + $group => 'banned'] as $user => $status) {
                        $wpdb->query('INSERT INTO `' . $this->members() . "` (gm_user_id, gm_group_id, gm_user_status) VALUES ({$user}, {$group}, '{$status}')");
                    }
                }

                $expect = [MissingWalletStop::HOLDERS => [1 => $cosmos, 2 => $ethereum, 3 => $off, 4 => $cosmos, 5 => $cosmos], MissingWalletStop::DELEGATORS => [11 => $cosmos, 12 => $off]];
                foreach ($expect as $check => $communities) {
                    $rows   = [];
                    $people = [];
                    foreach ($communities as $group => $chain) {
                        foreach ([1000 + $group, 2000 + $group, $both] as $user) {
                            $rows[] = [$chain, $group, $user];
                        }
                        $people[$chain] = ($people[$chain] ?? 2) + 2;

                        // One by one they give the same answer.
                        self::assertSame([1000 + $group, 2000 + $group, $both], MissingWalletStop::withoutWalletOrThrow($group, $chain));
                    }
                    $counts = WalletRepository::countRemovablePeopleByChainOrThrow($check);
                    $found  = array_map('array_values', MissingWalletStop::withoutWalletEverywhereOrThrow($check, array_keys($counts['chains'])));

                    self::assertEqualsCanonicalizing($rows, $found, $check);
                    ksort($people);
                    ksort($counts['chains']);
                    self::assertSame(['all' => 2 + 2 * count($communities), 'chains' => $people], $counts, $check);
                }
                self::assertCount(12, MissingWalletStop::withoutWalletEverywhereOrThrow(MissingWalletStop::HOLDERS, [$cosmos, $off]), 'only the chains asked about');

                $wpdb->failQueriesMatching = self::tableRegex($this->members());
                foreach ([
                    static fn () => MissingWalletStop::withoutWalletEverywhereOrThrow(MissingWalletStop::HOLDERS, [$cosmos]),
                    static fn () => WalletRepository::countRemovablePeopleByChainOrThrow(MissingWalletStop::HOLDERS),
                ] as $read) {
                    try {
                        $read();
                        self::fail('a read that did not run must not look like an answer');
                    } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
                    }
                }
            } finally {
                $wpdb->clearFaultInjection();
                $wpdb->query('UPDATE `' . ChainRepository::table() . "` SET is_active = 1 WHERE id = {$off}");
            }
        }

        /** @param array<string, int|string> $meta */
        private function insertCommunity(int $id, array $meta, string $status = 'publish'): void
        {
            $wpdb = $GLOBALS['wpdb'];
            $wpdb->query($wpdb->prepare(
                "INSERT INTO `{$wpdb->posts}` (ID, post_title, post_name, post_type, post_status) VALUES (%d, 'c', 'c', 'peepso-group', %s)",
                $id,
                $status
            ));
            foreach ($meta as $key => $value) {
                $wpdb->query($wpdb->prepare("INSERT INTO `{$wpdb->postmeta}` (post_id, meta_key, meta_value) VALUES (%d, %s, %s)", $id, $key, (string) $value));
            }
        }

        /** No community here is over a limit of its own. */
        public function testManySmallCommunitiesDoNotEmptyWhenTheWalletTableBreaks(): void
        {
            $cosmos = $this->chainId('cosmos');
            for ($group = 1; $group <= 5; $group++) {
                $this->insertCommunity($group, [
                    GatedGroupRepository::META_KIND => GatedGroupRepository::KIND_HOLDERS,
                    GatedGroupRepository::META_CHAIN_ID => $cosmos,
                    GatedGroupRepository::META_CONTRACT => 'x',
                ]);
                for ($i = 0; $i < 4; $i++) {
                    $GLOBALS['wpdb']->query('INSERT INTO `' . $this->members() . '` (gm_user_id, gm_group_id, gm_user_status) VALUES (' . (1000 + 4 * $group + $i) . ", {$group}, 'member')");
                }
            }

            $stats = self::service()->sweep();

            self::assertSame([0, 20], [$stats['revoked'], $stats['held_no_wallet']]);
            self::assertSame(['everything', 'chain'], array_column(MissingWalletStop::stopped(), 'stopped'));
        }

        public function testAWalletTableThatLostItsRowsEmptiesNoCommunity(): void
        {
            $this->seedGroup(20);
            $wpdb  = $GLOBALS['wpdb'];
            $links = WalletRepository::table();
            $wpdb->query("CREATE TEMPORARY TABLE wsu_saved AS SELECT * FROM `{$links}`");
            $wpdb->query("DELETE FROM `{$links}`");

            $stats = self::service()->sweep();

            self::assertSame(0, $stats['revoked']);
            self::assertSame(20, $stats['held_no_wallet']);
            self::assertCount(20, $this->remainingMembers());
            self::assertSame(0, $this->revokeAuditRows());
            self::assertSame(
                [['everything', null, 20, 20], ['chain', null, 20, 20], ['community', self::GROUP, 20, 20]],
                array_map(static fn (array $e): array => [$e['stopped'], $e['group_id'], $e['members'], $e['without_wallet']], MissingWalletStop::stopped())
            );

            // The rows are back: it leaves the list, and the check goes on as before.
            $wpdb->query("INSERT INTO `{$links}` SELECT * FROM wsu_saved");
            $wpdb->query('DROP TEMPORARY TABLE wsu_saved');
            self::assertSame(20, self::service()->sweep()['revoked'], 'complete zeros, asked and answered');
            self::assertSame([], MissingWalletStop::stopped());
        }

        public function testAFailedTokenStandardQueryIsUnknown(): void
        {
            $this->seedGroup(1);
            $GLOBALS['wpdb']->failQueriesMatching = '/SELECT token_standard/';

            $verdict = HoldingsService::eligibilityVerdict(self::FIRST_USER, 'cosmos', self::CONTRACT, 1);

            self::assertTrue($verdict->isUnknown());
            self::assertSame(EligibilityVerdict::REASON_READ_FAILED, $verdict->reason);
            self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault was really injected');
        }

        public function testAFailedTransferIndexQueryIsUnknownAndAFreshPositiveCounts(): void
        {
            $wpdb    = $GLOBALS['wpdb'];
            $chainId = $this->chainId('ethereum');
            $this->insertCollection(self::EVM_COLLECTION, $chainId, self::EVM_CONTRACT, 'ERC-1155');
            $link = $this->insertWallet(self::FIRST_USER, $chainId, self::EVM_WALLET);
            $wpdb->query($wpdb->prepare(
                'INSERT INTO `' . NftHoldingsRepository::table() . "` (wallet_link_id, chain_id, contract_address, token_id, token_standard, balance, metadata_status, last_seen_block, confirmed_at)
                 VALUES (%d, %d, %s, '7', 'ERC-1155', 2, 1, 100, NOW())",
                $link,
                $chainId,
                self::EVM_CONTRACT
            ));
            $wpdb->query($wpdb->prepare(
                'INSERT INTO `' . ChainCheckpointRepository::table() . "` (chain_id, state, last_run_at) VALUES (%d, 'healthy', UTC_TIMESTAMP())",
                $chainId
            ));

            $wpdb->failQueriesMatching = self::tableRegex(NftHoldingsRepository::table());
            $failed = HoldingsService::eligibilityVerdict(self::FIRST_USER, 'ethereum', self::EVM_CONTRACT, 1);
            self::assertSame(EligibilityVerdict::REASON_READ_FAILED, $failed->reason);

            $wpdb->clearFaultInjection();
            self::assertTrue(
                HoldingsService::eligibilityVerdict(self::FIRST_USER, 'ethereum', self::EVM_CONTRACT, 1)->isEligible(),
                'a healthy index row under a checkpoint that ran just now is proof'
            );

            $wpdb->query($wpdb->prepare(
                'UPDATE `' . ChainCheckpointRepository::table() . '` SET last_run_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE chain_id = %d',
                $chainId
            ));
            self::assertSame(
                EligibilityVerdict::REASON_EVIDENCE_STALE,
                HoldingsService::eligibilityVerdict(self::FIRST_USER, 'ethereum', self::EVM_CONTRACT, 1)->reason
            );
        }

        public function testAFailedVerifiedCollectionQueryIsAnIncompleteWalk(): void
        {
            $chain = ChainRepository::getById($this->chainId('cosmos'));
            self::assertNotNull($chain);
            $fetcher = new CosmosFetcher((object) array_merge((array) $chain, ['rest_url' => 'http://127.0.0.1:1']));

            self::assertTrue($fetcher->list_holdings(self::cosmosAddress(1))['complete'], 'control: no verified collections is a real empty');

            $GLOBALS['wpdb']->failQueriesMatching = self::tableRegex(CollectionRepository::table());
            $walk = $fetcher->list_holdings(self::cosmosAddress(1));

            self::assertSame([], $walk['items']);
            self::assertFalse($walk['complete'], 'a failed query is not "no verified collections"');
        }

        // ════════════════════════════════════════════════════════════════
        // Pagination: every member exactly once
        // ════════════════════════════════════════════════════════════════

        public function testEveryMemberIsEvaluatedAndRemovedExactlyOnceAcrossPagesAndTicks(): void
        {
            // 250 complete zeros. Default tick cap 200, page size 100. The
            // clock is frozen (self::service(), F-338), so this is exact: tick
            // 1 runs to the 200 cap, tick 2 takes the remaining 50.
            $addresses = $this->seedGroup(250);

            $ticks = $this->sweepUntilEmpty();

            self::assertSame([200, 50], array_column($ticks, 'checked'), 'tick 1 runs to the cap, tick 2 takes the rest');
            self::assertSame($addresses, RevocationScriptedFetcher::$asked, 'every member asked about exactly once, in order, across however many ticks it took');
            self::assertSame(250, array_sum(array_column($ticks, 'revoked')));
            self::assertSame([], $this->remainingMembers());
            self::assertSame(250, $this->revokeAuditRows());

            $owner = (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . $this->members() . "` WHERE gm_user_status = 'member_owner'");
            self::assertSame(1, $owner, 'the owner is never removed');
        }

        public function testKeptMembersBetweenRemovalsAreNeitherSkippedNorRevisited(): void
        {
            // Repeating pattern across pages: complete zero (removed), provider
            // could not answer (kept), proven holder (kept).
            $addresses = $this->seedGroup(230);
            $kept      = [];
            foreach ($addresses as $i => $address) {
                if ($i % 3 === 1) {
                    RevocationScriptedFetcher::$answers[$address] = null;
                    $kept[] = self::FIRST_USER + $i;
                } elseif ($i % 3 === 2) {
                    RevocationScriptedFetcher::$answers[$address] = 1;
                    $kept[] = self::FIRST_USER + $i;
                }
            }

            // Clock frozen (self::service(), F-338): 230 members against the
            // 200 cap is exactly two ticks.
            $ticks = $this->sweepUntilCovered(count($addresses));

            self::assertSame([200, 30], array_column($ticks, 'checked'));

            self::assertSame(230, array_sum(array_column($ticks, 'checked')));
            self::assertSame(77, array_sum(array_column($ticks, 'revoked')));
            self::assertSame(77, array_sum(array_column($ticks, 'skipped_unknown')));
            self::assertSame($addresses, RevocationScriptedFetcher::$asked, 'each member asked about exactly once, in order');
            self::assertSame($kept, $this->remainingMembers(), 'exactly the unverifiable members and the holders were kept');
        }

        public function testSuccessiveTicksReachEveryMemberBeforeRevisitingAny(): void
        {
            // 160 members at 4 units = 640 units against 300 per tick: 75
            // checks per tick, three ticks to cover the group. Every fourth
            // member is a complete zero (removed underneath the paging), the
            // rest are proven holders (kept).
            RevocationScriptedFetcher::$maxRequestsPerRead = 4;
            $addresses = $this->seedGroup(160);
            foreach ($addresses as $i => $address) {
                RevocationScriptedFetcher::$answers[$address] = $i % 4 === 0 ? 0 : 1;
            }

            $perTick = [];
            for ($tick = 1; $tick <= 4; $tick++) {
                $before = count(RevocationScriptedFetcher::$asked);
                self::service()->sweep();
                $perTick[] = count(RevocationScriptedFetcher::$asked) - $before;
            }

            // Clock frozen (self::service(), F-338), so this is exact: ticks 1
            // and 2 spend their whole 300 units (75 checks of 4), tick 3 reaches
            // the end of the group after the last 10 members and stops there,
            // and tick 4 wraps to the start with a full budget again.
            self::assertSame([75, 75, 10, 75], $perTick, 'budget-bound ticks, then the end of the rotation, then the wrap');

            $asked       = RevocationScriptedFetcher::$asked;
            $firstRepeat = count($asked);
            $seen        = [];
            foreach ($asked as $i => $address) {
                if (isset($seen[$address])) {
                    $firstRepeat = $i;
                    break;
                }
                $seen[$address] = true;
            }

            self::assertSame($addresses, array_slice($asked, 0, $firstRepeat), 'every member, in order, before anyone was checked twice');
            self::assertCount(120, $this->remainingMembers(), 'the 40 complete zeros were removed, the 120 holders kept');
        }

        public function testTheHolderGroupWalkIsAKeysetWithNoCeiling(): void
        {
            // F-278: listAllGatedGroupIds() stopped at 500 groups, so the
            // sweep never reached the rest. The keyset walk reaches them all,
            // and only published holder groups.
            $wpdb = $GLOBALS['wpdb'];
            $ids  = [];
            for ($i = 0; $i < 520; $i++) {
                $id = 80_000 + $i;
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO `{$wpdb->posts}` (ID, post_title, post_name, post_type, post_status) VALUES (%d, 'h', 'h', 'peepso-group', 'publish')",
                    $id
                ));
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO `{$wpdb->postmeta}` (post_id, meta_key, meta_value) VALUES (%d, %s, %s)",
                    $id,
                    GatedGroupRepository::META_KIND,
                    GatedGroupRepository::KIND_HOLDERS
                ));
                $ids[] = $id;
            }
            // Not holder groups: a draft holder group and a different kind.
            $wpdb->query("INSERT INTO `{$wpdb->posts}` (ID, post_title, post_name, post_type, post_status) VALUES (80600, 'd', 'd', 'peepso-group', 'draft'), (80601, 'v', 'v', 'peepso-group', 'publish')");
            $wpdb->query($wpdb->prepare(
                "INSERT INTO `{$wpdb->postmeta}` (post_id, meta_key, meta_value) VALUES (80600, %s, %s), (80601, %s, 'delegators')",
                GatedGroupRepository::META_KIND,
                GatedGroupRepository::KIND_HOLDERS,
                GatedGroupRepository::META_KIND
            ));

            self::assertSame(array_slice($ids, 0, 500), GatedGroupRepository::listGatedGroupIdsAfter(0, 500));
            self::assertSame(array_slice($ids, 500), GatedGroupRepository::listGatedGroupIdsAfter($ids[499], 500));
            self::assertSame([], GatedGroupRepository::listGatedGroupIdsAfter($ids[519], 500));
            self::assertSame([], GatedGroupRepository::listGatedGroupIdsAfter(0, 0));
        }

        public function testWalletOrderIsDeterministicAmongWalletsLinkedInTheSameSecond(): void
        {
            // A resumed join depends on position N meaning the same wallet next
            // time. 40 wallets share one created_at; the primary has the
            // highest id. Order must be: primary, then ascending id.
            $wpdb    = $GLOBALS['wpdb'];
            $chainId = $this->chainId('cosmos');
            $this->insertCollection(self::COLLECTION, $chainId, self::CONTRACT);

            $ids = [];
            for ($i = 0; $i < 40; $i++) {
                $address = self::cosmosAddress(50_000 + $i);
                $ok = $wpdb->query($wpdb->prepare(
                    'INSERT INTO `' . WalletRepository::table() . "` (user_id, post_id, wallet_address, chain_id, verified_at, is_primary, created_at)
                     VALUES (%d, 0, %s, %d, '2026-09-01 00:00:00', %d, '2026-09-01 00:00:00')",
                    self::FIRST_USER,
                    $address,
                    $chainId,
                    $i === 39 ? 1 : 0
                ));
                self::assertNotFalse($ok, $wpdb->last_error);
                $ids[(int) $wpdb->insert_id] = $address;
                RevocationScriptedFetcher::$answers[$address] = 0;
            }
            ksort($ids);
            $primary  = array_pop($ids);
            $expected = array_merge([$primary], array_values($ids));

            HoldingsService::eligibilityVerdict(
                self::FIRST_USER,
                'cosmos',
                self::CONTRACT,
                1,
                new \BCC\Trust\Onchain\Support\ProviderRequestBudget(40, 30)
            );

            self::assertSame($expected, RevocationScriptedFetcher::$asked);
        }

        public function testATickThatRunsOutOfBudgetResumesOnTheFirstUnevaluatedMember(): void
        {
            // 300 units per tick, 100 per read: three members per tick.
            RevocationScriptedFetcher::$maxRequestsPerRead = 100;
            $addresses = $this->seedGroup(5);

            $first = self::service()->sweep();
            self::assertTrue($first['stopped_on_budget']);
            self::assertSame(3, $first['revoked']);
            self::assertSame(array_slice($addresses, 0, 3), RevocationScriptedFetcher::$asked);

            $second = self::service()->sweep();
            self::assertSame(2, $second['revoked']);
            self::assertSame($addresses, RevocationScriptedFetcher::$asked);
            self::assertSame([], $this->remainingMembers());
        }

        public function testATickThatRunsOutOfTimeResumesOnTheFirstUnevaluatedMember(): void
        {
            // The WALL-CLOCK arm of the budget, pinned without depending on the
            // machine: a fake clock advances 7 s per read against a 20 s
            // deadline, so exactly three reads fit a tick (0→7→14→21) and the
            // fourth member finds the clock spent. Requests are plentiful
            // (300), so the clock and only the clock is what stops each tick.
            RevocationScriptedFetcher::$secondsPerRead = 7.0;
            $addresses = $this->seedGroup(7);
            $service   = new NftGroupRevokeService(
                static fn (): \BCC\Trust\Onchain\Support\ProviderRequestBudget => new \BCC\Trust\Onchain\Support\ProviderRequestBudget(
                    300,
                    20,
                    static fn (): float => RevocationScriptedFetcher::$clock
                )
            );

            $first = $service->sweep();
            self::assertTrue($first['stopped_on_budget'], 'tick 1 stopped on the clock');
            self::assertSame(3, $first['revoked']);
            self::assertSame(array_slice($addresses, 0, 3), RevocationScriptedFetcher::$asked);

            $second = $service->sweep();
            self::assertTrue($second['stopped_on_budget']);
            self::assertSame(3, $second['revoked']);
            self::assertSame(array_slice($addresses, 0, 6), RevocationScriptedFetcher::$asked, 'tick 2 resumed on the first unevaluated member');

            $third = $service->sweep();
            self::assertSame(1, $third['revoked']);
            self::assertSame($addresses, RevocationScriptedFetcher::$asked, 'every member exactly once, in order, across clock-stopped ticks');
            self::assertSame([], $this->remainingMembers());
            self::assertSame(7, $this->revokeAuditRows());
        }

        public function testATickStoppedByTheClockAmongKeptMembersNeitherRepeatsNorSkips(): void
        {
            // The removal-only case above cannot tell a correct resume from one
            // that re-asks: removed rows shift up, so the cursor lands on 0
            // either way. Here every member is a proven holder (kept), so the
            // position really advances and an off-by-one in either direction
            // shows up as a repeated or a missing address.
            RevocationScriptedFetcher::$secondsPerRead = 7.0;
            $addresses = $this->seedGroup(7);
            foreach ($addresses as $address) {
                RevocationScriptedFetcher::$answers[$address] = 1;
            }
            $service = new NftGroupRevokeService(
                static fn (): \BCC\Trust\Onchain\Support\ProviderRequestBudget => new \BCC\Trust\Onchain\Support\ProviderRequestBudget(
                    300,
                    20,
                    static fn (): float => RevocationScriptedFetcher::$clock
                )
            );

            $first = $service->sweep();
            self::assertTrue($first['stopped_on_budget']);
            self::assertSame(array_slice($addresses, 0, 3), RevocationScriptedFetcher::$asked);

            $service->sweep();
            self::assertSame(array_slice($addresses, 0, 6), RevocationScriptedFetcher::$asked, 'tick 2 starts on member 4: no repeat, no skip');

            $service->sweep();
            self::assertSame($addresses, RevocationScriptedFetcher::$asked);
            self::assertCount(7, $this->remainingMembers(), 'holders are kept');
            self::assertSame(0, $this->revokeAuditRows());
        }

        /**
         * Tick until the group has no removable members left, bounded.
         *
         * @return list<array{checked: int, revoked: int, skipped_unknown: int, groups_touched: int, skipped_reasons: array<string, int>, stopped_on_budget: bool}>
         */
        private function sweepUntilEmpty(int $maxTicks = 10): array
        {
            $ticks = [];
            for ($i = 0; $i < $maxTicks; $i++) {
                $ticks[] = self::service()->sweep();
                if ($this->remainingMembers() === []) {
                    return $ticks;
                }
            }
            self::fail('the sweep did not empty the group within ' . $maxTicks . ' ticks');
        }

        /**
         * Tick until every one of $members has been asked about once, bounded.
         *
         * @return list<array{checked: int, revoked: int, skipped_unknown: int, groups_touched: int, skipped_reasons: array<string, int>, stopped_on_budget: bool}>
         */
        private function sweepUntilCovered(int $members, int $maxTicks = 10): array
        {
            $ticks = [];
            for ($i = 0; $i < $maxTicks; $i++) {
                $ticks[] = self::service()->sweep();
                if (count(RevocationScriptedFetcher::$asked) >= $members) {
                    return $ticks;
                }
            }
            self::fail('the sweep did not cover the group within ' . $maxTicks . ' ticks');
        }

        // ════════════════════════════════════════════════════════════════
        // F-278: the targeted re-check after a holding is lost
        // ════════════════════════════════════════════════════════════════

        public function testARecheckRemovesAMemberWhoNoLongerHolds(): void
        {
            $this->seedGroup(2); // both answer 0 (sold)
            RevocationScriptedFetcher::$answers[self::cosmosAddress(self::FIRST_USER + 1)] = 1; // still holds

            self::assertSame('revoked', (new NftGroupRevokeService())->recheckMember(self::FIRST_USER, self::GROUP));

            self::assertSame([self::FIRST_USER + 1], $this->remainingMembers(), 'only the seller is removed');
            self::assertSame(1, $this->revokeAuditRows());
            $wpdb = $GLOBALS['wpdb'];
            self::assertSame(1, (int) $wpdb->get_var(
                'SELECT COUNT(*) FROM `' . $wpdb->prefix . "bcc_trust_activity` WHERE action = 'holder_group_revoked' AND meta LIKE '%holding_lost_recheck%'"
            ), 'audited as the targeted re-check, not the sweep');
        }

        public function testARecheckKeepsAMemberWhoStillHolds(): void
        {
            $this->seedGroup(1);
            RevocationScriptedFetcher::$answers[self::cosmosAddress(self::FIRST_USER)] = 1;

            self::assertSame('kept', (new NftGroupRevokeService())->recheckMember(self::FIRST_USER, self::GROUP));
            self::assertSame([self::FIRST_USER], $this->remainingMembers());
            self::assertSame(0, $this->revokeAuditRows());
        }

        public function testARecheckKeepsAMemberWhoMovedTheNftToTheirOtherWallet(): void
        {
            // Lost on wallet A, now held on the same member's wallet B, which
            // the index has not seen yet. The re-check reads every linked
            // wallet live, so the move is not a sale.
            $this->seedGroup(1); // wallet A answers 0
            $walletB = self::cosmosAddress(self::FIRST_USER + 500);
            $this->insertWallet(self::FIRST_USER, $this->chainId('cosmos'), $walletB);
            RevocationScriptedFetcher::$answers[$walletB] = 1;

            self::assertSame('kept', (new NftGroupRevokeService())->recheckMember(self::FIRST_USER, self::GROUP));
            self::assertContains($walletB, RevocationScriptedFetcher::$asked, 'wallet B was read live');
            self::assertSame([self::FIRST_USER], $this->remainingMembers());
            self::assertSame(0, $this->revokeAuditRows());
        }

        public function testARecheckNeverRemovesOnAnUnknownAnswer(): void
        {
            $this->seedGroup(1);
            RevocationScriptedFetcher::$answers[self::cosmosAddress(self::FIRST_USER)] = null; // provider could not answer

            self::assertSame('unknown', (new NftGroupRevokeService())->recheckMember(self::FIRST_USER, self::GROUP));
            self::assertSame([self::FIRST_USER], $this->remainingMembers(), 'remove only when sure');
        }

        public function testARecheckNeverRemovesTheOwnerOrTouchesANonMember(): void
        {
            $this->seedGroup(1);

            self::assertSame('owner', (new NftGroupRevokeService())->recheckMember(self::OWNER, self::GROUP));
            self::assertSame('not_member', (new NftGroupRevokeService())->recheckMember(self::FIRST_USER + 50, self::GROUP));
            self::assertSame('not_holder_group', (new NftGroupRevokeService())->recheckMember(self::FIRST_USER, self::GROUP + 999));
            self::assertSame(0, $this->revokeAuditRows());
        }

        public function testARecheckWaitsForARunningSweep(): void
        {
            $this->seedGroup(1);
            $other = new \mysqli(
                getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
                getenv('BCC_TEST_DB_USER') ?: 'root',
                getenv('BCC_TEST_DB_PASS') ?: 'root',
                getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
                (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
            );
            try {
                $other->query("SELECT GET_LOCK('" . NftGroupRevokeService::SWEEP_LOCK . "', 0)");
                self::assertSame('locked', (new NftGroupRevokeService())->recheckMember(self::FIRST_USER, self::GROUP));
                self::assertSame([self::FIRST_USER], $this->remainingMembers(), 'nothing done while a sweep runs');
            } finally {
                $other->query("SELECT RELEASE_LOCK('" . NftGroupRevokeService::SWEEP_LOCK . "')");
                $other->close();
            }

            self::assertSame('revoked', (new NftGroupRevokeService())->recheckMember(self::FIRST_USER, self::GROUP), 'and runs once it ends');
        }
    }
}
