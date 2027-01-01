<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\FormerAddressRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\SolanaVoteRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\ChainRefreshService;
use BCC\Trust\Onchain\Services\ClaimReverifySweepService;
use BCC\Trust\Onchain\Services\SolanaIdentityChange;
use BCC\Trust\Onchain\Services\SolanaVoteGate;
use BCC\Trust\Onchain\Support\ProviderRequestBudget;
use BCC\Trust\Onchain\Support\SolanaRowDecision;
use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A stored Solana validator is its vote account, against a real database: the
 * gate every list passes, the repository's writes, the questions to the two
 * services, and the staff button. {@see SolanaRowDecision} has its own unit
 * test for the rule, line by line.
 *
 * Only the RPC wire is scripted. Separate processes: it must not leak.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(SolanaVoteGate::class)]
#[CoversClass(SolanaVoteRepository::class)]
#[CoversClass(SolanaIdentityChange::class)]
#[CoversClass(FormerAddressRepository::class)]
#[CoversClass(ValidatorRepository::class)]
final class SolanaRowFollowsVoteAccountIntegrationTest extends TestCase
{
    /** The stored history: epoch 1128 finished at 700. */
    private const HISTORY = [[1127, 600, 500], [1128, 700, 600], [1129, 750, 700]];

    /** A history that is not the stored one. */
    private const OTHER_HISTORY = [[1129, 40, 0]];

    private const PAGE = 976201;

    /** Its own: other suites drop columns from the shared wp_posts. */
    private const POSTS = 'wp_bcc_vote_account_posts';

    private string $sharedPosts = '';

    private int $chainId = 0;
    private string $now  = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/blockchain-query-role-stub.php';
        require_once dirname(__DIR__) . '/Stubs/page-claim-endpoint-stubs.php';
        if (!defined('BCC_HELIUS_RPC_URL')) {
            define('BCC_HELIUS_RPC_URL', 'https://mainnet.helius-rpc.test/?api-key=TESTKEY');
        }
        if (!class_exists('\BCC\Core\Http\SafeHttpClient', false)) {
            eval('namespace BCC\Core\Http; final class SafeHttpClient { public static function prepareArgs(string $url, array $args = []) { return $args; } }');
        }
        if (!function_exists('wp_remote_post')) {
            eval('function wp_remote_post(string $url, array $args = []) { return \BCC\Trust\Tests\Integration\SolanaRowFollowsVoteAccountIntegrationTest::wire($url, (string) ($args["body"] ?? "")); }');
            eval('function wp_remote_retrieve_body($r): string { return is_array($r) ? (string) ($r["body"] ?? "") : ""; }');
            eval('function wp_remote_retrieve_response_code($r) { return is_array($r) ? (int) ($r["response"]["code"] ?? 0) : ""; }');
            eval('function wp_remote_retrieve_header($r, string $h) { return ""; }');
        }
        $GLOBALS['__vote_wire']        = [];
        $GLOBALS['__vote_reads']       = [];
        $GLOBALS['__bcc_current_user'] = 976001;
        if (!function_exists('clean_post_cache')) {
            eval('function clean_post_cache($post): void { $GLOBALS["__vote_account_cleaned"][] = (int) $post; }');
        }
        $GLOBALS['__vote_account_cleaned'] = [];
        $GLOBALS['wpdb']->clearFaultInjection();
        $GLOBALS['wpdb']->query('DROP TABLE IF EXISTS `' . self::POSTS . '`');
        self::assertNotFalse($GLOBALS['wpdb']->query('CREATE TABLE `' . self::POSTS . "` (
            ID BIGINT UNSIGNED NOT NULL, post_title TEXT NOT NULL, post_name VARCHAR(200) NOT NULL DEFAULT '',
            post_author BIGINT UNSIGNED NOT NULL DEFAULT 0, post_type VARCHAR(20) NOT NULL DEFAULT 'post', PRIMARY KEY (ID)
        ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"), $GLOBALS['wpdb']->last_error);
        $this->sharedPosts      = $GLOBALS['wpdb']->posts;
        $GLOBALS['wpdb']->posts = self::POSTS;
        $this->now = gmdate('Y-m-d H:i:s');
        $this->cleanUp();

        $GLOBALS['wpdb']->insert(ChainRepository::table(), ['slug' => 'vote-solana', 'name' => 'Vote Solana', 'chain_type' => 'solana', 'is_active' => 1]);
        $this->chainId = (int) $GLOBALS['wpdb']->insert_id;
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->cleanUp();
        $GLOBALS['wpdb']->query('DROP TABLE IF EXISTS `' . self::POSTS . '`');
        $GLOBALS['wpdb']->posts = $this->sharedPosts;
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        global $wpdb;
        $validators = ValidatorRepository::table();
        $chains     = ChainRepository::table();
        $wpdb->query('DELETE FROM `' . SolanaVoteRepository::table() . '`');
        $wpdb->query('DELETE FROM `' . FormerAddressRepository::table() . '`');
        $wpdb->query("DELETE FROM `{$validators}` WHERE chain_id IN (SELECT id FROM `{$chains}` WHERE slug = 'vote-solana')");
        $wpdb->query("DELETE FROM `{$chains}` WHERE slug = 'vote-solana'");
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d", self::PAGE));
        $wpdb->query('DELETE FROM `' . ClaimRepository::table() . '` WHERE user_id = 976001');
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_trust_activity` WHERE action = '" . SolanaIdentityChange::AUDIT_ACTION . "'");
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_trust_activity_archive` WHERE action = '" . SolanaIdentityChange::AUDIT_ACTION . "'");
        delete_option(SolanaVoteGate::BRAKE_OPTION);
        delete_option(SolanaVoteGate::UNREADABLE_OPTION);
        delete_option(SolanaVoteGate::HELD_BACK_OPTION);
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_wallet_links` WHERE user_id = 976001");
        delete_option(ValidatorIndexCleanRuns::OPTION);
    }

    // ── fixtures ───────────────────────────────────────────────────────

    /** The two services: who holds an account, and its history, per service. @return mixed */
    public static function wire(string $url, string $body)
    {
        $account = (string) (json_decode($body, true)['params'][0] ?? '');
        $service = str_contains($url, 'helius-rpc.test') ? 0 : 1;
        $GLOBALS['__vote_reads'][] = $account;
        $answer = $GLOBALS['__vote_wire'][$account][$service] ?? null;
        if ($answer === null) {
            return new \WP_Error('http_request_failed', 'unscripted');
        }
        [$node, $history] = $answer;

        return ['response' => ['code' => 200], 'headers' => [], 'body' => (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'context' => ['slot' => 1],
            'value'   => ['owner' => 'Vote111111111111111111111111111111111111111', 'data' => ['program' => 'vote', 'parsed' => ['type' => 'vote', 'info' => [
                'authorizedWithdrawer' => self::a('W'), 'nodePubkey' => $node,
                'epochCredits'         => array_map(static fn (array $e): array => ['epoch' => $e[0], 'credits' => (string) $e[1], 'previousCredits' => (string) $e[2]], $history),
            ]]]],
        ]])];
    }

    /** An address: one base58 letter, 44 times. */
    private static function a(string $letter): string
    {
        return str_repeat($letter, 44);
    }

    /**
     * @param list<array{0: int, 1: int, 2: int}>|null $first
     * @param list<array{0: int, 1: int, 2: int}>|null $second null: this service gives no answer
     */
    private static function services(string $vote, string $node, ?array $first, ?array $second): void
    {
        $GLOBALS['__vote_wire'][self::a($vote)] = array_map(
            static fn (?array $history): ?array => $history === null ? null : [self::a($node), $history],
            [$first, $second]
        );
    }

    /**
     * @param list<array{0: int, 1: int, 2: int}> $history
     * @return array<string, mixed> a list entry, as the fetcher returns it
     */
    private function entry(string $node, string $vote, array $history = self::HISTORY, float $stake = 200.0, ?string $name = null): array
    {
        return [
            'operator_address' => self::a($node), 'chain_id' => $this->chainId, 'moniker' => $name ?? 'Listed ' . $node,
            'status' => 'active', 'commission_rate' => 5.0, 'total_stake' => $stake, 'jailed_count' => 0, 'voting_power_rank' => 1,
            'vote_account' => self::a($vote), 'own_vote_account' => self::a($vote), 'epoch_credits' => $history, 'name_published' => true,
        ];
    }

    /**
     * A stored validator with a page, listed a day ago.
     *
     * @param array<string, mixed> $state columns of its history row; ['none' => true] for no row
     */
    private function stored(string $node, ?string $vote, array $state = [], bool $page = true, string $name = 'Stored name'): int
    {
        global $wpdb;
        $ok = $wpdb->insert(ValidatorRepository::table(), [
            'operator_address' => self::a($node), 'chain_id' => $this->chainId, 'moniker' => $name, 'status' => 'active',
            'commission_rate' => 5.0, 'total_stake' => 100.0, 'jailed_count' => 0, 'voting_power_rank' => 1,
            'fetched_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
            'last_indexed_at' => gmdate('Y-m-d H:i:s', time() - 86400),
        ] + ($vote === null ? [] : ['vote_account' => self::a($vote)]));
        self::assertNotFalse($ok, $wpdb->last_error);
        $id = (int) $wpdb->insert_id;
        if (!isset($state['none'])) {
            $known = $vote === null ? [] : ['vote_account' => self::a($vote), 'epoch' => 1128, 'credits' => 700];
            SolanaVoteRepository::save([$id => array_replace(SolanaRowDecision::EMPTY_STATE, $known, $state)]);
        }
        if ($page) {
            $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $id]);
        }

        return $id;
    }

    /**
     * What the index run does with a list.
     *
     * @param list<array<string, mixed>> $list
     * @return bool did the gate brake?
     */
    private function run_(array $list, bool $clean = true, bool $addNew = true): bool
    {
        $gate = SolanaVoteGate::pass($this->chainId, $list, $clean, $addNew, $this->now);
        ValidatorRepository::bulkUpsert($gate->validators(), 3600);
        if ($clean) {
            ValidatorIndexCleanRuns::record($this->chainId, $this->now);
        }
        $gate->settle();

        return $gate->braked();
    }

    /** @return array{0: string, 1: string|null, 2: string, 3: float} identity, vote account, name, stake; addresses by letter */
    private function row(int $id): array
    {
        $row = $GLOBALS['wpdb']->get_row('SELECT operator_address, vote_account, moniker, total_stake FROM `' . ValidatorRepository::table() . '` WHERE id = ' . $id);

        return [$row->operator_address[0], $row->vote_account === null ? null : $row->vote_account[0], (string) $row->moniker, (float) $row->total_stake];
    }

    /** @return array{0: string|null, 1: string|null} */
    private static function case_(int $id): array
    {
        $state = SolanaVoteRepository::find($id)['state'] ?? SolanaRowDecision::EMPTY_STATE;

        return [$state['case_kind'], $state['case_state']];
    }

    private function countRows(): int
    {
        return (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . ValidatorRepository::table() . '` WHERE chain_id = ' . $this->chainId);
    }

    /** @return list<object> */
    private static function log(): array
    {
        global $wpdb;

        return $wpdb->get_results("SELECT target_id, meta FROM `{$wpdb->prefix}bcc_trust_activity` WHERE action = '" . SolanaIdentityChange::AUDIT_ACTION . "'");
    }

    // ── what is stored ─────────────────────────────────────────────────

    public function testAStateIsReadBackAsItWasSaved(): void
    {
        $full = [
            'vote_account' => self::a('V'), 'epoch' => 1128, 'credits' => 9_000_000_000_000, 'case_kind' => 'new_identity', 'case_state' => 'waiting',
            'seen_identity' => self::a('N'), 'seen_vote' => self::a('V'), 'case_since' => '2026-12-28 08:00:00',
            'unclear_since' => '2026-12-27 08:00:00', 'checked_at' => '2026-12-30 08:00:00', 'keep_name' => true,
        ];
        $id = $this->stored('J', 'V', ['none' => true]);

        SolanaVoteRepository::save([$id => $full]);
        self::assertSame($full, SolanaVoteRepository::find($id)['state'] ?? null);
        self::assertSame($full, SolanaVoteRepository::rowsForChain($this->chainId)[0]['state']);

        SolanaVoteRepository::save([$id => SolanaRowDecision::EMPTY_STATE]);
        self::assertSame(SolanaRowDecision::EMPTY_STATE, SolanaVoteRepository::find($id)['state'] ?? null, 'every column can be emptied again');
        self::assertNull(SolanaVoteRepository::find($id + 1000));
    }

    /** Only a row nothing hangs on may take another account: a page, a claim in any state or a wallet protects it. */
    public function testWhatProtectsARow(): void
    {
        global $wpdb;
        $page  = $this->stored('J', 'V');
        $loose = $this->stored('K', 'X', page: false);
        $claim = $this->stored('L', 'Y', page: false);
        $link  = $this->stored('M', 'Z', page: false);
        $wpdb->insert(ClaimRepository::table(), ['user_id' => 976001, 'entity_type' => 'validator', 'entity_id' => $claim, 'wallet_address' => self::a('W'), 'chain_id' => $this->chainId, 'claim_role' => 'operator', 'status' => 'revoked']);
        self::assertSame('', $wpdb->last_error);
        $wpdb->update(ValidatorRepository::table(), ['wallet_link_id' => 5], ['id' => $link]);

        $ids = SolanaVoteRepository::protectedIds($this->chainId);
        ksort($ids);

        self::assertSame([$page, $claim, $link], array_keys($ids));
        self::assertArrayNotHasKey($loose, $ids);
    }

    public function testAFailedReadStopsTheListBeforeAnythingIsWritten(): void
    {
        $id = $this->stored('J', 'V');
        $GLOBALS['wpdb']->failQueriesMatching = '/bcc_onchain_solana_votes/';

        try {
            $this->run_([$this->entry('J', 'V')]);
            self::fail('the read failed');
        } catch (RepositoryReadFailure) {
            $GLOBALS['wpdb']->clearFaultInjection();
        }
        self::assertSame(100.0, $this->row($id)[3]);
    }

    // ── the list ───────────────────────────────────────────────────────

    public function testAnOrdinaryRunRefreshesStoresTheHistoryAndAddsTheNew(): void
    {
        $id = $this->stored('J', 'V', ['none' => true]);

        $this->run_([$this->entry('J', 'V'), $this->entry('K', 'X')]);

        self::assertSame(['J', 'V', 'Listed J', 200.0], $this->row($id));
        self::assertSame([1128, 700], array_values(array_slice(SolanaVoteRepository::find($id)['state'] ?? [], 1, 2)));
        self::assertSame(2, $this->countRows());

        $this->run_([$this->entry('J', 'V', [[1128, 700, 600], [1129, 780, 700], [1130, 790, 780]])]);

        $state = SolanaVoteRepository::find($id)['state'] ?? [];
        self::assertSame([1129, 780, null], [$state['epoch'], $state['credits'], $state['unclear_since']]);
    }

    /**
     * ⭐ The identity names another vote account and the stored one is gone:
     * the validator keeps its vote account and its figures, is held, and the
     * other account gets no second row while the identity is taken.
     */
    public function testAnotherAccountUnderTheIdentityTakesNothingOver(): void
    {
        $id = $this->stored('J', 'V');

        $this->run_([$this->entry('J', 'X', self::OTHER_HISTORY, 999.0, 'Another name')]);

        self::assertSame(['J', 'V', 'Stored name', 100.0], $this->row($id));
        self::assertSame(['other_vote', 'held'], self::case_($id));
        self::assertSame([$id => true], SolanaVoteRepository::blockedIds());
        self::assertSame(1, $this->countRows());

        $this->run_([$this->entry('J', 'V')]);
        self::assertSame([null, null], self::case_($id), 'the stored account is back, and goes on');
        self::assertSame(200.0, $this->row($id)[3]);
    }

    /** With nothing hanging on it there is nobody to protect: the row follows its identity. */
    public function testARowNothingHangsOnTakesTheNewAccount(): void
    {
        $id = $this->stored('J', 'V', page: false);

        $this->run_([$this->entry('J', 'X', stake: 999.0)]);

        self::assertSame(['J', 'X', 'Listed J', 999.0], $this->row($id));
        self::assertSame([null, null], self::case_($id));
    }

    /** ⭐ A list nobody could verify refreshes what is the same, and concludes nothing. */
    public function testAHalfListConcludesNothing(): void
    {
        $same  = $this->stored('J', 'V');
        $other = $this->stored('K', 'X', page: false);
        $moved = $this->stored('L', 'Y', page: false);

        $this->run_([$this->entry('J', 'V'), $this->entry('K', 'Z'), $this->entry('N', 'Y'), $this->entry('P', 'Q')], false, false);

        self::assertSame(200.0, $this->row($same)[3]);
        self::assertSame(['K', 'X', 'Stored name', 100.0], $this->row($other));
        self::assertSame(['L', 'Y', 'Stored name', 100.0], $this->row($moved));
        self::assertSame(3, $this->countRows());
        self::assertSame([[null, null], [null, null]], [self::case_($other), self::case_($moved)]);
    }

    // ── the two services ───────────────────────────────────────────────

    /**
     * What each service shows of an account whose history on the list is not
     * the stored one, and what becomes of the case.
     *
     * @return array<string, array{string, string, array{0: string|null, 1: string|null}}>
     */
    public static function bothServices(): array
    {
        return [
            'both show another history'  => ['other', 'other', ['history', 'held']],
            'both show the stored one'   => ['stored', 'stored', [null, null]],
            'only the first agrees'      => ['other', 'stored', ['history', 'suspected']],
            'only the second agrees'     => ['stored', 'other', ['history', 'suspected']],
            'one does not answer'        => ['other', 'none', ['history', 'suspected']],
        ];
    }

    /**
     * ⭐ An entry with another history takes nothing. Only both services
     * together confirm the suspicion or end it.
     *
     * @param array{0: string|null, 1: string|null} $case
     */
    #[DataProvider('bothServices')]
    public function testAnotherHistoryIsCheckedWithTwoServices(string $first, string $second, array $case): void
    {
        $shows = ['other' => self::OTHER_HISTORY, 'stored' => self::HISTORY, 'none' => null];
        self::services('V', 'J', $shows[$first], $shows[$second]);
        $id = $this->stored('J', 'V');

        $this->run_([$this->entry('J', 'V', self::OTHER_HISTORY, 999.0)]);

        self::assertSame(['J', 'V', 'Stored name', 100.0], $this->row($id));
        self::assertSame($case, self::case_($id));
        self::assertSame([1128, 700], [SolanaVoteRepository::find($id)['state']['epoch'] ?? null, SolanaVoteRepository::find($id)['state']['credits'] ?? null], 'what is stored is not replaced by it');
    }

    /** After days without a clean run the list no longer has the stored epoch; the services still do. */
    public function testALongGapIsClosedByTheTwoServices(): void
    {
        $long = [...self::HISTORY, [1130, 800, 750], [1136, 990, 950], [1137, 999, 990]];
        self::services('V', 'J', $long, [...array_slice($long, 0, -1), [1137, 996, 990]]);
        $id = $this->stored('J', 'V');

        $this->run_([$this->entry('J', 'V', [[1136, 990, 950], [1137, 999, 990]])]);

        $state = SolanaVoteRepository::find($id)['state'] ?? [];
        self::assertSame([1136, 990, null, null], [$state['epoch'], $state['credits'], $state['unclear_since'], $state['case_kind']]);
        self::assertSame(200.0, $this->row($id)[3], 'its figures went on');
    }

    /** More than one in ten: the list is at fault, so nobody is held and no service is asked. */
    public function testTheBrakeIsSetAndTakenOff(): void
    {
        $list = [];
        $ids  = [];
        foreach (str_split('ABCDEFGHJK') as $i => $letter) {
            $ids[]  = $this->stored($letter, strtolower($letter), page: $i === 0);
            $list[] = $this->entry($letter, strtolower($letter), self::OTHER_HISTORY);
        }
        $GLOBALS['wpdb']->query('UPDATE `' . ValidatorRepository::table() . '` SET wallet_link_id = id WHERE chain_id = ' . $this->chainId);

        self::assertTrue($this->run_($list));

        self::assertSame($this->now, get_option(SolanaVoteGate::BRAKE_OPTION)['since'] ?? null);
        self::assertSame([], $GLOBALS['__vote_reads']);
        self::assertSame(100.0, $this->row($ids[3])[3]);
        $health = SolanaVoteGate::contributeHealth([])['solana_vote_accounts'];
        self::assertSame([0, 10, 0, 0, $this->now], [$health['waiting'], $health['suspected'], $health['held'], $health['unclear'], $health['brake_since']]);

        self::assertFalse($this->run_(array_map(static fn (array $e): array => ['epoch_credits' => self::HISTORY] + $e, $list)));
        self::assertNull(get_option(SolanaVoteGate::BRAKE_OPTION, null));
        foreach ($ids as $id) {
            self::assertSame([[null, null], 200.0], [self::case_($id), $this->row($id)[3]], 'nobody is left behind');
        }
    }

    /** ⭐ A held validator whose own account is back after a long time: the services have the stored epoch, and the next run goes on. */
    public function testAHoldEndsWhenTheAccountIsBackAfterALongTime(): void
    {
        $long = [...self::HISTORY, [1136, 990, 950], [1137, 999, 990]];
        self::services('V', 'J', $long, $long);
        $id   = $this->stored('J', 'V', ['case_kind' => 'other_vote', 'case_state' => 'held', 'seen_identity' => self::a('J'), 'seen_vote' => self::a('X'), 'case_since' => $this->now]);
        $list = [$this->entry('J', 'V', array_slice($long, -2))];

        $this->run_($list);
        self::assertSame([['other_vote', 'held'], 100.0], [self::case_($id), $this->row($id)[3]], 'the list alone ends nothing');

        $this->run_($list);
        self::assertSame([[null, null], 200.0], [self::case_($id), $this->row($id)[3]]);
    }

    /** ⭐ A confirmed other history ends only when the list and both services show the stored one again. */
    public function testAConfirmedOtherHistoryEndsOnlyWithBothServices(): void
    {
        $id   = $this->stored('J', 'V', ['case_kind' => 'history', 'case_state' => 'held', 'seen_identity' => self::a('J'), 'seen_vote' => self::a('V'), 'case_since' => $this->now]);
        $list = [$this->entry('J', 'V')];

        self::services('V', 'J', self::HISTORY, self::OTHER_HISTORY);
        $this->run_($list);
        self::assertSame([['history', 'held'], 100.0], [self::case_($id), $this->row($id)[3]], 'one service is not enough');

        self::services('V', 'J', self::HISTORY, self::HISTORY);
        $this->run_($list);
        self::assertSame([[null, null], 100.0], [self::case_($id), $this->row($id)[3]]);
        $this->run_($list);
        self::assertSame(200.0, $this->row($id)[3], 'and the next run writes its figures');
    }

    /** The health block says how many histories the last clean run could not read. */
    public function testTheHealthBlockCountsUnreadableHistories(): void
    {
        $list = [['epoch_credits' => null] + $this->entry('J', 'V'), $this->entry('K', 'X')];

        $this->run_($list, clean: false);
        self::assertSame(0, SolanaVoteGate::contributeHealth([])['solana_vote_accounts']['unreadable']);
        $this->run_($list);
        self::assertSame(1, SolanaVoteGate::contributeHealth([])['solana_vote_accounts']['unreadable']);
        $this->run_([$this->entry('J', 'V'), $this->entry('K', 'X')]);
        self::assertSame(0, SolanaVoteGate::contributeHealth([])['solana_vote_accounts']['unreadable']);
    }

    /** ⭐ With an open case of any kind no logo is fetched: the stored identity may not be this validator's any more. */
    public function testAnOpenCaseFetchesNoLogo(): void
    {
        $this->stored('J', 'V', ['case_kind' => 'history', 'case_state' => 'suspected']);
        $this->stored('K', 'X', ['case_kind' => 'other_vote', 'case_state' => 'held'], false);
        $this->stored('L', 'Y', ['case_kind' => 'new_identity', 'case_state' => 'waiting'], false);
        $plain  = $this->stored('M', 'Z', ['none' => true], false);
        $normal = $this->stored('N', 'T', [], false);

        $rows = ValidatorRepository::logoFetchCandidates($this->chainId, array_map(self::a(...), ['J', 'K', 'L', 'M', 'N']), $this->now, 10);
        $ids  = array_map(static fn (object $r): int => (int) $r->id, $rows);
        sort($ids);

        self::assertSame([$plain, $normal], $ids);
    }

    // ── the staff list and its button ──────────────────────────────────

    /** The validator has a new identity address: it waits, and staff confirm it. */
    private function waiting(array $state = []): int
    {
        $id = $this->stored('J', 'V', $state);
        self::services('V', 'N', self::HISTORY, self::HISTORY);
        $this->run_([$this->entry('N', 'V')]);
        self::assertSame(['new_identity', 'waiting'], self::case_($id));

        return $id;
    }

    /** ⭐ Its page, name and vote account stay; only the address changes, and both addresses are in the staff log. */
    public function testAConfirmedIdentityChangesOnlyTheAddress(): void
    {
        $id = $this->waiting();
        self::assertSame(['J', 'V', 'Stored name', 200.0], $this->row($id), 'its own figures went on, without the other name');
        self::assertSame(1, $this->countRows());
        $cases = SolanaVoteRepository::openCases(SolanaVoteGate::unclearBefore(), true, 50);
        self::assertSame([[$id, self::a('J'), self::a('N'), $this->now]], array_map(static fn (array $c): array => [$c['validator_id'], $c['operator_address'], $c['seen_identity'], $c['since']], $cases));

        self::assertSame('changed', SolanaIdentityChange::confirm($id, self::a('N')));

        self::assertSame(['N', 'V', 'Stored name', 200.0], $this->row($id));
        self::assertSame([null, null], self::case_($id));
        self::assertSame([], SolanaVoteRepository::openCases(SolanaVoteGate::unclearBefore(), true, 50));
        $log = self::log();
        self::assertCount(1, $log);
        self::assertSame($id, (int) $log[0]->target_id);
        self::assertSame(
            ['previous_identity' => self::a('J'), 'new_identity' => self::a('N'), 'vote_account' => self::a('V')],
            array_intersect_key(json_decode((string) $log[0]->meta, true), ['previous_identity' => 1, 'new_identity' => 1, 'vote_account' => 1])
        );
        self::assertSame([[$id, 'J', 'staff']], self::former());
        self::assertSame('not_open', SolanaIdentityChange::confirm($id, self::a('N')), 'a second click finds no case');

        $unnamed = ['name_published' => false, 'moniker' => 'NNNNNN...NNNN'] + $this->entry('N', 'V');
        self::assertTrue(ValidatorRepository::enrichByOperator(['moniker' => 'NNNNNN...NNNN', 'keep_moniker' => true] + $this->entry('N', 'V'), 3600));
        self::assertSame('Stored name', $this->row($id)[2], 'also between two runs');
        $this->run_([$unnamed]);
        self::assertSame('Stored name', $this->row($id)[2], 'its name stays until the new address publishes one');
        $this->run_([$this->entry('N', 'V', name: 'New name')]);
        self::assertSame(['N', 'V', 'New name', 200.0], $this->row($id));
    }

    /** @return array<string, array{string}> what differs from a case that can be confirmed => the answer */
    public static function notConfirmed(): array
    {
        return [
            'another address was on the screen'  => ['not_open'],
            'the case is held'                   => ['not_open'],
            'another kind of case'               => ['not_open'],
            'the last clean run did not see it'  => ['not_fresh'],
            'the last clean run is too old'      => ['not_fresh'],
            'one service names the old address'  => ['not_confirmed'],
            'one service does not answer'        => ['not_confirmed'],
            'one service shows another history'  => ['history'],
            'another validator has the address'  => ['taken'],
        ];
    }

    #[DataProvider('notConfirmed')]
    public function testTheAddressIsNotChangedWhen(string $answer): void
    {
        $id   = $this->waiting();
        $seen = 'N';
        $wire = &$GLOBALS['__vote_wire'][self::a('V')];
        $old  = gmdate('Y-m-d H:i:s', time() - 9 * 3600);
        switch ($this->dataName()) {
            case 'another address was on the screen':
                $seen = 'P';
                break;
            case 'the case is held':
                $this->change($id, ['case_state' => 'held']);
                break;
            case 'another kind of case':
                $this->change($id, ['case_kind' => 'identity_taken']);
                break;
            case 'the last clean run did not see it':
                ValidatorIndexCleanRuns::record($this->chainId, gmdate('Y-m-d H:i:s', time() + 60));
                break;
            case 'the last clean run is too old':
                delete_option(ValidatorIndexCleanRuns::OPTION);
                ValidatorIndexCleanRuns::record($this->chainId, $old);
                $this->change($id, ['checked_at' => $old]);
                break;
            case 'one service names the old address':
                $wire[1][0] = self::a('J');
                break;
            case 'one service does not answer':
                $wire[0] = null;
                break;
            case 'one service shows another history':
                $wire[1][1] = self::OTHER_HISTORY;
                break;
            case 'another validator has the address':
                $this->stored('N', 'X', page: false);
                break;
        }

        self::assertSame($answer, SolanaIdentityChange::confirm($id, self::a($seen)));

        self::assertSame(['J', 'V'], array_slice($this->row($id), 0, 2));
        self::assertSame([], self::log());
    }

    /** @param array<string, mixed> $columns */
    private function change(int $id, array $columns): void
    {
        SolanaVoteRepository::save([$id => array_replace(SolanaVoteRepository::find($id)['state'] ?? SolanaRowDecision::EMPTY_STATE, $columns)]);
    }

    /** The case is looked at again under the lock: what changed while the services were asked counts. */
    public function testACaseThatChangedMeanwhileIsNotConfirmed(): void
    {
        $id   = $this->waiting();
        $real = $GLOBALS['wpdb'];
        // After the services answered: the row lock is the first thing asked for.
        $GLOBALS['wpdb'] = new class ($real, function () use ($id, $real): void {
            $GLOBALS['wpdb'] = $real;
            $real->query('UPDATE `' . SolanaVoteRepository::table() . "` SET case_state = 'held' WHERE validator_id = {$id}");
        }) {
            public function __construct(private readonly object $inner, private readonly \Closure $before) {}
            public function __call(string $name, array $args): mixed
            {
                if ($name === 'query' && str_contains((string) $args[0], 'FOR UPDATE')) {
                    ($this->before)();
                }

                return $this->inner->$name(...$args);
            }
            public function __get(string $name): mixed { return $this->inner->$name; }
            public function __set(string $name, mixed $value): void { $this->inner->$name = $value; }
            public function __isset(string $name): bool { return isset($this->inner->$name); }
        };

        self::assertSame('not_open', SolanaIdentityChange::confirm($id, self::a('N')));
        self::assertSame('J', $this->row($id)[0]);
    }

    /** With no history stored, both services must show one from before the day it was last listed. */
    public function testWithoutAStoredHistoryAnOlderOneIsNeeded(): void
    {
        $id = $this->waiting(['none' => true]);
        self::assertSame('history', SolanaIdentityChange::confirm($id, self::a('N')), 'three epochs could all be younger than that day');

        $old = [[1100, 90, 80], ...self::HISTORY];
        self::services('V', 'N', $old, self::HISTORY);
        self::assertSame('history', SolanaIdentityChange::confirm($id, self::a('N')), 'one service alone is not enough');

        self::services('V', 'N', $old, $old);
        self::assertSame('changed', SolanaIdentityChange::confirm($id, self::a('N')));
    }

    public function testTheButtonWaitsForTheRegularRefresh(): void
    {
        $id    = $this->waiting();
        $other = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        $lock = $other->real_escape_string(AdvisoryLock::nameOnServer(ChainRefreshService::INDEX_VALIDATORS_LOCK));
        self::assertSame('1', $other->query("SELECT GET_LOCK('{$lock}', 0)")->fetch_row()[0]);

        self::assertSame('running', SolanaIdentityChange::confirm($id, self::a('N')));
        self::assertSame('J', $this->row($id)[0]);

        $other->query("SELECT RELEASE_LOCK('{$lock}')");
        $other->close();
        self::assertSame('changed', SolanaIdentityChange::confirm($id, self::a('N')));
        self::assertTrue(AdvisoryLock::acquire(ChainRefreshService::INDEX_VALIDATORS_LOCK, 0), 'and gives the lock back');
        AdvisoryLock::release(ChainRefreshService::INDEX_VALIDATORS_LOCK);
    }

    /** ⭐ The write itself names the address and the vote account it was decided on. */
    public function testTheAddressIsOnlyWrittenOnWhatWasDecided(): void
    {
        $id = $this->stored('J', 'V');

        self::assertFalse(ValidatorRepository::changeIdentity($id, self::a('W'), self::a('J'), self::a('N')));
        self::assertFalse(ValidatorRepository::changeIdentity($id, self::a('V'), self::a('K'), self::a('N')));
        self::assertSame('J', $this->row($id)[0]);
        self::assertTrue(ValidatorRepository::changeIdentity($id, self::a('V'), self::a('J'), self::a('N')));
        self::assertSame('N', $this->row($id)[0]);
    }

    /** ⭐ No entry in the staff log, no change. */
    public function testWithoutALogEntryNothingChanges(): void
    {
        $id = $this->waiting();
        $GLOBALS['wpdb']->failQueriesMatching = '/INSERT INTO .*bcc_trust_activity/s';

        try {
            SolanaIdentityChange::confirm($id, self::a('N'));
            self::fail('the log entry could not be written');
        } catch (\RuntimeException) {
            self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
            $GLOBALS['wpdb']->clearFaultInjection();
        }
        self::assertSame('J', $this->row($id)[0]);
        self::assertSame(['new_identity', 'waiting'], self::case_($id));
    }

    /** What nobody could compare for too long is on the list; a shorter while isn't. */
    public function testAnOldOpenQuestionIsListed(): void
    {
        $long  = $this->stored('J', 'V', ['unclear_since' => gmdate('Y-m-d H:i:s', time() - 11 * 86400)]);
        $short = $this->stored('K', 'X', ['unclear_since' => gmdate('Y-m-d H:i:s', time() - 9 * 86400)], false);
        $held  = $this->stored('L', 'Y', ['case_kind' => 'other_vote', 'case_state' => 'held', 'case_since' => $this->now], false);
        $this->stored('M', 'Z', ['case_kind' => 'history', 'case_state' => 'suspected', 'case_since' => $this->now], false);

        $ids = static fn (bool $suspected): array => array_column(SolanaVoteRepository::openCases(SolanaVoteGate::unclearBefore(), $suspected, 50), 'validator_id');

        self::assertSame([$held, $long], $ids(false));
        self::assertCount(3, $ids(true));
        self::assertNotContains($short, $ids(true));
        self::assertSame(1, SolanaVoteRepository::counts(SolanaVoteGate::unclearBefore())['unclear']);
    }

    // ── the page's title ───────────────────────────────────────────────

    /** @return array<string, array{bool, string, string}> staff?, title before, title after */
    public static function titles(): array
    {
        $out   = [];
        $cases = [
            'the whole address'                => [self::a('J'), self::a('N')],
            'its short form'                   => ['JJJJJJ...JJJJ', 'NNNNNN...NNNN'],
            'its longer short form'            => ['JJJJJJJJ...JJJJ', 'NNNNNNNN...NNNN'],
            'a name'                           => ['My validator', 'My validator'],
            'a name with the address in it'    => ['JJJJJJ...JJJJ Staking', 'JJJJJJ...JJJJ Staking'],
            'another short form'               => ['JJJJJ...JJJJ', 'JJJJJ...JJJJ'],
            'the short form in small letters'  => ['jjjjjj...jjjj', 'jjjjjj...jjjj'],
        ];
        foreach (self::ways() as $way => [$staff]) {
            foreach ($cases as $name => [$before, $after]) {
                $out[$way . ': ' . $name] = [$staff, $before, $after];
            }
        }

        return $out;
    }

    private function page(string $title): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => self::PAGE, 'post_title' => $title, 'post_name' => 'jjjjjj-jjjj', 'post_author' => 976001, 'post_type' => 'peepso-page',
        ]), $wpdb->last_error);
    }

    /** @return array{string, string, int} title, web address, author */
    private static function storedPage(): array
    {
        $row = $GLOBALS['wpdb']->get_row('SELECT post_title, post_name, post_author FROM `' . self::POSTS . '` WHERE ID = ' . self::PAGE);

        return [(string) $row->post_title, (string) $row->post_name, (int) $row->post_author];
    }

    /** ⭐ A title that is exactly a form of the old address gets the same form of the new one, on a page with an owner too. Every other title stays. */
    #[DataProvider('titles')]
    public function testATitleThatIsOnlyTheOldAddressFollows(bool $staff, string $before, string $after): void
    {
        $this->page($before);
        $id = $this->waiting();
        self::assertSame($before, self::storedPage()[0], 'an open case changes no title');
        $GLOBALS['__vote_account_cleaned'] = [];

        $staff ? self::assertSame('changed', SolanaIdentityChange::confirm($id, self::a('N'))) : $this->laterRun([$this->entry('N', 'V')]);

        self::assertSame('N', $this->row($id)[0]);
        self::assertSame([$after, 'jjjjjj-jjjj', 976001], self::storedPage());
        self::assertSame($before === $after ? [] : [self::PAGE], $GLOBALS['__vote_account_cleaned']);
    }

    /** ⭐ The address and the title change together or not at all. */
    #[DataProvider('ways')]
    public function testWithoutTheTitleNothingChanges(bool $staff): void
    {
        $this->page('JJJJJJ...JJJJ');
        $id = $this->waiting();
        $GLOBALS['wpdb']->failQueriesMatching = '/UPDATE .*' . self::POSTS . '/s';

        try {
            $staff ? SolanaIdentityChange::confirm($id, self::a('N')) : $this->laterRun([$this->entry('N', 'V')]);
            self::assertFalse($staff);
        } catch (\RuntimeException) {
            self::assertTrue($staff);
        }
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertSame(['J', 'JJJJJJ...JJJJ'], [$this->row($id)[0], self::storedPage()[0]]);
        self::assertSame([[], []], [self::former(), self::log()]);
    }

    // ── the run follows by itself ──────────────────────────────────────

    /** The next run, four hours later. @param list<array<string, mixed>> $list */
    private function laterRun(array $list, bool $clean = true): void
    {
        $this->now = gmdate('Y-m-d H:i:s', (int) strtotime($this->now . ' UTC') + 4 * 3600);
        $this->run_($list, $clean);
    }

    /** @return list<array{0: int, 1: string, 2: string}> validator, former address by letter, who changed it */
    private static function former(): array
    {
        return array_map(
            static fn (object $r): array => [(int) $r->validator_id, $r->address[0], (string) $r->changed_by],
            $GLOBALS['wpdb']->get_results('SELECT validator_id, address, changed_by FROM `' . FormerAddressRepository::table() . '` ORDER BY changed_at, validator_id')
        );
    }

    /** ⭐ Seen in two clean runs and confirmed by both services: the address changes, the rest stays, the former one is kept. */
    public function testTheSecondRunFollowsTheNewIdentity(): void
    {
        $id = $this->waiting();
        self::assertSame('J', $this->row($id)[0], 'the first run only opens the case');
        self::assertSame([], self::former());

        $this->laterRun([$this->entry('N', 'V')]);

        self::assertSame(['N', 'V', 'Stored name', 200.0], $this->row($id));
        self::assertSame([null, null], self::case_($id));
        self::assertSame([[$id, 'J', 'run']], self::former());
        self::assertSame([], self::log(), 'the staff log is for what staff did');
        self::assertSame([$id], FormerAddressRepository::validatorsOnceAt($this->chainId, self::a('J')));
        self::assertSame([], FormerAddressRepository::validatorsOnceAt($this->chainId + 1, self::a('J')));

        // And back again: its own former address is no obstacle.
        self::services('V', 'J', self::HISTORY, self::HISTORY);
        $this->laterRun([$this->entry('J', 'V')]);
        $this->laterRun([$this->entry('J', 'V')]);
        self::assertSame('J', $this->row($id)[0]);
        self::assertSame([$id], FormerAddressRepository::validatorsOnceAt($this->chainId, self::a('N')));
    }

    /** @return array<string, array{0: string}> what is different => the open case afterwards */
    public static function notByItself(): array
    {
        return [
            'the second list is not clean'          => ['new_identity'],
            'the brake is on'                       => ['new_identity'],
            'no history was stored'                 => ['new_identity'],
            'one service shows another history'     => ['new_identity'],
            'one service names the old address'     => ['new_identity'],
            'one service does not answer'           => ['new_identity'],
            'another address than the first time'   => ['new_identity'],
            'another validator once had it'         => ['new_identity'],
            'another validator has it now'          => ['identity_taken'],
        ];
    }

    #[DataProvider('notByItself')]
    public function testItStaysForStaffWhen(string $case): void
    {
        $id    = $this->waiting($this->dataName() === 'no history was stored' ? ['none' => true] : []);
        $list  = [$this->entry('N', 'V')];
        $clean = true;
        $wire  = &$GLOBALS['__vote_wire'][self::a('V')];
        switch ($this->dataName()) {
            case 'the second list is not clean':
                $clean = false;
                break;
            case 'the brake is on':
                foreach (str_split('ABCDEFGHKL') as $letter) {
                    $this->stored($letter, strtolower($letter));
                    $list[] = $this->entry($letter, strtolower($letter), self::OTHER_HISTORY);
                }
                break;
            case 'no history was stored':
                $list = [$this->entry('N', 'V', [[1129, 750, 700]])]; // nothing finished in it: still nothing to compare with
                break;
            case 'one service shows another history':
                $wire[1][1] = self::OTHER_HISTORY;
                break;
            case 'one service names the old address':
                $wire[1][0] = self::a('J');
                break;
            case 'one service does not answer':
                $wire[0] = null;
                break;
            case 'another address than the first time':
                self::services('V', 'P', self::HISTORY, self::HISTORY);
                $list = [$this->entry('P', 'V')];
                break;
            case 'another validator once had it':
                $other = $this->stored('K', 'X', page: false);
                FormerAddressRepository::add($other, $this->chainId, self::a('N'), 'staff');
                break;
            case 'another validator has it now':
                $this->stored('N', 'X', page: false);
                break;
        }

        $this->laterRun($list, $clean);

        self::assertSame(['J', 'V'], array_slice($this->row($id), 0, 2));
        self::assertSame([$case, 'waiting'], self::case_($id));
        self::assertNotContains([$id, 'J', 'run'], self::former());
        $cases = array_column(SolanaVoteRepository::openCases(SolanaVoteGate::unclearBefore(), true, 50), 'former_of', 'validator_id');
        self::assertSame($this->dataName() === 'another validator once had it' ? 'Stored name' : null, $cases[$id], 'staff read why');
    }

    /** A list that is not clean changes no address, also one that a clean list of the same second has shown. */
    public function testAListThatIsNotCleanChangesNoAddress(): void
    {
        $id   = $this->waiting();
        $list = [$this->entry('N', 'V')];
        $wire = $GLOBALS['__vote_wire'][self::a('V')];
        $GLOBALS['__vote_wire'][self::a('V')][0] = null;
        $this->laterRun($list);
        $GLOBALS['__vote_wire'][self::a('V')] = $wire;

        $this->run_($list, false);
        self::assertSame('J', $this->row($id)[0]);

        $this->run_($list);
        self::assertSame('N', $this->row($id)[0], 'a clean one does');
    }

    /** Only what this run saw and an earlier one opened, with a stored history. The change asks again for itself. */
    public function testWhoTheRunTries(): void
    {
        $before = gmdate('Y-m-d H:i:s', time() - 4 * 3600);
        $case   = ['case_kind' => 'new_identity', 'case_state' => 'waiting', 'case_since' => $before, 'checked_at' => $this->now];
        $rows   = [
            'yes'                 => [],
            'opened by this run'  => ['case_since' => $this->now],
            'not seen this time'  => ['checked_at' => $before],
            'nothing stored'      => ['vote_account' => null, 'epoch' => null, 'credits' => null],
            'the address is taken' => ['case_kind' => 'identity_taken'],
            'held'                => ['case_state' => 'held'],
        ];
        $ids = [];
        foreach (array_keys($rows) as $i => $name) {
            $vote = chr(ord('a') + $i);
            $to   = chr(ord('P') + $i);
            $ids[$name] = $this->stored(chr(ord('A') + $i), $vote, $rows[$name] + $case + ['seen_identity' => self::a($to), 'seen_vote' => self::a($vote)], false);
            self::services($vote, $to, self::HISTORY, self::HISTORY);
        }

        self::assertSame([$ids['yes']], SolanaVoteRepository::seenAgain($this->chainId, $this->now, 50));
        self::assertSame([], SolanaVoteRepository::seenAgain($this->chainId + 1, $this->now, 50));
        foreach ($ids as $name => $id) {
            self::assertSame($name === 'yes', SolanaIdentityChange::byRun($id, $this->now), $name);
        }
        self::assertFalse(SolanaIdentityChange::byRun($id + 1000, $this->now), 'no such validator');
        self::assertSame([self::a('a'), self::a('d')], array_values(array_unique($GLOBALS['__vote_reads'])), 'no question about a case that is not open');
    }

    /** Five in a run: a page with an owner first, then the newest case. The rest follow in the next one. */
    public function testFiveInOneRunAndPagesWithAnOwnerFirst(): void
    {
        $since = static fn (int $days): string => gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $ids   = $list = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $i => $letter) {
            $to  = chr(ord('P') + $i);
            $ids[$letter] = $this->stored($letter, strtolower($letter), [
                'case_kind' => 'new_identity', 'case_state' => 'waiting', 'seen_identity' => self::a($to), 'seen_vote' => self::a(strtolower($letter)),
                'case_since' => $since($i + 1),
            ], false);
            $list[] = $this->entry($to, strtolower($letter));
            self::services(strtolower($letter), $to, self::HISTORY, self::HISTORY);
        }
        foreach (['G' => 'verified', 'F' => 'revoked'] as $letter => $status) {
            $GLOBALS['wpdb']->insert(ClaimRepository::table(), ['user_id' => 976001, 'entity_type' => 'validator', 'entity_id' => $ids[$letter], 'wallet_address' => self::a('W'), 'chain_id' => $this->chainId, 'claim_role' => 'operator', 'status' => $status]);
            self::assertSame('', $GLOBALS['wpdb']->last_error);
        }

        $this->run_($list);
        self::assertSame(['A', 'B', 'C', 'D', 'G'], array_column(self::former(), 1));

        $this->laterRun($list);
        self::assertSame([], array_diff(['E', 'F'], array_column(self::former(), 1)));
        self::assertCount(7, self::former());
    }

    /** @return array<string, array{bool}> */
    public static function ways(): array
    {
        return ['the staff button' => [true], 'the run' => [false]];
    }

    /** ⭐ Without its former address written down no validator gets a new one. */
    #[DataProvider('ways')]
    public function testWithoutTheFormerAddressNothingChanges(bool $staff): void
    {
        $id = $this->waiting();
        $GLOBALS['wpdb']->failQueriesMatching = '/INSERT INTO .*onchain_former_addresses/s';

        try {
            $staff ? SolanaIdentityChange::confirm($id, self::a('N')) : $this->laterRun([$this->entry('N', 'V')]);
            self::assertFalse($staff, 'the button says that it failed; the run goes on without it');
        } catch (\RuntimeException) {
            self::assertTrue($staff);
        }
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertSame('J', $this->row($id)[0]);
        self::assertSame(['new_identity', 'waiting'], self::case_($id));
        self::assertSame([[], []], [self::former(), self::log()]);
    }

    /** "Nobody had this address" is only believed when the question was answered. */
    public function testAFailedLookUpOfFormerAddressesIsNoAnswer(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = '/SELECT f\.address, f\.validator_id.*onchain_former_addresses/s';

        $this->expectException(RepositoryReadFailure::class);
        FormerAddressRepository::validatorsOnceAt($this->chainId, self::a('J'));
    }

    /** Staff read which other validator had the new address before: by its name, else its address. Its own former address names nobody. */
    public function testTheStaffListNamesWhoHadTheNewAddressBefore(): void
    {
        $ids = [];
        foreach (['own' => 'P', 'other' => 'Q', 'nameless' => 'R', 'gone' => 'S', 'nobody' => 'T'] as $who => $to) {
            $ids[$who] = $this->stored(chr(ord('A') + count($ids)), strtolower($to), ['case_kind' => 'new_identity', 'case_state' => 'waiting', 'case_since' => $this->now, 'seen_identity' => self::a($to), 'seen_vote' => self::a(strtolower($to))], false);
        }
        $other    = $this->stored('K', 'X', page: false, name: 'The other one');
        $nameless = $this->stored('L', 'Y', page: false, name: '');
        foreach ([[$ids['own'], 'P'], [$other, 'Q'], [$ids['other'], 'Q'], [$nameless, 'R'], [99999999, 'S'], [$other, 'W']] as [$id, $address]) {
            FormerAddressRepository::add($id, $this->chainId, self::a($address), 'run');
        }

        $named = array_column(SolanaVoteRepository::openCases(SolanaVoteGate::unclearBefore(), true, 50), 'former_of', 'validator_id');

        self::assertSame([null, 'The other one', self::a('L'), 'validator 99999999', null], array_map(static fn (int $id): ?string => $named[$id], array_values($ids)));
    }

    // ── a former address under another vote account ─────────────────────

    /** @return list<array{0: string, 1: string, 2: string, 3: string|null, 4: string}> name, identity, vote account, who had it, since */
    private static function heldBack(): array
    {
        return array_map(
            static fn (array $c): array => [(string) $c['moniker'], $c['seen_identity'][0] ?? '', $c['seen_vote'][0] ?? '', $c['former_of'], $c['since']],
            SolanaVoteGate::heldBack(get_option(SolanaVoteGate::HELD_BACK_OPTION, []))
        );
    }

    /** ⭐ It is no validator we know, and no new one by itself: no row and so no page, but staff see it for as long as it is listed. */
    public function testAFormerAddressUnderAnotherAccountIsForStaff(): void
    {
        $id   = $this->waiting();
        $mine = $this->entry('N', 'V', name: 'Mine');
        $this->laterRun([$mine]);
        self::assertSame([[$id, 'J', 'run']], self::former());
        $this->laterRun([$mine]);
        $list = [$mine, $this->entry('J', 'X', self::OTHER_HISTORY, 999.0, ' Another name '), $this->entry('K', 'Y')];

        $this->laterRun($list);
        $first = [['Another name', 'J', 'X', 'Mine', $this->now]];
        self::assertSame($first, self::heldBack());
        self::assertSame(2, $this->countRows(), 'K is new and was nobody\'s: added as ever');
        self::assertSame(['N', 'V', 'Mine', 200.0], $this->row($id));
        self::assertSame(1, SolanaVoteGate::contributeHealth([])['solana_vote_accounts']['held_back']);

        $this->laterRun($list);
        $this->run_($list, clean: false);
        self::assertSame($first, self::heldBack(), 'seen first then');
        self::assertSame(2, $this->countRows(), 'also a list without a baseline adds it not');
        $this->run_([$mine], addNew: false);
        self::assertSame($first, self::heldBack(), 'a list that adds nobody says nothing about it');

        $this->laterRun([$mine, $this->entry('P', 'X', self::OTHER_HISTORY), $this->entry('K', 'Y')]);
        self::assertSame([], self::heldBack());
        self::assertSame(3, $this->countRows(), 'under an address nobody had before it is a new validator');
    }

    /** With the brake on the list is not believed, so the staff list keeps what it had. */
    public function testTheBrakeLeavesTheHeldBackOnesAlone(): void
    {
        $gone = $this->stored('J', 'V', page: false);
        FormerAddressRepository::add($gone, $this->chainId, self::a('Z'), 'run');
        $list = [];
        foreach (str_split('ABCDEFGHKL') as $letter) {
            $this->stored($letter, strtolower($letter));
            $list[] = $this->entry($letter, strtolower($letter));
        }
        $this->run_([...$list, $this->entry('J', 'V'), $this->entry('Z', 'X')]);
        $before = self::heldBack();
        self::assertCount(1, $before);

        self::assertTrue($this->run_(array_map(static fn (array $e): array => ['epoch_credits' => self::OTHER_HISTORY] + $e, $list)));

        self::assertSame($before, self::heldBack());
    }

    /**
     * ⭐ A claim made with the identity key stays "nothing to say" after the
     * validator took a new identity; one made with that key later is compared
     * with the owner key. A wallet that never was its address, or
     * was another validator's, is still compared with the owner key.
     */
    public function testTheWeeklyCheckKnowsFormerAddresses(): void
    {
        global $wpdb;
        $id = $this->waiting();
        $this->laterRun([$this->entry('N', 'V')]);
        self::assertSame('N', $this->row($id)[0]);
        FormerAddressRepository::add($id + 1, $this->chainId, self::a('Q'), 'run');
        foreach (['J', 'K', 'Q', 'W'] as $letter) {
            $wpdb->insert($wpdb->prefix . 'bcc_wallet_links', ['user_id' => 976001, 'post_id' => 0, 'wallet_address' => self::a($letter), 'chain_id' => $this->chainId, 'wallet_type' => 'user', 'verified_at' => $this->now]);
            self::assertSame('', $wpdb->last_error);
        }
        $claim = ClaimRepository::upsert(976001, 'validator', $id, self::a('J'), $this->chainId, 'operator');
        self::assertIsArray($claim);
        $row = ClaimRepository::listVerifiedEntityClaimsAfter($claim['id'] - 1, 1)[0];
        self::assertSame(self::a('J'), $row->wallet_address);
        self::assertMatchesRegularExpression('/^20\d\d-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $row->verified_at);
        $decide = static function (string $wallet, string $claimedAt = '2020-01-01 00:00:00') use ($row): array {
            $GLOBALS['__vote_reads'] = [];
            $claim = clone $row;
            $claim->wallet_address = self::a($wallet);
            $claim->verified_at    = $claimedAt;

            return [...(new ClaimReverifySweepService())->decide($claim, new ProviderRequestBudget(10, 20)), $GLOBALS['__vote_reads'] !== []];
        };

        self::assertSame([ClaimReverifySweepService::UNKNOWN, 'owner_key_legacy_identity_wallet', false], $decide('J'));
        self::assertSame([ClaimReverifySweepService::REVOKE, 'owner_key_changed', true], $decide('K'));
        self::assertSame([ClaimReverifySweepService::REVOKE, 'owner_key_changed', true], $decide('Q'));
        self::assertSame(ClaimReverifySweepService::KEEP, $decide('W')[0]);

        // It left J just now. A claim from after that is read; once it has left J again, the later time counts.
        $read = [ClaimReverifySweepService::REVOKE, 'owner_key_changed', true];
        self::assertSame($read, $decide('J', '2098-01-01 00:00:00'));
        $wpdb->insert(FormerAddressRepository::table(), ['validator_id' => $id, 'address' => self::a('J'), 'changed_at' => '2099-01-01 00:00:00', 'chain_id' => $this->chainId, 'changed_by' => 'run']);
        self::assertSame([ClaimReverifySweepService::UNKNOWN, 'owner_key_legacy_identity_wallet', false], $decide('J', '2098-01-01 00:00:00'));
        self::assertSame($read, $decide('J', '2099-01-01 00:00:01'));

        $wpdb->failQueriesMatching = '/onchain_former_addresses/';
        self::assertSame([ClaimReverifySweepService::UNKNOWN, 'error', false], $decide('J'));
    }

    /** What staff confirmed before the table existed is copied from the staff log, the archive included, and only once. */
    public function testEarlierChangesAreCopiedFromTheStaffLog(): void
    {
        global $wpdb;
        require_once dirname(__DIR__, 2) . '/includes/database/migration-runner.php';
        require_once dirname(__DIR__, 2) . '/includes/database/copy-former-addresses.php';
        $id  = $this->stored('N', 'V');
        $new = $this->stored('M', 'X', page: false);
        self::assertNotNull(AuditLogger::logChecked(SolanaIdentityChange::AUDIT_ACTION, $id, ['previous_identity' => self::a('J'), 'new_identity' => self::a('N'), 'vote_account' => self::a('V')], 'validator'));
        $wpdb->query('INSERT INTO `' . TableRegistry::activityArchive() . '` (id, user_id, action, target_type, target_id, created_at, meta) VALUES (97620199, 1, \'' . SolanaIdentityChange::AUDIT_ACTION . "', 'validator', {$new}, '2026-08-01 10:00:00', '{\"previous_identity\":\"" . self::a('K') . "\"}')");
        self::assertSame('', $wpdb->last_error);

        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, bcc_onchain_copy_former_addresses());
        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, bcc_onchain_copy_former_addresses());

        self::assertSame([[$new, 'K', 'staff'], [$id, 'J', 'staff']], self::former());
        self::assertSame('2026-08-01 10:00:00', $wpdb->get_var('SELECT changed_at FROM `' . FormerAddressRepository::table() . "` WHERE validator_id = {$new}"));
        self::assertSame($this->chainId, (int) $wpdb->get_var('SELECT chain_id FROM `' . FormerAddressRepository::table() . "` WHERE validator_id = {$new}"));

        foreach (['/bcc_trust_activity_archive/', '/INSERT IGNORE INTO .*onchain_former_addresses/s'] as $fails) {
            $wpdb->failQueriesMatching = $fails;
            self::assertSame(BCC_TRUST_MIGRATION_INCOMPLETE, bcc_onchain_copy_former_addresses(), $fails);
            $wpdb->clearFaultInjection();
        }
        self::assertContains('bcc_onchain_copy_former_addresses', array_column(bcc_trust_pending_migrations(), 'callback'));
    }
}
