<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\SolanaVoteRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\ChainRefreshService;
use BCC\Trust\Onchain\Services\SolanaIdentityChange;
use BCC\Trust\Onchain\Services\SolanaVoteGate;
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
#[CoversClass(ValidatorRepository::class)]
final class SolanaRowFollowsVoteAccountIntegrationTest extends TestCase
{
    /** The stored history: epoch 1128 finished at 700. */
    private const HISTORY = [[1127, 600, 500], [1128, 700, 600], [1129, 750, 700]];

    /** A history that is not the stored one. */
    private const OTHER_HISTORY = [[1129, 40, 0]];

    private const PAGE = 976201;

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
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->now = gmdate('Y-m-d H:i:s');
        $this->cleanUp();

        $GLOBALS['wpdb']->insert(ChainRepository::table(), ['slug' => 'vote-solana', 'name' => 'Vote Solana', 'chain_type' => 'solana', 'is_active' => 1]);
        $this->chainId = (int) $GLOBALS['wpdb']->insert_id;
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        global $wpdb;
        $validators = ValidatorRepository::table();
        $chains     = ChainRepository::table();
        $wpdb->query('DELETE FROM `' . SolanaVoteRepository::table() . '`');
        $wpdb->query("DELETE FROM `{$validators}` WHERE chain_id IN (SELECT id FROM `{$chains}` WHERE slug = 'vote-solana')");
        $wpdb->query("DELETE FROM `{$chains}` WHERE slug = 'vote-solana'");
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d", self::PAGE));
        $wpdb->query('DELETE FROM `' . ClaimRepository::table() . '` WHERE user_id = 976001');
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_trust_activity` WHERE action = '" . SolanaIdentityChange::AUDIT_ACTION . "'");
        delete_option(SolanaVoteGate::BRAKE_OPTION);
        delete_option(SolanaVoteGate::UNREADABLE_OPTION);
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
}
