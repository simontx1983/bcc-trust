<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\ValidatorStepUpRepository as StepUps;
use BCC\Trust\Onchain\Services\PageOwnershipAligner;
use BCC\Trust\Onchain\Services\ValidatorRelationshipService as Service;
use BCC\Trust\Onchain\Services\ValidatorStepUpService;
use BCC\Trust\Onchain\Support\RelationshipLogAnchor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The staff owner link / revoke / cancel on a real engine: the step-up is
 * spent, the claim rows and the log row commit together (or not at all), D3
 * refuses any change against an owner proven by a wallet, and the page is
 * queued for the ownership aligner.
 *
 * Separate processes: the test defines BCC_ENCRYPTION_KEY and WordPress
 * hook shims that must not leak.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(Service::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorRelationshipServiceIntegrationTest extends TestCase
{
    private const STAFF = 971001;
    private const OWNER = 971002;
    private const OTHER = 971003;
    private const PAGE  = 971101;
    private const CODE  = '424242';

    private int $validatorId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'relationship-service-test-key');
        }
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void { $GLOBALS["__actions"][] = [$hook, ...$args]; }');
        }
        if (!function_exists('wp_next_scheduled')) {
            eval('function wp_next_scheduled(string $hook, array $args = []): int|false { return false; }');
        }
        $GLOBALS['__actions']      = [];
        $GLOBALS['bcc_scheduled']  = [];
        $GLOBALS['__bcc_ineligible_targets'] = [];
        require_once dirname(__DIR__) . '/Stubs/validator-link-target-stub.php';
        $this->cleanUp();

        global $wpdb;
        $wpdb->insert(ChainRepository::table(), ['slug' => 'vrs-chain', 'name' => 'VRS', 'chain_type' => 'cosmos']);
        $chainId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => 'cosmosvaloper1vrs' . uniqid(), 'chain_id' => $chainId,
            'moniker' => 'VRS Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $this->validatorId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validatorId]);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ClaimRepository::table() . '` WHERE user_id IN (%d, %d)', self::OWNER, self::OTHER));
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->prefix}bcc_wallet_links` WHERE user_id IN (%d, %d)", self::OWNER, self::OTHER));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . StepUps::table() . '` WHERE user_id = %d', self::STAFF));
        $wpdb->query('DELETE FROM `' . Log::table() . '`');
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE moniker = 'VRS Fixture'");
        $wpdb->query("DELETE FROM `" . ChainRepository::table() . "` WHERE slug = 'vrs-chain'");
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = '_bcc_onchain_validator_id'", self::PAGE));
        delete_option(RelationshipLogAnchor::OPTION);
        delete_option(PageOwnershipAligner::PENDING);
    }

    private static function stepUp(string $action, int $targetUserId): string
    {
        $id = bin2hex(random_bytes(16));
        StepUps::create([
            'id' => $id, 'user_id' => self::STAFF, 'action' => $action, 'page_id' => self::PAGE,
            'target_user_id' => $targetUserId, 'role' => 'owner', 'code_hash' => ValidatorStepUpService::codeHash($id, self::CODE),
            'created_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 600), 'resend_after' => null,
        ]);

        return $id;
    }

    private function seedOwner(int $userId, string $method): int
    {
        global $wpdb;
        foreach ([['validator', $this->validatorId], ['page', self::PAGE]] as [$type, $entity]) {
            $wpdb->insert(ClaimRepository::table(), [
                'user_id' => $userId, 'entity_type' => $type, 'entity_id' => $entity,
                'wallet_address' => $method === 'staff' ? '' : 'cosmos1own', 'chain_id' => $method === 'staff' ? 0 : 7,
                'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => $method,
                'verified_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if ($type === 'validator') {
                $claimId = (int) $wpdb->insert_id;
            }
        }

        return $claimId ?? 0;
    }

    /** @return array<string, mixed> */
    private function link(int $userId, ?string $stepUpId = null, string $code = self::CODE, ?string $ref = 'https://operator.example/proof'): array
    {
        return Service::linkOwnerByStaff(self::STAFF, self::PAGE, $userId, 'website', 'Confirmed on the operator site.', $ref, $stepUpId ?? self::stepUp('link_owner', $userId), $code);
    }

    /** @return list<string> */
    private static function logActions(): array
    {
        return array_map(static fn (object $r): string => (string) $r->action, Log::rowsAfter(0, 50));
    }

    public function testAStaffLinkWritesTheOwnerAndTheLogTogether(): void
    {
        $stepUp = self::stepUp('link_owner', self::OWNER);

        $result = $this->link(self::OWNER, $stepUp);

        self::assertTrue($result['ok']);
        self::assertSame(['state' => 'RESOLVED', 'user_id' => self::OWNER], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE));
        self::assertSame([['claim_id' => $result['link_id'], 'user_id' => self::OWNER, 'verification_method' => 'staff']], ClaimRepository::ownerClaimsForPageStrict(self::PAGE));
        self::assertSame(['owner_linked'], self::logActions());
        $row = Log::rowsAfter(0, 1)[0];
        self::assertSame(['staff', (string) self::STAFF, (string) self::OWNER], [$row->actor_kind, (string) $row->actor_user_id, (string) $row->subject_user_id]);
        self::assertSame(['seq' => 1, 'row_hash' => $row->row_hash], RelationshipLogAnchor::get(), 'the anchor follows the head');
        self::assertNotNull(StepUps::find($stepUp, self::STAFF)?->used_at, 'the step-up is spent');
        self::assertContains(['hook' => PageOwnershipAligner::HOOK, 'args' => [self::PAGE]], array_map(static fn (array $s): array => ['hook' => $s['hook'], 'args' => $s['args']], $GLOBALS['bcc_scheduled']));
        self::assertContains('bcc_validator_relationship_changed', array_column($GLOBALS['__actions'], 0));
    }

    public function testAWalletProvenOwnerIsLockedForStaff(): void
    {
        $this->seedOwner(self::OTHER, 'wallet');
        $stepUp = self::stepUp('link_owner', self::OWNER);

        self::assertSame(['ok' => false, 'reason' => 'wallet_owner_present', 'status' => 409], $this->link(self::OWNER, $stepUp));
        self::assertSame([], self::logActions(), 'nothing written');
        self::assertNull(StepUps::find($stepUp, self::STAFF)?->used_at, 'the step-up spend rolled back with the change');
        self::assertSame(self::OTHER, ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['user_id']);
    }

    public function testAnUnknownMethodIsLockedForStaffToo(): void
    {
        $this->seedOwner(self::OTHER, 'mystery');

        self::assertSame('wallet_owner_present', $this->link(self::OWNER)['reason']);
    }

    /** Exclusivity reads the page's own owner rows, not only the claims the resolvers see. */
    public function testAProofOwnerRowOnThePageAloneIsLockedForStaff(): void
    {
        global $wpdb;
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => self::PAGE,
            'wallet_address' => 'cosmos1own', 'chain_id' => 7, 'claim_role' => 'operator',
            'status' => 'verified', 'verification_method' => 'wallet', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);

        self::assertSame('wallet_owner_present', $this->link(self::OWNER)['reason']);
        self::assertSame([], self::logActions());
    }

    /** ...and every OTHER page bound to the validator. */
    public function testAnOwnerRowOnAnotherBoundPageIsAnIncumbentToo(): void
    {
        global $wpdb;
        $other = self::PAGE + 1;
        $wpdb->insert($wpdb->postmeta, ['post_id' => $other, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validatorId]);
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => $other,
            'wallet_address' => '', 'chain_id' => 0, 'claim_role' => 'operator',
            'status' => 'verified', 'verification_method' => 'staff', 'verified_by' => self::STAFF, 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
        try {
            self::assertSame('owner_exists', $this->link(self::OWNER)['reason']);
        } finally {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = '_bcc_onchain_validator_id'", $other));
        }
    }

    // ── a wallet proof claims the validator (the page-claim flow) ──────

    /** The wallet the proof was made with, linked and verified: claimByWallet() asks for it. */
    private static function linkedWallet(int $userId, string $address): string
    {
        global $wpdb;
        $table = $wpdb->prefix . 'bcc_wallet_links';
        $wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE user_id = %d AND wallet_address = %s", $userId, $address));
        self::assertNotFalse($wpdb->insert($table, [
            'user_id' => $userId, 'post_id' => 0, 'wallet_address' => $address, 'chain_id' => 7,
            'wallet_type' => 'user', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]), 'fixture: wallet ' . $wpdb->last_error);

        return $address;
    }

    /** @return array<string, mixed> */
    private function walletClaim(int $userId): array
    {
        return Service::claimByWallet($userId, $this->validatorId, self::linkedWallet($userId, 'cosmos1proof' . $userId), 7, self::PAGE);
    }

    /** @return array{status: string, method: string}|null */
    private function row(int $userId, string $type, int $entity): ?array
    {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare(
            'SELECT status, verification_method, claim_role FROM `' . ClaimRepository::table() . '` WHERE user_id = %d AND entity_type = %s AND entity_id = %d',
            $userId,
            $type,
            $entity
        ));

        return $r === null ? null : ['status' => (string) $r->status, 'method' => (string) $r->verification_method, 'role' => (string) $r->claim_role];
    }

    /** Phillip's precedence: a wallet proof supersedes a staff approval, in one run. */
    public function testAWalletProofSupersedesAStaffApprovedOwner(): void
    {
        $this->seedOwner(self::OTHER, 'staff');

        $result = $this->walletClaim(self::OWNER);

        self::assertTrue($result['success']);
        self::assertSame([self::OTHER], $result['superseded_user_ids']);
        self::assertTrue($result['mirror_written']);
        self::assertSame('revoked', $this->row(self::OTHER, 'validator', $this->validatorId)['status'] ?? null);
        self::assertSame('revoked', $this->row(self::OTHER, 'page', self::PAGE)['status'] ?? null, 'the staff owner\'s page mirror too');
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'role' => 'operator'], $this->row(self::OWNER, 'validator', $this->validatorId));
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'role' => 'operator'], $this->row(self::OWNER, 'page', self::PAGE), 'the mirror is a wallet claim like the claim');
        self::assertSame(['state' => 'RESOLVED', 'user_id' => self::OWNER], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE));
        self::assertSame(['owner_superseded', 'owner_linked'], self::logActions());
        $rows = Log::rowsAfter(0, 5);
        self::assertSame([(string) self::OTHER, 'member', (string) self::OWNER], [(string) $rows[0]->subject_user_id, $rows[0]->actor_kind, (string) $rows[0]->actor_user_id]);
        self::assertSame(['seq' => 2, 'row_hash' => $rows[1]->row_hash], RelationshipLogAnchor::get(), 'anchored after the commit');
        self::assertContains(['hook' => PageOwnershipAligner::HOOK, 'args' => [self::PAGE]], array_map(static fn (array $s): array => ['hook' => $s['hook'], 'args' => $s['args']], $GLOBALS['bcc_scheduled']), 'the page swap is left to the aligner');
        $changed = array_values(array_filter($GLOBALS['__actions'], static fn (array $a): bool => $a[0] === 'bcc_validator_relationship_changed'));
        self::assertSame('owner_superseded', $changed[0][1] ?? null);
        self::assertSame(self::OTHER, $changed[0][3] ?? null, 'the previous owner is the subject');
    }

    public function testAWalletProofNeverSupersedesAProofOwner(): void
    {
        $this->seedOwner(self::OTHER, 'wallet');

        self::assertSame(['success' => false, 'error' => 'already_claimed', 'message' => 'This project already has a verified Operator.'], $this->walletClaim(self::OWNER));
        self::assertSame('verified', $this->row(self::OTHER, 'validator', $this->validatorId)['status'] ?? null);
        self::assertNull($this->row(self::OWNER, 'validator', $this->validatorId));
        self::assertSame([], self::logActions(), 'nothing written');
    }

    public function testAnOwnerOfUnknownMethodIsNeverSupersededEither(): void
    {
        $this->seedOwner(self::OTHER, 'mystery');

        self::assertSame('already_claimed', $this->walletClaim(self::OWNER)['error'] ?? null);
        self::assertSame([], self::logActions());
    }

    // ── the Solana owner key (rev 3.13 §3, R1–R5) ───────────────────────

    /** @return array<string, mixed> */
    private function ownerKeyClaim(int $userId): array
    {
        return Service::claimByWallet($userId, $this->validatorId, self::linkedWallet($userId, 'OwnerKeyWallet' . $userId), 7, self::PAGE, true);
    }

    /** @return list<array<string, mixed>> */
    private static function changedHooks(): array
    {
        return array_values(array_filter($GLOBALS['__actions'], static fn (array $a): bool => $a[0] === 'bcc_validator_relationship_changed'));
    }

    /** @return array<string, mixed> */
    private static function payload(int $index): array
    {
        return (array) json_decode((string) Log::rowsAfter(0, 10)[$index]->payload, true);
    }

    /** R1: the owner key supersedes a node-key owner, on the record, with its own action and reason. */
    public function testAnOwnerKeyProofSupersedesANodeKeyOwner(): void
    {
        $this->seedOwner(self::OTHER, 'solana_identity');

        $result = $this->ownerKeyClaim(self::OWNER);

        self::assertSame([true, [self::OTHER], true], [$result['success'], $result['superseded_user_ids'], $result['mirror_written']]);
        self::assertSame('revoked', $this->row(self::OTHER, 'validator', $this->validatorId)['status'] ?? null);
        self::assertSame('revoked', $this->row(self::OTHER, 'page', self::PAGE)['status'] ?? null, 'the node-key owner\'s page mirror too');
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'role' => 'operator'], $this->row(self::OWNER, 'validator', $this->validatorId));
        self::assertSame(['state' => 'RESOLVED', 'user_id' => self::OWNER], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE));
        self::assertSame(['owner_superseded', 'owner_linked'], self::logActions());
        self::assertSame('superseded_by_owner_key', self::payload(0)['reason'] ?? null);
        self::assertEquals(['user_id' => self::OTHER, 'method' => 'solana_identity'], self::payload(0)['prev'] ?? null);
        self::assertEquals(['user_id' => self::OTHER, 'method' => 'solana_identity'], self::payload(1)['prev'] ?? null);
        $changed = self::changedHooks();
        self::assertSame(['owner_superseded_by_owner_key', self::PAGE, self::OTHER, self::OWNER], array_slice($changed[0] ?? [], 1, 4), 'the action the in-app notice and the email listen for');
        self::assertContains(['hook' => PageOwnershipAligner::HOOK, 'args' => [self::PAGE]], array_map(static fn (array $s): array => ['hook' => $s['hook'], 'args' => $s['args']], $GLOBALS['bcc_scheduled']));
    }

    /** A staff owner is still superseded as a staff owner, whatever the proof. */
    public function testAnOwnerKeyProofSupersedesAStaffOwnerAsAnyProofDoes(): void
    {
        $this->seedOwner(self::OTHER, 'staff');

        self::assertSame([self::OTHER], $this->ownerKeyClaim(self::OWNER)['superseded_user_ids'] ?? null);
        self::assertSame('superseded_by_proof', self::payload(0)['reason'] ?? null);
        self::assertSame('owner_superseded', self::changedHooks()[0][1] ?? null);
    }

    /** R4: the node-key owner proving the owner key is upgraded in place, superseding nobody. */
    public function testANodeKeyOwnerIsUpgradedInPlaceByTheirOwnerKey(): void
    {
        $claimId = $this->seedOwner(self::OWNER, 'solana_identity');

        $result = $this->ownerKeyClaim(self::OWNER);

        self::assertSame([true, $claimId, []], [$result['success'], $result['claim_id'], $result['superseded_user_ids']]);
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'role' => 'operator'], $this->row(self::OWNER, 'validator', $this->validatorId));
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'role' => 'operator'], $this->row(self::OWNER, 'page', self::PAGE));
        self::assertSame(['owner_linked'], self::logActions());
        self::assertEquals(['user_id' => self::OWNER, 'method' => 'solana_identity'], self::payload(0)['prev'] ?? null);
        self::assertContains(['hook' => PageOwnershipAligner::HOOK, 'args' => [self::PAGE]], array_map(static fn (array $s): array => ['hook' => $s['hook'], 'args' => $s['args']], $GLOBALS['bcc_scheduled']));
    }

    /** ...and only by the owner key: any other proof of theirs stays the idempotent no-op. */
    public function testANodeKeyOwnersOtherProofChangesNothing(): void
    {
        $claimId = $this->seedOwner(self::OWNER, 'solana_identity');

        self::assertSame($claimId, $this->walletClaim(self::OWNER)['claim_id'] ?? null);
        self::assertSame('solana_identity', $this->row(self::OWNER, 'validator', $this->validatorId)['method'] ?? null);
        self::assertSame([], self::logActions());
    }

    /**
     * An owner linked by staff proves the validator with their own wallet: the
     * same claim becomes a wallet claim, nobody is superseded, the owner keeps
     * their team, and staff can no longer end it.
     */
    #[DataProvider('walletProofs')]
    public function testAStaffLinkedOwnerIsUpgradedInPlaceByAnyWalletProof(bool $ownerKey): void
    {
        global $wpdb;
        $claimId = $this->link(self::OWNER)['link_id'];
        self::assertNotFalse($wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => self::PAGE, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'administrator', 'status' => 'active', 'verification_method' => 'staff', 'verified_by' => self::STAFF,
            'verified_at' => gmdate('Y-m-d H:i:s'),
        ]));

        $result = $ownerKey ? $this->ownerKeyClaim(self::OWNER) : $this->walletClaim(self::OWNER);

        self::assertSame([true, $claimId, [], true], [$result['success'], $result['claim_id'], $result['superseded_user_ids'], $result['mirror_written']]);
        $proven = ['status' => 'verified', 'method' => 'wallet', 'role' => 'operator'];
        self::assertSame($proven, $this->row(self::OWNER, 'validator', $this->validatorId));
        self::assertSame($proven, $this->row(self::OWNER, 'page', self::PAGE));
        self::assertSame('active', $this->row(self::OTHER, 'page', self::PAGE)['status'] ?? null, 'the owner did not change, so the team stays');
        self::assertSame(['owner_linked', 'owner_linked'], self::logActions());
        self::assertEquals(['user_id' => self::OWNER, 'method' => 'staff'], self::payload(1)['prev'] ?? null);

        // From here it is a proven claim: a second proof writes nothing, staff cannot replace it.
        self::assertSame($claimId, $this->walletClaim(self::OWNER)['claim_id'] ?? null);
        self::assertSame(['owner_linked', 'owner_linked'], self::logActions());
        self::assertSame('wallet_owner_present', $this->link(self::OTHER)['reason'] ?? null);
        self::assertSame($proven, $this->row(self::OWNER, 'validator', $this->validatorId));
    }

    /** A validator with two pages: the upgrade reaches both, so the claim ends on both. */
    public function testAnUpgradedClaimEndsOnEveryPageOfTheValidator(): void
    {
        global $wpdb;
        $second = self::PAGE + 2;
        $wpdb->insert($wpdb->postmeta, ['post_id' => $second, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validatorId]);
        try {
            $claimId = $this->link(self::OWNER)['link_id'];
            // Another member's owner row on the page itself: it stays, and only the member's own changes.
            $wpdb->insert(ClaimRepository::table(), [
                'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => self::PAGE, 'wallet_address' => 'cosmos1other', 'chain_id' => 7,
                'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'wallet',
            ]);

            $result = $this->walletClaim(self::OWNER);

            self::assertSame([true, $claimId, false], [$result['success'], $result['claim_id'], $result['mirror_written']]);
            foreach ([self::PAGE, $second] as $page) {
                self::assertSame(['status' => 'verified', 'method' => 'wallet', 'role' => 'operator'], $this->row(self::OWNER, 'page', $page));
            }
            self::assertSame('cosmos1other', $wpdb->get_var($wpdb->prepare('SELECT wallet_address FROM `' . ClaimRepository::table() . "` WHERE user_id = %d AND entity_type = 'page'", self::OTHER)));

            delete_option(PageOwnershipAligner::PENDING);
            self::assertTrue(Service::endOwnerClaim($claimId, 'wallet_unlinked', 'system', null));

            foreach ([self::PAGE, $second] as $page) {
                self::assertSame('revoked', $this->row(self::OWNER, 'page', $page)['status'] ?? null);
                self::assertTrue(ClaimRepository::userHadRevokedOwnerRowOnPage(self::OWNER, $page), 'the aligner may take the page off them');
            }
            self::assertEqualsCanonicalizing([self::PAGE, $second], PageOwnershipAligner::pending());
        } finally {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = '_bcc_onchain_validator_id'", $second));
        }
    }

    /** A page row the member holds through another claim, or another member's row, is not this claim's to change. */
    public function testAnUpgradeLeavesAPageRowOfAnotherClaim(): void
    {
        global $wpdb;
        $second = self::PAGE + 2;
        $third  = self::PAGE + 3;
        $this->link(self::OWNER);
        foreach ([$second, $third] as $page) {
            $wpdb->insert($wpdb->postmeta, ['post_id' => $page, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validatorId]);
        }
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => $third, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'staff', 'verified_by' => self::STAFF,
        ]);
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OWNER, 'entity_type' => 'page', 'entity_id' => $second, 'wallet_address' => 'cosmos1elsewhere', 'chain_id' => 9,
            'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'wallet',
        ]);
        try {
            self::assertTrue($this->walletClaim(self::OWNER)['success']);

            self::assertSame('cosmos1elsewhere', $wpdb->get_var($wpdb->prepare('SELECT wallet_address FROM `' . ClaimRepository::table() . "` WHERE user_id = %d AND entity_type = 'page' AND entity_id = %d", self::OWNER, $second)));
            self::assertNull($this->row(self::OWNER, 'page', $third));
            self::assertSame('staff', $this->row(self::OTHER, 'page', $third)['method'] ?? null);
        } finally {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id IN (%d, %d) AND meta_key = '_bcc_onchain_validator_id'", $second, $third));
        }
    }

    /** @return array<string, array{bool}> */
    public static function walletProofs(): array
    {
        return ['a wallet' => [false], 'the owner key' => [true]];
    }

    /** R3: two wallet proofs of the same kind never replace each other (until A4). */
    public function testAnOwnerKeyProofNeverSupersedesAWalletOwner(): void
    {
        $this->seedOwner(self::OTHER, 'wallet');

        self::assertSame('already_claimed', $this->ownerKeyClaim(self::OWNER)['error'] ?? null);
        self::assertSame('verified', $this->row(self::OTHER, 'validator', $this->validatorId)['status'] ?? null);
        self::assertNull($this->row(self::OWNER, 'validator', $this->validatorId));
        self::assertSame([], self::logActions());
    }

    /** Only the owner key outranks the node key: any other wallet proof is refused. */
    public function testANodeKeyOwnerIsNeverSupersededByAnyOtherProof(): void
    {
        $this->seedOwner(self::OTHER, 'solana_identity');

        self::assertSame('already_claimed', $this->walletClaim(self::OWNER)['error'] ?? null);
        self::assertSame('verified', $this->row(self::OTHER, 'validator', $this->validatorId)['status'] ?? null);
        self::assertSame([], self::logActions());
    }

    /** Every bound page the proof takes is aligned, not only the page claimed through (a pre-existing gap). */
    public function testEveryBoundPageTheProofTakesIsAligned(): void
    {
        global $wpdb;
        $other = self::PAGE + 2;
        $wpdb->insert($wpdb->postmeta, ['post_id' => $other, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validatorId]);
        try {
            self::assertTrue($this->walletClaim(self::OWNER)['success']);

            self::assertSame(['state' => 'RESOLVED', 'user_id' => self::OWNER], ClaimRepository::resolveVerifiedOperatorForPageStrict($other));
            $aligned = array_map(
                static fn (array $s): int => (int) ($s['args'][0] ?? 0),
                array_values(array_filter($GLOBALS['bcc_scheduled'], static fn (array $s): bool => $s['hook'] === PageOwnershipAligner::HOOK))
            );
            self::assertEqualsCanonicalizing([self::PAGE, $other], array_values(array_unique($aligned)));
        } finally {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = '_bcc_onchain_validator_id'", $other));
        }
    }

    public function testAFirstWalletClaimIsLinkedAndMirrored(): void
    {
        $result = $this->walletClaim(self::OWNER);

        self::assertSame([true, [], true], [$result['success'], $result['superseded_user_ids'], $result['mirror_written']]);
        self::assertSame(['owner_linked'], self::logActions());
        self::assertSame('wallet', $this->row(self::OWNER, 'page', self::PAGE)['method'] ?? null);
    }

    /** The stored row carries the owner and the claim mark: a claim refreshes it, a repeat has nothing to refresh. */
    public function testAWalletClaimQueuesThePageForARefreshOnce(): void
    {
        self::unqueue(self::PAGE);
        self::assertTrue($this->walletClaim(self::OWNER)['success']);
        self::assertSame(1, self::unqueue(self::PAGE));

        self::assertTrue($this->walletClaim(self::OWNER)['success']);
        self::assertSame(0, self::unqueue(self::PAGE));
    }

    public function testEveryWayAClaimEndsQueuesThePageForARefresh(): void
    {
        self::unqueue(self::PAGE);
        $claims  = \BCC\Trust\Onchain\Services\ClaimService::class;
        $claimId = $this->seedOwner(self::OWNER, 'wallet');
        self::assertTrue($claims::revokeClaim($claimId, 'wallet_link_gone', 'system', null));
        self::assertSame(1, self::unqueue(self::PAGE), 'the weekly check');

        self::assertTrue($this->walletClaim(self::OWNER)['success']);
        self::unqueue(self::PAGE);
        self::assertSame(1, $claims::revokeAllForUser(self::OWNER, 'wallet_unlinked', 'cosmos1proof' . self::OWNER, 7, 'member', self::OWNER));
        self::assertSame(1, self::unqueue(self::PAGE), 'the member removes the wallet');

        $link = $this->link(self::OWNER);
        self::assertTrue($link['ok']);
        self::assertSame(1, self::unqueue(self::PAGE), 'a staff link');
        self::assertTrue(Service::revokeOwnerByStaff(self::STAFF, self::PAGE, (int) $link['link_id'], 'linked_in_error', '', self::stepUp('revoke_owner', self::OWNER), self::CODE)['ok']);
        self::assertSame(1, self::unqueue(self::PAGE), 'staff end it');
    }

    /** Takes the page out of the refresh queue and says whether it was in it. */
    private static function unqueue(int $pageId): int
    {
        global $wpdb;

        return (int) $wpdb->query($wpdb->prepare('DELETE FROM `' . \BCC\Trust\Core\Database\TableRegistry::dirtyQueue() . '` WHERE page_id = %d', $pageId));
    }

    public function testAReClaimBySameUserIsIdempotent(): void
    {
        $first  = $this->walletClaim(self::OWNER);
        $second = $this->walletClaim(self::OWNER);

        self::assertSame($first['claim_id'], $second['claim_id']);
        self::assertSame(['owner_linked'], self::logActions(), 'one record, not two');
    }

    /** C-a+: a team member's own wallet proof ends their membership on the record. */
    public function testATeamMembersWalletClaimEndsTheirMembershipOnTheRecord(): void
    {
        global $wpdb;
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OWNER, 'entity_type' => 'page', 'entity_id' => self::PAGE,
            'wallet_address' => '', 'chain_id' => 0, 'claim_role' => 'representative',
            'status' => 'active', 'verification_method' => 'staff', 'verified_by' => self::STAFF,
        ]);

        self::assertTrue($this->walletClaim(self::OWNER)['success']);

        self::assertSame(['team_member_removed', 'owner_linked'], self::logActions());
        self::assertSame(['status' => 'verified', 'method' => 'wallet', 'role' => 'operator'], $this->row(self::OWNER, 'page', self::PAGE));
        self::assertEquals(['role' => 'representative', 'reason' => 'became_owner'], json_decode((string) Log::rowsAfter(0, 1)[0]->payload, true));
    }

    public function testAnotherUsersOwnerRowOnThePageSkipsOnlyTheMirror(): void
    {
        global $wpdb;
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => self::PAGE,
            'wallet_address' => 'cosmos1x', 'chain_id' => 7, 'claim_role' => 'operator',
            'status' => 'verified', 'verification_method' => 'wallet', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $result = $this->walletClaim(self::OWNER);

        self::assertSame([true, false], [$result['success'], $result['mirror_written']]);
        self::assertSame('verified', $this->row(self::OWNER, 'validator', $this->validatorId)['status'] ?? null, 'the claim stands');
        self::assertNull($this->row(self::OWNER, 'page', self::PAGE));
    }

    /** Security #881: a link to a member who is not eligible is refused INSIDE the run. */
    public function testALinkToAnIneligibleMemberIsRefusedAndNothingIsWritten(): void
    {
        $GLOBALS['__bcc_ineligible_targets'] = [self::OWNER];
        $stepUp = self::stepUp('link_owner', self::OWNER);

        self::assertSame(['ok' => false, 'reason' => 'target_not_eligible', 'status' => 422], $this->link(self::OWNER, $stepUp));
        self::assertNull(ClaimRepository::getUserClaim(self::OWNER, 'validator', $this->validatorId, ['operator']));
        self::assertSame([], self::logActions());
        self::assertNull(StepUps::find($stepUp, self::STAFF)?->used_at, 'the step-up is not spent');
    }

    /** Security #881 belt: a page that is not bound to the validator is never mirrored. */
    public function testAWalletClaimNeverMirrorsAnUnboundPage(): void
    {
        $result = Service::claimByWallet(self::OWNER, $this->validatorId, self::linkedWallet(self::OWNER, 'cosmos1proof'), 7, self::PAGE + 50);

        self::assertSame([true, false], [$result['success'], $result['mirror_written']]);
        self::assertSame('verified', $this->row(self::OWNER, 'validator', $this->validatorId)['status'] ?? null);
        self::assertNull($this->row(self::OWNER, 'page', self::PAGE + 50));
        self::assertSame('0', (string) Log::rowsAfter(0, 1)[0]->page_id, 'and never named in the log');
    }

    /** Review #881: a validator's page mirror is written under the PAGE lock a collection mirror takes. */
    public function testAWalletClaimWaitsForThePageLock(): void
    {
        $other = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        $held = $other->query("SELECT GET_LOCK('bcc_claim:page:" . self::PAGE . ":operator', 0) AS got")->fetch_assoc();
        self::assertSame('1', (string) ($held['got'] ?? ''), 'control: the other connection holds the page lock');
        try {
            $result = $this->walletClaim(self::OWNER);
        } finally {
            $other->query("SELECT RELEASE_LOCK('bcc_claim:page:" . self::PAGE . ":operator')");
            $other->close();
        }

        self::assertSame(['success' => false, 'error' => 'transient'], array_intersect_key($result, ['success' => 1, 'error' => 1]));
        self::assertNull($this->row(self::OWNER, 'validator', $this->validatorId), 'nothing written without the page lock');
        self::assertSame([], self::logActions());
    }

    // ── member-side and system ends (C1b-2) ────────────────────────────

    /** @return list<object> */
    private static function revokedRows(): array
    {
        return array_values(array_filter(Log::rowsAfter(0, 50), static fn (object $r): bool => (string) $r->action === 'owner_revoked'));
    }

    public function testTheWeeklySweepEndsAnOwnerClaimOnTheRecordAsTheSystem(): void
    {
        $claimId = $this->seedOwner(self::OWNER, 'wallet');

        self::assertTrue(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, 'wallet_link_gone', 'system', null));

        self::assertSame('revoked', $this->row(self::OWNER, 'validator', $this->validatorId)['status'] ?? null);
        $rows = self::revokedRows();
        self::assertCount(1, $rows);
        self::assertSame(['system', '', (string) self::OWNER], [$rows[0]->actor_kind, (string) $rows[0]->actor_user_id, (string) $rows[0]->subject_user_id]);
        $payload = json_decode((string) $rows[0]->payload, true);
        self::assertSame(['wallet_link_gone', 'wallet'], [$payload['reason'] ?? null, $payload['prev']['method'] ?? null]);
        self::assertSame(['seq' => (int) $rows[0]->seq, 'row_hash' => $rows[0]->row_hash], RelationshipLogAnchor::get(), 'anchored after the commit');
        self::assertContains(['hook' => PageOwnershipAligner::HOOK, 'args' => [self::PAGE]], array_map(static fn (array $s): array => ['hook' => $s['hook'], 'args' => $s['args']], $GLOBALS['bcc_scheduled']), 'the aligner retries the page release');
    }

    /** The re-verify ending an owner-key claim whose withdraw authority changed: on the record, with that reason. */
    public function testTheWeeklySweepEndsAChangedOwnerKeyClaimOnTheRecord(): void
    {
        $claimId = $this->seedOwner(self::OWNER, 'wallet');

        self::assertTrue(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, 'owner_key_changed', 'system', null));

        self::assertSame('revoked', $this->row(self::OWNER, 'validator', $this->validatorId)['status'] ?? null);
        self::assertSame('revoked', $this->row(self::OWNER, 'page', self::PAGE)['status'] ?? null);
        $rows = self::revokedRows();
        self::assertCount(1, $rows);
        self::assertSame(['system', (string) self::OWNER], [$rows[0]->actor_kind, (string) $rows[0]->subject_user_id]);
        self::assertSame('owner_key_changed', json_decode((string) $rows[0]->payload, true)['reason'] ?? null);
    }

    public function testAWalletUnlinkAndADeletionNameTheirInitiator(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::assertSame(1, \BCC\Trust\Onchain\Services\ClaimService::revokeAllForUser(self::OWNER, 'wallet_unlinked', 'cosmos1own', 7, 'member', self::OWNER));
        $rows = self::revokedRows();
        self::assertSame(['member', (string) self::OWNER], [$rows[0]->actor_kind, (string) $rows[0]->actor_user_id]);

        $this->seedOtherValidatorOwner();
        \BCC\Trust\Onchain\Services\ClaimService::purgeForDeletedUser(self::OTHER, 'staff', self::STAFF);
        $rows = self::revokedRows();
        self::assertSame(['staff', (string) self::STAFF, (string) self::OTHER], [$rows[1]->actor_kind, (string) $rows[1]->actor_user_id, (string) $rows[1]->subject_user_id]);
        self::assertNull($this->row(self::OTHER, 'validator', $this->validatorId), 'and the rows are purged, as before');
    }

    public function testNothingToEndWritesNoRecord(): void
    {
        $claimId = $this->seedOwner(self::OWNER, 'wallet');
        self::assertTrue(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, 'wallet_link_gone'));

        self::assertFalse(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, 'wallet_link_gone'), 'already revoked');
        self::assertCount(1, self::revokedRows(), 'owner_revoked only when something was revoked');
    }

    /**
     * This path announced nothing at all, so the member was never told
     * their ownership had ended. It announces now, carrying the actor kind
     * the dispatcher picks the audience from.
     */
    public function testAMemberEndAnnouncesTheChangeWithTheActorKind(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');

        self::assertSame(1, \BCC\Trust\Onchain\Services\ClaimService::revokeAllForUser(self::OWNER, 'wallet_unlinked', 'cosmos1own', 7, 'member', self::OWNER));

        $changed = self::changedHooks();
        self::assertCount(1, $changed, 'one announcement for one revoke');
        self::assertSame(
            ['owner_revoked', self::PAGE, self::OWNER, self::OWNER],
            [$changed[0][1] ?? null, $changed[0][2] ?? null, $changed[0][3] ?? null, $changed[0][4] ?? null]
        );
        self::assertSame('member', $changed[0][7] ?? null, 'the actor kind rides along');
        self::assertSame(
            (int) self::revokedRows()[0]->page_id,
            $changed[0][2] ?? null,
            'the announcement and the log row name the same page'
        );
    }

    /** A system end announces itself too; what it means is the dispatcher's business. */
    public function testASystemEndAnnouncesItselfAsTheSystem(): void
    {
        $claimId = $this->seedOwner(self::OWNER, 'wallet');

        self::assertTrue(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, 'wallet_link_gone', 'system', null));

        $changed = self::changedHooks();
        self::assertCount(1, $changed);
        self::assertSame(['owner_revoked', 'system'], [$changed[0][1] ?? null, $changed[0][7] ?? null]);
    }

    /** F-648: a chain-side end announces its reason; ending it again announces nothing. */
    public function testAChainSideSystemEndAnnouncesItsReasonOnce(): void
    {
        foreach (['owner_key_changed', 'validator_row_gone', 'operator_address_mismatch'] as $reason) {
            $GLOBALS['__actions'] = [];
            $this->cleanUpClaims();
            $claimId = $this->seedOwner(self::OWNER, 'wallet');

            self::assertTrue(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, $reason, 'system', null));
            self::assertFalse(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, $reason, 'system', null));

            $changed = self::changedHooks();
            self::assertCount(1, $changed, $reason);
            self::assertSame(['system', $reason], [$changed[0][7] ?? null, $changed[0][8] ?? null]);
        }
    }

    private function cleanUpClaims(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ClaimRepository::table() . '` WHERE user_id = %d', self::OWNER));
    }

    /**
     * The announcement sits in the same branch as the log row: a revoke
     * that revoked nothing announces nothing. Without this, an
     * unconditional raise would ring on every repeat call.
     */
    public function testAnEndThatRevokedNothingAnnouncesNothing(): void
    {
        $claimId = $this->seedOwner(self::OWNER, 'wallet');
        self::assertTrue(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, 'wallet_unlinked', 'member', self::OWNER));
        self::assertCount(1, self::changedHooks(), 'the first end announced');

        self::assertFalse(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, 'wallet_unlinked', 'member', self::OWNER), 'already revoked');
        self::assertCount(1, self::changedHooks(), 'and the second announced nothing');
    }

    public function testAnEndThatCannotTakeTheLogLockThrowsAndWritesNothing(): void
    {
        $claimId = $this->seedOwner(self::OWNER, 'wallet');
        $other   = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        $other->query("SELECT GET_LOCK('" . Log::LOCK_NAME . "', 0)");
        try {
            \BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, 'wallet_link_gone');
            self::fail('a revoke without the log lock must throw (the caller counts it as failed)');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('busy', $e->getMessage());
        } finally {
            $other->query("SELECT RELEASE_LOCK('" . Log::LOCK_NAME . "')");
            $other->close();
        }

        self::assertSame('verified', $this->row(self::OWNER, 'validator', $this->validatorId)['status'] ?? null);
        self::assertSame([], self::revokedRows());
    }

    public function testTheBreakGlassPutsTheApproverAndEvidenceOnTheRecord(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');

        self::assertSame(1, \BCC\Trust\Onchain\Services\ClaimService::revokeBatchForUser(self::OWNER, 'ownership_disputed', 10, null, null, 'system', null, ['approver' => 'Approver', 'via' => 'cli'], 'Lost key; written approval on file.'));

        $row     = self::revokedRows()[0];
        $payload = json_decode((string) $row->payload, true);
        self::assertSame(['Approver', 'cli', 'ownership_disputed'], [$payload['approver'] ?? null, $payload['via'] ?? null, $payload['reason'] ?? null]);
        self::assertSame('Lost key; written approval on file.', (string) $row->evidence_note);
        self::assertTrue(\BCC\Trust\Onchain\Repositories\ClaimRepository::verifiedValidatorClaimExists(self::OWNER) === false);
    }

    public function testAValidatorClaimArrivingAfterCliPreflightStillRequiresApproval(): void
    {
        self::assertFalse(ClaimRepository::verifiedValidatorClaimExists(self::OWNER));
        $this->seedOwner(self::OWNER, 'wallet');

        foreach ([[[], null], [['approver' => 'Approver'], null], [[], 'Approval recorded'], [['approver' => '  '], 'Approval recorded']] as [$extra, $evidence]) {
            try {
                \BCC\Trust\Onchain\Services\ClaimService::revokeBatchForUser(self::OWNER, 'ownership_disputed', 10, null, null, 'system', null, $extra + ['via' => 'cli'], $evidence);
                self::fail('A fresh validator claim must not bypass CLI approval.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('cli_approval_required', $error->getMessage());
            }
            self::assertSame('verified', $this->row(self::OWNER, 'validator', $this->validatorId)['status'] ?? null);
            self::assertSame([], self::revokedRows());
        }
    }

    /**
     * A claim that moves between the unlocked read (which names the locks)
     * and the locked revoke is not revoked under the wrong validator's
     * locks: the run is abandoned and retried, and the record names the
     * validator the claim is actually on. The move is made from a second
     * connection right after the first read, as a concurrent writer would.
     */
    public function testAClaimThatMovesBeforeTheLocksIsRetriedUnderTheRightLocks(): void
    {
        global $wpdb;
        $claimId = $this->seedOwner(self::OWNER, 'wallet');
        $chainId = (int) $wpdb->get_var("SELECT id FROM `" . ChainRepository::table() . "` WHERE slug = 'vrs-chain'");
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => 'cosmosvaloper1vrs' . uniqid(), 'chain_id' => $chainId,
            'moniker' => 'VRS Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $second = (int) $wpdb->insert_id;
        $page2  = self::PAGE + 1;
        $wpdb->insert($wpdb->postmeta, ['post_id' => $page2, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $second]);

        $other = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        $moved = false;
        $real  = $GLOBALS['wpdb'];
        $GLOBALS['wpdb'] = new class ($real, static function (string $sql) use (&$moved, $other, $claimId, $second): void {
            if (!$moved && str_contains($sql, 'SELECT user_id, entity_type, entity_id, claim_role, status, verification_method')) {
                $moved = true;
                $other->query('UPDATE `' . ClaimRepository::table() . '` SET entity_id = ' . $second . ' WHERE id = ' . $claimId);
            }
        }) {
            public function __construct(private object $inner, private \Closure $afterQuery)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->inner->$name;
            }

            public function __set(string $name, mixed $value): void
            {
                $this->inner->$name = $value;
            }

            public function __isset(string $name): bool
            {
                return isset($this->inner->$name);
            }

            /** @param array<int, mixed> $args */
            public function __call(string $method, array $args): mixed
            {
                return $this->inner->$method(...$args);
            }

            public function query(string $sql): mixed
            {
                $result = $this->inner->query($sql);
                ($this->afterQuery)($sql);

                return $result;
            }
        };
        try {
            self::assertTrue(Service::endOwnerClaim($claimId, 'wallet_link_gone', 'system', null));
        } finally {
            $GLOBALS['wpdb'] = $real;
            $other->close();
            $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = '_bcc_onchain_validator_id'", $page2));
        }

        self::assertTrue($moved, 'the claim moved after the first read');
        self::assertSame('revoked', $this->row(self::OWNER, 'validator', $second)['status'] ?? null);
        $rows = self::revokedRows();
        self::assertCount(1, $rows);
        $payload = json_decode((string) $rows[0]->payload, true);
        self::assertSame($second, $payload['validator_id'] ?? null, 'revoked under the locks of the validator it is on');
        self::assertSame($page2, (int) $rows[0]->page_id);
    }

    /** Only an owner-role validator claim ends through the relationship service; any other keeps the old path. */
    public function testANonOwnerValidatorClaimKeepsTheOldRevokePath(): void
    {
        global $wpdb;
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OWNER, 'entity_type' => 'validator', 'entity_id' => $this->validatorId,
            'wallet_address' => 'cosmos1own', 'chain_id' => 7, 'claim_role' => 'holder',
            'status' => 'verified', 'verification_method' => 'wallet', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $claimId = (int) $wpdb->insert_id;

        self::assertTrue(\BCC\Trust\Onchain\Services\ClaimService::revokeClaim($claimId, 'wallet_link_gone'), 'revoked, never silently skipped');
        self::assertSame('revoked', (string) $wpdb->get_var($wpdb->prepare('SELECT status FROM `' . ClaimRepository::table() . '` WHERE id = %d', $claimId)));
        self::assertSame([], self::revokedRows(), 'no owner record for a non-owner claim');
    }

    private function seedOtherValidatorOwner(): void
    {
        global $wpdb;
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'validator', 'entity_id' => $this->validatorId,
            'wallet_address' => 'cosmos1oth', 'chain_id' => 7, 'claim_role' => 'operator',
            'status' => 'verified', 'verification_method' => 'wallet', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function testAStaffApprovedOwnerMustBeRevokedFirst(): void
    {
        $this->seedOwner(self::OTHER, 'staff');

        self::assertSame(['ok' => false, 'reason' => 'owner_exists', 'status' => 409], $this->link(self::OWNER));
    }

    public function testAWrongCodeIsRefusedAndNothingIsWritten(): void
    {
        $stepUp = self::stepUp('link_owner', self::OWNER);

        self::assertSame(['ok' => false, 'reason' => 'code_invalid', 'status' => 403], $this->link(self::OWNER, $stepUp, '000000'));
        self::assertSame([], ClaimRepository::ownerClaimsForPageStrict(self::PAGE));
        self::assertSame('1', (string) StepUps::find($stepUp, self::STAFF)?->attempts, 'the attempt counted');
    }

    public function testAStepUpForAnotherActionOrTargetIsRefused(): void
    {
        self::assertSame('step_up_invalid', $this->link(self::OWNER, self::stepUp('revoke_owner', self::OWNER))['reason']);
        self::assertSame('step_up_invalid', $this->link(self::OWNER, self::stepUp('link_owner', self::OTHER))['reason']);
        self::assertSame([], ClaimRepository::ownerClaimsForPageStrict(self::PAGE));
        self::assertSame([], self::logActions());
    }

    public function testRevokingAStaffOwnerEndsTheLinkOnTheRecord(): void
    {
        $linkId = $this->link(self::OWNER)['link_id'];

        $result = Service::revokeOwnerByStaff(self::STAFF, self::PAGE, $linkId, 'evidence_withdrawn', 'The proof page is gone.', self::stepUp('revoke_owner', self::OWNER), self::CODE);

        self::assertSame(['ok' => true], $result);
        self::assertSame([], ClaimRepository::ownerClaimsForPageStrict(self::PAGE));
        self::assertSame(['owner_linked', 'owner_revoked'], self::logActions());
        self::assertSame('UNCLAIMED', ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['state']);
    }

    public function testARevokeSpendsAStepUpBoundToThatRevoke(): void
    {
        $linkId = $this->link(self::OWNER)['link_id'];

        foreach ([self::stepUp('cancel_link', self::OWNER), self::stepUp('revoke_owner', self::OTHER)] as $wrong) {
            self::assertSame('step_up_invalid', Service::revokeOwnerByStaff(self::STAFF, self::PAGE, $linkId, 'linked_in_error', '', $wrong, self::CODE)['reason']);
        }
        self::assertSame(self::OWNER, ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['user_id'], 'still the owner');

        $right = self::stepUp('revoke_owner', self::OWNER);
        self::assertSame(['ok' => true], Service::revokeOwnerByStaff(self::STAFF, self::PAGE, $linkId, 'linked_in_error', '', $right, self::CODE));
        self::assertNotNull(StepUps::find($right, self::STAFF)?->used_at, 'the step-up is spent');
    }

    public function testStaffCannotRevokeOrCancelAWalletOwner(): void
    {
        $claimId = $this->seedOwner(self::OTHER, 'wallet');

        self::assertSame('wallet_owner_present', Service::revokeOwnerByStaff(self::STAFF, self::PAGE, $claimId, 'ownership_disputed', '', self::stepUp('revoke_owner', self::OTHER), self::CODE)['reason']);
        self::assertSame('wallet_owner_present', Service::cancelLinkByStaff(self::STAFF, self::PAGE, $claimId, '', self::stepUp('cancel_link', self::OTHER), self::CODE)['reason']);
        self::assertSame(self::OTHER, ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['user_id']);
    }

    public function testACancelledLinkCannotBeCancelledAgain(): void
    {
        $linkId = $this->link(self::OWNER)['link_id'];

        self::assertSame(['ok' => true], Service::cancelLinkByStaff(self::STAFF, self::PAGE, $linkId, 'Linked by mistake.', self::stepUp('cancel_link', self::OWNER), self::CODE));
        self::assertSame(['ok' => false, 'reason' => 'already_cancelled', 'status' => 409], Service::cancelLinkByStaff(self::STAFF, self::PAGE, $linkId, '', self::stepUp('cancel_link', self::OWNER), self::CODE));
        self::assertSame(['owner_linked', 'owner_link_cancelled'], self::logActions());
    }

    public function testEvidenceIsBoundedTextAndAReferenceIsAnHttpLink(): void
    {
        self::assertSame('invalid_evidence', $this->link(self::OWNER, null, self::CODE, 'javascript:alert(1)')['reason']);
        self::assertSame('invalid_evidence', $this->link(self::OWNER, null, self::CODE, 'ftp://operator.example')['reason']);
        self::assertSame('invalid_evidence', Service::linkOwnerByStaff(self::STAFF, self::PAGE, self::OWNER, 'website', str_repeat('x', 2001), null, self::stepUp('link_owner', self::OWNER), self::CODE)['reason']);
        self::assertSame('invalid_evidence', Service::linkOwnerByStaff(self::STAFF, self::PAGE, self::OWNER, 'rumour', 'note', null, self::stepUp('link_owner', self::OWNER), self::CODE)['reason']);
        self::assertSame([], ClaimRepository::ownerClaimsForPageStrict(self::PAGE));
    }

    public function testAPageWithNoValidatorIsNotFound(): void
    {
        self::assertSame(['ok' => false, 'reason' => 'not_a_validator_page', 'status' => 404], Service::linkOwnerByStaff(self::STAFF, 999999, self::OWNER, 'website', 'note', null, self::stepUp('link_owner', self::OWNER), self::CODE));
    }
}
