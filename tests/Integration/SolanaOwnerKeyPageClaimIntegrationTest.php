<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\REST\PagesEndpoint;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\SolanaVoteRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Services\ClaimService;
use BCC\Trust\Onchain\Services\PageOwnershipAligner;
use BCC\Trust\Onchain\Support\RelationshipLogAnchor;
use BCC\Trust\Onchain\Support\SolanaRowDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The Solana owner-key claim (rev 3.13 §3) end to end, through the real page
 * claim route and a real database. The only fakes are the RPC wire and the
 * route's own rate limiter (tests/Stubs/page-claim-endpoint-stubs.php).
 *
 *  - R4: a member holding the validator by its NODE key is let through both
 *    "already claimed" checks (the route's and the service's), and the owner
 *    key upgrades the claim in place.
 *  - R1: the owner key replaces another member's node-key ownership.
 *  - An owner key the endpoints cannot settle is a 503 that changes nothing.
 *  - R5: the identity key itself, linked as a wallet, proves nothing.
 *  - A settled answer from the last minute is reused: no second read.
 *  - The vote account must still be the one BCC stored, by its credit history,
 *    when the chain is asked and again when the claim is written.
 *
 * Separate processes: the wire and the endpoint constant must not leak.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(PagesEndpoint::class)]
#[CoversClass(ClaimService::class)]
final class SolanaOwnerKeyPageClaimIntegrationTest extends TestCase
{
    private const USER  = 974001;
    private const OTHER = 974002;
    private const PAGE  = 974101;
    private const VOTE  = 'VVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVV';
    private const NODE  = 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN';
    private const OWNER = 'WWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWW';
    private const ELSE  = 'XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX';

    private int $chainId     = 0;
    private int $validatorId = 0;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/blockchain-query-role-stub.php';
        require_once dirname(__DIR__) . '/Stubs/page-claim-endpoint-stubs.php';
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'owner-key-claim-test-key'); // the relationship log is hash-chained
        }
        if (!defined('BCC_HELIUS_RPC_URL')) {
            define('BCC_HELIUS_RPC_URL', 'https://mainnet.helius-rpc.test/?api-key=TESTKEY');
        }
        if (!class_exists('\BCC\Core\Http\SafeHttpClient', false)) {
            // A pass-through: the SSRF pinning resolves hosts and has its own
            // suite; here the scripted wire is the only thing faked below the
            // real fetcher and ApiRetry.
            eval('namespace BCC\Core\Http; final class SafeHttpClient { public static function prepareArgs(string $url, array $args = []) { return $args; } }');
        }
        if (!function_exists('wp_remote_post')) {
            // The RPC wire: each URL is answered by the first scripted needle it contains.
            eval('function wp_remote_post(string $url, array $args = []) { $GLOBALS["__s2_reads"][] = [$url, (string) ($args["body"] ?? "")]; if ($GLOBALS["__s2_during"] !== null) { ($GLOBALS["__s2_during"])(); } foreach ($GLOBALS["__s2_wire"] as [$needle, $body]) { if (str_contains($url, $needle)) { return ["response" => ["code" => 200], "body" => $body, "headers" => []]; } } return new \WP_Error("http_request_failed", "unscripted"); }');
            eval('function wp_remote_retrieve_body($r): string { return is_array($r) ? (string) ($r["body"] ?? "") : ""; }');
            eval('function wp_remote_retrieve_response_code($r) { return is_array($r) ? (int) ($r["response"]["code"] ?? 0) : ""; }');
            eval('function wp_remote_retrieve_header($r, string $h) { return ""; }');
        }
        $GLOBALS['__s2_wire']          = [];
        $GLOBALS['__s2_reads']         = [];
        $GLOBALS['__s2_during']        = null;
        $GLOBALS['__bcc_actions']      = [];
        $GLOBALS['__bcc_posts']        = [];
        $GLOBALS['__bcc_current_user'] = self::USER;
        $GLOBALS['__bcc_bqs_roles']    = [];
        $GLOBALS['__bcc_bqs_calls']    = [];
        $GLOBALS['bcc_scheduled']      = [];
        $this->cleanUp();

        global $wpdb;
        $wpdb->insert(ChainRepository::table(), ['slug' => 's2-solana', 'name' => 'Solana S2', 'chain_type' => 'solana']);
        $this->chainId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => self::NODE, 'vote_account' => self::VOTE, 'chain_id' => $this->chainId,
            'moniker' => 'S2 Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $this->validatorId = (int) $wpdb->insert_id;
        $this->storedState([]);
        $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validatorId]);

        $post              = new \WP_Post();
        $post->ID          = self::PAGE;
        $post->post_type   = 'peepso-page';
        $post->post_status = 'publish';
        $post->post_author = 0;
        $GLOBALS['__bcc_posts'][self::PAGE] = $post;
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ClaimRepository::table() . '` WHERE user_id IN (%d, %d)', self::USER, self::OTHER));
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->prefix}bcc_wallet_links` WHERE user_id IN (%d, %d)", self::USER, self::OTHER));
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE moniker = 'S2 Fixture'");
        $wpdb->query('DELETE FROM `' . SolanaVoteRepository::table() . '`');
        $wpdb->query('DELETE FROM `' . ChainRepository::table() . "` WHERE slug = 's2-solana'");
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d", self::PAGE));
        $wpdb->query('DELETE FROM `' . Log::table() . '`');
        delete_option(RelationshipLogAnchor::OPTION);
        delete_option(PageOwnershipAligner::PENDING);
    }

    /**
     * The stored credit history and case of the validator: one the chain's
     * answer goes on from, unless a test says otherwise.
     *
     * @param array<string, mixed> $columns
     */
    private function storedState(array $columns): void
    {
        SolanaVoteRepository::save([$this->validatorId => array_replace(
            SolanaRowDecision::EMPTY_STATE,
            ['vote_account' => self::VOTE, 'epoch' => 899, 'credits' => 5000],
            $columns
        )]);
    }

    /**
     * Both endpoints name $withdrawer (and the stored identity) for the vote account.
     *
     * @param list<array{0: int, 1: int, 2: int}> $credits epoch, total, total before
     */
    private static function chainSays(string $withdrawer, ?string $publicWithdrawer = null, array $credits = [[899, 5000, 4000], [900, 5400, 5000]]): void
    {
        $credits = array_map(static fn (array $e): array => ['epoch' => $e[0], 'credits' => (string) $e[1], 'previousCredits' => (string) $e[2]], $credits);
        foreach (['helius-rpc.test' => $withdrawer, 'mainnet-beta' => $publicWithdrawer ?? $withdrawer] as $needle => $w) {
            $GLOBALS['__s2_wire'][] = [$needle, (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
                'context' => ['slot' => 300000000],
                'value'   => [
                    'data'       => ['parsed' => ['info' => ['authorizedWithdrawer' => $w, 'nodePubkey' => self::NODE, 'commission' => 5, 'epochCredits' => $credits], 'type' => 'vote'], 'program' => 'vote', 'space' => 3762],
                    'executable' => false, 'lamports' => 27074400, 'owner' => 'Vote111111111111111111111111111111111111111', 'rentEpoch' => 0,
                ],
            ]])];
        }
    }

    private function linkWallet(int $userId, string $address): void
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id' => $userId, 'post_id' => 0, 'wallet_address' => $address, 'chain_id' => $this->chainId,
            'wallet_type' => 'user', 'verified_at' => gmdate('Y-m-d H:i:s'), 'created_at' => gmdate('Y-m-d H:i:s', time() - 3600),
        ]);
        self::assertNotFalse($ok, 'wallet fixture: ' . $wpdb->last_error);
    }

    /** A node-key ownership: the validator claim and its page mirror, as the node-key challenge records them. */
    private function nodeKeyOwner(int $userId): void
    {
        global $wpdb;
        foreach ([['validator', $this->validatorId], ['page', self::PAGE]] as [$type, $entity]) {
            $wpdb->insert(ClaimRepository::table(), [
                'user_id' => $userId, 'entity_type' => $type, 'entity_id' => $entity, 'wallet_address' => self::NODE,
                'chain_id' => $this->chainId, 'claim_role' => 'operator', 'status' => 'verified',
                'verification_method' => 'solana_identity', 'verified_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    private function claim(): \WP_REST_Response
    {
        return (new PagesEndpoint())->claim(new \WP_REST_Request([
            'id' => self::PAGE, 'entity_type' => 'validator', 'entity_id' => $this->validatorId,
        ]));
    }

    /** @return array{status: string, method: string, wallet: string}|null */
    private function row(int $userId, string $type, int $entity): ?array
    {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare(
            'SELECT status, verification_method, wallet_address FROM `' . ClaimRepository::table() . '` WHERE user_id = %d AND entity_type = %s AND entity_id = %d',
            $userId,
            $type,
            $entity
        ));

        return $r === null ? null : ['status' => (string) $r->status, 'method' => (string) $r->verification_method, 'wallet' => (string) $r->wallet_address];
    }

    /** @return list<string> */
    private static function logActions(): array
    {
        return array_map(static fn (object $r): string => (string) $r->action, Log::rowsAfter(0, 50));
    }

    /** @return array<string, mixed> */
    private static function errorOf(\WP_REST_Response $response): array
    {
        $data = $response->get_data();
        self::assertIsArray($data['error'] ?? null, 'expected an error envelope');

        return $data['error'];
    }

    public function testANodeKeyOwnerIsUpgradedByTheOwnerKeyThroughThePageClaim(): void
    {
        $this->nodeKeyOwner(self::USER);
        $this->linkWallet(self::USER, self::OWNER);
        self::chainSays(self::OWNER);

        $response = $this->claim();

        self::assertSame(200, $response->get_status(), (string) json_encode($response->get_data()));
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'wallet' => self::OWNER], $this->row(self::USER, 'validator', $this->validatorId));
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'wallet' => self::OWNER], $this->row(self::USER, 'page', self::PAGE));
        self::assertSame(['owner_linked'], self::logActions(), 'an upgrade in place: nobody superseded');
        self::assertCount(2, $GLOBALS['__s2_reads'], 'one read per endpoint');
        foreach ($GLOBALS['__s2_reads'] as [, $body]) {
            self::assertSame(self::VOTE, json_decode($body, true)['params'][0] ?? null, 'only the stored vote account is read');
        }
    }

    public function testTheOwnerKeyReplacesAnotherMembersNodeKeyOwnership(): void
    {
        $this->nodeKeyOwner(self::OTHER);
        $this->linkWallet(self::USER, self::OWNER);
        self::chainSays(self::OWNER);

        self::assertSame(200, $this->claim()->get_status());

        self::assertSame('revoked', $this->row(self::OTHER, 'validator', $this->validatorId)['status'] ?? null);
        self::assertSame('revoked', $this->row(self::OTHER, 'page', self::PAGE)['status'] ?? null);
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'wallet' => self::OWNER], $this->row(self::USER, 'validator', $this->validatorId));
        self::assertSame(['owner_superseded', 'owner_linked'], self::logActions());
        self::assertSame('superseded_by_owner_key', json_decode((string) Log::rowsAfter(0, 1)[0]->payload, true)['reason'] ?? null);
    }

    public function testAnOwnerKeyTheEndpointsCannotSettleIsA503AndChangesNothing(): void
    {
        $this->nodeKeyOwner(self::OTHER);
        $this->linkWallet(self::USER, self::OWNER);
        self::chainSays(self::OWNER, self::ELSE);

        $response = $this->claim();

        self::assertSame(503, $response->get_status());
        self::assertSame(['bcc_unavailable', 'verification_unavailable'], [self::errorOf($response)['code'] ?? null, self::errorOf($response)['data']['reason'] ?? null]);
        self::assertSame('verified', $this->row(self::OTHER, 'validator', $this->validatorId)['status'] ?? null, 'the node-key owner stands');
        self::assertNull($this->row(self::USER, 'validator', $this->validatorId));
        self::assertSame([], self::logActions());
    }

    /** R5: the identity key linked as a wallet is never an owner-key proof, and is not even read for. */
    public function testTheIdentityKeyLinkedAsAWalletProvesNothing(): void
    {
        $this->linkWallet(self::USER, self::NODE);
        self::chainSays(self::NODE);

        $response = $this->claim();

        self::assertSame(403, $response->get_status());
        self::assertNull($this->row(self::USER, 'validator', $this->validatorId));
        self::assertSame([], $GLOBALS['__s2_reads']);
    }

    /**
     * A settled answer is reused on the claim path for a minute: after
     * another member's attempt read it, the owner's claim completes with
     * no second read.
     */
    public function testTheOwnersClaimReusesARecentSettledAnswer(): void
    {
        $this->linkWallet(self::OTHER, self::ELSE);
        $this->linkWallet(self::USER, self::OWNER);
        self::chainSays(self::OWNER);

        $GLOBALS['__bcc_current_user'] = self::OTHER;
        self::assertSame(403, $this->claim()->get_status(), 'not the withdraw authority');
        self::assertCount(2, $GLOBALS['__s2_reads'], 'one read per endpoint');

        $GLOBALS['__bcc_current_user'] = self::USER;
        $response = $this->claim();

        self::assertSame(200, $response->get_status(), (string) json_encode($response->get_data()));
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'wallet' => self::OWNER], $this->row(self::USER, 'validator', $this->validatorId));
        self::assertCount(2, $GLOBALS['__s2_reads'], 'no second read');
    }

    /**
     * A node-key owner's re-submit that proves no owner key: the wallets it
     * links, whether the validator has its vote account, and the reads made.
     *
     * @return array<string, array{list<string>, bool, int}>
     */
    public static function noOwnerKeyProof(): array
    {
        return [
            'no wallet linked'                   => [[], true, 0],
            'only the node key linked'           => [[self::NODE], true, 0],
            'a wallet that is not the owner key' => [[self::ELSE], true, 2],
            'no stored vote account'             => [[self::OWNER], false, 0],
        ];
    }

    /**
     * R4 takes nothing from a node-key owner: a re-submit that proves no
     * owner key gets the answer it got before S2, `already_verified`
     * (finishing an interrupted ownership transfer), and changes nothing.
     *
     * @param list<string> $wallets
     */
    #[DataProvider('noOwnerKeyProof')]
    public function testANodeKeyOwnerWhoProvesNoOwnerKeyIsAlreadyVerified(array $wallets, bool $hasVoteAccount, int $reads): void
    {
        global $wpdb;
        $this->nodeKeyOwner(self::USER);
        foreach ($wallets as $address) {
            $this->linkWallet(self::USER, $address);
        }
        if (!$hasVoteAccount) {
            self::assertSame(1, $wpdb->update($wpdb->prefix . 'bcc_onchain_validators', ['vote_account' => ''], ['id' => $this->validatorId]));
        }
        self::chainSays(self::OWNER);

        $response = $this->claim();

        self::assertSame(200, $response->get_status(), (string) json_encode($response->get_data()));
        self::assertSame('already_verified', $response->get_data()['data']['status'] ?? null);
        $nodeKey = ['status' => 'verified', 'method' => 'solana_identity', 'wallet' => self::NODE];
        self::assertSame($nodeKey, $this->row(self::USER, 'validator', $this->validatorId));
        self::assertSame($nodeKey, $this->row(self::USER, 'page', self::PAGE));
        self::assertSame([], self::logActions());
        self::assertCount($reads, $GLOBALS['__s2_reads']);
        self::assertSame(
            [['bcc_page_claimed', self::USER, self::PAGE, 'validator', $this->validatorId, 'operator']],
            $GLOBALS['__bcc_actions'],
            'the unowned page is still handed over, as before'
        );
    }

    /** An ended node-key claim is no ownership: the member is answered like anyone else. */
    public function testAnEndedNodeKeyClaimIsNotAlreadyVerified(): void
    {
        global $wpdb;
        $this->nodeKeyOwner(self::USER);
        $wpdb->query($wpdb->prepare('UPDATE `' . ClaimRepository::table() . "` SET status = 'revoked' WHERE user_id = %d", self::USER));

        $response = $this->claim();

        self::assertSame(412, $response->get_status(), (string) json_encode($response->get_data()));
        self::assertSame([], $GLOBALS['__bcc_actions']);
    }

    // ── is it still the vote account BCC stored? ───────────────────────

    private function assertClaimWaits(\WP_REST_Response $response): void
    {
        self::assertSame(503, $response->get_status(), (string) json_encode($response->get_data()));
        self::assertSame('verified', $this->row(self::OTHER, 'validator', $this->validatorId)['status'] ?? null, 'the owner stands');
        self::assertNull($this->row(self::USER, 'validator', $this->validatorId));
        self::assertSame([], self::logActions());
    }

    /** ⭐ The credit history is not the stored one: nothing is taken over. */
    public function testAnAccountWithAnotherHistoryTakesNothingOver(): void
    {
        $this->nodeKeyOwner(self::OTHER);
        $this->linkWallet(self::USER, self::OWNER);
        self::chainSays(self::OWNER, credits: [[900, 300, 0]]);

        $this->assertClaimWaits($this->claim());
        self::assertCount(2, $GLOBALS['__s2_reads']);
    }

    public function testWithNoStoredHistoryTheClaimWaits(): void
    {
        $this->storedState(['vote_account' => null, 'epoch' => null, 'credits' => null]);
        $this->nodeKeyOwner(self::OTHER);
        $this->linkWallet(self::USER, self::OWNER);
        self::chainSays(self::OWNER);

        $this->assertClaimWaits($this->claim());
        self::assertSame([], $GLOBALS['__s2_reads']);
    }

    /** @return array<string, array{string}> what changes after the chain was asked and before the claim is written */
    public static function changesMeanwhile(): array
    {
        return [
            'a hold is opened'      => ['hold'],
            'another vote account'  => ['vote_account'],
            'another identity'      => ['operator_address'],
        ];
    }

    /** ⭐ What was proven is looked at again in the transaction that writes the claim. */
    #[DataProvider('changesMeanwhile')]
    public function testAChangeBetweenTheProofAndTheClaimStopsIt(string $what): void
    {
        $this->nodeKeyOwner(self::OTHER);
        $this->linkWallet(self::USER, self::OWNER);
        self::chainSays(self::OWNER);
        $GLOBALS['__s2_during'] = function () use ($what): void {
            if ($what === 'hold') {
                $this->storedState(['case_kind' => 'history', 'case_state' => 'suspected']);

                return;
            }
            $GLOBALS['wpdb']->update($GLOBALS['wpdb']->prefix . 'bcc_onchain_validators', [$what => self::ELSE], ['id' => $this->validatorId]);
        };

        $this->assertClaimWaits($this->claim());
    }
}
