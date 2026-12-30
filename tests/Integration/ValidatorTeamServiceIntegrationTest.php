<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\REST\ValidatorTeamEndpoint;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Core\Services\ValidatorTeamReadService;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\ValidatorStepUpRepository as StepUps;
use BCC\Trust\Onchain\Services\ClaimReverifySweepService;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\PageTeamSettings;
use BCC\Trust\Onchain\Services\PageOwnershipAligner;
use BCC\Trust\Onchain\Services\ValidatorRelationshipService;
use BCC\Trust\Onchain\Services\ValidatorTeamService as Team;
use BCC\Trust\Onchain\Support\RelationshipLogAnchor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Validator page teams on a real engine: invites, answers, removals, leaving
 * and visibility run under the relationship lock order, every decision is
 * the role policy's on live reads, team rows are never written over an
 * owner row, passwords arrive as bound step-ups, staff obey D3, and each
 * change commits with its log row (or nothing does).
 *
 * Separate processes: the test defines BCC_ENCRYPTION_KEY and WordPress
 * hook shims that must not leak.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(Team::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamServiceIntegrationTest extends TestCase
{
    private const OWNER = 972001;
    private const ADMIN = 972002;
    private const REP   = 972003;
    private const OTHER = 972004;
    private const STAFF = 972005;
    private const PAGE  = 972101;
    private const CAP_BASE = 973000;
    private const BULK_BASE = 975000;
    private const PAGE2 = 972102;

    private int $validatorId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'team-service-test-key');
        }
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void { $GLOBALS["__actions"][] = [$hook, ...$args]; }');
        }
        if (!function_exists('wp_next_scheduled')) {
            eval('function wp_next_scheduled(string $hook, array $args = []): int|false { return false; }');
        }
        $GLOBALS['__actions']                = [];
        $GLOBALS['__bcc_ineligible_targets'] = [];
        require_once dirname(__DIR__) . '/Stubs/validator-link-target-stub.php';
        global $wpdb;
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_blocks` (
            blk_user_id BIGINT UNSIGNED NOT NULL, blk_blocked_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (blk_user_id, blk_blocked_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"));
        $this->cleanUp();

        global $wpdb;
        $wpdb->insert(ChainRepository::table(), ['slug' => 'team-chain', 'name' => 'Team', 'chain_type' => 'cosmos']);
        $chainId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => 'cosmosvaloper1team' . uniqid(), 'chain_id' => $chainId,
            'moniker' => 'Team Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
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
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->prefix}peepso_blocks`
            WHERE blk_user_id IN (%d,%d,%d,%d,%d) OR blk_blocked_id IN (%d,%d,%d,%d,%d)",
            self::OWNER, self::ADMIN, self::REP, self::OTHER, self::STAFF,
            self::OWNER, self::ADMIN, self::REP, self::OTHER, self::STAFF));
        $wpdb->query($wpdb->prepare(
            'DELETE FROM `' . ClaimRepository::table() . '` WHERE user_id IN (%d, %d, %d, %d) OR user_id BETWEEN %d AND %d',
            self::OWNER, self::ADMIN, self::REP, self::OTHER, self::CAP_BASE, self::CAP_BASE + 99
        ));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ClaimRepository::table() . '` WHERE user_id BETWEEN %d AND %d', self::BULK_BASE, self::BULK_BASE + 9999));
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = '_bcc_onchain_validator_id'", self::PAGE2));
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->prefix}bcc_wallet_links` WHERE user_id IN (%d, %d, %d, %d)", self::OWNER, self::ADMIN, self::REP, self::OTHER));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . StepUps::table() . '` WHERE user_id IN (%d, %d, %d)', self::OWNER, self::ADMIN, self::STAFF));
        $wpdb->query('DELETE FROM `' . Log::table() . '`');
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE moniker = 'Team Fixture'");
        $wpdb->query("DELETE FROM `" . ChainRepository::table() . "` WHERE slug = 'team-chain'");
        $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key IN ('_bcc_onchain_validator_id', %s)",
            self::PAGE,
            PageTeamSettings::META_KEY
        ));
        $wpdb->query("DELETE FROM `" . \BCC\Trust\Core\Database\TableRegistry::activity() . "` WHERE action LIKE 'validator_team_%'");
        delete_option(RelationshipLogAnchor::OPTION);
        delete_option(PageOwnershipAligner::PENDING);
        // The page's invite allowance, both buckets the sliding window weighs
        // (RateLimiter keeps each as an options row: _transient_bcc_rl_ +
        // md5(key + '_b' + bucket)), so no count survives into the next test.
        $bucket = intdiv(time(), Team::INVITE_WINDOW_SECS);
        foreach ([$bucket, $bucket - 1] as $b) {
            $wpdb->delete($wpdb->options, ['option_name' => '_transient_bcc_rl_' . md5('validator_team_invite:' . self::PAGE . '_b' . $b)]);
        }
    }

    /** A password-only grant, as ValidatorStepUpService::start() writes one after a correct password. */
    private static function password(int $actor, string $action, int $member, string $role): string
    {
        $id = bin2hex(random_bytes(16));
        StepUps::create([
            'id' => $id, 'user_id' => $actor, 'action' => $action, 'page_id' => self::PAGE,
            'target_user_id' => $member, 'role' => $role, 'code_hash' => null,
            'created_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 600), 'resend_after' => null,
        ]);

        return $id;
    }

    private function seedOwner(int $userId, string $method): void
    {
        global $wpdb;
        foreach ([['validator', $this->validatorId], ['page', self::PAGE]] as [$type, $entity]) {
            $wpdb->insert(ClaimRepository::table(), [
                'user_id' => $userId, 'entity_type' => $type, 'entity_id' => $entity,
                'wallet_address' => $method === 'staff' ? '' : 'cosmos1own', 'chain_id' => $method === 'staff' ? 0 : 7,
                'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => $method,
                'verified_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    private static function seedMember(int $userId, string $role, string $status = 'active', bool $reconfirmed = true, ?int $expiresIn = 86400, int $invitedBy = self::OWNER, bool $byStaff = false): int
    {
        global $wpdb;
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => $userId, 'entity_type' => 'page', 'entity_id' => self::PAGE, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => $role, 'status' => $status, 'verification_method' => 'team', 'invited_by' => $invitedBy,
            'added_by_staff' => $byStaff ? 1 : 0,
            'invite_expires_at' => $expiresIn === null ? null : gmdate('Y-m-d H:i:s', time() + $expiresIn),
            'accepted_at' => $status === 'active' ? gmdate('Y-m-d H:i:s') : null, 'reconfirmed' => $reconfirmed ? 1 : 0,
        ]);

        return (int) $wpdb->insert_id;
    }

    /** @param array<string, array<string, bool>> $roles */
    private static function settings(array|string $roles): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->postmeta, [
            'post_id' => self::PAGE, 'meta_key' => PageTeamSettings::META_KEY,
            'meta_value' => is_string($roles) ? $roles : (string) json_encode(['roles' => $roles]),
        ]);
    }

    /** @return array<string, mixed>|null */
    private static function row(int $userId): ?array
    {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare(
            'SELECT id, claim_role, status, verification_method, invited_by, added_by_staff, reconfirmed, show_publicly, accepted_at
               FROM `' . ClaimRepository::table() . "` WHERE user_id = %d AND entity_type = 'page' AND entity_id = %d",
            $userId,
            self::PAGE
        ), ARRAY_A);

        return is_array($r) ? $r : null;
    }

    /** @return list<array{action: string, actor_kind: string, actor: int|null, subject: int|null, payload: array<mixed>, note: string|null}> */
    private static function log(): array
    {
        return array_map(static fn (object $r): array => [
            'action'     => (string) $r->action,
            'actor_kind' => (string) $r->actor_kind,
            'actor'      => $r->actor_user_id === null ? null : (int) $r->actor_user_id,
            'subject'    => $r->subject_user_id === null ? null : (int) $r->subject_user_id,
            'payload'    => (array) json_decode((string) $r->payload, true),
            'note'       => $r->evidence_note === null ? null : (string) $r->evidence_note,
        ], Log::rowsAfter(0, 50));
    }

    private static function audited(string $action): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM `' . \BCC\Trust\Core\Database\TableRegistry::activity() . '` WHERE action = %s',
            $action
        ));
    }

    /** @return array<string, int|string|bool> */
    private static function refusal(string $reason, int $status): array
    {
        return ['ok' => false, 'reason' => $reason, 'status' => $status];
    }

    // ── inviting ────────────────────────────────────────────────────────

    public function testTheOwnerInvitesAnAdministratorWithTheirPasswordAndTheLogRecordsIt(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');

        $result = Team::inviteByMember(self::OWNER, self::PAGE, self::ADMIN, 'administrator', self::password(self::OWNER, Team::ACTION_ADD, self::ADMIN, 'administrator'));

        self::assertTrue($result['ok']);
        $row = self::row(self::ADMIN);
        self::assertNotNull($row);
        self::assertSame((int) $row['id'], $result['membership_id'] ?? null);
        self::assertSame(['administrator', 'invited', 'team', (string) self::OWNER, '0', '1', '0'], [
            $row['claim_role'], $row['status'], $row['verification_method'], (string) $row['invited_by'],
            (string) $row['added_by_staff'], (string) $row['reconfirmed'], (string) $row['show_publicly'],
        ]);
        $log = self::log();
        self::assertCount(1, $log);
        self::assertSame(['team_member_invited', 'member', self::OWNER, self::ADMIN], [$log[0]['action'], $log[0]['actor_kind'], $log[0]['actor'], $log[0]['subject']]);
        self::assertNull($log[0]['payload']['prev']);
        self::assertSame(['role' => 'administrator', 'status' => 'invited'], $log[0]['payload']['new']);
        self::assertSame('password', $log[0]['payload']['step_up']);
        self::assertNotFalse(get_option(RelationshipLogAnchor::OPTION, false), 'the anchor advanced after the commit');
        self::assertContains(['bcc_validator_team_changed', 'invited', self::PAGE, self::ADMIN, self::OWNER, 'member', (int) $row['id'], 'administrator', (int) Log::rowsAfter(0, 1)[0]->id, false], $GLOBALS['__actions']);
        self::assertSame(1, self::audited('validator_team_invited'));
    }

    public function testAnAdministratorInviteWithoutThePasswordIsRefusedAndWritesNothing(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');

        self::assertSame(self::refusal('password_required', 422), Team::inviteByMember(self::OWNER, self::PAGE, self::ADMIN, 'administrator', null));
        self::assertNull(self::row(self::ADMIN));
        self::assertSame([], self::log());
    }

    public function testAPasswordGrantForAnotherMemberOrRoleDoesNotBind(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $forOther = self::password(self::OWNER, Team::ACTION_ADD, self::OTHER, 'administrator');
        $forRep   = self::password(self::OWNER, Team::ACTION_ADD, self::ADMIN, 'representative');

        self::assertSame(self::refusal('step_up_invalid', 403), Team::inviteByMember(self::OWNER, self::PAGE, self::ADMIN, 'administrator', $forOther));
        self::assertSame(self::refusal('step_up_invalid', 403), Team::inviteByMember(self::OWNER, self::PAGE, self::ADMIN, 'administrator', $forRep));
        self::assertNull(self::row(self::ADMIN));
        self::assertSame([], self::log());
    }

    public function testARepresentativeInviteThatReachesNoDelegatorNeedsNoPassword(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::settings([
            'representative' => ['publish_announcements' => false, 'reply_messages' => false, 'post_feed' => false],
        ]);

        $result = Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', null);

        self::assertTrue($result['ok']);
        self::assertSame('0', (string) self::row(self::REP)['reconfirmed'], 'no password, so never reconfirmed (C-c)');
        self::assertNull(self::log()[0]['payload']['step_up']);
    }

    public function testARepresentativeInviteThatReachesDelegatorsNeedsThePassword(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');

        self::assertSame(self::refusal('password_required', 422), Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', null));
        self::assertNull(self::row(self::REP));
    }

    public function testAnAdministratorCannotInviteAnAdministratorAndTheAttemptIsAudited(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');

        $result = Team::inviteByMember(self::ADMIN, self::PAGE, self::OTHER, 'administrator', self::password(self::ADMIN, Team::ACTION_ADD, self::OTHER, 'administrator'));

        self::assertSame(self::refusal('role_not_allowed', 409), $result);
        self::assertNull(self::row(self::OTHER));
        self::assertSame(1, self::audited('validator_team_escalation_refused'));
    }

    public function testAReconfirmedAdministratorInvitesARepresentative(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');

        $result = Team::inviteByMember(self::ADMIN, self::PAGE, self::REP, 'representative', self::password(self::ADMIN, Team::ACTION_ADD, self::REP, 'representative'));

        self::assertTrue($result['ok']);
        self::assertSame((string) self::ADMIN, (string) self::row(self::REP)['invited_by']);
    }

    public function testAnAdministratorWhoWasNeverReconfirmedCannotGrantPowersTheyLack(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator', 'active', false);

        $result = Team::inviteByMember(self::ADMIN, self::PAGE, self::REP, 'representative', self::password(self::ADMIN, Team::ACTION_ADD, self::REP, 'representative'));

        self::assertSame(self::refusal('role_not_allowed', 409), $result);
        self::assertNull(self::row(self::REP));
    }

    public function testUnreadableSettingsGrantTeamMembersNothing(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        self::settings('{not json');

        $result = Team::inviteByMember(self::ADMIN, self::PAGE, self::REP, 'representative', self::password(self::ADMIN, Team::ACTION_ADD, self::REP, 'representative'));

        self::assertSame(self::refusal('role_not_allowed', 409), $result);
    }

    public function testSomeoneWithNoPlaceOnThePageIsForbiddenAndNotAudited(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator', 'invited');

        self::assertSame(self::refusal('forbidden', 403), Team::inviteByMember(self::OTHER, self::PAGE, self::REP, 'representative', null));
        self::assertSame(self::refusal('forbidden', 403), Team::inviteByMember(self::ADMIN, self::PAGE, self::REP, 'representative', null), 'an invite holds no role');
        self::assertSame(0, self::audited('validator_team_escalation_refused'));
    }

    public function testAnOwnerWhoIsNoLongerAnEligibleMemberHoldsNoTeamPower(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $GLOBALS['__bcc_ineligible_targets'] = [self::OWNER];

        self::assertSame(self::refusal('forbidden', 403), Team::inviteByMember(self::OWNER, self::PAGE, self::ADMIN, 'administrator', self::password(self::OWNER, Team::ACTION_ADD, self::ADMIN, 'administrator')));
    }

    public function testAnIneligibleOrSelfInviteeIsNotPossible(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $GLOBALS['__bcc_ineligible_targets'] = [self::ADMIN];

        self::assertSame(self::refusal('invite_not_possible', 409), Team::inviteByMember(self::OWNER, self::PAGE, self::ADMIN, 'administrator', self::password(self::OWNER, Team::ACTION_ADD, self::ADMIN, 'administrator')));
        self::assertSame(self::refusal('invite_not_possible', 409), Team::inviteByMember(self::OWNER, self::PAGE, self::OWNER, 'administrator', null));
        self::assertNull(self::row(self::ADMIN));
    }

    public function testTheOwnerIsNeverInvitedOrDemoted(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');

        self::assertSame(self::refusal('is_owner', 409), Team::inviteByMember(self::ADMIN, self::PAGE, self::OWNER, 'representative', self::password(self::ADMIN, Team::ACTION_ADD, self::OWNER, 'representative')));
        self::assertSame(['operator', 'verified'], [self::row(self::OWNER)['claim_role'], self::row(self::OWNER)['status']]);
    }

    public function testAnOwnerThroughTheValidatorClaimAloneIsNeverInvited(): void
    {
        global $wpdb;
        // The page's only owner, by a staff-approved validator claim with no page row of their own.
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'validator', 'entity_id' => $this->validatorId,
            'wallet_address' => '', 'chain_id' => 0, 'claim_role' => 'operator', 'status' => 'verified',
            'verification_method' => 'staff', 'verified_by' => self::STAFF, 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
        self::assertFalse(Team::teamLockedForStaff(self::PAGE), 'control: a staff-approved owner');

        self::assertSame(self::refusal('is_owner', 409), Team::addByStaff(self::STAFF, self::PAGE, self::OTHER, 'administrator', self::password(self::STAFF, Team::ACTION_ADD, self::OTHER, 'administrator'), ''));
        self::assertNull(self::row(self::OTHER), 'no team row written for the owner');
    }

    public function testAnOwnerRowThatEndedIsNeverTurnedIntoATeamRow(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => self::PAGE, 'wallet_address' => 'cosmos1old', 'chain_id' => 7,
            'claim_role' => 'operator', 'status' => 'revoked', 'verification_method' => 'wallet',
        ]);

        self::assertSame(self::refusal('invite_not_possible', 409), Team::inviteByMember(self::OWNER, self::PAGE, self::OTHER, 'administrator', self::password(self::OWNER, Team::ACTION_ADD, self::OTHER, 'administrator')));
        self::assertSame(['operator', 'revoked'], [self::row(self::OTHER)['claim_role'], self::row(self::OTHER)['status']]);
    }

    public function testAPendingInviteOrAnActiveMemberIsNotInvitedAgain(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        self::seedMember(self::REP, 'representative', 'invited');

        self::assertSame(self::refusal('already_member', 409), Team::inviteByMember(self::OWNER, self::PAGE, self::ADMIN, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::ADMIN, 'representative')));
        self::assertSame(self::refusal('invite_pending', 409), Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::REP, 'representative')));
        self::assertSame([], self::log());
    }

    public function testAnExpiredInviteCannotBeAcceptedButCanBeSentAgain(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $id = self::seedMember(self::REP, 'representative', 'invited', false, -60);

        self::assertSame(self::refusal('invite_expired', 409), Team::accept(self::REP, $id));
        $again = Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::REP, 'representative'));

        self::assertSame(['ok' => true, 'membership_id' => $id], $again, 'the same row, invited again');
        self::assertSame(['role' => 'representative', 'status' => 'invited'], self::log()[0]['payload']['prev']);
    }

    public function testTheTeamCapCountsMembersAndOpenInvitesOnly(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        for ($i = 0; $i < Team::MAX_TEAM_SIZE - 1; $i++) {
            self::seedMember(self::CAP_BASE + $i, 'representative');
        }
        self::seedMember(self::CAP_BASE + 60, 'representative', 'invited', false, -60); // expired: not counted

        self::assertTrue(Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::REP, 'representative'))['ok']);
        self::assertSame(self::refusal('invite_not_possible', 409), Team::inviteByMember(self::OWNER, self::PAGE, self::OTHER, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::OTHER, 'representative')));
    }

    public function testThePerPageInviteLimitAnswersWithRetryAfter(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        for ($i = 0; $i < Team::INVITES_PER_PAGE; $i++) {
            RateLimiter::allowByKey('validator_team_invite:' . self::PAGE, Team::INVITES_PER_PAGE, Team::INVITE_WINDOW_SECS);
        }

        $result = Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::REP, 'representative'));

        self::assertSame(['rate_limited', 429], [$result['reason'] ?? null, $result['status'] ?? null]);
        self::assertGreaterThan(0, $result['retry_after'] ?? 0);
        self::assertNull(self::row(self::REP));
    }

    public function testOnlyAnInviteThatPassedTheDecisionUsesThePageAllowance(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');

        // More refused calls than the whole allowance: a stranger (no place),
        // an administrator reaching for an owner's power, the owner
        // re-inviting a member, and the owner without the password.
        for ($i = 0; $i <= Team::INVITES_PER_PAGE; $i++) {
            self::assertSame(self::refusal('forbidden', 403), Team::inviteByMember(self::OTHER, self::PAGE, self::REP, 'representative', null));
        }
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(self::refusal('role_not_allowed', 409), Team::inviteByMember(self::ADMIN, self::PAGE, self::OTHER, 'administrator', null));
            self::assertSame(self::refusal('already_member', 409), Team::inviteByMember(self::OWNER, self::PAGE, self::ADMIN, 'administrator', self::password(self::OWNER, Team::ACTION_ADD, self::ADMIN, 'administrator')));
            self::assertSame(self::refusal('password_required', 422), Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', null));
        }

        // None of them was charged: the owner still has exactly the whole
        // allowance, and the invite after it is refused.
        for ($i = 0; $i < Team::INVITES_PER_PAGE - 1; $i++) {
            self::assertTrue(RateLimiter::allowByKey('validator_team_invite:' . self::PAGE, Team::INVITES_PER_PAGE, Team::INVITE_WINDOW_SECS));
        }
        self::assertTrue(Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::REP, 'representative'))['ok']);
        $over = Team::inviteByMember(self::OWNER, self::PAGE, self::OTHER, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::OTHER, 'representative'));
        self::assertSame(['rate_limited', 429], [$over['reason'] ?? null, $over['status'] ?? null]);
        self::assertNull(self::row(self::OTHER));
    }

    public function testATeamChangeWaitsForThePageLockAndWritesNothingWithoutIt(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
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
            $result = Team::inviteByMember(self::OWNER, self::PAGE, self::ADMIN, 'administrator', self::password(self::OWNER, Team::ACTION_ADD, self::ADMIN, 'administrator'));
        } finally {
            $other->query("SELECT RELEASE_LOCK('bcc_claim:page:" . self::PAGE . ":operator')");
            $other->close();
        }

        self::assertSame(self::refusal('busy', 503), $result);
        self::assertNull(self::row(self::ADMIN));
        self::assertSame([], self::log());
    }

    // ── answering ───────────────────────────────────────────────────────

    public function testTheInviteeAcceptsAndHoldsTheRoleFromThen(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $id = self::seedMember(self::REP, 'representative', 'invited');
        self::assertNull(ClaimRepository::activeTeamMembershipStrict(self::REP, self::PAGE), 'control: an invite holds no role');

        self::assertSame(['ok' => true, 'membership_id' => $id], Team::accept(self::REP, $id));

        self::assertSame('active', self::row(self::REP)['status']);
        self::assertNotNull(self::row(self::REP)['accepted_at']);
        self::assertSame('representative', ClaimRepository::activeTeamMembershipStrict(self::REP, self::PAGE)['role'] ?? null);
        self::assertSame(['team_invite_accepted', self::REP, self::REP], [self::log()[0]['action'], self::log()[0]['actor'], self::log()[0]['subject']]);
        self::assertSame(self::refusal('not_pending', 409), Team::accept(self::REP, $id));
    }

    public function testOnlyTheInviteeAnswersTheirInvite(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $id = self::seedMember(self::REP, 'representative', 'invited');

        self::assertSame(self::refusal('membership_not_found', 404), Team::accept(self::OTHER, $id));
        self::assertSame(self::refusal('membership_not_found', 404), Team::decline(self::OTHER, $id));
        self::assertSame('invited', self::row(self::REP)['status']);
    }

    public function testAnIneligibleInviteeCannotAcceptButCanDecline(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $id = self::seedMember(self::REP, 'representative', 'invited');
        $GLOBALS['__bcc_ineligible_targets'] = [self::REP];

        self::assertSame(self::refusal('invite_not_possible', 409), Team::accept(self::REP, $id));
        self::assertSame(['ok' => true, 'membership_id' => $id], Team::decline(self::REP, $id));
        self::assertSame('revoked', self::row(self::REP)['status']);
        self::assertSame('team_invite_declined', self::log()[0]['action']);
    }

    public function testAnInviteeWhoBecameTheOwnerCannotAcceptATeamRole(): void
    {
        global $wpdb;
        $id = self::seedMember(self::REP, 'representative', 'invited');
        // They own the page through the validator claim (the page row stays their invite).
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::REP, 'entity_type' => 'validator', 'entity_id' => $this->validatorId,
            'wallet_address' => 'cosmos1rep', 'chain_id' => 7, 'claim_role' => 'operator', 'status' => 'verified',
            'verification_method' => 'wallet', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);

        self::assertSame(self::refusal('is_owner', 409), Team::accept(self::REP, $id));
        self::assertSame('invited', self::row(self::REP)['status']);
    }

    public function testTheRepositoryNeverWritesATeamRowOverAnOwnerRow(): void
    {
        global $wpdb;
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => self::PAGE, 'wallet_address' => 'cosmos1c', 'chain_id' => 7,
            'claim_role' => 'creator', 'status' => 'verified', 'verification_method' => 'wallet',
        ]);

        $result = \BCC\Trust\Core\Security\TransactionManager::run(
            static fn (): array => ClaimRepository::inviteTeamMember(self::OTHER, self::PAGE, 'representative', self::OWNER, false, false, time())
        );

        self::assertSame(['ok' => false, 'reason' => 'is_owner'], $result);
        self::assertSame(['creator', 'verified'], [self::row(self::OTHER)['claim_role'], self::row(self::OTHER)['status']]);
    }

    // ── removing, leaving, visibility ───────────────────────────────────

    public function testRemovingAnAdministratorNeedsTheOwnersPasswordBoundToThatMember(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $id = self::seedMember(self::ADMIN, 'administrator');

        self::assertSame(self::refusal('password_required', 422), Team::removeByMember(self::OWNER, self::PAGE, $id, null));
        self::assertSame(self::refusal('step_up_invalid', 403), Team::removeByMember(self::OWNER, self::PAGE, $id, self::password(self::OWNER, Team::ACTION_REMOVE, self::ADMIN, 'representative')));
        self::assertSame('active', self::row(self::ADMIN)['status']);

        self::assertSame(['ok' => true, 'membership_id' => $id], Team::removeByMember(self::OWNER, self::PAGE, $id, self::password(self::OWNER, Team::ACTION_REMOVE, self::ADMIN, 'administrator')));
        self::assertSame('revoked', self::row(self::ADMIN)['status']);
        $log = self::log()[0];
        self::assertSame(['team_member_removed', 'removed', ['role' => 'administrator', 'status' => 'active']], [$log['action'], $log['payload']['reason'], $log['payload']['prev']]);
    }

    public function testAnAdministratorRemovesARepresentativeWithoutAPassword(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $id = self::seedMember(self::REP, 'representative');

        self::assertSame(['ok' => true, 'membership_id' => $id], Team::removeByMember(self::ADMIN, self::PAGE, $id, null));
        self::assertSame([self::ADMIN, 'member'], [self::log()[0]['actor'], self::log()[0]['actor_kind']]);
    }

    public function testARepresentativeCannotRemoveAMemberAndAnAdministratorCannotRemoveAnAdministrator(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::REP, 'representative');
        $admin = self::seedMember(self::ADMIN, 'administrator');
        $other = self::seedMember(self::OTHER, 'representative');

        self::assertSame(self::refusal('role_not_allowed', 409), Team::removeByMember(self::REP, self::PAGE, $other, null));
        self::assertSame(self::refusal('use_leave', 409), Team::removeByMember(self::ADMIN, self::PAGE, $admin, null), 'removing yourself is leaving');
        self::assertSame(1, self::audited('validator_team_escalation_refused'), 'only the representative tried a power they lack');
        self::assertSame('active', self::row(self::OTHER)['status']);
    }

    public function testAMembershipOfAnotherPageIsNotFound(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::REP, 'entity_type' => 'page', 'entity_id' => self::PAGE + 1, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'representative', 'status' => 'active', 'verification_method' => 'team',
        ]);
        $elsewhere = (int) $wpdb->insert_id;

        self::assertSame(self::refusal('membership_not_found', 404), Team::removeByMember(self::OWNER, self::PAGE, $elsewhere, null));
        $wpdb->delete(ClaimRepository::table(), ['id' => $elsewhere]);
    }

    public function testAMemberLeavesAndChoosesTheirVisibility(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::REP, 'representative');

        self::assertTrue(Team::setVisibility(self::REP, self::PAGE, true)['ok']);
        self::assertTrue(Team::setVisibility(self::REP, self::PAGE, true)['ok'], 'the same choice again');
        self::assertSame('1', (string) self::row(self::REP)['show_publicly']);
        self::assertSame(['team_visibility_changed'], array_column(self::log(), 'action'), 'an unchanged choice logs nothing');

        self::assertTrue(Team::leave(self::REP, self::PAGE)['ok']);
        self::assertSame('revoked', self::row(self::REP)['status']);
        self::assertSame('left', self::log()[1]['payload']['reason']);
        self::assertSame(self::refusal('membership_not_found', 404), Team::setVisibility(self::REP, self::PAGE, false));
        self::assertSame(self::refusal('membership_not_found', 404), Team::leave(self::REP, self::PAGE));
    }

    public function testAnInviteeDoesNotLeaveTheyDecline(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::OTHER, 'representative', 'invited');

        self::assertSame(self::refusal('membership_not_found', 404), Team::leave(self::OTHER, self::PAGE));
        self::assertSame(self::refusal('membership_not_found', 404), Team::setVisibility(self::OTHER, self::PAGE, true));
        self::assertSame('invited', self::row(self::OTHER)['status']);
    }

    // ── staff (D3) ──────────────────────────────────────────────────────

    public function testStaffNeverManageTheTeamOfAProofOwner(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $id = self::seedMember(self::REP, 'representative');

        self::assertTrue(Team::teamLockedForStaff(self::PAGE));
        self::assertSame(self::refusal('wallet_owner_present', 409), Team::addByStaff(self::STAFF, self::PAGE, self::ADMIN, 'administrator', self::password(self::STAFF, Team::ACTION_ADD, self::ADMIN, 'administrator'), ''));
        self::assertSame(self::refusal('wallet_owner_present', 409), Team::removeByStaff(self::STAFF, self::PAGE, $id, 'owner_requested', '', self::password(self::STAFF, Team::ACTION_REMOVE, self::REP, 'representative')));
        self::assertNull(self::row(self::ADMIN));
        self::assertSame('active', self::row(self::REP)['status']);
        self::assertSame([], self::log());
    }

    public function testAnOwnerOfUnknownMethodLocksTheTeamForStaffToo(): void
    {
        $this->seedOwner(self::OWNER, 'mystery');

        self::assertTrue(Team::teamLockedForStaff(self::PAGE));
    }

    public function testStaffAddIsAnInviteOnAStaffOwnedPageAndStaffRemoveCancelsIt(): void
    {
        $this->seedOwner(self::OWNER, 'staff');
        self::assertFalse(Team::teamLockedForStaff(self::PAGE));

        $added = Team::addByStaff(self::STAFF, self::PAGE, self::ADMIN, 'administrator', self::password(self::STAFF, Team::ACTION_ADD, self::ADMIN, 'administrator'), 'Requested by the operator.');

        self::assertTrue($added['ok']);
        self::assertSame(['invited', '1', '1'], [self::row(self::ADMIN)['status'], (string) self::row(self::ADMIN)['added_by_staff'], (string) self::row(self::ADMIN)['reconfirmed']]);
        self::assertSame(['staff', self::STAFF, 'Requested by the operator.', true], [self::log()[0]['actor_kind'], self::log()[0]['actor'], self::log()[0]['note'], self::log()[0]['payload']['added_by_staff']]);

        $removed = Team::removeByStaff(self::STAFF, self::PAGE, (int) $added['membership_id'], 'added_in_error', '', self::password(self::STAFF, Team::ACTION_REMOVE, self::ADMIN, 'administrator'));
        self::assertTrue($removed['ok']);
        self::assertSame('revoked', self::row(self::ADMIN)['status']);
        self::assertSame(['added_in_error', ['role' => 'administrator', 'status' => 'invited']], [self::log()[1]['payload']['reason'], self::log()[1]['payload']['prev']]);
    }

    public function testStaffManageAStaffOwnedPagesTeamOnlyWithTheirOwnBoundPassword(): void
    {
        $this->seedOwner(self::OWNER, 'staff');
        self::assertFalse(Team::teamLockedForStaff(self::PAGE));

        self::assertSame(self::refusal('step_up_invalid', 403), Team::addByStaff(self::STAFF, self::PAGE, self::REP, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::REP, 'representative'), ''));
        self::assertSame(self::refusal('invalid_reason', 422), Team::removeByStaff(self::STAFF, self::PAGE, 1, 'because', '', 'x'));
        self::assertTrue(Team::addByStaff(self::STAFF, self::PAGE, self::REP, 'representative', self::password(self::STAFF, Team::ACTION_ADD, self::REP, 'representative'), '')['ok']);
    }

    public function testAPageWithNoValidatorIsNotFound(): void
    {
        self::assertSame(self::refusal('not_a_validator_page', 404), Team::inviteByMember(self::OWNER, self::PAGE + 7, self::ADMIN, 'administrator', null));
    }

    // ── memberships the system ends (Phillip, 2026-12-02) ──────────────

    /**
     * What each 'removed' call says about the member: who, whether an accepted
     * member lost their place, and whether the call names a log event about
     * that member. No event reads false.
     *
     * @return list<array{int, bool, bool}>
     */
    private static function placesLost(): array
    {
        $subjects = [];
        foreach (Log::rowsAfter(0, 50) as $row) {
            $subjects[(int) $row->id] = (int) $row->subject_user_id;
        }

        return array_values(array_map(
            static fn (array $h): array => [$h[3], $h[9] ?? false, ($subjects[$h[8] ?? 0] ?? 0) === $h[3]],
            array_filter(self::teamHooks(), static fn (array $h): bool => $h[1] === 'removed')
        ));
    }

    /** @return list<array<mixed>> the bcc_validator_team_changed calls, in order */
    private static function teamHooks(): array
    {
        return array_values(array_filter($GLOBALS['__actions'], static fn (array $a): bool => $a[0] === 'bcc_validator_team_changed'));
    }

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
        return ValidatorRelationshipService::claimByWallet($userId, $this->validatorId, self::linkedWallet($userId, 'cosmos1proof' . $userId), 7, self::PAGE);
    }

    public function testARemovedMemberTakesTheirOpenInvitesWithThem(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $admin = self::seedMember(self::ADMIN, 'administrator');
        self::seedMember(self::REP, 'representative', 'invited', true, 86400, self::ADMIN);                 // open, theirs: cancelled
        self::seedMember(self::OTHER, 'representative', 'invited', true, -60, self::ADMIN);                 // expired: stays
        self::seedMember(self::CAP_BASE, 'representative', 'invited', true, 86400);                          // the owner's: stays
        self::seedMember(self::CAP_BASE + 1, 'representative', 'invited', true, 86400, self::ADMIN, true);   // added by staff: stays
        self::seedMember(self::CAP_BASE + 2, 'representative', 'active', true, 86400, self::ADMIN);          // accepted: stays

        self::assertTrue(Team::removeByMember(self::OWNER, self::PAGE, $admin, self::password(self::OWNER, Team::ACTION_REMOVE, self::ADMIN, 'administrator'))['ok']);

        self::assertSame('revoked', self::row(self::REP)['status'] ?? null);
        self::assertSame(
            ['invited', 'invited', 'invited', 'active'],
            [self::row(self::OTHER)['status'] ?? null, self::row(self::CAP_BASE)['status'] ?? null, self::row(self::CAP_BASE + 1)['status'] ?? null, self::row(self::CAP_BASE + 2)['status'] ?? null]
        );
        $log = self::log();
        self::assertSame(['team_member_removed', 'team_member_removed'], array_column($log, 'action'));
        self::assertSame(['system', null, self::REP], [$log[1]['actor_kind'], $log[1]['actor'], $log[1]['subject']]);
        self::assertSame(['inviter_removed', self::ADMIN], [$log[1]['payload']['reason'] ?? null, $log[1]['payload']['inviter_user_id'] ?? null]);
        self::assertSame(['removed', self::PAGE, self::REP, 0, 'system'], array_slice(self::teamHooks()[1] ?? [], 1, 5));
        self::assertSame([[self::ADMIN, true, true], [self::REP, false, false]], self::placesLost(), 'the member lost a place, the cancelled invite did not');
        self::assertSame(2, self::audited('validator_team_removed'));
        self::assertSame(self::refusal('not_pending', 409), Team::accept(self::REP, (int) (self::row(self::REP)['id'] ?? 0)));
    }

    /** Any member who sent invites, not only administrators (a representative the owner let manage representatives). */
    public function testARepresentativesInvitesEndWithThem(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $rep = self::seedMember(self::REP, 'representative');
        self::seedMember(self::OTHER, 'representative', 'invited', true, 86400, self::REP);

        self::assertTrue(Team::removeByMember(self::OWNER, self::PAGE, $rep, null)['ok']);

        self::assertSame(['revoked', 'revoked'], [self::row(self::REP)['status'] ?? null, self::row(self::OTHER)['status'] ?? null]);
    }

    public function testLeavingCancelsTheInvitesYouSent(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        self::seedMember(self::REP, 'representative', 'invited', true, 86400, self::ADMIN);

        self::assertTrue(Team::leave(self::ADMIN, self::PAGE)['ok']);

        self::assertSame('revoked', self::row(self::REP)['status'] ?? null);
        self::assertSame('inviter_removed', self::log()[1]['payload']['reason'] ?? null);
    }

    public function testAStaffRemovalCancelsTheMembersInvitesToo(): void
    {
        $this->seedOwner(self::OWNER, 'staff');
        $admin = self::seedMember(self::ADMIN, 'administrator');
        self::seedMember(self::REP, 'representative', 'invited', true, 86400, self::ADMIN);

        self::assertTrue(Team::removeByStaff(self::STAFF, self::PAGE, $admin, 'owner_requested', '', self::password(self::STAFF, Team::ACTION_REMOVE, self::ADMIN, 'administrator'))['ok']);

        self::assertSame('revoked', self::row(self::REP)['status'] ?? null);
        self::assertSame([[self::ADMIN, true, true], [self::REP, false, false]], self::placesLost());
    }

    /** Taking back an invitation nobody accepted takes no place away. */
    public function testARemovedInvitationIsNoLostPlace(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $id = self::seedMember(self::REP, 'representative', 'invited');

        self::assertTrue(Team::removeByMember(self::OWNER, self::PAGE, $id, null)['ok']);

        self::assertSame([[self::REP, false, true]], self::placesLost());
    }

    /** Stated reading: the first wallet or key proof on an UNOWNED page clears the team staff built there. */
    public function testAProofOnAnUnownedPageClearsTheTeamStaffBuilt(): void
    {
        self::seedMember(self::ADMIN, 'administrator', 'active', true, 86400, self::STAFF, true);
        self::seedMember(self::REP, 'representative', 'invited', true, 86400, self::STAFF, true);

        self::assertTrue($this->walletClaim(self::OTHER)['success']);

        self::assertSame(['revoked', 'revoked'], [self::row(self::ADMIN)['status'] ?? null, self::row(self::REP)['status'] ?? null]);
        $log = self::log();
        self::assertSame(['team_member_removed', 'team_member_removed', 'owner_linked'], array_column($log, 'action'));
        self::assertSame(
            ['system', null, self::ADMIN, 'owner_changed', self::OTHER],
            [$log[0]['actor_kind'], $log[0]['actor'], $log[0]['subject'], $log[0]['payload']['reason'] ?? null, $log[0]['payload']['new_owner_user_id'] ?? null]
        );
        self::assertSame(
            [['removed', self::ADMIN, 'system'], ['removed', self::REP, 'system']],
            array_map(static fn (array $h): array => [$h[1], $h[3], $h[5]], self::teamHooks())
        );
        self::assertSame([[self::ADMIN, true, true], [self::REP, false, true]], self::placesLost());
        self::assertSame(2, self::audited('validator_team_removed'));
        self::assertSame(self::refusal('not_pending', 409), Team::accept(self::REP, (int) (self::row(self::REP)['id'] ?? 0)));
    }

    public function testAProofSupersedingAStaffOwnerClearsTheirTeam(): void
    {
        $this->seedOwner(self::OWNER, 'staff');
        self::seedMember(self::ADMIN, 'administrator');
        self::seedMember(self::REP, 'representative', 'invited', true, 86400, self::ADMIN);

        $result = $this->walletClaim(self::OTHER);

        self::assertSame([true, [self::OWNER]], [$result['success'], $result['superseded_user_ids']]);
        self::assertSame(['revoked', 'revoked'], [self::row(self::ADMIN)['status'] ?? null, self::row(self::REP)['status'] ?? null]);
        self::assertSame(['owner_superseded', 'team_member_removed', 'team_member_removed', 'owner_linked'], array_column(self::log(), 'action'));
    }

    /**
     * The same owner proving a page they already hold keeps the team they
     * built. A page's owner is whoever holds its bound validators, so this
     * is only reachable on a page bound to two validators: the owner holds
     * one and proves the other (holding the proven one is the idempotent path).
     */
    public function testAnOwnerProvingThePageTheyHoldKeepsTheirTeam(): void
    {
        global $wpdb;
        $chainId = (int) $wpdb->get_var($wpdb->prepare("SELECT chain_id FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE id = %d", $this->validatorId));
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => 'cosmosvaloper1team' . uniqid(), 'chain_id' => $chainId,
            'moniker' => 'Team Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $second = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $second]);
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OWNER, 'entity_type' => 'validator', 'entity_id' => $second, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'staff', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
        self::seedMember(self::ADMIN, 'administrator');
        self::assertSame(['state' => 'RESOLVED', 'user_id' => self::OWNER], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE));

        $result = $this->walletClaim(self::OWNER);

        self::assertSame([true, true], [$result['success'], $result['mirror_written']]);
        self::assertSame('active', self::row(self::ADMIN)['status'] ?? null);
        self::assertSame(['owner_linked'], array_column(self::log(), 'action'));
    }

    /** A proof that does not take the page (another member still holds an owner row on it) clears nothing. */
    public function testAProofThatDoesNotTakeThePageClearsNothing(): void
    {
        global $wpdb;
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => self::PAGE, 'wallet_address' => 'cosmos1x', 'chain_id' => 7,
            'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'wallet', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
        self::seedMember(self::ADMIN, 'administrator', 'active', true, 86400, self::OTHER);

        $result = $this->walletClaim(self::OWNER);

        self::assertSame([true, false], [$result['success'], $result['mirror_written']]);
        self::assertSame('active', self::row(self::ADMIN)['status'] ?? null);
    }

    public function testAProofRepeatedByTheSameOwnerClearsNothing(): void
    {
        self::assertTrue($this->walletClaim(self::OWNER)['success']);
        self::seedMember(self::ADMIN, 'administrator');

        self::assertTrue($this->walletClaim(self::OWNER)['success']);

        self::assertSame('active', self::row(self::ADMIN)['status'] ?? null);
        self::assertSame(['owner_linked'], array_column(self::log(), 'action'));
    }

    // ── a team ends with its page's last owner ──────────────────────────

    /** A code-confirmed staff step-up, as the owner tools need one. */
    private static function ownerStepUp(string $action, int $targetUserId): string
    {
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'team-service-test-key');
        }
        $id = bin2hex(random_bytes(16));
        StepUps::create([
            'id' => $id, 'user_id' => self::STAFF, 'action' => $action, 'page_id' => self::PAGE,
            'target_user_id' => $targetUserId, 'role' => 'owner',
            'code_hash' => \BCC\Trust\Onchain\Services\ValidatorStepUpService::codeHash($id, '424242'),
            'created_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 600), 'resend_after' => null,
        ]);

        return $id;
    }

    private function ownerClaimId(int $userId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM `' . ClaimRepository::table() . "` WHERE user_id = %d AND entity_type = 'validator' AND entity_id = %d",
            $userId,
            $this->validatorId
        ));
    }

    /** An active administrator, an invite of theirs, and an expired invite. */
    private static function seedTeam(): void
    {
        self::seedMember(self::ADMIN, 'administrator');
        self::seedMember(self::REP, 'representative', 'invited', true, 86400, self::ADMIN);
        self::seedMember(self::CAP_BASE, 'representative', 'invited', true, -60);
    }

    /** @return list<string|null> the statuses of seedTeam()'s rows */
    private static function teamStatuses(): array
    {
        return [self::row(self::ADMIN)['status'] ?? null, self::row(self::REP)['status'] ?? null, self::row(self::CAP_BASE)['status'] ?? null];
    }

    private function assertTeamEnded(string $lastAction): void
    {
        self::assertSame(['revoked', 'revoked', 'invited'], self::teamStatuses(), 'members and open invites; an expired one can never be accepted');
        $log = self::log();
        self::assertSame(['team_member_removed', 'team_member_removed', $lastAction], array_column($log, 'action'));
        foreach ([[$log[0], self::ADMIN], [$log[1], self::REP]] as [$row, $member]) {
            self::assertSame(['system', null, $member, 'owner_left', self::OWNER], [$row['actor_kind'], $row['actor'], $row['subject'], $row['payload']['reason'] ?? null, $row['payload']['former_owner_user_id'] ?? null]);
        }
        self::assertSame(
            [['removed', self::ADMIN, 'system'], ['removed', self::REP, 'system']],
            array_map(static fn (array $h): array => [$h[1], $h[3], $h[5]], self::teamHooks())
        );
        self::assertSame([[self::ADMIN, true, true], [self::REP, false, true]], self::placesLost(), 'the member hears it, the invited person never joined');
        self::assertSame(2, self::audited('validator_team_removed'));
        self::assertSame((int) Log::rowsAfter(2, 1)[0]->seq, RelationshipLogAnchor::get()['seq'] ?? null, 'the anchor follows the last row');
    }

    /** The wallet unlink, the weekly check, an account deletion and the break-glass all end a claim here. */
    public function testTheTeamEndsWhenTheOwnersClaimEnds(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedTeam();

        self::assertTrue(ValidatorRelationshipService::endOwnerClaim($this->ownerClaimId(self::OWNER), 'wallet_unlinked', 'member', self::OWNER));

        $this->assertTeamEnded('owner_revoked');
    }

    public function testTheTeamEndsWhenStaffRevokeTheOwner(): void
    {
        $this->seedOwner(self::OWNER, 'staff');
        self::seedTeam();

        self::assertSame(['ok' => true], ValidatorRelationshipService::revokeOwnerByStaff(self::STAFF, self::PAGE, $this->ownerClaimId(self::OWNER), 'owner_requested', '', self::ownerStepUp('revoke_owner', self::OWNER), '424242'));

        $this->assertTeamEnded('owner_revoked');
    }

    public function testTheTeamEndsWhenStaffCancelTheLink(): void
    {
        $this->seedOwner(self::OWNER, 'staff');
        self::seedTeam();

        self::assertSame(['ok' => true], ValidatorRelationshipService::cancelLinkByStaff(self::STAFF, self::PAGE, $this->ownerClaimId(self::OWNER), '', self::ownerStepUp('cancel_link', self::OWNER), '424242'));

        $this->assertTeamEnded('owner_link_cancelled');
    }

    /**
     * The weekly check ends a claim, and with it the team, only on a definite
     * answer. A read that failed answers nothing: claim and team stay.
     */
    public function testTheWeeklyCheckEndsATeamOnlyOnADefiniteAnswer(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedTeam();
        $chainId = (int) $wpdb->get_var($wpdb->prepare("SELECT chain_id FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE id = %d", $this->validatorId));
        $wpdb->update(ClaimRepository::table(), ['chain_id' => $chainId], ['user_id' => self::OWNER]);
        $sweep = new class ($this->ownerClaimId(self::OWNER)) extends ClaimReverifySweepService {
            public function __construct(private int $claimId) {}
            public function enforcing(): bool { return true; }
            protected function acquireLock(): bool { return true; }
            protected function releaseLock(): void {}
            protected function readCursor(): int { return $this->claimId - 1; }
            protected function clearCursor(): void {}
            protected function listClaims(int $afterId, int $limit): array { return parent::listClaims($afterId, 1); }
            protected function writeCursor(int $claimId): void {}
            protected function scheduleContinuation(): void {}
            protected function now(): int { static $n = 0; return $n++ * 3600; } // one claim per tick
            protected function notify(int $userId, int $claimId, string $entityName, string $reason): void {}
            protected function logStats(array $stats): void {}
        };

        $wpdb->failQueriesMatching = '/^\s*SELECT .*bcc_wallet_links/s';
        $failed = $sweep->sweep();
        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame([1, 0, ['error' => 1]], [$failed['checked'], $failed['revoked'], $failed['skipped_reasons']]);
        self::assertSame(self::OWNER, ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['user_id']);
        self::assertSame(['active', 'invited', 'invited'], self::teamStatuses());
        self::assertSame([], self::log());

        // Read well: the claim's wallet is no longer linked to its member.
        self::assertSame([1, 1], [($done = $sweep->sweep())['checked'], $done['revoked']]);
        $this->assertTeamEnded('owner_revoked');
    }

    /** The claim and the team end together or not at all. */
    public function testATeamThatCannotBeEndedKeepsTheClaim(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedTeam();
        foreach (["/^\\s*UPDATE .*'revoked'.*administrator/s", "/^\\s*SELECT .*'administrator'.*'active'/s"] as $fails) {
            $wpdb->failQueriesMatching = $fails;
            try {
                ValidatorRelationshipService::endOwnerClaim($this->ownerClaimId(self::OWNER), 'wallet_unlinked', 'member', self::OWNER);
                self::fail($fails . ': must not count as done');
            } catch (\RuntimeException) {
            }
            self::assertGreaterThan(0, $wpdb->injectedFailures, $fails);
            $wpdb->clearFaultInjection();
            self::assertSame(self::OWNER, ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['user_id'], $fails);
            self::assertSame(['active', 'invited', 'invited'], self::teamStatuses(), $fails);
            self::assertSame([], self::log(), $fails);
        }
    }

    /** A second validator bound to the page, owned by $owner. */
    private function seedSecondValidator(int $owner): void
    {
        global $wpdb;
        if (!function_exists('get_current_user_id')) {
            // The resolver audits a page reading as contested; this process only.
            eval('function get_current_user_id(): int { return 0; }');
        }
        $chainId = (int) $wpdb->get_var($wpdb->prepare("SELECT chain_id FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE id = %d", $this->validatorId));
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => 'cosmosvaloper1team' . uniqid(), 'chain_id' => $chainId,
            'moniker' => 'Team Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $second = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $second]);
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => $owner, 'entity_type' => 'validator', 'entity_id' => $second, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'staff', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** It ends with the LAST owner: whoever still holds the page's other validator, the team stays. */
    public function testAPageSomebodyStillOwnsKeepsItsTeam(): void
    {
        foreach ([self::OWNER, self::OTHER] as $stillThere) {
            $this->seedOwner(self::OWNER, 'wallet');
            $this->seedSecondValidator($stillThere);
            self::seedTeam();

            self::assertTrue(ValidatorRelationshipService::endOwnerClaim($this->ownerClaimId(self::OWNER), 'wallet_unlinked', 'member', self::OWNER));

            self::assertSame(['state' => 'RESOLVED', 'user_id' => $stillThere], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE));
            self::assertSame(['active', 'invited', 'invited'], self::teamStatuses());
            self::assertSame(['owner_revoked'], array_column(self::log(), 'action'));
            $this->tearDown();
            $this->setUp();
        }
    }

    /** The same when staff end the link: another owner is still there. */
    public function testAStaffEndKeepsTheTeamWhileSomebodyElseOwnsThePage(): void
    {
        foreach (['revoke_owner', 'cancel_link'] as $action) {
            $this->seedOwner(self::OWNER, 'staff');
            $this->seedSecondValidator(self::OTHER);
            self::seedTeam();
            $link   = $this->ownerClaimId(self::OWNER);
            $stepUp = self::ownerStepUp($action, self::OWNER);

            self::assertSame(['ok' => true], $action === 'cancel_link'
                ? ValidatorRelationshipService::cancelLinkByStaff(self::STAFF, self::PAGE, $link, '', $stepUp, '424242')
                : ValidatorRelationshipService::revokeOwnerByStaff(self::STAFF, self::PAGE, $link, 'owner_requested', '', $stepUp, '424242'), $action);

            self::assertSame(['state' => 'RESOLVED', 'user_id' => self::OTHER], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE));
            self::assertSame(['active', 'invited', 'invited'], self::teamStatuses(), $action);
            $this->tearDown();
            $this->setUp();
        }
    }

    /** Owners who disagree are still owners. Nobody joins meanwhile, and a member can go. */
    public function testATeamStaysWhileTheOwnersWhoAreLeftDisagree(): void
    {
        $this->seedOwner(self::OWNER, 'staff');
        $this->seedSecondValidator(self::OTHER);
        $this->seedSecondValidator(self::CAP_BASE + 1);
        self::seedTeam();

        self::assertTrue(ValidatorRelationshipService::endOwnerClaim($this->ownerClaimId(self::OWNER), 'wallet_unlinked', 'member', self::OWNER));

        self::assertSame('AMBIGUOUS', ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['state']);
        self::assertSame(['active', 'invited', 'invited'], self::teamStatuses());
        self::assertTrue(ValidatorRelationshipService::endTeamOfUnownedPage(self::PAGE), 'the repair job has nothing to end');
        self::assertSame(['active', 'invited', 'invited'], self::teamStatuses());

        $target = self::CAP_BASE + 2;
        self::assertSame(self::refusal('ownership_unresolved', 409), Team::addByStaff(self::STAFF, self::PAGE, $target, 'representative', self::password(self::STAFF, Team::ACTION_ADD, $target, 'representative'), ''));
        self::assertNull(self::row($target));

        ValidatorTeamReadService::authorizeLeaving(self::ADMIN, self::PAGE);
        self::assertTrue(Team::leave(self::ADMIN, self::PAGE)['ok']);
    }

    /** No claim names an owner, but somebody's owner row on the page is verified: not a page nobody owns. */
    public function testAVerifiedOwnerRowOnThePageKeepsTheTeam(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedTeam();
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => self::PAGE, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'staff', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);

        self::assertTrue(ValidatorRelationshipService::endOwnerClaim($this->ownerClaimId(self::OWNER), 'wallet_unlinked', 'member', self::OWNER));

        self::assertSame('UNCLAIMED', ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['state']);
        self::assertSame(['active', 'invited', 'invited'], self::teamStatuses());
        self::assertTrue(ValidatorRelationshipService::endTeamOfUnownedPage(self::PAGE));
        self::assertSame(['active', 'invited', 'invited'], self::teamStatuses());
    }

    /** A new owner linked by staff starts with no team, as after a wallet proof; their own team row became the owner row. */
    public function testAStaffLinkClearsATeamStillOnThePage(): void
    {
        self::seedTeam();

        $linked = ValidatorRelationshipService::linkOwnerByStaff(self::STAFF, self::PAGE, self::REP, 'website', 'Confirmed on the operator site.', 'https://operator.example/proof', self::ownerStepUp('link_owner', self::REP), '424242');

        self::assertTrue($linked['ok']);
        self::assertSame(['revoked', 'verified', 'invited'], self::teamStatuses());
        $log = self::log();
        self::assertSame(['team_member_removed', 'owner_linked', 'team_member_removed'], array_column($log, 'action'));
        self::assertSame([self::ADMIN, 'owner_changed', self::REP], [$log[0]['subject'], $log[0]['payload']['reason'] ?? null, $log[0]['payload']['new_owner_user_id'] ?? null]);
        self::assertSame([self::REP, 'became_owner'], [$log[2]['subject'], $log[2]['payload']['reason'] ?? null]);
        self::assertSame([[self::PAGE, self::ADMIN]], array_map(static fn (array $h): array => [$h[2], $h[3]], self::teamHooks()));
    }

    /** A left-over team row holds no place, but its member can always go, through the route the website uses. */
    public function testAMemberLeavesAPageNobodyOwnsThroughTheRoute(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Stubs/team-leave-route-stubs.php';
        $GLOBALS['__bcc_viewer'] = self::REP;
        $request                 = new \WP_REST_Request(['pageId' => (string) self::PAGE], ['show_publicly' => false]);
        $endpoint                = new ValidatorTeamEndpoint();
        $wpdb->insert($wpdb->posts, ['ID' => self::PAGE, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_author' => 0, 'post_title' => 'Team Fixture', 'post_name' => 'team-fixture']);
        try {
            self::seedMember(self::REP, 'representative');
            self::assertSame(403, $endpoint->visibility($request)->get_status(), 'control: the row holds no place');

            $GLOBALS['__bcc_ineligible_targets'] = [self::REP];
            self::assertSame(403, $endpoint->leave($request)->get_status(), 'a suspended member changes nothing');
            self::assertSame('active', self::row(self::REP)['status'] ?? null);
            $GLOBALS['__bcc_ineligible_targets'] = [];

            $left = $endpoint->leave($request);
            self::assertSame([200, ['left' => true]], [$left->get_status(), $left->get_data()['data']]);
            self::assertSame('revoked', self::row(self::REP)['status'] ?? null);
            self::assertSame('left', self::log()[0]['payload']['reason'] ?? null);

            self::assertSame(403, $endpoint->leave($request)->get_status(), 'nobody of the team any more');
            self::seedMember(self::OTHER, 'representative', 'invited');
            $GLOBALS['__bcc_viewer'] = self::OTHER;
            self::assertSame(403, $endpoint->leave($request)->get_status(), 'an invitation is declined, not left');
        } finally {
            $wpdb->delete($wpdb->posts, ['ID' => self::PAGE]);
        }
    }

    /** Nobody owns the page: a team row left there gives no power, and nobody joins. Going is always possible. */
    public function testAPageWithoutAnOwnerTakesNoTeamAction(): void
    {
        self::seedMember(self::ADMIN, 'administrator', 'active', true, 86400, self::STAFF, true);
        $invite = self::seedMember(self::REP, 'representative', 'invited', true, 86400, self::STAFF, true);

        self::assertNull(Team::placeOnPage(self::ADMIN, self::PAGE)['role']);
        self::assertSame(self::refusal('forbidden', 403), Team::inviteByMember(self::ADMIN, self::PAGE, self::OTHER, 'representative', null));
        self::assertSame(self::refusal('forbidden', 403), Team::removeByMember(self::ADMIN, self::PAGE, $invite, null));
        self::assertSame(self::refusal('ownership_unresolved', 409), Team::accept(self::REP, $invite));
        self::assertSame(self::refusal('ownership_unresolved', 409), Team::addByStaff(self::STAFF, self::PAGE, self::OTHER, 'representative', self::password(self::STAFF, Team::ACTION_ADD, self::OTHER, 'representative'), ''));
        self::assertNull(self::row(self::OTHER));
        self::assertSame([], self::log());

        self::assertTrue(Team::decline(self::REP, $invite)['ok']);
        self::assertTrue(Team::leave(self::ADMIN, self::PAGE)['ok']);
        $left = self::seedMember(self::OTHER, 'representative');
        self::assertTrue(Team::removeByStaff(self::STAFF, self::PAGE, $left, 'added_in_error', '', self::password(self::STAFF, Team::ACTION_REMOVE, self::OTHER, 'representative'))['ok']);
    }

    /** The repair job's step: a team left on a page nobody owns, and only there. */
    public function testTheRepairJobEndsATeamLeftBehind(): void
    {
        global $wpdb;
        self::assertTrue(ValidatorRelationshipService::endTeamOfUnownedPage(self::PAGE), 'no team: nothing to do');
        self::seedTeam();

        $wpdb->failQueriesMatching = '/^\\s*SELECT .*' . ClaimRepository::table() . '/s';
        self::assertFalse(ValidatorRelationshipService::endTeamOfUnownedPage(self::PAGE), 'can not be read: try again later');
        $wpdb->clearFaultInjection();
        self::assertSame(['active', 'invited', 'invited'], self::teamStatuses());

        self::assertTrue(ValidatorRelationshipService::endTeamOfUnownedPage(self::PAGE));
        self::assertSame(['revoked', 'revoked', 'invited'], self::teamStatuses());
        self::assertSame(['owner_left', 'owner_left'], array_map(static fn (array $r): mixed => $r['payload']['reason'] ?? null, self::log()));
        self::assertSame([[self::ADMIN, true, true], [self::REP, false, true]], self::placesLost());
        self::assertTrue(ValidatorRelationshipService::endTeamOfUnownedPage(self::PAGE));
        self::assertCount(2, self::teamHooks(), 'a second run ends nobody again');
        self::assertSame((int) Log::rowsAfter(1, 1)[0]->seq, RelationshipLogAnchor::get()['seq'] ?? null, 'the anchor follows the last row');

        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::OTHER, 'representative');
        self::assertTrue(ValidatorRelationshipService::endTeamOfUnownedPage(self::PAGE));
        self::assertSame('active', self::row(self::OTHER)['status'] ?? null, 'somebody owns it');
    }

    // ── more rows than one read (review of #948) ────────────────────────

    /** $count invites on the page from BULK_BASE + $from up, all sent by $inviter, expired or live. */
    private static function bulkInvites(int $from, int $count, bool $expired, int $inviter = self::OWNER): void
    {
        global $wpdb;
        $expires = gmdate('Y-m-d H:i:s', time() + ($expired ? -60 : 86400));
        $values  = [];
        for ($i = 0; $i < $count; $i++) {
            $values[] = $wpdb->prepare(
                "(%d, 'page', %d, '', 0, 'representative', 'invited', 'team', %d, 0, %s, 1)",
                self::BULK_BASE + $from + $i, self::PAGE, $inviter, $expires
            );
        }
        $wpdb->query('INSERT INTO `' . ClaimRepository::table() . '` (user_id, entity_type, entity_id, wallet_address, chain_id, claim_role, status, verification_method, invited_by, added_by_staff, invite_expires_at, reconfirmed) VALUES ' . implode(', ', $values));
    }

    public function testAnEndingMembersNewestInviteIsCancelledHoweverManyOlderRowsThePageHolds(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::bulkInvites(0, ClaimRepository::TEAM_READ_LIMIT + 1, true); // older, expired: fill a whole read
        $admin = self::seedMember(self::ADMIN, 'administrator');
        self::seedMember(self::REP, 'representative', 'invited', true, 86400, self::ADMIN); // newest, theirs

        self::assertTrue(Team::leave(self::ADMIN, self::PAGE)['ok']);

        self::assertSame('revoked', self::row(self::REP)['status'] ?? null);
        self::assertSame(self::refusal('not_pending', 409), Team::accept(self::REP, (int) (self::row(self::REP)['id'] ?? 0)));
        self::assertNotSame(0, $admin);
    }

    public function testTheTeamCapCountsLiveRowsHoweverManyExpiredInvitesComeFirst(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::bulkInvites(0, ClaimRepository::TEAM_READ_LIMIT, true);       // older, expired
        self::bulkInvites(1000, Team::MAX_TEAM_SIZE, false);                 // newer, live: the team is full

        self::assertSame(
            self::refusal('invite_not_possible', 409),
            Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::REP, 'representative'))
        );
        self::assertNull(self::row(self::REP));
    }

    public function testExpiredInvitesNeverBlockAnOwnersProof(): void
    {
        self::bulkInvites(0, ClaimRepository::TEAM_READ_LIMIT * 10 + 1, true); // past the clear's old bound
        self::seedMember(self::ADMIN, 'administrator', 'active', true, 86400, self::STAFF, true);

        self::assertTrue($this->walletClaim(self::OTHER)['success']);

        self::assertSame('revoked', self::row(self::ADMIN)['status'] ?? null);
        self::assertSame(['team_member_removed', 'owner_linked'], array_column(self::log(), 'action'));
    }

    /** A validator bound to two pages: a proof through one takes both, so both teams are cleared. */
    public function testAProofClearsTheTeamOfEveryPageTheValidatorIsBoundTo(): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE2, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validatorId]);
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::ADMIN, 'entity_type' => 'page', 'entity_id' => self::PAGE2, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'administrator', 'status' => 'active', 'verification_method' => 'team', 'invited_by' => self::STAFF,
            'added_by_staff' => 1, 'invite_expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'accepted_at' => gmdate('Y-m-d H:i:s'), 'reconfirmed' => 1,
        ]);
        $second = (int) $wpdb->insert_id;
        self::seedMember(self::REP, 'representative', 'invited', true, 86400, self::STAFF, true);
        self::assertSame(['state' => 'UNCLAIMED', 'user_id' => null], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE2));

        self::assertTrue($this->walletClaim(self::OTHER)['success']);

        self::assertSame(['state' => 'RESOLVED', 'user_id' => self::OTHER], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE2));
        self::assertSame('revoked', (string) $wpdb->get_var($wpdb->prepare('SELECT status FROM `' . ClaimRepository::table() . '` WHERE id = %d', $second)));
        self::assertSame('revoked', self::row(self::REP)['status'] ?? null);
        $ends = array_values(array_filter(Log::rowsAfter(0, 50), static fn (object $r): bool => (string) $r->action === 'team_member_removed'));
        self::assertEqualsCanonicalizing([self::PAGE, self::PAGE2], array_map(static fn (object $r): int => (int) $r->page_id, $ends));
        self::assertEqualsCanonicalizing(
            [[self::PAGE, self::REP], [self::PAGE2, self::ADMIN]],
            array_map(static fn (array $h): array => [$h[2], $h[3]], self::teamHooks())
        );
    }

    /** A member who proves the validator owns its other page from then on: they lost no place there, the others did. */
    public function testATeamMemberWhoBecomesTheOwnerLostNoPlace(): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE2, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validatorId]);
        foreach ([self::ADMIN => 'administrator', self::REP => 'representative'] as $userId => $role) {
            $wpdb->insert(ClaimRepository::table(), [
                'user_id' => $userId, 'entity_type' => 'page', 'entity_id' => self::PAGE2, 'wallet_address' => '', 'chain_id' => 0,
                'claim_role' => $role, 'status' => 'active', 'verification_method' => 'team', 'invited_by' => self::STAFF,
                'added_by_staff' => 1, 'invite_expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'accepted_at' => gmdate('Y-m-d H:i:s'), 'reconfirmed' => 1,
            ]);
        }

        self::assertTrue($this->walletClaim(self::ADMIN)['success']);

        self::assertSame(['state' => 'RESOLVED', 'user_id' => self::ADMIN], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE2));
        self::assertEqualsCanonicalizing([[self::ADMIN, false, true], [self::REP, true, true]], self::placesLost());
    }

    /** A proof that leaves the page contested (another member owns its other validator) takes nothing, so clears nothing. */
    public function testAProofThatLeavesThePageContestedClearsNothing(): void
    {
        global $wpdb;
        if (!function_exists('get_current_user_id')) {
            // The resolver audits the page turning contested; this process only.
            eval('function get_current_user_id(): int { return 0; }');
        }
        $chainId = (int) $wpdb->get_var($wpdb->prepare("SELECT chain_id FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE id = %d", $this->validatorId));
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => 'cosmosvaloper1team' . uniqid(), 'chain_id' => $chainId,
            'moniker' => 'Team Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $second = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $second]);
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OWNER, 'entity_type' => 'validator', 'entity_id' => $second, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'staff', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
        self::seedMember(self::ADMIN, 'administrator');

        self::assertTrue($this->walletClaim(self::OTHER)['success']);

        self::assertSame('AMBIGUOUS', ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['state']);
        self::assertSame('active', self::row(self::ADMIN)['status'] ?? null);
        self::assertSame([], array_values(array_filter(self::log(), static fn (array $r): bool => $r['action'] === 'team_member_removed')));
    }

    /**
     * The stated rule for a contested page: a page that was AMBIGUOUS before
     * the proof and resolves to the claimer after it is TAKEN, so its team is
     * cleared, even when the claimer was one of the contesting owners. While
     * contested nobody could run the team, so it is staff's or a previous
     * owner's, never one the settling owner built.
     */
    public function testAProofThatSettlesAContestedPageForTheClaimerClearsItsTeam(): void
    {
        global $wpdb;
        if (!function_exists('get_current_user_id')) {
            // The resolver audits the page reading as contested; this process only.
            eval('function get_current_user_id(): int { return 0; }');
        }
        $chainId = (int) $wpdb->get_var($wpdb->prepare("SELECT chain_id FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE id = %d", $this->validatorId));
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => 'cosmosvaloper1team' . uniqid(), 'chain_id' => $chainId,
            'moniker' => 'Team Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $second = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $second]);
        foreach ([[self::OWNER, $second], [self::OTHER, $this->validatorId]] as [$holder, $validator]) {
            $wpdb->insert(ClaimRepository::table(), [
                'user_id' => $holder, 'entity_type' => 'validator', 'entity_id' => $validator, 'wallet_address' => '', 'chain_id' => 0,
                'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'staff', 'verified_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
        self::seedMember(self::ADMIN, 'administrator', 'active', true, 86400, self::STAFF, true);
        self::assertSame('AMBIGUOUS', ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['state']);

        $result = $this->walletClaim(self::OWNER);

        self::assertSame([true, [self::OTHER]], [$result['success'], $result['superseded_user_ids']]);
        self::assertSame(['state' => 'RESOLVED', 'user_id' => self::OWNER], ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE));
        self::assertSame('revoked', self::row(self::ADMIN)['status'] ?? null);
        $ends = array_values(array_filter(self::log(), static fn (array $r): bool => $r['action'] === 'team_member_removed'));
        self::assertSame([[self::ADMIN, 'owner_changed', self::OWNER]], array_map(static fn (array $r): array => [$r['subject'], $r['payload']['reason'] ?? null, $r['payload']['new_owner_user_id'] ?? null], $ends));
    }

    /** R4: a node-key owner upgraded by their own owner key keeps the team they built. */
    public function testAnOwnerKeyUpgradeKeepsTheTeam(): void
    {
        $this->seedOwner(self::OWNER, 'solana_identity');
        self::seedMember(self::ADMIN, 'administrator');

        $result = ValidatorRelationshipService::claimByWallet(self::OWNER, $this->validatorId, self::linkedWallet(self::OWNER, 'OwnerKeyWallet'), 7, self::PAGE, true);

        self::assertSame([true, []], [$result['success'], $result['superseded_user_ids']]);
        self::assertSame('active', self::row(self::ADMIN)['status'] ?? null);
        self::assertSame(['owner_linked'], array_column(self::log(), 'action'));
    }

    /** R1: the owner key replacing a node-key owner clears the team that owner built. */
    public function testAnOwnerKeySupersedeClearsTheNodeKeyOwnersTeam(): void
    {
        $this->seedOwner(self::OTHER, 'solana_identity');
        self::seedMember(self::ADMIN, 'administrator', 'active', true, 86400, self::OTHER);

        $result = ValidatorRelationshipService::claimByWallet(self::OWNER, $this->validatorId, self::linkedWallet(self::OWNER, 'OwnerKeyWallet'), 7, self::PAGE, true);

        self::assertSame([true, [self::OTHER]], [$result['success'], $result['superseded_user_ids']]);
        self::assertSame('revoked', self::row(self::ADMIN)['status'] ?? null);
        self::assertSame(['owner_superseded', 'team_member_removed', 'owner_linked'], array_column(self::log(), 'action'));
    }

    /** More live invites from one member than one read holds (seeded past the cap): every batch is cancelled. */
    public function testEveryBatchOfAnEndingMembersInvitesIsCancelled(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $admin = self::seedMember(self::ADMIN, 'administrator');
        self::bulkInvites(0, ClaimRepository::TEAM_READ_LIMIT + 5, false, self::ADMIN);

        self::assertTrue(Team::removeByMember(self::OWNER, self::PAGE, $admin, self::password(self::OWNER, Team::ACTION_REMOVE, self::ADMIN, 'administrator'))['ok']);

        global $wpdb;
        self::assertSame('0', (string) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM `' . ClaimRepository::table() . "` WHERE entity_type = 'page' AND entity_id = %d AND status = 'invited' AND invited_by = %d",
            self::PAGE,
            self::ADMIN
        )));
    }

    // ── the permissions page (C2b-2) ────────────────────────────────────

    public function testTheOwnerSeesThePermissionsPageWithTheDefaultsWhenNothingIsSaved(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');

        $view = Team::permissionsView(self::OWNER, self::PAGE);

        self::assertTrue($view['ok']);
        self::assertSame(PageClaimRolePolicy::DEFAULTS, $view['roles']);
        self::assertSame(PageClaimRolePolicy::DEFAULTS, $view['defaults']);
        self::assertContains(PageClaimRolePolicy::LOCKED_CHANGE_PERMISSIONS, $view['locked']);
        self::assertNull($view['updated_at']);
        self::assertNull($view['updated_by']);
    }

    public function testOnlyTheOwnerSeesThePermissionsPage(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');

        self::assertSame(self::refusal('forbidden', 403), Team::permissionsView(self::ADMIN, self::PAGE));
        self::assertSame(self::refusal('forbidden', 403), Team::permissionsView(self::OTHER, self::PAGE));
    }

    public function testUnreadableSettingsAreUnavailableNeverTheDefaults(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::settings('not a grid');

        self::assertSame(self::refusal('unavailable', 503), Team::permissionsView(self::OWNER, self::PAGE));
    }

    public function testTheOwnerSavesThePermissionsWithTheirPasswordAndTheLogKeepsBothGrids(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $grid = PageClaimRolePolicy::DEFAULTS;
        $grid['representative']['post_feed'] = true;

        $result = Team::changePermissions(self::OWNER, self::PAGE, $grid, self::password(self::OWNER, Team::ACTION_CHANGE_PERMISSIONS, 0, ''));

        self::assertSame(['ok' => true, 'changed' => true], $result);
        $view = Team::permissionsView(self::OWNER, self::PAGE);
        self::assertTrue($view['ok']);
        self::assertSame($grid, $view['roles']);
        self::assertSame(self::OWNER, $view['updated_by']);
        self::assertNotNull($view['updated_at']);
        $changes = array_values(array_filter(self::log(), static fn (array $r): bool => $r['action'] === 'team_permissions_changed'));
        self::assertCount(1, $changes);
        self::assertSame('member', $changes[0]['actor_kind']);
        self::assertSame(self::OWNER, $changes[0]['actor']);
        self::assertEquals(PageClaimRolePolicy::DEFAULTS, $changes[0]['payload']['prev']);
        self::assertEquals($grid, $changes[0]['payload']['new']);
        self::assertSame(1, self::audited('validator_team_permissions_changed'));
        self::assertSame(['permissions_changed'], array_map(static fn (array $a): string => $a[1], self::teamHooks()));
    }

    public function testSavingTheSameGridChangesNothing(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');

        $result = Team::changePermissions(self::OWNER, self::PAGE, PageClaimRolePolicy::DEFAULTS, self::password(self::OWNER, Team::ACTION_CHANGE_PERMISSIONS, 0, ''));

        self::assertSame(['ok' => true, 'changed' => false], $result);
        self::assertSame([], array_filter(self::log(), static fn (array $r): bool => $r['action'] === 'team_permissions_changed'));
        $view = Team::permissionsView(self::OWNER, self::PAGE);
        self::assertTrue($view['ok']);
        self::assertNull($view['updated_by']);
        self::assertSame([], self::teamHooks());
    }

    public function testSavingThePermissionsNeedsTheOwnersOwnPasswordBoundToThisChange(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $grid = PageClaimRolePolicy::DEFAULTS;
        $grid['administrator']['edit_links'] = false;

        self::assertSame(self::refusal('password_required', 422), Team::changePermissions(self::OWNER, self::PAGE, $grid, null));
        $other = self::password(self::OWNER, Team::ACTION_RECONFIRM, 0, '');
        self::assertSame(self::refusal('step_up_invalid', 403), Team::changePermissions(self::OWNER, self::PAGE, $grid, $other));
        self::assertSame(PageClaimRolePolicy::DEFAULTS, Team::permissionsView(self::OWNER, self::PAGE)['roles'] ?? null);
    }

    public function testATeamMemberCannotChangeThePermissionsAndIsAuditedAStrangerIsNot(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $grid = PageClaimRolePolicy::DEFAULTS;
        $grid['administrator']['message_history_before_join'] = true;

        self::assertSame(self::refusal('forbidden', 403), Team::changePermissions(self::ADMIN, self::PAGE, $grid, self::password(self::ADMIN, Team::ACTION_CHANGE_PERMISSIONS, 0, '')));
        self::assertSame(1, self::audited('validator_team_escalation_refused'));
        self::assertSame(self::refusal('forbidden', 403), Team::changePermissions(self::OTHER, self::PAGE, $grid, self::password(self::OTHER, Team::ACTION_CHANGE_PERMISSIONS, 0, '')));
        self::assertSame(1, self::audited('validator_team_escalation_refused'));
        self::assertSame(PageClaimRolePolicy::DEFAULTS, Team::permissionsView(self::OWNER, self::PAGE)['roles'] ?? null);
    }

    public function testAMalformedGridNamesTheFieldOnlyToTheOwnerAndSpendsNoPassword(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $bad = PageClaimRolePolicy::DEFAULTS;
        $bad['administrator']['change_permissions'] = true;
        $password = self::password(self::OWNER, Team::ACTION_CHANGE_PERMISSIONS, 0, '');

        self::assertSame(
            ['ok' => false, 'reason' => 'invalid_field', 'status' => 422, 'field' => 'roles.administrator.change_permissions'],
            Team::changePermissions(self::OWNER, self::PAGE, $bad, $password)
        );
        self::assertSame(self::refusal('forbidden', 403), Team::changePermissions(self::ADMIN, self::PAGE, $bad, self::password(self::ADMIN, Team::ACTION_CHANGE_PERMISSIONS, 0, '')));
        $good = PageClaimRolePolicy::DEFAULTS;
        $good['administrator']['edit_community'] = false;
        self::assertSame(['ok' => true, 'changed' => true], Team::changePermissions(self::OWNER, self::PAGE, $good, $password));
    }

    // ── reconfirm (C2b-2) ───────────────────────────────────────────────

    public function testTheOwnerReconfirmsAMemberWithTheirPassword(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $membership = self::seedMember(self::REP, 'representative', 'active', false);

        $result = Team::reconfirm(self::OWNER, self::PAGE, $membership, self::password(self::OWNER, Team::ACTION_RECONFIRM, self::REP, 'representative'));

        self::assertSame(['ok' => true, 'membership_id' => $membership], $result);
        self::assertSame('1', (string) (self::row(self::REP)['reconfirmed'] ?? ''));
        $rows = array_values(array_filter(self::log(), static fn (array $r): bool => $r['action'] === 'team_member_reconfirmed'));
        self::assertCount(1, $rows);
        self::assertSame(self::REP, $rows[0]['subject']);
        self::assertSame(self::OWNER, $rows[0]['actor']);
        self::assertEquals(['reconfirmed' => false], $rows[0]['payload']['prev']);
        self::assertEquals(['reconfirmed' => true], $rows[0]['payload']['new']);
        self::assertSame(1, self::audited('validator_team_reconfirmed'));
        self::assertSame(['reconfirmed'], array_map(static fn (array $a): string => $a[1], self::teamHooks()));
    }

    public function testAnAdministratorReconfirmsARepresentativeWhenTheyHoldEveryPowerOfTheRole(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $membership = self::seedMember(self::REP, 'representative', 'active', false);

        self::assertTrue(Team::reconfirm(self::ADMIN, self::PAGE, $membership, self::password(self::ADMIN, Team::ACTION_RECONFIRM, self::REP, 'representative'))['ok']);
        self::assertSame('1', (string) (self::row(self::REP)['reconfirmed'] ?? ''));
    }

    public function testAnAdministratorMissingAPowerOfTheRoleCannotReconfirmAndIsAudited(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::settings(['administrator' => ['publish_announcements' => false], 'representative' => ['publish_announcements' => true]]);
        self::seedMember(self::ADMIN, 'administrator');
        $membership = self::seedMember(self::REP, 'representative', 'active', false);

        self::assertSame(self::refusal('role_not_allowed', 409), Team::reconfirm(self::ADMIN, self::PAGE, $membership, self::password(self::ADMIN, Team::ACTION_RECONFIRM, self::REP, 'representative')));
        self::assertSame('0', (string) (self::row(self::REP)['reconfirmed'] ?? ''));
        self::assertSame(1, self::audited('validator_team_escalation_refused'));
    }

    public function testNobodyReconfirmsThemselvesOrAnAdministratorBesideThem(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $self  = self::seedMember(self::ADMIN, 'administrator', 'active', false);
        $other = self::seedMember(self::OTHER, 'administrator', 'active', false);

        self::assertSame(self::refusal('role_not_allowed', 409), Team::reconfirm(self::ADMIN, self::PAGE, $self, self::password(self::ADMIN, Team::ACTION_RECONFIRM, self::ADMIN, 'administrator')));
        self::assertSame(self::refusal('role_not_allowed', 409), Team::reconfirm(self::ADMIN, self::PAGE, $other, self::password(self::ADMIN, Team::ACTION_RECONFIRM, self::OTHER, 'administrator')));
        self::assertSame('0', (string) (self::row(self::ADMIN)['reconfirmed'] ?? ''));
        self::assertSame('0', (string) (self::row(self::OTHER)['reconfirmed'] ?? ''));
    }

    public function testReconfirmingAReconfirmedMemberIsANoOpWithNoPassword(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $membership = self::seedMember(self::REP, 'representative', 'active', true);

        self::assertSame(['ok' => true, 'membership_id' => $membership], Team::reconfirm(self::OWNER, self::PAGE, $membership, null));
        self::assertSame([], array_filter(self::log(), static fn (array $r): bool => $r['action'] === 'team_member_reconfirmed'));
        self::assertSame([], self::teamHooks());
    }

    public function testReconfirmNeedsAPasswordBoundToThatMember(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $membership = self::seedMember(self::REP, 'representative', 'active', false);

        self::assertSame(self::refusal('password_required', 422), Team::reconfirm(self::OWNER, self::PAGE, $membership, null));
        self::assertSame(self::refusal('step_up_invalid', 403), Team::reconfirm(self::OWNER, self::PAGE, $membership, self::password(self::OWNER, Team::ACTION_RECONFIRM, self::ADMIN, 'representative')));
        self::assertSame('0', (string) (self::row(self::REP)['reconfirmed'] ?? ''));
    }

    public function testOnlyAnActiveMembershipOnThisPageIsReconfirmedAndOnlyByAMember(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $invite = self::seedMember(self::REP, 'representative', 'invited', false);
        $active = self::seedMember(self::ADMIN, 'administrator', 'active', false);

        self::assertSame(self::refusal('membership_not_found', 404), Team::reconfirm(self::OWNER, self::PAGE, $invite, self::password(self::OWNER, Team::ACTION_RECONFIRM, self::REP, 'representative')));
        self::assertSame(self::refusal('forbidden', 403), Team::reconfirm(self::OTHER, self::PAGE, $active, self::password(self::OTHER, Team::ACTION_RECONFIRM, self::ADMIN, 'administrator')));
        self::assertSame('0', (string) (self::row(self::ADMIN)['reconfirmed'] ?? ''));
    }

    public function testUnreadableSettingsRefuseAPermissionsSaveNeverCompareAgainstTheDefaults(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::settings('not a grid');

        self::assertSame(self::refusal('unavailable', 503), Team::changePermissions(self::OWNER, self::PAGE, PageClaimRolePolicy::DEFAULTS, self::password(self::OWNER, Team::ACTION_CHANGE_PERMISSIONS, 0, '')));
        self::assertSame([], array_filter(self::log(), static fn (array $r): bool => $r['action'] === 'team_permissions_changed'));
    }

    public function testAMemberWhoMayManageTheirOwnRoleStillCannotReconfirmThemselves(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::settings(['representative' => ['manage_representatives' => true]]);
        $self = self::seedMember(self::REP, 'representative', 'active', true);

        self::assertSame(self::refusal('role_not_allowed', 409), Team::reconfirm(self::REP, self::PAGE, $self, null));
    }

    public function testAMembershipOnAnotherPageIsNotFound(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        global $wpdb;
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::REP, 'entity_type' => 'page', 'entity_id' => self::PAGE + 1, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'representative', 'status' => 'active', 'verification_method' => 'team', 'invited_by' => self::OTHER,
            'invite_expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'accepted_at' => gmdate('Y-m-d H:i:s'), 'reconfirmed' => 0,
        ]);
        $elsewhere = (int) $wpdb->insert_id;

        self::assertSame(self::refusal('membership_not_found', 404), Team::reconfirm(self::OWNER, self::PAGE, $elsewhere, self::password(self::OWNER, Team::ACTION_RECONFIRM, self::REP, 'representative')));
        self::assertSame('0', (string) $wpdb->get_var($wpdb->prepare('SELECT reconfirmed FROM `' . ClaimRepository::table() . '` WHERE id = %d', $elsewhere)));
    }

    // ── review of #950 ──────────────────────────────────────────────────

    /** Unreadable settings are no answer: never judged, or audited, as the actor lacking the power. */
    public function testUnreadableSettingsMakeAReconfirmUnavailableNeverAnAuditedRefusal(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::settings('not a grid');
        self::seedMember(self::ADMIN, 'administrator');
        $membership = self::seedMember(self::REP, 'representative', 'active', false);

        self::assertSame(self::refusal('unavailable', 503), Team::reconfirm(self::ADMIN, self::PAGE, $membership, self::password(self::ADMIN, Team::ACTION_RECONFIRM, self::REP, 'representative')));
        self::assertSame(0, self::audited('validator_team_escalation_refused'));
        self::assertSame(self::refusal('unavailable', 503), Team::reconfirm(self::OWNER, self::PAGE, $membership, self::password(self::OWNER, Team::ACTION_RECONFIRM, self::REP, 'representative')));
        self::assertSame('0', (string) (self::row(self::REP)['reconfirmed'] ?? ''));
    }

    public function testOwnerRecoveryUsesTheRecordedTeamActorAndOneUseProof(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $invite = Team::inviteByMember(self::ADMIN, self::PAGE, self::REP, 'representative', self::password(self::ADMIN, Team::ACTION_ADD, self::REP, 'representative'));
        self::assertTrue($invite['ok']);
        $event = Log::rowsAfter(0, 1)[0];
        self::assertSame('administrator', json_decode($event->payload, true)['actor_role']);
        self::assertSame([(int) $event->id], array_column(Team::revertable(self::OWNER, self::PAGE)['items'], 'event_id'));
        self::assertTrue(Team::accept(self::REP, $invite['membership_id'])['ok']);
        self::assertTrue(Team::setVisibility(self::REP, self::PAGE, true)['ok']);
        self::assertTrue(Team::revert(self::OWNER, self::PAGE, (int) $event->id)['ok']);
        self::assertSame('revoked', self::row(self::REP)['status']);
        $rows = Log::rowsAfter(0, 50);
        self::assertSame((int) $event->id, json_decode($rows[count($rows) - 1]->payload, true)['reverts_event_id']);
        self::assertSame(self::refusal('not_revertable', 409), Team::revert(self::OWNER, self::PAGE, (int) $event->id));
        self::assertSame([], Team::revertable(self::OWNER, self::PAGE)['items']);
    }

    public function testRecoveryOfRemovalRetainsTheRowAsAPendingUnconfirmedInvitation(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $id = self::seedMember(self::REP, 'representative');
        self::assertTrue(Team::removeByMember(self::ADMIN, self::PAGE, $id, null)['ok']);
        $event = Log::rowsAfter(0, 1)[0];
        self::assertTrue(Team::revert(self::OWNER, self::PAGE, (int) $event->id)['ok']);
        $row = self::row(self::REP);
        self::assertSame($id, (int) $row['id']);
        self::assertSame(['invited', '0', '0'], [$row['status'], (string) $row['reconfirmed'], (string) $row['show_publicly']]);
        self::assertSame([], Team::revertable(self::OWNER, self::PAGE)['items']);
    }

    public function testEitherDirectionBlockRefusesAnInviteWithoutWritingOrChargingIt(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        foreach ([[self::OWNER, self::REP], [self::REP, self::OWNER]] as [$blocker, $blocked]) {
            self::assertSame(1, $wpdb->insert($wpdb->prefix . 'peepso_blocks', ['blk_user_id' => $blocker, 'blk_blocked_id' => $blocked]));
            self::assertSame(self::refusal('invite_not_possible', 409), Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::REP, 'representative')));
            self::assertNull(self::row(self::REP));
            self::assertSame([], self::log());
            $wpdb->delete($wpdb->prefix . 'peepso_blocks', ['blk_user_id' => $blocker, 'blk_blocked_id' => $blocked]);
        }
        self::assertTrue(Team::inviteByMember(self::OWNER, self::PAGE, self::REP, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::REP, 'representative'))['ok']);
    }

    public function testPendingAcceptanceRechecksTheLiveGridWithoutCancellingTheRow(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $invite = Team::inviteByMember(self::ADMIN, self::PAGE, self::REP, 'representative', self::password(self::ADMIN, Team::ACTION_ADD, self::REP, 'representative'));
        self::assertTrue($invite['ok']);
        $grid = PageClaimRolePolicy::DEFAULTS;
        $grid['administrator']['manage_representatives'] = false;
        self::settings($grid);
        self::assertSame(self::refusal('invite_not_possible', 409), Team::accept(self::REP, $invite['membership_id']));
        self::assertSame('invited', self::row(self::REP)['status']);
        self::assertCount(1, self::log());
        self::assertTrue(Team::decline(self::REP, $invite['membership_id'])['ok']);
    }

    public function testUnreadableRemovalSettingsAndBlockReadsAreUnavailable(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $id = self::seedMember(self::REP, 'representative');
        self::settings('not a grid');
        self::assertSame(self::refusal('unavailable', 503), Team::removeByMember(self::ADMIN, self::PAGE, $id, null));
        self::assertSame(0, self::audited('validator_team_escalation_refused'));
        self::assertSame('active', self::row(self::REP)['status']);
        $wpdb->failQueriesMatching = '/FROM\s+[^\s]*peepso_blocks/i';
        try {
            self::assertSame(self::refusal('unavailable', 503), Team::inviteByMember(self::OWNER, self::PAGE, self::OTHER, 'representative', self::password(self::OWNER, Team::ACTION_ADD, self::OTHER, 'representative')));
            self::assertGreaterThan(0, $wpdb->injectedFailures);
        } finally {
            $wpdb->failQueriesMatching = null;
        }
        self::assertNull(self::row(self::OTHER));
    }

    public function testAnOverflowedRecoveryProofIsUnavailableRatherThanAPartialList(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $result = \BCC\Trust\Onchain\Services\ValidatorRelationshipLocks::underLocks($this->validatorId, static function (): array {
            $last = [];
            for ($i = 0; $i <= Log::MAX_PAGE; $i++) {
                $last = Log::append(['action' => 'recovery_fixture', 'page_id' => self::PAGE, 'subject_user_id' => self::REP, 'actor_kind' => 'member', 'actor_user_id' => self::OWNER, 'payload' => []]);
            }
            return ['appended' => $last];
        }, static fn (array $done): array => ['ok' => true], [self::PAGE]);
        self::assertTrue($result['ok']);
        self::assertSame(self::refusal('unavailable', 503), Team::revertable(self::OWNER, self::PAGE));
    }

    public function testARecoveryLogFailureRollsBackItsInverseAndCanBeRetried(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $invite = Team::inviteByMember(self::ADMIN, self::PAGE, self::REP, 'representative', self::password(self::ADMIN, Team::ACTION_ADD, self::REP, 'representative'));
        self::assertTrue($invite['ok']);
        $event = Log::rowsAfter(0, 1)[0];
        $wpdb->failQueriesMatching = '/INSERT\s+INTO\s+[^\s]*bcc_validator_relationship_log/i';
        try {
            self::assertSame(self::refusal('unavailable', 503), Team::revert(self::OWNER, self::PAGE, (int) $event->id));
            self::assertGreaterThan(0, $wpdb->injectedFailures);
        } finally {
            $wpdb->failQueriesMatching = null;
        }
        self::assertSame('invited', self::row(self::REP)['status']);
        self::assertCount(1, self::log());
        self::assertTrue(Team::revert(self::OWNER, self::PAGE, (int) $event->id)['ok']);
    }

    public function testAnUndoCascadeAnchorsItsFinalRowAndNotifiesWithItsPrimaryEvent(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $invite = Team::inviteByMember(self::ADMIN, self::PAGE, self::REP, 'representative', self::password(self::ADMIN, Team::ACTION_ADD, self::REP, 'representative'));
        self::assertTrue($invite['ok']);
        $event = Log::rowsAfter(0, 1)[0];
        self::assertTrue(Team::accept(self::REP, $invite['membership_id'])['ok']);
        self::seedMember(self::OTHER, 'representative', 'invited', true, 86400, self::REP);
        self::assertTrue(Team::revert(self::OWNER, self::PAGE, (int) $event->id)['ok']);
        self::assertSame(Log::head(), RelationshipLogAnchor::get());
        $rows = Log::rowsAfter(0, 50);
        $primary = array_values(array_filter($rows, static fn (object $r): bool => $r->action === 'team_member_removed' && (int) $r->subject_user_id === self::REP))[0];
        $hooks = array_values(array_filter(self::teamHooks(), static fn (array $h): bool => $h[1] === 'removed' && $h[3] === self::REP));
        self::assertSame((int) $primary->id, $hooks[0][8]);
        self::assertTrue($hooks[0][9], 'undoing an accepted invitation takes a place away');
        self::assertNotSame((int) $rows[count($rows) - 1]->id, $hooks[0][8]);
        self::assertSame('revoked', self::row(self::OTHER)['status']);
    }

    public function testACascadeAppendFailureRollsBackEveryMembershipAndTheRecoveryMarker(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        self::seedMember(self::ADMIN, 'administrator');
        $invite = Team::inviteByMember(self::ADMIN, self::PAGE, self::REP, 'representative', self::password(self::ADMIN, Team::ACTION_ADD, self::REP, 'representative'));
        self::assertTrue($invite['ok']);
        $event = Log::rowsAfter(0, 1)[0];
        self::assertTrue(Team::accept(self::REP, $invite['membership_id'])['ok']);
        self::seedMember(self::OTHER, 'representative', 'invited', true, 86400, self::REP);
        $beforeHooks = self::teamHooks();
        $wpdb->failQueriesMatching = '/INSERT\s+INTO.*bcc_validator_relationship_log.*inviter_removed/is';
        try {
            self::assertSame(self::refusal('unavailable', 503), Team::revert(self::OWNER, self::PAGE, (int) $event->id));
            self::assertGreaterThan(0, $wpdb->injectedFailures);
        } finally {
            $wpdb->failQueriesMatching = null;
        }
        self::assertSame('active', self::row(self::REP)['status']);
        self::assertSame('invited', self::row(self::OTHER)['status']);
        self::assertCount(2, self::log());
        self::assertSame($beforeHooks, self::teamHooks());
        self::assertSame(Log::head(), RelationshipLogAnchor::get());
    }

    public function testAPermissionsStepUpIsSpentOnceAndCannotBeReplayed(): void
    {
        $this->seedOwner(self::OWNER, 'wallet');
        $password = self::password(self::OWNER, Team::ACTION_CHANGE_PERMISSIONS, 0, '');
        $first    = PageClaimRolePolicy::DEFAULTS;
        $first['representative']['post_feed'] = true;
        $second   = PageClaimRolePolicy::DEFAULTS;
        $second['administrator']['edit_links'] = false;

        self::assertSame(['ok' => true, 'changed' => true], Team::changePermissions(self::OWNER, self::PAGE, $first, $password));
        self::assertSame(self::refusal('step_up_invalid', 403), Team::changePermissions(self::OWNER, self::PAGE, $second, $password));
        self::assertSame($first, Team::permissionsView(self::OWNER, self::PAGE)['roles'] ?? null);
    }

    public function testAReconfirmStepUpIsSpentOnceAndCannotBeReplayed(): void
    {
        global $wpdb;
        $this->seedOwner(self::OWNER, 'wallet');
        $membership = self::seedMember(self::REP, 'representative', 'active', false);
        $password   = self::password(self::OWNER, Team::ACTION_RECONFIRM, self::REP, 'representative');

        self::assertTrue(Team::reconfirm(self::OWNER, self::PAGE, $membership, $password)['ok']);
        $wpdb->update(ClaimRepository::table(), ['reconfirmed' => 0], ['id' => $membership]); // not re-confirmed again, as if it had never happened

        self::assertSame(self::refusal('step_up_invalid', 403), Team::reconfirm(self::OWNER, self::PAGE, $membership, $password));
        self::assertSame('0', (string) (self::row(self::REP)['reconfirmed'] ?? ''));
    }
}
