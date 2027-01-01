<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Crypto\Bech32;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\REST\PagesEndpoint;
use BCC\Trust\Core\Services\AdminClaimHoldReadService as Reads;
use BCC\Trust\Core\Services\AdminValidatorReadService;
use BCC\Trust\Core\Support\AdminMail;
use BCC\Trust\Core\Services\ClaimHoldMailer;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimHoldRepository as Holds;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\ValidatorStepUpRepository as StepUps;
use BCC\Trust\Onchain\Services\ClaimHolds;
use BCC\Trust\Onchain\Services\ClaimHoldService as Service;
use BCC\Trust\Onchain\Services\PageOwnershipAligner;
use BCC\Trust\Onchain\Services\ValidatorClaimSupport;
use BCC\Trust\Onchain\Services\ValidatorRelationshipService;
use BCC\Trust\Onchain\Services\ValidatorStepUpService;
use BCC\Trust\Onchain\Support\RelationshipLogAnchor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Claiming on hold, on a real database: what a hold stops (a wallet claim
 * with its key, on every page), what it leaves alone (an owner proven by a
 * wallet, every other key), who may set, end and work around it, and what
 * staff read. The claim runs through the real page route.
 *
 * Separate processes: encryption key, WordPress shims and the mailer double.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(Service::class)]
#[CoversClass(ClaimHolds::class)]
#[CoversClass(Holds::class)]
#[CoversClass(Reads::class)]
#[CoversClass(ClaimHoldMailer::class)]
#[CoversClass(AdminMail::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ClaimHoldServiceIntegrationTest extends TestCase
{
    private const STAFF  = 976001;
    private const STAFF2 = 976002;
    private const MEMBER = 976003;
    private const OTHER  = 976004;
    private const CODE   = '424242';
    private const SOURCE = 'https://project.example/news/stolen-key';

    private const HUB   = 976101; // the key K on one chain
    private const OSMO  = 976102; // the same key K on another
    private const ELSE  = 976103; // another key
    private const THOR  = 976104; // nobody can claim here with a wallet
    private const SOL   = 976105;
    private const SOL2  = 976106;

    private const NODE  = 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN';
    private const VOTE  = 'VVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVV';
    private const NODE2 = 'MMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMMM';
    private const VOTE2 = 'UUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUUU';
    private const OWNERKEY = 'WWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWW';

    /** @var array<string, int> */
    private array $chains = [];
    /** @var array<int, int> validator by page */
    private array $validators = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'claim-hold-test-key');
        }
        eval('class WP_User { public int $ID = 0; public string $user_email = ""; public string $user_login = ""; }');
        eval('function get_userdata(int $id) { $u = new \WP_User(); $u->ID = $id; $u->user_login = "user" . $id; $u->user_email = "admin" . $id . "@example.org"; return $u; }');
        eval('function get_users(array $args = []): array { return $GLOBALS["__admins"]; }');
        eval('function get_bloginfo(string $show = ""): string { return "BCC"; }');
        eval('function home_url(string $path = ""): string { return "https://site.example" . $path; }');
        eval('function get_avatar_url(int $id) { return false; }');
        eval('function wp_next_scheduled(string $hook, array $args = []): int|false { return false; }');
        eval('namespace BCC\Core\Mail; final class BccMailer { public static function send(string $to, string $subject, string $html, string $event): bool { $GLOBALS["__mails"][] = [$to, $subject, $html]; return $GLOBALS["__mail_ok"]; } }');
        require_once dirname(__DIR__) . '/Stubs/validator-link-target-stub.php';
        require_once dirname(__DIR__) . '/Stubs/blockchain-query-role-stub.php';
        require_once dirname(__DIR__) . '/Stubs/page-claim-endpoint-stubs.php';
        $GLOBALS['__admins']      = [self::STAFF, self::STAFF2];
        $GLOBALS['__mails']       = [];
        $GLOBALS['__mail_ok']     = true;
        $GLOBALS['__bcc_actions'] = [];
        $GLOBALS['__bcc_posts']   = [];
        $GLOBALS['bcc_scheduled'] = [];
        $GLOBALS['__bcc_bqs_roles'] = [];
        $GLOBALS['__bcc_bqs_calls'] = [];
        $GLOBALS['__bcc_ineligible_targets'] = [];
        $GLOBALS['__bcc_current_user'] = self::MEMBER;
        $this->cleanUp();

        global $wpdb;
        foreach (['ch-hub' => ['Cosmos Hub', 'cosmos'], 'ch-osmo' => ['Osmosis', 'cosmos'], 'thorchain' => ['THORChain', 'cosmos'], 'ch-sol' => ['Solana', 'solana']] as $slug => [$name, $type]) {
            $wpdb->insert(ChainRepository::table(), ['slug' => $slug, 'name' => $name, 'chain_type' => $type]);
            $this->chains[$slug] = (int) $wpdb->insert_id;
        }
        $this->page(self::HUB, 'Northgate', 'ch-hub', self::address('cosmosvaloper'));
        $this->page(self::ELSE, 'Somebody Else', 'ch-hub', self::address('cosmosvaloper', 'ff'));
        $this->page(self::THOR, 'Thor Node', 'thorchain', self::address('thor', 'ee'));
        $this->page(self::SOL, 'Sol One', 'ch-sol', self::NODE, self::VOTE);
        $this->page(self::SOL2, 'Sol Two', 'ch-sol', self::NODE2, self::VOTE2);
        foreach ([self::STAFF => 'ana', self::STAFF2 => 'ben', self::MEMBER => 'mia', self::OTHER => 'otto'] as $id => $handle) {
            $wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => 'u_' . $handle, 'display_name' => ucfirst($handle)]);
            $wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => 'bcc_handle', 'meta_value' => $handle]);
        }
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        global $wpdb;
        $users = implode(',', [self::STAFF, self::STAFF2, self::MEMBER, self::OTHER]);
        $wpdb->query('DELETE FROM `' . Holds::table() . '`');
        Holds::forget();
        $wpdb->query('DELETE FROM `' . ClaimRepository::table() . "` WHERE user_id IN ({$users})");
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_wallet_links` WHERE user_id IN ({$users})");
        $wpdb->query("DELETE FROM `{$wpdb->users}` WHERE ID IN ({$users})");
        $wpdb->query("DELETE FROM `{$wpdb->usermeta}` WHERE user_id IN ({$users})");
        $wpdb->query('DELETE FROM `' . StepUps::table() . "` WHERE user_id IN ({$users})");
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE moniker = 'Hold Fixture'");
        $wpdb->query('DELETE FROM `' . ChainRepository::table() . "` WHERE slug IN ('ch-hub', 'ch-osmo', 'thorchain', 'ch-sol')");
        $wpdb->query("DELETE FROM `{$wpdb->posts}` WHERE ID BETWEEN 976101 AND 976110");
        $wpdb->query("DELETE FROM `{$wpdb->postmeta}` WHERE post_id BETWEEN 976101 AND 976110");
        $wpdb->query('DELETE FROM `' . Log::table() . '`');
        $wpdb->query('DELETE FROM `' . TableRegistry::activity() . "` WHERE action = 'claim_hold_try'");
        delete_option(RelationshipLogAnchor::OPTION);
        delete_option(PageOwnershipAligner::PENDING);
    }

    /** An address of the key $byte repeated: the same key for every prefix. */
    private static function address(string $prefix, string $byte = 'ab'): string
    {
        return (string) Bech32::encode($prefix, (string) hex2bin(str_repeat($byte, 20)));
    }

    private function page(int $pageId, string $title, string $chain, string $operator, ?string $vote = null): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => $operator, 'vote_account' => $vote, 'chain_id' => $this->chains[$chain],
            'moniker' => 'Hold Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $this->validators[$pageId] = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->validators[$pageId], 'fixture: ' . $wpdb->last_error);
        $wpdb->insert($wpdb->posts, ['ID' => $pageId, 'post_title' => $title, 'post_name' => 'p' . $pageId, 'post_type' => 'peepso-page', 'post_status' => 'publish']);
        $wpdb->insert($wpdb->postmeta, ['post_id' => $pageId, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validators[$pageId]]);
        $post              = new \WP_Post();
        $post->ID          = $pageId;
        $post->post_type   = 'peepso-page';
        $post->post_status = 'publish';
        $GLOBALS['__bcc_posts'][$pageId] = $post;
    }

    /**
     * @param array<string, string> $with
     * @return array{source: string, named_address: string, note: string, owner_yes: string}
     */
    private static function fields(array $with = []): array
    {
        return $with + ['source' => self::SOURCE, 'named_address' => '', 'note' => 'The announcement names this operator.', 'owner_yes' => ''];
    }

    private static function stepUp(int $staffId, string $action, int $pageId, string $role, int $target = 0): string
    {
        $id = bin2hex(random_bytes(16));
        StepUps::create([
            'id' => $id, 'user_id' => $staffId, 'action' => $action, 'page_id' => $pageId,
            'target_user_id' => $target, 'role' => $role, 'code_hash' => ValidatorStepUpService::codeHash($id, self::CODE),
            'created_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 600), 'resend_after' => null,
        ]);

        return $id;
    }

    /**
     * @param array<string, string> $with
     * @return array<string, mixed>
     */
    private function hold(int $pageId, array $with = [], int $staffId = self::STAFF): array
    {
        $fields   = self::fields($with);
        $prepared = Service::prepare($staffId, $pageId, $fields);
        if (!$prepared['ok']) {
            return $prepared;
        }

        return Service::set($staffId, $pageId, $fields, self::stepUp($staffId, Service::HOLD, $pageId, $prepared['plan']['digest']), self::CODE);
    }

    /** @return array<string, mixed> */
    private function end(int $pageId, int $holdId, string $reason = 'The key was moved.'): array
    {
        return Service::end(self::STAFF2, $pageId, $holdId, $reason, self::stepUp(self::STAFF2, Service::END, $pageId, Service::endDigest($holdId, $reason)), self::CODE);
    }

    /** @return array<string, mixed> */
    private function link(int $staffId, int $pageId, int $userId, string $yes = ''): array
    {
        return ValidatorRelationshipService::linkOwnerByStaff($staffId, $pageId, $userId, 'website', 'Two proofs.', 'https://operator.example/proof', self::stepUp($staffId, 'link_owner', $pageId, 'owner', $userId), self::CODE, $yes);
    }

    private function wallet(int $userId, string $chain, string $address): string
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id' => $userId, 'post_id' => 0, 'wallet_address' => $address, 'chain_id' => $this->chains[$chain],
            'wallet_type' => 'user', 'verified_at' => gmdate('Y-m-d H:i:s'), 'created_at' => gmdate('Y-m-d H:i:s', time() - 3600),
        ]), 'fixture: ' . $wpdb->last_error);

        return $address;
    }

    /** The claim through the page's own route. */
    private function claim(int $pageId, int $userId = self::MEMBER): \WP_REST_Response
    {
        Holds::forget(); // a new request
        $GLOBALS['__bcc_current_user'] = $userId;

        return (new PagesEndpoint())->claim(new \WP_REST_Request(['id' => $pageId, 'entity_type' => 'validator', 'entity_id' => $this->validators[$pageId]]));
    }

    private function owner(int $pageId): ?int
    {
        return ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId)['user_id'];
    }

    /** @return list<array{action: string, page: int, subject: int, actor: int, payload: array<string, mixed>}> */
    private static function log(string $action): array
    {
        $rows = [];
        foreach (Log::rowsAfter(0, 50) as $row) {
            if ($row->action === $action) {
                $rows[] = ['action' => $action, 'page' => (int) $row->page_id, 'subject' => (int) $row->subject_user_id, 'actor' => (int) $row->actor_user_id, 'payload' => (array) json_decode((string) $row->payload, true)];
            }
        }

        return $rows;
    }

    /** @return list<array{page: int, user: int, ip: string|null, payload: array<string, mixed>}> the refused claims in the security log */
    private static function tries(): array
    {
        global $wpdb;

        return array_map(static fn (object $row): array => [
            'page'    => (int) $row->target_id,
            'user'    => (int) $row->user_id,
            'ip'      => $row->ip_address,
            'payload' => (array) json_decode((string) $row->meta, true),
        ], $wpdb->get_results('SELECT target_id, user_id, ip_address, meta FROM `' . TableRegistry::activity() . "` WHERE action = 'claim_hold_try' ORDER BY id"));
    }

    // ── what a hold stops ───────────────────────────────────────────────

    /** The point of a hold per key: set on one page, it stops the claim on every page the key could prove, later ones too. */
    public function testAHeldKeyStopsTheClaimOnEveryPageWithThatKey(): void
    {
        $this->wallet(self::MEMBER, 'ch-hub', self::address('cosmos'));
        $this->wallet(self::MEMBER, 'ch-osmo', self::address('osmo'));
        $this->wallet(self::OTHER, 'ch-hub', self::address('cosmos', 'ff'));
        self::assertTrue($this->hold(self::HUB)['ok']);
        $this->page(self::OSMO, 'Northgate on Osmosis', 'ch-osmo', self::address('osmovaloper'));

        foreach ([self::HUB, self::OSMO] as $pageId) {
            $response = $this->claim($pageId);
            self::assertSame(403, $response->get_status());
            self::assertNull($this->owner($pageId));
        }
        self::assertSame(200, $this->claim(self::ELSE, self::OTHER)->get_status(), 'another key is not touched');
        self::assertSame(self::OTHER, $this->owner(self::ELSE));
    }

    /** The visitor reads the card's one sentence; staff see that the key was there. */
    public function testARefusedClaimSaysTheCardsSentenceAndIsRecordedOnce(): void
    {
        $address = $this->wallet(self::MEMBER, 'ch-hub', self::address('cosmos'));
        $holdId  = $this->hold(self::HUB)['hold_id'];

        $error = $this->claim(self::HUB)->get_data()['error'];
        $this->claim(self::HUB);

        $sentence = ValidatorClaimSupport::onHold()['hint'];
        self::assertSame(['bcc_forbidden', $sentence, 'not_claimable', 'operator_unprovable'], [$error['code'], $error['message'], $error['data']['reason'], $error['data']['unclaimable_reason_code']]);
        $tries = self::tries();
        self::assertSame([['page' => self::HUB, 'user' => self::MEMBER, 'ip' => null, 'payload' => ['hold_id' => $holdId, 'validator_id' => $this->validators[self::HUB]]]], $tries, 'once a day per member, page and hold, without an IP address');
        self::assertStringNotContainsString($address, (string) json_encode($tries));
        self::assertSame([], self::log(Log::CLAIM_HOLD_TRY), 'the page history keeps every row, so it gets none');
        self::assertSame(self::MEMBER, Holds::readActive()[0]['last_try_by']);
    }

    /** Somebody without the held key is refused as well, and staff are not told about them. */
    public function testAMemberWithoutTheKeyIsRefusedAndNotRecorded(): void
    {
        $this->wallet(self::OTHER, 'ch-hub', self::address('cosmos', 'cc'));
        $this->hold(self::HUB);

        self::assertSame(403, $this->claim(self::HUB, self::OTHER)->get_status());
        self::assertSame([], self::tries());
    }

    /** The claim's own locked run asks again: a hold set after the first look still stops it. */
    public function testTheLockedRunRefusesAHeldKeyByItself(): void
    {
        $address = $this->wallet(self::MEMBER, 'ch-hub', self::address('cosmos'));
        $this->hold(self::HUB);

        $result = ValidatorRelationshipService::claimByWallet(self::MEMBER, $this->validators[self::HUB], $address, $this->chains['ch-hub'], self::HUB);

        self::assertSame([false, 'not_claimable', 'operator_unprovable'], [$result['success'], $result['error'], $result['reason_code']]);
        self::assertNull($this->owner(self::HUB));
        self::assertCount(1, self::tries());
    }

    /** It reads the holds now, not the list a card read earlier in the same request. */
    public function testTheLockedRunSeesAHoldSetAfterTheCardsList(): void
    {
        global $wpdb;
        $address = $this->wallet(self::MEMBER, 'ch-hub', self::address('cosmos'));
        $this->hold(self::HUB);
        $row = $wpdb->get_row('SELECT * FROM `' . Holds::table() . '`', 'ARRAY_A');
        self::assertIsArray($row);
        $wpdb->query('DELETE FROM `' . Holds::table() . '`');
        Holds::forget();
        self::assertSame([], Holds::active(), 'the list is read while nothing is held');

        // Another request sets the hold: nothing here forgets the list.
        self::assertSame(1, $wpdb->insert(Holds::table(), array_filter($row, static fn ($v): bool => $v !== null)));
        self::assertSame([], Holds::active(), 'the list is still the old one');
        $result = ValidatorRelationshipService::claimByWallet(self::MEMBER, $this->validators[self::HUB], $address, $this->chains['ch-hub'], self::HUB);

        self::assertSame([false, 'not_claimable', 'operator_unprovable'], [$result['success'], $result['error'], $result['reason_code']]);
        self::assertNull($this->owner(self::HUB));
    }

    /** At most ten records a day on one page, whoever tries. */
    public function testTheRecordOfRefusedClaimsIsBounded(): void
    {
        $this->hold(self::HUB);
        $hold = Holds::readActive()[0];
        for ($i = 1; $i <= 12; $i++) {
            ClaimHolds::noteTry($hold, 976200 + $i, self::HUB, $this->validators[self::HUB]);
        }

        self::assertCount(10, self::tries());
    }

    /** An owner staff linked by hand stays the owner while the key is on hold. */
    public function testAHeldKeyNeverReplacesTheOwnerStaffLinked(): void
    {
        $this->wallet(self::MEMBER, 'ch-hub', self::address('cosmos'));
        self::assertTrue($this->link(self::STAFF2, self::HUB, self::OTHER)['ok']);
        self::assertTrue($this->hold(self::HUB)['ok']);

        self::assertSame(403, $this->claim(self::HUB)->get_status());
        self::assertSame(self::OTHER, $this->owner(self::HUB));
    }

    /** Never against an owner who proved the page with a wallet. */
    public function testAnOwnerProvenByAWalletStays(): void
    {
        $this->wallet(self::MEMBER, 'ch-hub', self::address('cosmos'));
        self::assertSame(200, $this->claim(self::HUB)->get_status());
        self::assertTrue($this->hold(self::HUB)['ok']);

        self::assertSame(self::MEMBER, $this->owner(self::HUB));
        self::assertSame(200, $this->claim(self::HUB)->get_status(), 'their own second claim still says it is theirs');
        self::assertSame(self::MEMBER, $this->owner(self::HUB));
        self::assertTrue(Reads::state(self::HUB, self::STAFF)['claimed_with_wallet'] ?? false);
    }

    public function testAfterTheHoldEndsTheClaimIsOpenAgain(): void
    {
        $this->wallet(self::MEMBER, 'ch-hub', self::address('cosmos'));
        $holdId = $this->hold(self::HUB)['hold_id'];
        self::assertSame(403, $this->claim(self::HUB)->get_status());

        self::assertTrue($this->end(self::HUB, $holdId)['ok']);

        self::assertSame(200, $this->claim(self::HUB)->get_status());
        self::assertSame(self::MEMBER, $this->owner(self::HUB));
    }

    /** "Not known" is never "no hold": nobody claims and nobody is linked. */
    public function testHoldsThatCannotBeReadStopEverything(): void
    {
        global $wpdb;
        $address = $this->wallet(self::MEMBER, 'ch-hub', self::address('cosmos'));
        $wpdb->failQueriesMatching = '/FROM .*onchain_claim_holds/';

        self::assertSame(503, $this->claim(self::HUB)->get_status());
        self::assertSame('transient', ValidatorRelationshipService::claimByWallet(self::MEMBER, $this->validators[self::HUB], $address, $this->chains['ch-hub'], self::HUB)['error']);
        self::assertSame(['ok' => false, 'reason' => 'unavailable', 'status' => 503], $this->link(self::STAFF, self::HUB, self::OTHER));
        $wpdb->clearFaultInjection();
        self::assertNull($this->owner(self::HUB));
    }

    // ── setting a hold ──────────────────────────────────────────────────

    public function testSettingAHoldWritesTheRowTheLogAndTheMail(): void
    {
        $named = self::address('cosmos');

        $result = $this->hold(self::HUB, ['named_address' => $named, 'note' => '']);

        self::assertSame(['ok' => true, 'hold_id' => $result['hold_id'], 'mail_sent' => true], $result);
        $holds = Holds::readActive();
        self::assertCount(1, $holds);
        self::assertSame(
            [self::HUB, $this->validators[self::HUB], 'cosmos:' . str_repeat('ab', 20), null, self::SOURCE, $named, '', self::STAFF],
            [$holds[0]['page_id'], $holds[0]['validator_id'], $holds[0]['claim_key'], $holds[0]['owner_key'], $holds[0]['source'], $holds[0]['named_address'], $holds[0]['note'], $holds[0]['set_by']]
        );
        $log = self::log('claim_hold_set');
        self::assertSame([self::HUB, 0, self::STAFF], [$log[0]['page'], $log[0]['subject'], $log[0]['actor']]);
        self::assertSame([$result['hold_id'], 'password+code'], [$log[0]['payload']['hold_id'], $log[0]['payload']['step_up']]);
        self::assertSame(['admin976001@example.org', 'admin976002@example.org'], array_column($GLOBALS['__mails'], 0), 'every administrator');
        self::assertSame('[BCC] Claiming on hold: Northgate', $GLOBALS['__mails'][0][1]);
        self::assertStringContainsString('@ana put wallet claiming on hold for Northgate (Cosmos Hub). Announcement: ' . self::SOURCE, $GLOBALS['__mails'][0][2]);
        self::assertStringContainsString('/admin/validators/' . self::HUB, $GLOBALS['__mails'][0][2]);
    }

    public function testNoMailSentIsSaidAndTheHoldStands(): void
    {
        $GLOBALS['__mail_ok'] = false;

        self::assertFalse($this->hold(self::HUB)['mail_sent']);
        self::assertCount(1, Holds::readActive());
    }

    /** The confirmation counts for exactly what was confirmed, by that person, on that page. */
    public function testAConfirmationCountsOnlyForWhatWasConfirmed(): void
    {
        $fields = self::fields();
        $digest = Service::prepare(self::STAFF, self::HUB, $fields)['plan']['digest'];
        $step   = self::stepUp(self::STAFF, Service::HOLD, self::HUB, $digest);

        foreach ([['source' => 'https://other.example/'], ['note' => 'Something else.'], ['named_address' => self::address('cosmos')], ['owner_yes' => 'Yes, on the phone.']] as $changed) {
            self::assertSame('step_up_invalid', Service::set(self::STAFF, self::HUB, self::fields($changed), $step, self::CODE)['reason'], (string) key($changed));
        }
        self::assertSame('step_up_invalid', Service::set(self::STAFF2, self::HUB, $fields, $step, self::CODE)['reason'], 'another administrator');
        self::assertSame([], Holds::readActive());
        self::assertSame([], self::log('claim_hold_set'));

        $fresh = self::stepUp(self::STAFF, Service::HOLD, self::HUB, $digest);
        self::assertSame('code_invalid', Service::set(self::STAFF, self::HUB, $fields, $fresh, '000000')['reason']);
        self::assertTrue(Service::set(self::STAFF, self::HUB, $fields, $fresh, self::CODE)['ok']);
        self::assertSame('already_on_hold', Service::set(self::STAFF, self::HUB, $fields, $fresh, self::CODE)['reason']);
    }

    /** @return array<string, array{array<string, string>, string, string}> */
    public static function refusedFields(): array
    {
        return [
            'no link'                     => [['source' => ''], 'source', 'invalid'],
            'not https'                   => [['source' => 'http://project.example/news'], 'source', 'invalid'],
            'a link that hides its host'  => [['source' => 'https://project.example@evil.example/'], 'source', 'invalid'],
            'two lines'                   => [['source' => "https://project.example/\nnews"], 'source', 'invalid'],
            'a link that is too long'     => [['source' => 'https://project.example/' . str_repeat('a', 500)], 'source', 'invalid'],
            'no address and no note'      => [['note' => ' '], 'note', 'required'],
            'a note that is too long'     => [['note' => str_repeat('n', 1001)], 'note', 'invalid'],
            'an address nobody can read'  => [['named_address' => 'cosmos1nonsense'], 'named_address', 'unreadable'],
        ];
    }

    /** @param array<string, string> $with */
    #[DataProvider('refusedFields')]
    public function testWhatStaffWroteIsChecked(array $with, string $field, string $reason): void
    {
        self::assertSame(['ok' => false, 'reason' => $reason, 'status' => 422, 'field' => $field], Service::prepare(self::STAFF, self::HUB, self::fields($with)));
    }

    /** The announced address decides whether staff stand on the right page. */
    public function testTheAnnouncedAddressMustBeThisValidators(): void
    {
        self::assertSame('not_this_validator', Service::prepare(self::STAFF, self::HUB, self::fields(['named_address' => self::address('cosmosvaloper', 'ff')]))['reason']);
        foreach (['cosmosvaloper', 'cosmos', 'osmo'] as $prefix) {
            self::assertTrue(Service::prepare(self::STAFF, self::HUB, self::fields(['named_address' => self::address($prefix)]))['ok'], $prefix);
        }
    }

    public function testThereIsNothingToHoldWhereNobodyCanClaim(): void
    {
        self::assertSame(['ok' => false, 'reason' => 'nothing_to_hold', 'status' => 409], Service::prepare(self::STAFF, self::THOR, self::fields()));
        self::assertSame(['ok' => false, 'reason' => 'not_a_validator_page', 'status' => 404], Service::prepare(self::STAFF, 976199, self::fields()));
    }

    // ── ending a hold ───────────────────────────────────────────────────

    public function testEndingAHoldNeedsAReasonAndHappensOnce(): void
    {
        $this->page(self::OSMO, 'Northgate on Osmosis', 'ch-osmo', self::address('osmovaloper'));
        $holdId = $this->hold(self::HUB)['hold_id'];
        $GLOBALS['__mails'] = [];

        self::assertSame(['ok' => false, 'reason' => 'invalid', 'status' => 422, 'field' => 'reason'], $this->end(self::HUB, $holdId, ' '));
        self::assertSame('hold_ended', $this->end(self::ELSE, $holdId)['reason'], 'not from a page the hold is not on');
        $step = self::stepUp(self::STAFF2, Service::END, self::HUB, Service::endDigest($holdId, 'A reason.'));
        self::assertSame('step_up_invalid', Service::end(self::STAFF2, self::HUB, $holdId, 'Another reason.', $step, self::CODE)['reason']);
        self::assertCount(1, Holds::readActive());

        self::assertTrue($this->end(self::OSMO, $holdId)['ok'], 'from another page with the key');

        self::assertSame([], Holds::readActive());
        self::assertSame('hold_ended', $this->end(self::HUB, $holdId)['reason']);
        self::assertCount(1, self::log('claim_hold_ended'));
        self::assertStringContainsString('@ben ended the hold on Northgate on Osmosis (Osmosis). Reason: The key was moved.', $GLOBALS['__mails'][0][2]);
        global $wpdb;
        self::assertSame(['1', (string) self::STAFF2, 'The key was moved.'], array_values((array) $wpdb->get_row('SELECT COUNT(*) AS n, MAX(ended_by) AS who, MAX(end_reason) AS why FROM `' . Holds::table() . '`')), 'the ended hold stays as a record');
    }

    // ── two people ──────────────────────────────────────────────────────

    /** Whoever set the hold can't also choose the owner alone. */
    public function testWhoeverSetTheHoldNeedsAYesToLinkTheOwner(): void
    {
        $holdId = $this->hold(self::HUB)['hold_id'];
        $GLOBALS['__mails'] = [];

        self::assertSame(['ok' => false, 'reason' => 'second_person_needed', 'status' => 409], $this->link(self::STAFF, self::HUB, self::OTHER));
        self::assertSame(['ok' => false, 'reason' => 'second_person_needed', 'status' => 409], $this->link(self::STAFF, self::HUB, self::OTHER, '  '));
        self::assertNull($this->owner(self::HUB));
        self::assertTrue($this->link(self::STAFF, self::ELSE, self::OTHER)['ok'], 'an ordinary page needs none');
        self::assertSame([], $GLOBALS['__mails'], 'and sends none of these mails');

        self::assertTrue($this->link(self::STAFF, self::HUB, self::OTHER, 'Yes, 31 Dec, in the call.')['ok']);

        $payload = self::log('owner_linked')[1]['payload'];
        self::assertSame([[$holdId], 'Yes, 31 Dec, in the call.'], [$payload['claim_hold_ids'], $payload['owner_yes']]);
        self::assertSame('[BCC] Owner linked while on hold: Northgate', $GLOBALS['__mails'][0][1]);
        self::assertStringContainsString('@ana linked @otto as the owner of Northgate (Cosmos Hub) by hand.', $GLOBALS['__mails'][0][2]);
        self::assertStringContainsString('Yes, 31 Dec, in the call.', $GLOBALS['__mails'][0][2]);
        self::assertCount(1, Holds::readActive(), 'the hold stays on');
    }

    public function testAnotherAdministratorLinksWithoutAYes(): void
    {
        $this->hold(self::HUB);

        self::assertTrue($this->link(self::STAFF2, self::HUB, self::OTHER)['ok']);
    }

    /** The same the other way round, on every page with the key. */
    public function testWhoeverLinkedTheOwnerNeedsAYesToSetTheHold(): void
    {
        $this->page(self::OSMO, 'Northgate on Osmosis', 'ch-osmo', self::address('osmovaloper'));
        self::assertTrue($this->link(self::STAFF, self::OSMO, self::OTHER)['ok']);

        self::assertSame(['ok' => false, 'reason' => 'second_person_needed', 'status' => 409], $this->hold(self::HUB));
        self::assertTrue(Reads::state(self::HUB, self::STAFF)['hold_needs_yes'] ?? false);
        self::assertFalse(Reads::state(self::HUB, self::STAFF2)['hold_needs_yes'] ?? true);
        self::assertTrue($this->hold(self::HUB, ['owner_yes' => 'Yes, by message.'])['ok']);
        self::assertSame('Yes, by message.', self::log('claim_hold_set')[0]['payload']['owner_yes']);
    }

    /** Not known who linked the owner: then it could have been this person. */
    public function testAnOwnerNobodyIsRecordedForNeedsAYesFromEverybody(): void
    {
        self::assertTrue($this->link(self::STAFF, self::HUB, self::OTHER)['ok']);
        global $wpdb;
        $wpdb->query('DELETE FROM `' . Log::table() . '`');

        self::assertSame('second_person_needed', $this->hold(self::HUB, [], self::STAFF2)['reason']);
    }

    // ── Solana: a validator is named by its vote account, proven by its owner key ──

    public function testAnAnnouncedOwnerKeyStopsEveryProofMadeWithIt(): void
    {
        $this->wallet(self::MEMBER, 'ch-sol', self::OWNERKEY);
        self::assertTrue($this->hold(self::SOL, ['named_address' => self::OWNERKEY])['ok']);
        self::assertSame(['solana-vote:' . self::VOTE, 'solana:' . self::OWNERKEY], [Holds::readActive()[0]['claim_key'], Holds::readActive()[0]['owner_key']]);

        foreach ([self::SOL, self::SOL2] as $pageId) {
            self::assertSame('not_claimable', ValidatorRelationshipService::claimByWallet(self::MEMBER, $this->validators[$pageId], self::OWNERKEY, $this->chains['ch-sol'], $pageId, true)['error'], (string) $pageId);
            self::assertNull($this->owner($pageId));
        }
    }

    /** Any owner key is refused for the held validator itself, also one the announcement didn't name. */
    public function testAHeldVoteAccountStopsEveryOwnerKey(): void
    {
        $this->wallet(self::MEMBER, 'ch-sol', self::OWNERKEY);
        self::assertTrue($this->hold(self::SOL, ['named_address' => self::NODE])['ok']);
        self::assertNull(Holds::readActive()[0]['owner_key'], 'the identity is this validator, not an owner key');

        self::assertSame('not_claimable', ValidatorRelationshipService::claimByWallet(self::MEMBER, $this->validators[self::SOL], self::OWNERKEY, $this->chains['ch-sol'], self::SOL, true)['error']);
        self::assertTrue(ValidatorRelationshipService::claimByWallet(self::MEMBER, $this->validators[self::SOL2], self::OWNERKEY, $this->chains['ch-sol'], self::SOL2, true)['success'], 'the other validator is open');
    }

    public function testAnotherValidatorsSolanaAddressIsNotThisValidator(): void
    {
        foreach ([self::NODE2, self::VOTE2] as $named) {
            self::assertSame('not_this_validator', Service::prepare(self::STAFF, self::SOL, self::fields(['named_address' => $named]))['reason'], $named);
        }
    }

    /** Whose owner key it is, is not known: whoever holds one links nobody on that chain alone. */
    public function testWhoeverHeldAnOwnerKeyNeedsAYesOnEveryPageOfThatChain(): void
    {
        $holdId = $this->hold(self::SOL, ['named_address' => self::OWNERKEY])['hold_id'];
        $GLOBALS['__mails'] = [];

        $state = Reads::state(self::SOL2, self::STAFF);
        self::assertSame([null, true, true], [$state['hold'], $state['link_needs_yes'], $state['owner_key_hold_elsewhere']]);
        self::assertSame([false, true], [Reads::state(self::SOL2, self::STAFF2)['link_needs_yes'], Reads::state(self::SOL2, self::STAFF2)['owner_key_hold_elsewhere']]);
        self::assertSame([true, false], [Reads::state(self::SOL, self::STAFF)['link_needs_yes'], Reads::state(self::SOL, self::STAFF)['owner_key_hold_elsewhere']], 'on its own page it is the hold itself');
        self::assertSame([false, false], [Reads::state(self::ELSE, self::STAFF)['link_needs_yes'], Reads::state(self::ELSE, self::STAFF)['owner_key_hold_elsewhere']], 'another chain has no owner keys');

        self::assertSame('second_person_needed', $this->link(self::STAFF, self::SOL2, self::OTHER)['reason']);
        self::assertSame([], $GLOBALS['__mails']);
        $linked = $this->link(self::STAFF, self::SOL2, self::OTHER, 'Yes, in the call.');
        self::assertSame([true, true], [$linked['ok'], $linked['mail_sent'] ?? null]);
        $payload = self::log('owner_linked')[0]['payload'];
        self::assertSame([[$holdId], 'Yes, in the call.'], [$payload['claim_hold_ids'], $payload['owner_yes']]);
        self::assertSame("[BCC] Owner linked, another validator's key on hold: Sol Two", $GLOBALS['__mails'][0][1]);
        self::assertStringContainsString('Another validator&#039;s owner key is on hold', $GLOBALS['__mails'][0][2]);
        self::assertStringNotContainsString('Claiming is on hold there', $GLOBALS['__mails'][0][2]);
    }

    public function testAnotherAdministratorLinksOnThatChainWithoutAYes(): void
    {
        $this->hold(self::SOL, ['named_address' => self::OWNERKEY]);

        self::assertTrue($this->link(self::STAFF2, self::SOL2, self::OTHER)['ok']);
    }

    /** A hold without an owner key says nothing about other validators. */
    public function testAHoldWithoutAnOwnerKeyAsksNothingElsewhere(): void
    {
        $this->hold(self::SOL);

        self::assertFalse(Reads::state(self::SOL2, self::STAFF)['owner_key_hold_elsewhere']);
        self::assertSame(['ok', 'link_id'], array_keys($this->link(self::STAFF, self::SOL2, self::OTHER)), 'no mail is due, so none is spoken of');
    }

    /** The other way round: linked first, then the owner key held from another page. */
    public function testWhoeverLinkedAnOwnerOnThatChainNeedsAYesToHoldAnOwnerKey(): void
    {
        self::assertTrue($this->link(self::STAFF, self::SOL2, self::OTHER)['ok']);
        $ownerKey = ['named_address' => self::OWNERKEY];

        $state = Reads::state(self::SOL, self::STAFF);
        self::assertSame([false, true], [$state['hold_needs_yes'], $state['owner_key_needs_yes']]);
        self::assertFalse(Reads::state(self::SOL, self::STAFF2)['owner_key_needs_yes']);
        self::assertFalse(Reads::state(self::HUB, self::STAFF)['owner_key_needs_yes'], 'another chain has no owner keys');

        self::assertSame(['ok' => false, 'reason' => 'second_person_needed', 'status' => 409], $this->hold(self::SOL, $ownerKey));
        self::assertTrue(Service::prepare(self::STAFF, self::SOL, self::fields())['ok'], 'this validator alone');
        self::assertTrue(Service::prepare(self::STAFF2, self::SOL, self::fields($ownerKey))['ok'], 'another administrator');
        self::assertTrue($this->hold(self::SOL, $ownerKey + ['owner_yes' => 'Yes, by message.'])['ok']);
    }

    /** An old link nobody is recorded for: the owner key needs a yes from everybody, the validator itself can be held at once. */
    public function testAnUnrecordedLinkNeverDelaysAHoldOnTheValidatorItself(): void
    {
        self::assertTrue($this->link(self::STAFF, self::SOL2, self::OTHER)['ok']);
        global $wpdb;
        $wpdb->query('DELETE FROM `' . Log::table() . '`');

        self::assertSame('second_person_needed', $this->hold(self::SOL, ['named_address' => self::OWNERKEY], self::STAFF2)['reason']);
        self::assertTrue($this->hold(self::SOL, [], self::STAFF2)['ok']);
    }

    /** @return array<string, array{int, int, array<string, string>}> held page, linked page, what the hold names */
    public static function holdsSetAgain(): array
    {
        return [
            'the validator key' => [self::HUB, self::HUB, []],
            'a vote account'    => [self::SOL, self::SOL, []],
            'an owner key'      => [self::SOL, self::SOL2, ['named_address' => self::OWNERKEY]],
        ];
    }

    /**
     * End, link, set again: the last step needs a second person.
     *
     * @param array<string, string> $with
     */
    #[DataProvider('holdsSetAgain')]
    public function testWhoeverEndsAHoldAndLinksCannotSetItAgainAlone(int $held, int $linked, array $with): void
    {
        $holdId = $this->hold($held, $with)['hold_id'];
        $reason = 'The key was moved.';
        self::assertTrue(Service::end(self::STAFF, $held, $holdId, $reason, self::stepUp(self::STAFF, Service::END, $held, Service::endDigest($holdId, $reason)), self::CODE)['ok']);
        self::assertTrue($this->link(self::STAFF, $linked, self::OTHER)['ok']);

        self::assertSame('second_person_needed', $this->hold($held, $with)['reason']);
        self::assertSame([], Holds::readActive());
        self::assertTrue($this->hold($held, $with, self::STAFF2)['ok']);
    }

    /** An owner linked on another chain has nothing to do with an owner key. */
    public function testAnOwnerLinkedOnAnotherChainDoesNotCount(): void
    {
        self::assertTrue($this->link(self::STAFF, self::HUB, self::OTHER)['ok']);

        self::assertTrue($this->hold(self::SOL, ['named_address' => self::OWNERKEY])['ok']);
    }

    /** End a hold and set it again: the rule, the old record and new records all go on. */
    public function testARefusedClaimIsNotForgottenWhenAHoldIsSetAgain(): void
    {
        $this->wallet(self::MEMBER, 'ch-sol', self::OWNERKEY);
        $try   = fn () => ValidatorRelationshipService::claimByWallet(self::MEMBER, $this->validators[self::SOL2], self::OWNERKEY, $this->chains['ch-sol'], self::SOL2, true);
        $first = $this->hold(self::SOL)['hold_id'];
        self::assertTrue($this->end(self::SOL, $first)['ok']);
        $second = $this->hold(self::SOL, ['named_address' => self::OWNERKEY])['hold_id'];
        $try();
        self::assertTrue($this->end(self::SOL, $second)['ok']);
        $third = $this->hold(self::SOL, ['named_address' => self::OWNERKEY])['hold_id'];

        self::assertSame('second_person_needed', $this->link(self::STAFF, self::SOL2, self::OTHER)['reason']);
        $try();
        $try();

        self::assertSame([$second, $third], array_map(static fn (array $row): int => $row['payload']['hold_id'], self::tries()), 'once for each hold');
        self::assertSame([$third, self::MEMBER], [Holds::readActive()[0]['id'], Holds::readActive()[0]['last_try_by']]);
    }

    /** The other administrators read which owner key is held, and the yes. */
    public function testTheMailNamesTheHeldOwnerKeyAndTheYes(): void
    {
        $this->hold(self::SOL, ['named_address' => self::OWNERKEY, 'owner_yes' => 'Yes, on the phone.']);
        self::assertStringContainsString('This owner key is on hold too, for every page it could prove: ' . self::OWNERKEY, $GLOBALS['__mails'][0][2]);
        self::assertStringContainsString('Phillip&#039;s yes: Yes, on the phone.', $GLOBALS['__mails'][0][2]);
        self::assertSame('Yes, on the phone.', Reads::state(self::SOL, self::STAFF2)['hold']['owner_yes'] ?? null);

        $GLOBALS['__mails'] = [];
        $this->hold(self::SOL2, ['named_address' => self::NODE2]);
        self::assertStringNotContainsString('owner key', $GLOBALS['__mails'][0][2], 'the identity is no owner key');
        self::assertStringContainsString('Phillip&#039;s yes: not needed', $GLOBALS['__mails'][0][2]);
    }

    /** Linked while on hold and no email went out: the answer says so, and the link stands. */
    public function testALinkWithoutAMailSaysSo(): void
    {
        $this->hold(self::HUB);
        $GLOBALS['__mail_ok'] = false;

        $linked = $this->link(self::STAFF2, self::HUB, self::OTHER);

        self::assertSame([true, false], [$linked['ok'], $linked['mail_sent'] ?? null]);
        self::assertSame(self::OTHER, $this->owner(self::HUB));
    }

    // ── what staff read ─────────────────────────────────────────────────

    public function testTheStateOfAPageNamesTheOtherPagesWithTheKey(): void
    {
        $this->page(self::OSMO, 'Northgate on Osmosis', 'ch-osmo', self::address('osmovaloper'));
        self::assertTrue($this->link(self::STAFF2, self::OSMO, self::OTHER)['ok']);

        $open = Reads::state(self::HUB, self::STAFF);
        self::assertSame([
            'page_id' => self::HUB, 'chain' => ['slug' => 'ch-hub', 'name' => 'Cosmos Hub'], 'operator_address' => self::address('cosmosvaloper'),
            'can_hold' => true, 'owner_key_chain' => false, 'claimed_with_wallet' => false, 'hold' => null,
            'same_key' => [['page_id' => self::OSMO, 'title' => 'Northgate on Osmosis', 'chain' => ['slug' => 'ch-osmo', 'name' => 'Osmosis'], 'operator_address' => self::address('osmovaloper'), 'owner' => 'staff']],
            'hold_needs_yes' => false, 'owner_key_needs_yes' => false, 'link_needs_yes' => false, 'owner_key_hold_elsewhere' => false,
        ], $open);
        self::assertFalse(Reads::state(self::OSMO, self::STAFF)['claimed_with_wallet'] ?? true, 'its owner was linked by staff');

        $holdId = $this->hold(self::HUB)['hold_id'];
        $this->wallet(self::MEMBER, 'ch-osmo', self::address('osmo'));
        $this->claim(self::OSMO);

        $hold = Reads::state(self::OSMO, self::STAFF)['hold'] ?? null;
        self::assertSame([$holdId, self::HUB, 'Northgate', 'ana', self::SOURCE, 'project.example', 'mia'], [$hold['id'], $hold['page']['page_id'], $hold['page']['title'], $hold['set_by']['handle'], $hold['source'], $hold['source_host'], $hold['last_try']['user']['handle']]);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $hold['set_at']);
        self::assertSame([$hold], Reads::all()['items']);
    }

    public function testAPageNobodyCanClaimAndNoPage(): void
    {
        self::assertSame([false, null, []], [Reads::state(self::THOR, self::STAFF)['can_hold'] ?? null, Reads::state(self::THOR, self::STAFF)['hold'] ?? null, Reads::state(self::THOR, self::STAFF)['same_key'] ?? null]);
        self::assertNull(Reads::state(976199, self::STAFF));
        self::assertSame(['items' => []], Reads::all());
    }

    /** The directory: this validator can't be claimed, its network still can. */
    public function testTheDirectorySeparatesTheValidatorFromItsNetwork(): void
    {
        $this->hold(self::HUB);
        Holds::forget();

        $list = AdminValidatorReadService::directory('ch-hub', '', '', 0, 25);

        self::assertSame([self::HUB => false, self::ELSE => true], array_column($list['items'], 'wallet_claim_possible', 'page_id'));
        self::assertTrue(array_column($list['chains'], 'wallet_claim_possible', 'slug')['ch-hub']);
    }

    public function testStaffReadsFailInsteadOfSayingNoHold(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/FROM .*onchain_claim_holds/';
        foreach ([static fn () => Reads::state(self::HUB, self::STAFF), Reads::all(...)] as $read) {
            try {
                $read();
                self::fail('a failed read must not answer');
            } catch (RepositoryReadFailure) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
