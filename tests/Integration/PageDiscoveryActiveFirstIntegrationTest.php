<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
use BCC\Trust\Core\Support\ScoreState;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Explore's validator list leads with pages somebody has scored, claimed or
 * watched (`quiet_last`), on a real server.
 *
 * The SQL mirrors three facts that live in PHP, so each is run, not read:
 *   - SCORED is {@see ScoreState::forReadModel()}: every branch alone, and
 *     the PHP verdict is asserted next to the SQL's for every page;
 *   - CLAIMED is the source of the card's `is_claimed`: a VERIFIED owner
 *     claim (operator or creator) on the page itself. A pending claim, a
 *     team role, and the read model's own `has_verified_claim` flag are not;
 *   - WATCHED is a follower, which is NOT a ScoreState signal.
 *
 * ⚠ Every fixture is asserted to be what it claims to be (ScoreState's own
 * verdict for the scored ones), so a fixture that silently matches nothing
 * cannot make the ordering assertions pass for the wrong reason.
 */
#[Group('integration')]
#[CoversClass(PageDiscoveryRepository::class)]
final class PageDiscoveryActiveFirstIntegrationTest extends TestCase
{
    private const LOW  = 994100;
    private const HIGH = 994199;

    /** Page ids of the named/unnamed tier fixtures, clear of the 994101.. block above. */
    private const TIER_LOW = 994150;

    /** Operator addresses of the tier fixtures' validators start with this (purged by it). */
    private const TIER_ADDRESS = 'cosmosvaloper1tierfx';

    /** Read-model columns that make a page SCORED, alone (all but the score). */
    private const COUNTERS = [
        'vote_count', 'unique_voters', 'endorsement_count',
        'positive_score', 'negative_score', 'attestation_bonus', 'onchain_bonus',
    ];

    /** @var array<string, int> label => page id */
    private array $ids = [];

    /** @var list<string> labels of pages that must lead */
    private array $active = [];

    /** @var list<string> labels of pages that must trail */
    private array $quiet = [];

    /** @var array<string, int> label => page id, the named/unnamed tier fixtures */
    private array $tierIds = [];

    private int $chainId = 0;

    protected function setUp(): void
    {
        $this->ensureTables();
        $chainId = ChainRepository::resolveIdAnyState('solana');
        self::assertIsInt($chainId, 'the chain registry must be seeded');
        $this->chainId = $chainId;
        $this->purge();
        $this->seed();
        $this->seedTiers();
    }

    protected function tearDown(): void
    {
        $this->purge();
    }

    // ── the SQL agrees with its three sources, page by page ─────────────

    public function testEveryBranchAloneLeadsAndEveryOtherPageTrails(): void
    {
        $order = $this->ids(self::discover('trust', true));

        $lead  = array_slice($order, 0, count($this->active));
        $trail = array_slice($order, count($this->active));

        self::assertEqualsCanonicalizing($this->idsOf($this->active), $lead, 'the active pages come first, whatever their score');
        self::assertEqualsCanonicalizing($this->idsOf($this->quiet), $trail, 'and every quiet page after them');
        self::assertCount(count($this->active) + count($this->quiet), $order, 'each page once');
    }

    /** ScoreState's own verdict, next to the SQL's, on every scored and every unscored fixture. */
    public function testTheScoredBranchIsExactlyScoreStates(): void
    {
        global $wpdb;

        foreach ($this->ids as $label => $id) {
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM `' . TableRegistry::pageReadModel() . '` WHERE page_id = %d', $id));
            self::assertIsObject($row, $label);

            $scored = ScoreState::forReadModel($row) === ScoreState::SCORED;
            if (str_starts_with($label, 'scored_')) {
                self::assertTrue($scored, "{$label}: precondition, ScoreState calls it scored");
            }
            if (str_starts_with($label, 'quiet_') || in_array($label, ['claimed_pending', 'team_role_only', 'watched', 'claimed'], true)) {
                self::assertFalse($scored, "{$label}: precondition, ScoreState calls it unscored");
            }
        }

        $leading = $this->ids(self::discover('trust', true));
        foreach ($this->ids as $label => $id) {
            if (str_starts_with($label, 'scored_')) {
                self::assertContains($id, array_slice($leading, 0, count($this->active)), "{$label} leads");
            }
        }
    }

    /** Claimed means the verified owner claim the card reads, and nothing near it. */
    public function testOnlyAVerifiedOwnerClaimCounts(): void
    {
        $leading = array_slice($this->ids(self::discover('trust', true)), 0, count($this->active));

        self::assertContains($this->ids['claimed'], $leading);
        self::assertContains($this->ids['claimed_creator'], $leading);
        self::assertNotContains($this->ids['claimed_pending'], $leading, 'a pending claim is not a claim');
        self::assertNotContains($this->ids['team_role_only'], $leading, 'a team role never makes a page claimed');
        self::assertNotContains($this->ids['quiet_flag_only'], $leading, 'the read model flag is a different fact');
    }

    /** A follower alone leads, though it moves no score. */
    public function testAWatchedPageLeads(): void
    {
        self::assertContains($this->ids['watched'], array_slice($this->ids(self::discover('trust', true)), 0, count($this->active)));
    }

    // ── order, paging, and what stays as it was ─────────────────────────

    /** Within each tier the ranking decides, then the newest id; paging repeats and skips nothing. */
    public function testTheTiersAreRankedAndPagedStably(): void
    {
        $all   = self::discover('trust', true, 50);
        $order = $this->ids($all);

        $split = count($this->active);
        foreach ([[0, $split], [$split, count($order)]] as [$from, $to]) {
            $segment = array_slice($all['rows'], $from, $to - $from);
            for ($i = 1; $i < count($segment); $i++) {
                $prev = (float) $segment[$i - 1]->ranking_score;
                $cur  = (float) $segment[$i]->ranking_score;
                self::assertTrue(
                    $prev > $cur || ($prev === $cur && (int) $segment[$i - 1]->ID > (int) $segment[$i]->ID),
                    'ranking DESC, then id DESC, inside a tier'
                );
            }
        }

        $paged = [];
        for ($page = 1; $page <= 10; $page++) {
            $paged = array_merge($paged, $this->ids(self::discover('trust', true, 3, $page)));
        }
        self::assertSame($order, $paged, 'pages of 3 stitch back into the one list, nothing repeated or skipped');
    }

    /** Without the flag the order is today's: ranking, then newest id, no tier. */
    public function testWithoutTheFlagTheOrderIsToday(): void
    {
        $plain = self::discover('trust', false, 50);

        $expected = $plain['rows'];
        usort($expected, static function (object $a, object $b): int {
            return [(float) $b->ranking_score, (int) $b->ID] <=> [(float) $a->ranking_score, (int) $a->ID];
        });
        self::assertSame($this->ids(['rows' => $expected]), $this->ids($plain));

        self::assertSame($plain['total'], self::discover('trust', true, 50)['total'], 'the flag reorders, it never filters');
        self::assertEqualsCanonicalizing($this->ids($plain), $this->ids(self::discover('trust', true, 50)));
    }

    /** A chosen sort keeps its meaning: `newest` is the same list with or without the flag. */
    public function testNewestIsUnchangedByTheFlag(): void
    {
        foreach (['newest', 'endorsements', 'followers'] as $sort) {
            self::assertSame(
                $this->ids(self::discover($sort, false, 50)),
                $this->ids(self::discover($sort, true, 50)),
                "sort {$sort}"
            );
        }
    }

    // ── active first, named first inside it ─────────────────────────────

    private const TIER_SEARCH = 'ActiveFirstTier';

    /**
     * Owner ruling: active first wins over named first. The list is
     * 1) active named, 2) active unnamed, 3) quiet named, 4) quiet unnamed,
     * and inside a tier the ranking, then the newest id.
     *
     * The fixtures tell the tier from the RANKING: both quiet pages carry
     * confidence 1.0, so their ranking (about 25) is far above every active
     * page's (1.5 at best, 0 for the follower-only one). A tier applied after
     * the ranking would put the quiet pages first.
     */
    public function testActiveBeatsNamedAndTheTierBeatsTheRanking(): void
    {
        self::assertSame(
            ['active_named_a', 'active_named_b', 'active_unnamed', 'quiet_named', 'quiet_unnamed_hi', 'quiet_unnamed_lo'],
            $this->tierLabels(self::discover('trust', true, 50, 1, self::TIER_SEARCH)),
            'active named, active unnamed, quiet named, quiet unnamed; the ranking inside each'
        );
    }

    /** Same pages, no flag: F-560 exactly as before (named first, then ranking). */
    public function testWithoutTheFlagNamedStillLeads(): void
    {
        self::assertSame(
            ['quiet_named', 'active_named_a', 'active_named_b', 'quiet_unnamed_hi', 'active_unnamed', 'quiet_unnamed_lo'],
            $this->tierLabels(self::discover('trust', false, 50, 1, self::TIER_SEARCH))
        );
    }

    /** The ruling holds across page boundaries and for the blank sort. */
    public function testTheFourTierOrderPagesStably(): void
    {
        $all = $this->tierLabels(self::discover('', true, 50, 1, self::TIER_SEARCH));
        self::assertCount(6, $all);

        $paged = [];
        for ($page = 1; $page <= 3; $page++) {
            $paged = array_merge($paged, $this->tierLabels(self::discover('trust', true, 2, $page, self::TIER_SEARCH)));
        }
        self::assertSame($all, $paged);
        self::assertSame(6, self::discover('trust', true, 50, 1, self::TIER_SEARCH)['total'], 'reordered, never filtered');
    }

    /**
     * @param array{rows: list<object>} $result
     * @return list<string> tier fixture labels in listed order
     */
    private function tierLabels(array $result): array
    {
        $byId = array_flip($this->tierIds);

        return array_map(static fn (object $row): string => (string) ($byId[(int) $row->ID] ?? 'unknown:' . $row->ID), $result['rows']);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /** @return array{rows: list<object>, total: int, pages: int, page: int} */
    private static function discover(string $sort, bool $quietLast, int $limit = 50, int $page = 1, string $search = 'ActiveFirstFixture'): array
    {
        // `search` pins the run to the fixture: other suites leave pages behind.
        return PageDiscoveryRepository::queryFromReadModel(
            ['validator'], $sort, false, '', 0.0, false, 0, $limit, $page, $search,
            false, '', '', null, [], [], [], [], $quietLast
        );
    }

    /**
     * @param array{rows: list<object>} $result
     * @return list<int>
     */
    private function ids(array $result): array
    {
        return array_map(static fn (object $row): int => (int) $row->ID, $result['rows']);
    }

    /**
     * @param list<string> $labels
     * @return list<int>
     */
    private function idsOf(array $labels): array
    {
        return array_map(fn (string $label): int => $this->ids[$label], $labels);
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

    private function seed(): void
    {
        $pages = [];
        // Every ScoreState branch ALONE: the score off neutral, then each counter.
        $pages['scored_score'] = ['trust_score' => 55.00];
        foreach (self::COUNTERS as $column) {
            $pages['scored_' . $column] = [$column => 1];
        }
        // Claimed and watched, each alone (no score signal at all).
        $pages['claimed']         = [];
        $pages['claimed_creator'] = [];
        $pages['watched']         = ['follower_count' => 2];
        // Look-alikes that must NOT lead.
        $pages['claimed_pending'] = [];
        $pages['team_role_only']  = [];
        $pages['quiet_flag_only'] = ['has_verified_claim' => 1];
        $pages['quiet_neutral']   = ['trust_score' => 50.00];
        $pages['quiet_a']         = [];
        $pages['quiet_b']         = [];

        $this->active = array_values(array_filter(
            array_keys($pages),
            static fn (string $label): bool => str_starts_with($label, 'scored_')
                || in_array($label, ['claimed', 'claimed_creator', 'watched'], true)
        ));
        $this->quiet = array_values(array_diff(array_keys($pages), $this->active));

        global $wpdb;
        $id   = self::LOW;
        $day  = 1;
        foreach ($pages as $label => $columns) {
            $id++;
            $day++;
            $this->ids[$label] = $id;
            self::assertNotFalse(
                $wpdb->insert($wpdb->posts, [
                    'ID'          => $id,
                    'post_title'  => 'ActiveFirstFixture ' . $label,
                    'post_name'   => 'active-first-' . $id,
                    'post_type'   => 'peepso-page',
                    'post_status' => 'publish',
                    'post_date'   => sprintf('2026-02-%02d 00:00:00', $day),
                ]),
                'page fixture: ' . $wpdb->last_error
            );
            self::assertNotFalse(
                $wpdb->insert(TableRegistry::pageReadModel(), ['page_id' => $id, 'page_type' => 'validator'] + $columns),
                'read-model fixture: ' . $wpdb->last_error
            );
        }

        foreach ([
            ['claimed', 'operator', 'verified'],
            ['claimed_creator', 'creator', 'verified'],
            ['claimed_pending', 'operator', 'pending'],
            // VERIFIED, so only the role filter keeps it from leading.
            ['team_role_only', 'administrator', 'verified'],
        ] as $n => [$label, $role, $status]) {
            self::assertNotFalse(
                $wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
                    'user_id'        => 994900 + $n,
                    'entity_type'    => 'page',
                    'entity_id'      => $this->ids[$label],
                    'wallet_address' => 'fixture' . $n,
                    'chain_id'       => 1,
                    'claim_role'     => $role,
                    'status'         => $status,
                ]),
                'claim fixture: ' . $wpdb->last_error
            );
        }

        // ⚠ Asserted, not assumed.
        self::assertSame(
            count($pages),
            (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'peepso-page' AND ID BETWEEN %d AND %d",
                self::LOW, self::HIGH
            )),
            'fixture precondition: every page was inserted'
        );
    }

    /**
     * Six validator pages whose NAME and ACTIVITY are set independently.
     * Ids rise in the order listed, dates likewise, so the newest-id tiebreak
     * is the OPPOSITE of the expected ranking order wherever it could mask it.
     */
    private function seedTiers(): void
    {
        global $wpdb;

        // label => [moniker, read-model columns]. A blank moniker is unnamed.
        $pages = [
            'active_named_a'   => ['Tier Alpha', ['endorsement_count' => 1]],
            'active_named_b'   => ['Tier Beta', ['follower_count' => 1]],
            'active_unnamed'   => ['', ['endorsement_count' => 1]],
            'quiet_named'      => ['Tier Delta', ['confidence_score' => 1.00]],
            'quiet_unnamed_hi' => ['', ['confidence_score' => 1.00]],
            'quiet_unnamed_lo' => ['', []],
        ];

        $id  = self::TIER_LOW;
        $day = 1;
        foreach ($pages as $label => [$moniker, $columns]) {
            $id++;
            $day++;
            $this->tierIds[$label] = $id;
            self::assertNotFalse($wpdb->insert($wpdb->posts, [
                'ID'          => $id,
                'post_title'  => self::TIER_SEARCH . ' ' . $label,
                'post_name'   => 'active-first-tier-' . $id,
                'post_type'   => 'peepso-page',
                'post_status' => 'publish',
                'post_date'   => sprintf('2026-03-%02d 00:00:00', $day),
            ]), 'tier page fixture: ' . $wpdb->last_error);
            self::assertNotFalse(
                $wpdb->insert(TableRegistry::pageReadModel(), ['page_id' => $id, 'page_type' => 'validator'] + $columns),
                'tier read-model fixture: ' . $wpdb->last_error
            );
            self::assertNotFalse($wpdb->insert(ValidatorRepository::table(), [
                'operator_address' => self::TIER_ADDRESS . $id,
                'chain_id'         => $this->chainId,
                'moniker'          => $moniker,
                'status'           => 'active',
                'expires_at'       => '2030-01-01 00:00:00',
            ]), 'tier validator fixture: ' . $wpdb->last_error);
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
                'post_id' => $id, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $wpdb->insert_id,
            ]), 'tier meta fixture: ' . $wpdb->last_error);
        }

        // ⚠ Asserted, not assumed: the fixtures are what the names say.
        self::assertSame(
            3,
            (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM `" . ValidatorRepository::table() . "` WHERE operator_address LIKE %s AND TRIM(moniker) = ''",
                self::TIER_ADDRESS . '%'
            )),
            'fixture precondition: exactly three unnamed validators'
        );
    }

    private function purge(): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id BETWEEN %d AND %d", self::TIER_LOW, self::TIER_LOW + 49));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID BETWEEN %d AND %d", self::TIER_LOW, self::TIER_LOW + 49));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . TableRegistry::pageReadModel() . '` WHERE page_id BETWEEN %d AND %d', self::TIER_LOW, self::TIER_LOW + 49));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ValidatorRepository::table() . '` WHERE operator_address LIKE %s', self::TIER_ADDRESS . '%'));

        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID BETWEEN %d AND %d", self::LOW, self::HIGH));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . TableRegistry::pageReadModel() . '` WHERE page_id BETWEEN %d AND %d', self::LOW, self::HIGH));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$wpdb->prefix}bcc_onchain_claims` WHERE entity_type = 'page' AND entity_id BETWEEN %d AND %d",
            self::LOW, self::HIGH
        ));
    }
}
