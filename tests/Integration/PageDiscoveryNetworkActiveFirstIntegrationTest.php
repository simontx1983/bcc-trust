<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Support\StoppedNetworks;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Explore's validator list puts a validator that SHOWS `active` on its
 * network ahead of every other page (`quiet_last`, no `status`), on a real
 * server.
 *
 * The SQL has to agree with the card, so the PHP verdict
 * ({@see ValidatorStatusProjection::effective()}, the rule the card reads) is
 * computed for every fixture and compared with where the SQL put it. The
 * projection's per-request state is set to a known current chain, a stale
 * chain and an unseen cutoff, so the verdict is not whatever the local
 * options happen to hold.
 *
 * ⚠ Every fixture is asserted to be what it claims to be, so one that
 * silently matches nothing cannot make an ordering assertion pass for the
 * wrong reason.
 */
#[Group('integration')]
#[CoversClass(PageDiscoveryRepository::class)]
final class PageDiscoveryNetworkActiveFirstIntegrationTest extends TestCase
{
    private const LOW  = 995100;
    private const HIGH = 995199;

    private const ADDRESS = 'cosmosvaloper1netactfx';
    /** An operator prefix of a stopped network (StoppedNetworks), so the row's card reads `unknown`. */
    private const STOPPED_ADDRESS = 'kujiravaloper1netactfx';
    private const SEARCH  = 'NetActFixture';

    private const CUTOFF = '2026-06-01 00:00:00';
    private const SEEN   = '2026-07-01 00:00:00';
    private const UNSEEN = '2026-05-01 00:00:00';

    /** @var array<string, int> label => page id */
    private array $ids = [];

    /** @var array<string, array{status: string, chain: string, indexed: string, stopped: bool}> label => validator fixture */
    private array $validators = [];

    private int $current = 0;
    private int $stale   = 0;

    protected function setUp(): void
    {
        $this->ensureTables();
        $current = ChainRepository::resolveIdAnyState('solana');
        $stale   = ChainRepository::resolveIdAnyState('cosmos');
        self::assertIsInt($current, 'the chain registry must be seeded');
        self::assertIsInt($stale, 'a second chain must be seeded');
        self::assertNotSame($current, $stale);
        $this->current = $current;
        $this->stale   = $stale;

        $this->projection([$current => false, $stale => true], [$current => self::CUTOFF]);
        $this->purge();
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->purge();
        ValidatorStatusProjection::reset();
    }

    // ── what leads ──────────────────────────────────────────────────────

    /** Active before locked out on one chain, whatever each page's own activity. */
    public function testAnActiveValidatorLeadsALockedOutOne(): void
    {
        $order = $this->labels(self::discover($this->inputs()));

        $firstNotActive = null;
        foreach ($order as $i => $label) {
            if (!$this->showsActive($label)) {
                $firstNotActive = $i;
                break;
            }
        }
        self::assertNotNull($firstNotActive);
        self::assertSame(
            [],
            array_values(array_filter(array_slice($order, $firstNotActive), fn (string $l): bool => $this->showsActive($l))),
            'no page that shows active comes after one that does not'
        );
        self::assertLessThan(
            array_search('locked_claimed', $order, true),
            array_search('active_quiet', $order, true),
            'a quiet active page beats a claimed locked-out one'
        );
    }

    /** The SQL's half and the card's rule agree on every fixture. */
    public function testTheSqlAgreesWithTheCardsRuleOnEveryPage(): void
    {
        $order = $this->labels(self::discover($this->inputs()));
        $lead  = array_values(array_filter($order, fn (string $l): bool => $this->showsActive($l)));

        self::assertSame($lead, array_slice($order, 0, count($lead)), 'exactly the pages the card shows active lead');
        self::assertEqualsCanonicalizing(['active_quiet', 'active_scored', 'duplicate_meta', 'two_active'], $lead, 'precondition: the fixture has these four');

        foreach (['unseen_active', 'stale_chain_active', 'stopped_active', 'unknown', 'inactive', 'locked_claimed', 'no_validator'] as $label) {
            self::assertFalse($this->showsActive($label), "{$label}: precondition, the card does not show it active");
        }
    }

    /** A row the projection hides counts as not active, in both ways it hides one. */
    public function testAHiddenRowCountsAsNotActive(): void
    {
        $order = $this->labels(self::discover($this->inputs()));
        $last  = max(array_search('active_quiet', $order, true), array_search('active_scored', $order, true), array_search('duplicate_meta', $order, true), array_search('two_active', $order, true));

        self::assertGreaterThan($last, array_search('unseen_active', $order, true), 'stored active, no longer listed by its chain');
        self::assertGreaterThan($last, array_search('stale_chain_active', $order, true), 'stored active, on a chain that stopped answering');
    }

    /**
     * A row stored `active` on a current chain, but on a stopped network: its
     * card reads `unknown`, so it does not lead, however much activity its page has.
     */
    public function testAStoppedNetworkRowStoredActiveDoesNotLead(): void
    {
        $order = $this->labels(self::discover($this->inputs()));
        $last  = max(array_search('active_quiet', $order, true), array_search('active_scored', $order, true), array_search('duplicate_meta', $order, true), array_search('two_active', $order, true));

        self::assertGreaterThan($last, array_search('stopped_active', $order, true), 'behind every page that shows active');

        $filtered = array_values(array_unique($this->labels(self::discover($this->inputs(), 50, 1, 'solana'))));
        self::assertContains('stopped_active', $filtered, 'precondition: it is in the chain-filtered list');
        self::assertGreaterThan(
            max(array_map(static fn (string $l) => array_search($l, $filtered, true), ['active_quiet', 'active_scored', 'duplicate_meta', 'two_active'])),
            array_search('stopped_active', $filtered, true),
            'with a chain filter too'
        );
    }

    /** The `status` filter agrees with the card: a stopped-network row is not "active". */
    public function testTheStatusFilterAgreesWithTheCardOnAStoppedNetwork(): void
    {
        $active = $this->labels(self::discover($this->inputs(), 50, 1, '', 'active'));

        self::assertNotContains('stopped_active', $active);
        self::assertEqualsCanonicalizing(
            array_values(array_filter(array_keys($this->ids), fn (string $l): bool => $this->showsActive($l))),
            array_values(array_unique($active)),
            'status=active lists exactly the pages whose card shows active'
        );
    }

    /**
     * The self-stake floor and sort read the self-stake the card shows, and a
     * stopped network's card shows none (ValidatorSignalsComposer), so such a
     * row has no stake reading: below any floor, last in a stake sort. Every
     * row here stores the same figure, so only the shown rule can tell them apart.
     */
    public function testAStoppedNetworkRowHasNoSelfStakeForTheFloorOrTheSort(): void
    {
        $in = $this->inputs();

        $floored = $this->labels(PageDiscoveryRepository::queryFromReadModel(
            ['validator'], 'trust', false, '', 0.0, false, 0, 50, 1, self::SEARCH,
            false, '', '', 1.0, $in['chains'], $in['cutoffs'], $in['chains'], $in['cutoffs'], true
        ));
        self::assertNotContains('stopped_active', $floored, 'under the floor');
        self::assertContains('active_scored', $floored, 'a shown row with the same stored figure passes it');
        self::assertNotContains('stale_chain_active', $floored, 'as does not a row whose chain is stale (unchanged)');

        $sorted = array_values(array_unique($this->labels(PageDiscoveryRepository::queryFromReadModel(
            ['validator'], 'self_stake', false, '', 0.0, false, 0, 50, 1, self::SEARCH,
            false, '', '', null, $in['chains'], $in['cutoffs'], $in['chains'], $in['cutoffs'], false
        ))));
        $stoppedAt = array_search('stopped_active', $sorted, true);
        self::assertNotFalse($stoppedAt);
        foreach (['active_scored', 'duplicate_meta', 'two_active'] as $label) {
            self::assertGreaterThan(array_search($label, $sorted, true), $stoppedAt, "{$label} (a shown stake) sorts ahead of it");
        }
    }

    // ── what stays as it was ────────────────────────────────────────────

    /** Inside each half the order is exactly today's: the same list with no chain current at all. */
    public function testInsideEachHalfTheOrderIsToday(): void
    {
        $today = $this->labels(self::discover(['chains' => [], 'cutoffs' => []]));
        $now   = $this->labels(self::discover($this->inputs()));

        $partition = array_merge(
            array_values(array_filter($today, fn (string $l): bool => $this->showsActive($l))),
            array_values(array_filter($today, fn (string $l): bool => !$this->showsActive($l)))
        );

        self::assertSame($partition, $now, "today's order, split into active and the rest, each half keeping its own order");
        self::assertContains('no_validator', $now, 'a page with no validator row is still listed');
    }

    /** Nobody leaves the list and nobody repeats across pages. */
    public function testNobodyIsDroppedOrRepeatedAcrossPages(): void
    {
        $all = self::discover($this->inputs());

        $paged = [];
        for ($page = 1; $page <= 6; $page++) {
            $paged = array_merge($paged, $this->labels(self::discover($this->inputs(), 3, $page)));
        }

        self::assertSame($this->labels($all), $paged, 'pages of 3 stitch back into the one list');
        self::assertSame(array_values(array_unique($paged)), $paged, 'no page twice, a page with two active validator rows included');
        self::assertCount(count($this->ids), $paged, 'every fixture page, once');
        self::assertSame(count($this->ids), $all['total'], 'the count is unchanged by the key');
    }

    /** The chain filter keeps the key (it reads the joined row); a status filter lists as it did. */
    public function testTheChainFilterKeepsItAndOtherListsDoNot(): void
    {
        // The chain filter's INNER JOIN lists a page once per validator row, as before this key
        // (the meta is single-valued in production; the fixture's two-row page is the anomaly),
        // so the first listing of each page is the one that is compared.
        $filtered = array_values(array_unique($this->labels(self::discover($this->inputs(), 50, 1, 'solana'))));
        $lead     = array_values(array_filter($filtered, fn (string $l): bool => $this->showsActive($l)));
        self::assertSame($lead, array_slice($filtered, 0, count($lead)), 'with a chain filter active still leads');
        self::assertEqualsCanonicalizing(['active_quiet', 'active_scored', 'duplicate_meta', 'two_active'], $lead, 'precondition: the four active pages are in the filtered list');
        self::assertNotContains('no_validator', $filtered, 'the chain filter is the one that narrows the list, as before');

        // The status filter has no key of its own: it selects the one status, as before.
        self::assertEqualsCanonicalizing(
            ['locked_claimed', 'duplicate_meta'],
            $this->labels(self::discover($this->inputs(), 50, 1, '', 'jailed')),
            'status=jailed lists the jailed rows, a page with two validator rows once'
        );
        self::assertSame(
            ['inactive'],
            $this->labels(self::discover($this->inputs(), 50, 1, '', 'inactive')),
            'status=inactive is as it was'
        );
    }

    /** A chosen sort and the absent flag return the list they always did. */
    public function testAChosenSortAndAnAbsentFlagAreUnchanged(): void
    {
        foreach (['newest', 'endorsements', 'followers'] as $sort) {
            self::assertSame(
                $this->labels(self::discover(['chains' => [], 'cutoffs' => []], 50, 1, '', '', $sort)),
                $this->labels(self::discover($this->inputs(), 50, 1, '', '', $sort)),
                "sort {$sort}"
            );
        }
        self::assertSame(
            $this->labels(self::discover(['chains' => [], 'cutoffs' => []], 50, 1, '', '', 'trust', false)),
            $this->labels(self::discover($this->inputs(), 50, 1, '', '', 'trust', false)),
            'without quiet_last'
        );
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /** @return array{chains: list<int>, cutoffs: array<int, string>} what the service passes: the real projection's. */
    private function inputs(): array
    {
        $chains = ValidatorStatusProjection::currentAmong([$this->current, $this->stale]);

        return [
            'chains'  => $chains,
            'cutoffs' => ValidatorStatusProjection::unseenCutoffs(ValidatorStatusProjection::UNSEEN_JUDGES, $chains),
        ];
    }

    /**
     * @param array{chains: list<int>, cutoffs: array<int, string>} $in
     * @return array{rows: list<object>, total: int, pages: int, page: int}
     */
    private static function discover(array $in, int $limit = 50, int $page = 1, string $chainSlug = '', string $status = '', string $sort = 'trust', bool $quietLast = true): array
    {
        return PageDiscoveryRepository::queryFromReadModel(
            ['validator'], $sort, false, '', 0.0, false, 0, $limit, $page, self::SEARCH,
            false, $chainSlug, $status, null, $in['chains'], $in['cutoffs'], [], [], $quietLast
        );
    }

    /**
     * @param array{rows: list<object>} $result
     * @return list<string>
     */
    private function labels(array $result): array
    {
        $byId = array_flip($this->ids);

        return array_map(static fn (object $row): string => (string) ($byId[(int) $row->ID] ?? 'unknown:' . $row->ID), $result['rows']);
    }

    /** The card's rule, for a fixture: the projection's own verdict. */
    private function showsActive(string $label): bool
    {
        $v = $this->validators[$label] ?? null;
        if ($v === null) {
            return false;
        }

        // The card hides a stopped network's row (ValidatorSignalsComposer::compose()),
        // which the projection alone does not know.
        if ($v['stopped']) {
            return false;
        }

        return ValidatorStatusProjection::effective(
            $v['status'],
            $v['chain'] === 'current' ? $this->current : $this->stale,
            $v['indexed']
        ) === 'active';
    }

    /**
     * Put the projection in a known state for this request.
     *
     * @param array<int, bool> $stale chain id => stale
     * @param array<int, string|null> $cutoff chain id => unseen cutoff
     */
    private function projection(array $stale, array $cutoff): void
    {
        ValidatorStatusProjection::reset();
        foreach (['stale' => $stale, 'cutoff' => $cutoff] as $property => $value) {
            $ref = new \ReflectionProperty(ValidatorStatusProjection::class, $property);
            $ref->setValue(null, $value);
        }
        self::assertTrue(ValidatorStatusProjection::isStale($this->stale), 'precondition: the second chain reads stale');
        self::assertFalse(ValidatorStatusProjection::isStale($this->current), 'precondition: the first chain is current');
        self::assertSame(self::CUTOFF, ValidatorStatusProjection::unseenCutoff($this->current), 'precondition: the first chain has a cutoff');
    }

    private function seed(): void
    {
        global $wpdb;

        // label => [status, chain, last_indexed_at, moniker, read-model columns]. Ids rise in the
        // order listed, so the newest-id tiebreak is the OPPOSITE of the expected order wherever
        // it could mask it.
        $pages = [
            'locked_claimed'     => ['jailed', 'current', self::SEEN, 'Net Alpha', ['confidence_score' => 1.00]],
            'inactive'           => ['inactive', 'current', self::SEEN, 'Net Beta', ['confidence_score' => 1.00]],
            'unknown'            => ['unknown', 'current', self::SEEN, '', ['confidence_score' => 1.00]],
            'unseen_active'      => ['active', 'current', self::UNSEEN, 'Net Gamma', ['endorsement_count' => 1]],
            'stale_chain_active' => ['active', 'stale', self::SEEN, 'Net Delta', ['endorsement_count' => 1]],
            'active_quiet'       => ['active', 'current', self::SEEN, '', []],
            'active_scored'      => ['active', 'current', self::SEEN, 'Net Epsilon', ['endorsement_count' => 1]],
            'duplicate_meta'     => ['active', 'current', self::SEEN, 'Net Zeta', ['follower_count' => 1]],
            'two_active'         => ['active', 'current', self::SEEN, 'Net Eta', ['follower_count' => 1]],
            'stopped_active'     => ['active', 'current', self::SEEN, 'Net Theta', ['endorsement_count' => 1, 'follower_count' => 1], self::STOPPED_ADDRESS],
            'no_validator'       => null,
        ];

        $id  = self::LOW;
        $day = 1;
        foreach ($pages as $label => $def) {
            $id++;
            $day++;
            $this->ids[$label] = $id;
            self::assertNotFalse($wpdb->insert($wpdb->posts, [
                'ID'          => $id,
                'post_title'  => self::SEARCH . ' ' . $label,
                'post_name'   => 'net-active-' . $id,
                'post_type'   => 'peepso-page',
                'post_status' => 'publish',
                'post_date'   => sprintf('2026-04-%02d 00:00:00', $day),
            ]), 'page fixture: ' . $wpdb->last_error);
            self::assertNotFalse(
                $wpdb->insert(TableRegistry::pageReadModel(), ['page_id' => $id, 'page_type' => 'validator'] + ($def[4] ?? [])),
                'read-model fixture: ' . $wpdb->last_error
            );
            if ($def === null) {
                continue;
            }

            [$status, $chain, $indexed, $moniker] = $def;
            $address = $def[5] ?? self::ADDRESS;
            $this->validators[$label] = [
                'status' => $status, 'chain' => $chain, 'indexed' => $indexed,
                'stopped' => StoppedNetworks::forOperator($address . $id) !== null,
            ];
            $validatorId = $this->insertValidator($id, $chain === 'current' ? $this->current : $this->stale, $status, $indexed, $moniker, $address);
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
                'post_id' => $id, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $validatorId,
            ]), 'meta fixture: ' . $wpdb->last_error);
        }

        // A page with TWO validator meta rows (an active one and a jailed one) is listed once.
        $second = $this->insertValidator($this->ids['duplicate_meta'] + 5000, $this->current, 'jailed', self::SEEN, 'Net Zeta 2');
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
            'post_id' => $this->ids['duplicate_meta'], 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $second,
        ]), 'duplicate meta fixture: ' . $wpdb->last_error);

        // A page with two ACTIVE validator rows would be listed twice by a join that did not collapse them.
        $third = $this->insertValidator($this->ids['two_active'] + 5000, $this->current, 'active', self::SEEN, 'Net Eta 2');
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
            'post_id' => $this->ids['two_active'], 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $third,
        ]), 'second active meta fixture: ' . $wpdb->last_error);

        // The locked-out page is CLAIMED, so only the network key can put it behind the quiet active one.
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
            'user_id'        => 995900,
            'entity_type'    => 'page',
            'entity_id'      => $this->ids['locked_claimed'],
            'wallet_address' => 'netactfixture',
            'chain_id'       => $this->current,
            'claim_role'     => 'operator',
            'status'         => 'verified',
        ]), 'claim fixture: ' . $wpdb->last_error);

        // ⚠ Asserted, not assumed.
        self::assertSame(
            count($pages),
            (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'peepso-page' AND ID BETWEEN %d AND %d",
                self::LOW, self::HIGH
            )),
            'fixture precondition: every page was inserted'
        );
        foreach (['duplicate_meta', 'two_active'] as $label) {
            self::assertSame(
                2,
                (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_bcc_onchain_validator_id'",
                    $this->ids[$label]
                )),
                "fixture precondition: {$label} has two validator rows"
            );
        }
    }

    private function insertValidator(int $pageId, int $chainId, string $status, string $indexed, string $moniker, string $address = self::ADDRESS): int
    {
        global $wpdb;

        self::assertNotFalse($wpdb->insert(ValidatorRepository::table(), [
            'operator_address' => $address . $pageId,
            'chain_id'         => $chainId,
            'moniker'          => $moniker,
            'status'           => $status,
            'last_indexed_at'  => $indexed,
            'self_stake'       => '100.00000000',
            'expires_at'       => '2030-01-01 00:00:00',
        ]), 'validator fixture: ' . $wpdb->last_error);

        return (int) $wpdb->insert_id;
    }

    private function ensureTables(): void
    {
        global $wpdb;

        $readModel = TableRegistry::pageReadModel();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)) !== $readModel) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            \bcc_trust_create_page_tables();
        }
        self::assertSame($readModel, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)));

        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        $adds = [];
        foreach ([
            'post_author' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_date'   => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }
        if ($adds !== []) {
            self::assertNotFalse(
                $wpdb->query("ALTER TABLE {$wpdb->posts} " . implode(', ', $adds)),
                'posts fixture: ' . $wpdb->last_error
            );
        }
    }

    private function purge(): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id BETWEEN %d AND %d", self::LOW, self::HIGH));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID BETWEEN %d AND %d", self::LOW, self::HIGH));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . TableRegistry::pageReadModel() . '` WHERE page_id BETWEEN %d AND %d', self::LOW, self::HIGH));
        foreach ([self::ADDRESS, self::STOPPED_ADDRESS] as $prefix) {
            $wpdb->query($wpdb->prepare('DELETE FROM `' . ValidatorRepository::table() . '` WHERE operator_address LIKE %s', $prefix . '%'));
        }
        $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$wpdb->prefix}bcc_onchain_claims` WHERE entity_type = 'page' AND entity_id BETWEEN %d AND %d",
            self::LOW, self::HIGH
        ));
    }
}
