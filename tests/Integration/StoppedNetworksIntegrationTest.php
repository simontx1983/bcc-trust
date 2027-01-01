<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\PublicIndexRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Services\HallsService;
use BCC\Trust\Onchain\REST\ValidatorGroupsEndpoint;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\ValidatorPageFacts;
use BCC\Trust\Onchain\Support\StoppedNetworks;
use BCC\Trust\Onchain\Support\ValidatorSignalsComposer;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Stopped networks on REAL ROWS: what search indexes, what the page facts say,
 * and that no stored figure of a stopped network is sent as current.
 *
 * Every "stopped" case has a control on a running network that differs only in
 * its operator address or chain. Every validator here is named and reviewed,
 * so nothing but the stopped rule can keep a page out.
 *
 * Fixture pages live in 9971xx; chains and validators are created here (or
 * reused when the bootstrap already has the slug) and removed by their marks.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(StoppedNetworks::class)]
#[CoversClass(PublicIndexRepository::class)]
#[CoversClass(ValidatorPageFacts::class)]
final class StoppedNetworksIntegrationTest extends TestCase
{
    private const FIRST_PAGE = 997100;
    private const LAST_PAGE  = 997199;
    private const NO_CHAIN   = 997999;
    private const RUN        = '2026-12-15 14:00:00';

    private int $nextPage = self::FIRST_PAGE;

    /** @var list<int> chains this test inserted */
    private array $madeChains = [];

    protected function setUp(): void
    {
        $readModel = TableRegistry::pageReadModel();
        global $wpdb;
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)) !== $readModel) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            \bcc_trust_create_page_tables();
        }
        $columns = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        $adds = [];
        foreach ([
            'post_excerpt' => 'TEXT NULL',
            'post_content' => 'LONGTEXT NULL',
            // The page list sends each page's last change (`updated_at`).
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
            'post_modified_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ] as $column => $definition) {
            if (!in_array($column, $columns, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }
        if ($adds !== []) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} " . implode(', ', $adds)), $wpdb->last_error);
        }

        $wpdb->clearFaultInjection();
        ValidatorStatusProjection::reset();
        $this->purge();
        ValidatorPageFacts::bumpGeneration();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        ValidatorStatusProjection::reset();
    }

    // ══════════════════════════════════════════════════════════════
    // search
    // ══════════════════════════════════════════════════════════════

    public function testAPageOnAStoppedNetworkIsNotIndexedHoweverActiveItIs(): void
    {
        $kujira  = $this->chain('kujira', 'Kujira', true);
        $running = $this->chain('stop-run', 'Stop Running Chain', true);

        $onKujira  = $this->boundPage($this->validator($kujira, 'Kilo', 'kujiravaloper1stopfix1'));
        $onMissing = $this->boundPage($this->validator(self::NO_CHAIN, 'Sigma', 'starsvaloper1stopfix2'));
        // Controls: the same pages with a running network's address.
        $control      = $this->boundPage($this->validator($running, 'Romeo', 'cosmosvaloper1stopfix3'));
        $chainless    = $this->boundPage($this->validator(self::NO_CHAIN, 'Uniform', 'cosmosvaloper1stopfix4'));

        $this->assertIndexed(false, $onKujira, 'a reviewed, named page on a stopped network');
        $this->assertIndexed(false, $onMissing, 'a stopped network whose chain row is gone');
        $this->assertIndexed(true, $control, 'the same page on a running network');
        $this->assertIndexed(true, $chainless, 'a missing chain row alone is not "stopped"');
    }

    public function testAChainThatStoppedAnsweringIsNotAStoppedNetwork(): void
    {
        $silent = $this->chain('stop-silent', 'Stop Silent Chain', false);
        $id     = $this->validator($silent, 'Quiet But Named', 'cosmosvaloper1stopfix5', 'unknown');
        $page   = $this->boundPage($id);

        $this->assertIndexed(true, $page, 'an outage never drops a page from search');
        self::assertNull(ValidatorPageFacts::forValidator($id)['chain_stopped']);
    }

    public function testAPageOnAStoppedAndARunningNetworkStaysInSearch(): void
    {
        $kujira  = $this->chain('kujira', 'Kujira', true);
        $running = $this->chain('stop-zulu', 'Zulu Stop Chain', true);

        $both = $this->linkedPage([
            [$kujira, $this->validator($kujira, 'Twin', 'kujiravaloper1stopfix6')],
            [$running, $this->validator($running, 'Twin', 'cosmosvaloper1stopfix7')],
        ]);
        $onlyStopped = $this->linkedPage([
            [$kujira, $this->validator($kujira, 'Lone', 'kujiravaloper1stopfix8')],
        ]);

        $this->assertIndexed(true, $both, 'one network still runs');
        $this->assertIndexed(false, $onlyStopped, 'every linked network has stopped');

        // The running row leads, although "Kujira" sorts before "Zulu".
        self::assertSame('stop-zulu', ValidatorRepository::findAllByPageId($both)[0]->chain_slug);
        self::assertSame('stop-zulu', ValidatorRepository::findCardRowsByPageIds([$both])[$both][0]->chain_slug);
        self::assertSame('stop-zulu', ValidatorRepository::findSignalsByPageId($both)->chain_slug ?? null);
    }

    // ══════════════════════════════════════════════════════════════
    // page facts
    // ══════════════════════════════════════════════════════════════

    public function testAStoppedNetworkIsNamedFromTheListAndCarriesNoChainFigures(): void
    {
        $kujira = $this->chain('kujira', 'Kujira', true);
        $first  = $this->validator($kujira, 'Alpha', 'kujiravaloper1stopfix9', rank: 1);
        $second = $this->validator($kujira, 'Bravo', 'kujiravaloper1stopfix10', rank: 2);
        $this->boundPage($first);
        $this->boundPage($second);

        $facts = ValidatorPageFacts::forValidator($first);

        self::assertSame(['slug' => 'kujira', 'name' => 'Kujira'], $facts['chain']);
        self::assertSame(['reason' => 'stopped_by_team', 'year' => 2026], $facts['chain_stopped']);
        self::assertNull($facts['chain_context']);
        self::assertSame([], $facts['neighbours'], 'a ranked neighbour exists and is still not offered');

        // No chain row at all: the list still names the network.
        $gone = $this->validator(self::NO_CHAIN, 'Gazer', 'starsvaloper1stopfix11');
        $facts = ValidatorPageFacts::forValidator($gone);

        self::assertSame(['slug' => 'stargaze', 'name' => 'Stargaze'], $facts['chain']);
        self::assertSame(['reason' => 'listed_as_shut_down', 'year' => null], $facts['chain_stopped']);
    }

    public function testAStoppedRowIsNeverListedOnAnotherPage(): void
    {
        $kujira  = $this->chain('kujira', 'Kujira', true);
        $running = $this->chain('stop-run', 'Stop Running Chain', true);
        $other   = $this->chain('stop-other', 'Stop Other Chain', true);

        $subject = $this->validator($running, 'Same Name', 'cosmosvaloper1stopfix12', identity: 'STOP-ID');
        $this->boundPage($this->validator($kujira, 'Same Name', 'kujiravaloper1stopfix13', identity: 'STOP-ID'));
        $this->boundPage($this->validator($other, 'Same Name', 'cosmosvaloper1stopfix14', identity: 'STOP-ID'));

        $listed = array_map(
            static fn (array $row): string => $row['chain']['slug'],
            ValidatorPageFacts::forValidator($subject)['also_listed']
        );

        self::assertSame(['stop-other'], $listed);
    }

    // ══════════════════════════════════════════════════════════════
    // figures
    // ══════════════════════════════════════════════════════════════

    public function testNoStoredFigureOfAStoppedNetworkIsSent(): void
    {
        $kujira  = $this->chain('kujira', 'Kujira', true);
        $running = $this->chain('stop-run', 'Stop Running Chain', true);
        $stopped = $this->validator($kujira, 'Alpha', 'kujiravaloper1stopfix15', rank: 3);
        $live    = $this->validator($running, 'Bravo', 'cosmosvaloper1stopfix16', rank: 3);
        $stoppedPage = $this->boundPage($stopped);
        $livePage    = $this->boundPage($live);

        $row     = ValidatorRepository::findSignalsByPageId($stoppedPage);
        $control = ValidatorRepository::findSignalsByPageId($livePage);
        self::assertNotNull($row);
        self::assertNotNull($control);

        $signals = ValidatorSignalsComposer::compose($row);
        self::assertSame('unknown', $signals['status']);
        foreach (['uptime_30d', 'commission_rate', 'voting_power_rank', 'total_stake', 'self_stake', 'delegator_count'] as $key) {
            self::assertNull($signals[$key], $key);
        }
        $signals = ValidatorSignalsComposer::compose($control);
        self::assertSame(0.05, $signals['commission_rate']);
        self::assertSame(3, $signals['voting_power_rank']);

        $stats = ValidatorRepository::findCommunityStatsByIds([$stopped, $live]);
        $gone  = ValidatorGroupsEndpoint::composeValidatorStats($stats[$stopped], null);
        $here  = ValidatorGroupsEndpoint::composeValidatorStats($stats[$live], null);
        self::assertNotNull($gone);
        self::assertNotNull($here);
        self::assertSame(['unknown', null, null, null], [$gone['status'], $gone['commission'], $gone['total_stake'], $gone['delegator_count']]);
        self::assertSame(['active', 5.0], [$here['status'], $here['commission']]);
    }

    public function testAStoppedNetworksHallPreviewsNoValidators(): void
    {
        $kujira  = $this->chain('kujira', 'Kujira', true);
        $running = $this->chain('stop-run', 'Stop Running Chain', true);
        $this->validator($kujira, 'Alpha', 'kujiravaloper1stopfix17', rank: 1);
        $this->validator($running, 'Bravo', 'cosmosvaloper1stopfix18', rank: 1);

        $service = (new \ReflectionClass(HallsService::class))->newInstanceWithoutConstructor();
        $preview = new \ReflectionMethod(HallsService::class, 'loadChainPreview');
        $count   = new \ReflectionMethod(HallsService::class, 'validatorCountFor');

        self::assertSame([], $preview->invoke($service, 'kujira')['validators']);
        self::assertCount(1, $preview->invoke($service, 'stop-run')['validators']);
        self::assertNull($count->invoke(null, 'kujira', ['validators' => 1, 'collections' => 0]));
        self::assertSame(1, $count->invoke(null, 'stop-run', ['validators' => 1, 'collections' => 0]));
        self::assertSame(0, $count->invoke(null, 'stop-run', null));
    }

    // ── fixture ─────────────────────────────────────────────────────────

    private function chain(string $slug, string $name, bool $current): int
    {
        global $wpdb;
        $table = \BCC\Core\DB\DB::table('chains');
        $id    = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM `{$table}` WHERE slug = %s", $slug));
        if ($id === 0) {
            self::assertNotFalse($wpdb->insert($table, ['slug' => $slug, 'name' => $name, 'chain_type' => 'cosmos']), 'chain fixture: ' . $wpdb->last_error);
            $id = (int) $wpdb->insert_id;
            $this->madeChains[] = $id;
        }
        if ($current) {
            update_option('bcc_onchain_last_success_' . $id, time());
        } else {
            delete_option('bcc_onchain_last_success_' . $id);
        }

        return $id;
    }

    private function validator(int $chainId, string $moniker, string $address, string $status = 'active', ?int $rank = null, ?string $identity = null): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(ValidatorRepository::table(), [
            'operator_address' => $address, 'chain_id' => $chainId, 'moniker' => $moniker, 'status' => $status,
            'commission_rate' => '5.00', 'uptime_30d' => '99.00', 'total_stake' => '100', 'self_stake' => '1',
            'delegator_count' => 7, 'voting_power_rank' => $rank, 'identity' => $identity,
            'last_indexed_at' => self::RUN, 'fetched_at' => self::RUN, 'expires_at' => '2030-01-01 00:00:00',
        ]), 'validator fixture: ' . $wpdb->last_error);

        return (int) $wpdb->insert_id;
    }

    private function page(): int
    {
        global $wpdb;
        $id = $this->nextPage++;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => $id, 'post_title' => 'stop ' . $id, 'post_name' => 'stop-' . $id,
            'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_content' => '',
        ]), 'page fixture: ' . $wpdb->last_error);
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => '_bcc_page_type', 'meta_value' => 'validator']));
        self::assertNotFalse($wpdb->insert(TableRegistry::pageReadModel(), [
            'page_id' => $id, 'trust_score' => 50.0, 'page_type' => 'validator', 'vote_count' => 1,
        ]), 'read-model fixture: ' . $wpdb->last_error);

        return $id;
    }

    /** A placeholder page: bound to its validator by post meta. */
    private function boundPage(int $validatorId): int
    {
        global $wpdb;
        $id = $this->page();
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
            'post_id' => $id, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $validatorId,
        ]));

        return $id;
    }

    /** @param list<array{0: int, 1: int}> $validators [chain id, validator id], linked through wallets */
    private function linkedPage(array $validators): int
    {
        global $wpdb;
        $id = $this->page();
        foreach ($validators as [$chainId, $validatorId]) {
            self::assertNotFalse($wpdb->insert(WalletRepository::table(), [
                'user_id' => 997_100, 'post_id' => $id, 'wallet_address' => 'stopwallet-' . $validatorId,
                'chain_id' => $chainId, 'is_primary' => 0, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]), 'wallet fixture: ' . $wpdb->last_error);
            self::assertNotFalse($wpdb->update(
                ValidatorRepository::table(),
                ['wallet_link_id' => (int) $wpdb->insert_id],
                ['id' => $validatorId]
            ), $wpdb->last_error);
        }

        return $id;
    }

    /** The card's flag and the sitemap's own list, which must agree. */
    private function assertIndexed(bool $expected, int $pageId, string $why): void
    {
        $index = new PublicIndexRepository(new UserInfoRepository());
        self::assertSame($expected, $index->pageIsIndexable($pageId), 'card: ' . $why);

        $listed = $index->pagesAfter(self::FIRST_PAGE - 1, PublicIndexRepository::PAGE_MAX);
        self::assertNotNull($listed, $GLOBALS['wpdb']->last_error);
        self::assertSame($expected, in_array($pageId, array_column($listed, 'id'), true), 'sitemap: ' . $why);
    }

    private function purge(): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id BETWEEN %d AND %d", self::FIRST_PAGE, self::LAST_PAGE));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID BETWEEN %d AND %d", self::FIRST_PAGE, self::LAST_PAGE));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . TableRegistry::pageReadModel() . '` WHERE page_id BETWEEN %d AND %d', self::FIRST_PAGE, self::LAST_PAGE));
        $wpdb->query('DELETE FROM `' . ValidatorRepository::table() . "` WHERE operator_address LIKE '%stopfix%'");
        $wpdb->query('DELETE FROM `' . WalletRepository::table() . "` WHERE wallet_address LIKE 'stopwallet-%'");
        $chains = \BCC\Core\DB\DB::table('chains');
        foreach ($this->madeChains as $id) {
            delete_option('bcc_onchain_last_success_' . $id);
            $wpdb->query($wpdb->prepare("DELETE FROM `{$chains}` WHERE id = %d", $id));
        }
        $this->madeChains = [];
        $this->nextPage   = self::FIRST_PAGE;
    }
}
