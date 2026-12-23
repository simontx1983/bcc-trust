<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\CommunityOwnerAppointmentService as Service;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use OwnerWorld as World;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Staff give a community without an owner a new one.
 *
 * Pins who may be appointed per kind of community, the order of the checks,
 * the locks a transfer uses too, what is recorded when, and that a SECRET
 * community with an owner answers as one that does not exist (owner ruling,
 * 2026-12-22). The SQL and the write itself are bcc-core's
 * PeepSoGroupWriterAppointOwnerTest; both together on MySQL are
 * CommunityOwnerAppointmentIntegrationTest.
 */
#[CoversClass(Service::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommunityOwnerAppointmentServiceTest extends TestCase
{
    private const GROUP  = 40;
    private const HALL   = 50;
    private const MEMBER = 7;
    private const OTHER  = 8;
    private const ADMIN  = 1;
    /** No accounts with these numbers. */
    private const GONE   = 90;
    private const GONE2  = 91;

    private const NOT_FOUND = ['error' => 'bcc_not_found', 'message' => 'Community not found.'];
    private const LOCKS     = ['+bcc_community_custody_group_40', '+bcc_community_custody_7', '-bcc_community_custody_7', '-bcc_community_custody_group_40'];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/community-owner-stubs.php';
        $GLOBALS['wpdb'] = (object) ['prefix' => 'wp_']; // Plugin builds repositories for the bell
        World::$accounts = [self::ADMIN, self::MEMBER, self::OTHER];
        World::$admins   = [self::ADMIN];
        self::group(self::GROUP);
        self::group(self::HALL, GroupType::Hall);
        World::$members[self::GROUP] = [self::MEMBER => 'member', self::OTHER => 'member_manager'];
        World::$members[self::HALL]  = [self::MEMBER => 'member', self::ADMIN => 'member'];
    }

    private static function group(int $id, GroupType $type = GroupType::User, PeepSoPrivacy $privacy = PeepSoPrivacy::Closed, ?int $owner = null, string $status = 'publish'): void
    {
        World::$groups[$id]   = ['name' => 'Group ' . $id, 'status' => $status, 'owner_id' => $owner];
        World::$contexts[$id] = new GroupContext($id, $type, $privacy, false, null, null, null);
    }

    /** @return array<string, mixed> */
    private static function appoint(int $groupId = self::GROUP, int $userId = self::MEMBER, mixed $password = 'right'): array
    {
        return (new Service())->appoint($groupId, $userId, new \WP_REST_Request(['current_password' => $password]), self::ADMIN);
    }

    /** @param array<string, mixed> $result */
    private static function assertRefused(string $code, ?string $reason, array $result): void
    {
        self::assertSame([$code, $reason], [$result['error'] ?? null, $result['data']['reason'] ?? null]);
        self::assertSame([], self::did('appoint'), 'nothing was written');
        self::assertSame([], self::did('ledger'));
        self::assertSame([], self::did('bell'), 'and nobody is told');
        self::assertSame([], World::$audits);
    }

    /** @return list<string> */
    private static function did(string $what): array
    {
        return array_values(array_filter(World::$log, static fn (string $line): bool => str_starts_with($line, $what)));
    }

    /** @return array{user_id: int, handle: string, display_name: string, avatar_url: string} */
    private static function person(int $id): array
    {
        return ['user_id' => $id, 'handle' => 'm' . $id, 'display_name' => 'Member ' . $id, 'avatar_url' => "https://example.test/{$id}.png"];
    }

    // ── The list ─────────────────────────────────────────────────────────

    public function testTheListShowsEveryKindAndSaysWhoCanBeGivenAnOwner(): void
    {
        self::group(41, GroupType::User, PeepSoPrivacy::Secret);
        self::group(42, GroupType::Nft);
        self::group(43, GroupType::Validator);
        self::group(44, GroupType::System, PeepSoPrivacy::Open);
        self::group(45, owner: self::MEMBER);
        self::group(46, privacy: PeepSoPrivacy::Secret, owner: self::MEMBER);
        self::group(47, status: 'trash');

        $list = (new Service())->withoutOwner(0, 20);

        self::assertSame([
            'id' => 40, 'slug' => 'g-40', 'name' => 'Group 40', 'kind' => 'user', 'privacy' => 'closed', 'member_count' => 2,
            'can_appoint' => ['allowed' => true, 'reason_code' => null], 'unfinished_for' => null, 'links' => ['self' => '/communities/g-40'],
        ], $list['items'][0]);
        self::assertSame([
            [40, 'user', 'closed', true, null],
            [41, 'user', 'secret', true, null],
            [42, 'nft', 'closed', false, 'kind_not_supported'],
            [43, 'validator', 'closed', false, 'kind_not_supported'],
            [44, 'system', 'open', false, 'kind_not_supported'],
            [50, 'hall', 'closed', true, null],
        ], array_map(static fn (array $i): array => [$i['id'], $i['kind'], $i['privacy'], ...array_values($i['can_appoint'])], $list['items']));
        self::assertSame(['has_more' => false, 'next_cursor' => null], $list['pagination']);
    }

    /** ⭐ Owner ruling 2026-12-22: by name and marked secret, and nothing that gives its address away. */
    public function testTheAddressOfASecretCommunityIsNotSent(): void
    {
        self::group(41, GroupType::User, PeepSoPrivacy::Secret);
        self::group(42, GroupType::Nft, PeepSoPrivacy::Secret);
        self::group(43, GroupType::User, PeepSoPrivacy::Open);
        self::group(44);
        unset(World::$contexts[44]); // its privacy can't be read

        $items = array_column((new Service())->withoutOwner(0, 20)['items'], null, 'id');

        foreach ([41, 42, 44] as $id) {
            self::assertSame(['Group ' . $id, null, ['self' => null]], [$items[$id]['name'], $items[$id]['slug'], $items[$id]['links']]);
            self::assertStringNotContainsString('g-' . $id, json_encode($items[$id], JSON_THROW_ON_ERROR));
        }
        foreach ([40, 43, 50] as $id) {
            self::assertSame(['g-' . $id, ['self' => '/communities/g-' . $id]], [$items[$id]['slug'], $items[$id]['links']]);
        }
    }

    public function testTheListGoesOnFromTheLastNumber(): void
    {
        $first = (new Service())->withoutOwner(0, 1);
        self::assertSame([40], array_column($first['items'], 'id'));
        self::assertSame(['has_more' => true, 'next_cursor' => 40], $first['pagination']);

        $second = (new Service())->withoutOwner(40, 1);
        self::assertSame([50], array_column($second['items'], 'id'));
        self::assertSame(['has_more' => false, 'next_cursor' => null], $second['pagination']);

        self::assertSame([40], array_column((new Service())->withoutOwner(-5, 0)['items'], 'id'), 'at least one, from the start');
        self::group(45);
        self::assertSame(45, (new Service())->withoutOwner(0, 2)['pagination']['next_cursor'], 'the last number of the page');
        for ($id = 100; $id < 160; $id++) {
            self::group($id);
        }
        self::assertCount(50, (new Service())->withoutOwner(0, 500)['items'], 'at most fifty');
    }

    public function testACommunityThatGetsItsOwnerWhileTheListIsReadIsLeftOut(): void
    {
        self::group(41, privacy: PeepSoPrivacy::Secret);
        self::group(42);
        World::$onListed = static function (): void {
            World::$groups[41]['owner_id'] = self::MEMBER;
            unset(World::$groups[42]);
        };

        self::assertSame([40, 50], array_column((new Service())->withoutOwner(0, 20)['items'], 'id'));
    }

    public function testAnUnfinishedAppointmentShowsForWhom(): void
    {
        World::$members[self::GROUP][self::MEMBER] = 'member_owner';
        World::$members[self::GROUP][self::GONE]   = 'member_owner';
        World::$members[self::HALL]                = [self::MEMBER => 'member_owner', self::OTHER => 'member_owner'];

        [$group, $hall] = (new Service())->withoutOwner(0, 20)['items'];

        self::assertSame(self::person(self::MEMBER), $group['unfinished_for']);
        self::assertSame(['allowed' => true, 'reason_code' => null], $group['can_appoint']);
        self::assertNull($hall['unfinished_for']);
        self::assertSame(['allowed' => false, 'reason_code' => 'several_owners'], $hall['can_appoint']);
    }

    public function testACommunityWhoseKindCannotBeReadIsListedWithoutIt(): void
    {
        unset(World::$contexts[self::GROUP]);

        $item = (new Service())->withoutOwner(0, 20)['items'][0];

        self::assertSame([40, null, null, ['allowed' => false, 'reason_code' => 'kind_unknown'], null], [$item['id'], $item['kind'], $item['privacy'], $item['can_appoint'], $item['links']['self']]);
    }

    /** @return array<string, array{string}> */
    public static function listReads(): array
    {
        return ['the list' => ['ownerlessGroupIds'], 'the owners' => ['ownersOrUnknown'], 'the names of the groups' => ['findManyByIds'], 'the names of members' => ['users']];
    }

    #[DataProvider('listReads')]
    public function testAFailedReadIsNeverAShorterList(string $read): void
    {
        World::$fails = [$read];
        self::assertSame(['error', 'message'], array_keys((new Service())->withoutOwner(0, 20)));
        self::assertSame('bcc_unavailable', (new Service())->withoutOwner(0, 20)['error']);
    }

    // ── The appointment ──────────────────────────────────────────────────

    public function testAMemberBecomesTheOwnerOfAMemberMadeCommunity(): void
    {
        World::$members[self::GROUP][self::GONE]  = 'member_owner';
        World::$members[self::GROUP][self::GONE2] = 'member_owner';

        self::assertSame(['group_id' => 40, 'owner' => self::person(self::MEMBER), 'audit_degraded' => false], self::appoint());

        self::assertSame([
            'password:1', self::LOCKS[0], self::LOCKS[1], 'can:7:receive_community', 'appoint:40:7', 'ledger:7:40:receive:nobody', 'bell:7:40', self::LOCKS[2], self::LOCKS[3],
        ], World::$log, 'the password first, then the transfer\'s two locks around the check, the write, the wait and the notice');
        self::assertSame(['community_owner_password:1/10/900'], World::$limitKeys);
        self::assertSame([[
            'admin_community_owner_appointed', 40, ['group_id' => 40, 'owner_id' => 7, 'removed_owner_ids' => [self::GONE, self::GONE2]], 'group', self::ADMIN,
        ]], World::$audits);
        self::assertStringNotContainsString('right', json_encode([World::$audits, World::$lines], JSON_THROW_ON_ERROR), 'the password is recorded nowhere');

        // Again: nothing is written, so the 30 days do not start again and no second notice goes out. No password is needed for that.
        World::$log = [];
        self::assertSame(['group_id' => 40, 'owner' => self::person(self::MEMBER), 'audit_degraded' => false], self::appoint(password: null));
        self::assertSame([], World::$log);
        self::assertCount(1, World::$audits);
        self::assertRefusedAfter('has_owner', self::appoint(userId: self::OTHER));
    }

    /** @param array<string, mixed> $result */
    private static function assertRefusedAfter(string $reason, array $result): void
    {
        self::assertSame(['bcc_conflict', $reason], [$result['error'] ?? null, $result['data']['reason'] ?? null]);
        self::assertSame([], World::$log);
    }

    /** ⭐ Halls: administrators only, and Halls do not count towards a member's limit or wait. */
    public function testOnlyAnAdministratorWhoIsAMemberCanOwnAHall(): void
    {
        self::assertRefused('bcc_invalid_request', 'not_administrator', self::appoint(self::HALL));

        World::$denied = [self::ADMIN => 'cap_reached'];
        self::assertSame(self::ADMIN, self::appoint(self::HALL, self::ADMIN)['owner']['user_id']);
        self::assertSame([], self::did('ledger'));
        self::assertSame([], self::did('can'));
        self::assertCount(1, World::$audits);
        self::assertSame(['bell:1:50'], self::did('bell'));
    }

    public function testAnAdministratorWhoIsNotAMemberOfTheHallIsRefused(): void
    {
        unset(World::$members[self::HALL][self::ADMIN]);
        self::assertRefused('bcc_invalid_request', 'not_a_member', self::appoint(self::HALL, self::ADMIN));
    }

    /** ⭐ No exception for staff: an administrator needs what every receiver needs. */
    public function testAnAdministratorPassesTheSameChecksInAMemberMadeCommunity(): void
    {
        World::$members[self::GROUP][self::ADMIN] = 'member';
        World::$denied = [self::ADMIN => 'new_member'];
        self::assertRefused('bcc_forbidden', 'receiver_ineligible', self::appoint(userId: self::ADMIN));
    }

    /** @return array<string, array{string}> */
    public static function denials(): array
    {
        return array_combine($r = ['suspended', 'new_member', 'below_neutral', 'in_recovery', 'cap_reached', 'cooldown_active'], array_map(static fn (string $x): array => [$x], $r));
    }

    #[DataProvider('denials')]
    public function testTheReasonAMemberCannotReceiveStaysOnTheServer(string $reason): void
    {
        World::$denied = [self::MEMBER => $reason];
        $result = self::appoint();
        self::assertRefused('bcc_forbidden', 'receiver_ineligible', $result);
        self::assertStringNotContainsString($reason, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([['info', ['group_id' => 40, 'admin_id' => 1, 'user_id' => 7, 'true_reason' => $reason]]], World::$lines);
        self::assertSame(self::LOCKS, array_values(array_filter(World::$log, static fn (string $l): bool => $l[0] === '+' || $l[0] === '-')), 'both locks given back');
    }

    public function testAReadOnlyMemberGetsTheSameAnswer(): void
    {
        World::$members[self::GROUP][self::MEMBER] = 'member_readonly';
        self::assertRefused('bcc_forbidden', 'receiver_ineligible', self::appoint());
        self::assertSame('member_readonly', World::$lines[0][1]['true_reason']);
    }

    /** @return array<string, array{string|null}> */
    public static function notMembers(): array
    {
        return ['no row' => [null], 'asked to join' => ['pending_admin'], 'invited' => ['pending_user'], 'banned' => ['banned']];
    }

    #[DataProvider('notMembers')]
    public function testOnlyAnActiveMember(?string $role): void
    {
        World::$members[self::GROUP] = array_filter([self::MEMBER => $role]);
        self::assertRefused('bcc_invalid_request', 'not_a_member', self::appoint());
        self::assertSame([['info', ['group_id' => 40, 'admin_id' => 1, 'user_id' => 7, 'true_reason' => 'not_a_member']]], World::$lines);
    }

    public function testARowOfAnAccountThatIsGoneIsNoMember(): void
    {
        World::$members[self::GROUP][self::GONE] = 'member';
        self::assertRefused('bcc_invalid_request', 'not_a_member', self::appoint(userId: self::GONE));
    }

    /** @return array<string, array{GroupType}> */
    public static function otherKinds(): array
    {
        return ['holders' => [GroupType::Nft], 'delegators' => [GroupType::Validator], 'official' => [GroupType::System]];
    }

    #[DataProvider('otherKinds')]
    public function testTheOtherKindsTakeNoOwnerHere(GroupType $type): void
    {
        self::group(self::GROUP, $type);
        self::assertRefused('bcc_invalid_request', 'kind_not_supported', self::appoint());
        self::assertSame([], World::$log, 'before the password');
    }

    // ── Communities that have an owner, and secret ones ──────────────────

    /** @return array<string, array{int|null, array<int, string>, string}> owner field, rows, reason */
    public static function owned(): array
    {
        return [
            'in both places'                    => [self::OTHER, [self::OTHER => 'member_owner', self::MEMBER => 'member'], 'has_owner'],
            'only in the owner field'           => [self::OTHER, [self::MEMBER => 'member'], 'has_owner'],
            'the member, without the row'       => [self::MEMBER, [self::MEMBER => 'member'], 'has_owner'],
            'the member, beside a second row'   => [self::MEMBER, [self::MEMBER => 'member_owner', self::OTHER => 'member_owner'], 'has_owner'],
            'unfinished for someone else'       => [null, [self::OTHER => 'member_owner', self::MEMBER => 'member'], 'other_member_started'],
            'two rows and no owner field'       => [null, [self::OTHER => 'member_owner', self::MEMBER => 'member_owner'], 'several_owners'],
        ];
    }

    /** @param array<int, string> $members */
    #[DataProvider('owned')]
    public function testAnOwnerIsNeverReplaced(?int $owner, array $members, string $reason): void
    {
        self::group(self::GROUP, owner: $owner);
        World::$members[self::GROUP] = $members;
        self::assertRefused('bcc_conflict', $reason, self::appoint());
        self::assertSame([], World::$log, 'before the password');
    }

    /** ⭐ Owner ruling 2026-12-22: only while it has no owner. */
    public function testASecretCommunityWithoutAnOwnerCanBeGivenOne(): void
    {
        self::group(self::GROUP, privacy: PeepSoPrivacy::Secret);
        self::assertSame(self::MEMBER, self::appoint()['owner']['user_id']);

        self::assertSame(self::NOT_FOUND, self::appoint(), 'from then on it does not exist, also for the same member');
        self::assertNotContains(40, array_column((new Service())->withoutOwner(0, 20)['items'], 'id'));
    }

    /**
     * ⭐ Whoever is named, whatever its kind and whoever owns it: a secret
     * community with an owner answers exactly as a number that is no community.
     */
    public function testASecretCommunityWithAnOwnerAnswersAsOneThatDoesNotExist(): void
    {
        $nothing = self::appoint(999);
        self::assertSame(self::NOT_FOUND, $nothing);
        foreach ([GroupType::User, GroupType::Nft, GroupType::Validator, GroupType::System, GroupType::Hall] as $type) {
            foreach ([self::OTHER, self::MEMBER] as $owner) {
                foreach (['member_owner', 'member'] as $role) {
                    self::group(self::GROUP, $type, PeepSoPrivacy::Secret, $owner);
                    World::$members[self::GROUP] = [$owner => $role, self::ADMIN => 'member'];
                    self::assertSame($nothing, self::appoint(), "{$type->value}, owned by {$owner} ({$role})");
                }
            }
        }
        unset(World::$contexts[self::GROUP]);
        self::assertSame($nothing, self::appoint(), 'a privacy that cannot be read counts as secret');
        self::assertSame([], World::$log);
        self::assertSame([], World::$lines);
    }

    public function testASecretCommunityThatGetsItsOwnerMeanwhileIsHiddenToo(): void
    {
        self::group(self::GROUP, privacy: PeepSoPrivacy::Secret);
        World::$onLocked = static function (): void {
            World::$groups[self::GROUP]['owner_id'] = self::OTHER;
        };
        self::assertSame(self::NOT_FOUND, self::appoint());
        self::assertSame([], self::did('appoint'));
    }

    public function testAnUnpublishedOrMissingCommunityIsNotFound(): void
    {
        self::group(self::GROUP, status: 'trash');
        self::assertSame([self::NOT_FOUND, self::NOT_FOUND, self::NOT_FOUND], [self::appoint(), self::appoint(999), self::appoint(0)]);
    }

    // ── The password ─────────────────────────────────────────────────────

    /** @return array<string, array{mixed}> */
    public static function noPassword(): array
    {
        return ['none' => [null], 'empty' => [''], 'not a text' => [['x']]];
    }

    #[DataProvider('noPassword')]
    public function testWithoutThePasswordNothingHappens(mixed $password): void
    {
        self::assertRefused('bcc_step_up_failed', 'password', self::appoint(password: $password));
        self::assertSame([[], []], [World::$log, World::$limitKeys]);
    }

    public function testAWrongPasswordAndTooManyTries(): void
    {
        World::$passwordRight = false;
        self::assertRefused('bcc_step_up_failed', 'password', self::appoint());
        self::assertSame(['password:1'], World::$log);

        World::$attemptsLeft = false;
        $result = self::appoint();
        self::assertSame(['bcc_rate_limited', ['retry_after' => 120]], [$result['error'], $result['data']]);
        self::assertSame(['password:1'], World::$log, 'the password is not even looked at');
    }

    // ── Failures, and finishing what stopped ─────────────────────────────

    /** @return array<string, array{string}> */
    public static function reads(): array
    {
        return [
            'the community'                => ['findPublishedIdentitiesOrUnknown'],
            'the owners'                   => ['ownersOrUnknown#1'],
            'the owners, under the locks'  => ['ownersOrUnknown#2'],
            'the membership'               => ['getMembershipStatusOrFail'],
        ];
    }

    #[DataProvider('reads')]
    public function testAFailedReadStopsAndTheNextCallFinishes(string $read): void
    {
        World::$fails = [$read];
        self::assertRefused('bcc_unavailable', null, self::appoint());

        World::$fails = [];
        self::assertSame(self::MEMBER, self::appoint()['owner']['user_id']);
    }

    public function testAnUnreadableKindOrStandingIsNotARefusal(): void
    {
        World::$denied = [self::MEMBER => 'unavailable'];
        self::assertRefused('bcc_unavailable', null, self::appoint());
        self::assertSame([], World::$lines);

        unset(World::$contexts[self::GROUP]);
        self::assertRefused('bcc_unavailable', null, self::appoint());
    }

    /** @return array<string, array{string}> */
    public static function locks(): array
    {
        return ['the community' => ['bcc_community_custody_group_40'], 'the member' => ['bcc_community_custody_7']];
    }

    /** A transfer of the same community, or to the same member, holds one of these. */
    #[DataProvider('locks')]
    public function testABusyLockIsRetryable(string $key): void
    {
        World::$busy = [$key];
        self::assertRefused('bcc_conflict', 'busy', self::appoint());
        self::assertSame(count(array_filter(World::$log, static fn (string $l): bool => $l[0] === '+')), count(array_filter(World::$log, static fn (string $l): bool => $l[0] === '-')));
    }

    public function testWhatChangesWhileWaitingForTheLocksCounts(): void
    {
        World::$onLocked = static function (): void {
            World::$members[self::GROUP][self::MEMBER] = 'banned';
        };
        self::assertRefused('bcc_invalid_request', 'not_a_member', self::appoint());

        World::$onLocked = static function (): void {
            World::$groups[self::GROUP]['owner_id'] = self::OTHER;
        };
        self::assertRefused('bcc_conflict', 'has_owner', self::appoint());

        // The same member, by another administrator: done, and not recorded twice.
        World::$onLocked = static function (): void {
            World::$groups[self::GROUP]['owner_id']    = self::MEMBER;
            World::$members[self::GROUP][self::MEMBER] = 'member_owner';
        };
        World::$groups[self::GROUP]['owner_id'] = null;
        self::assertSame(self::MEMBER, self::appoint()['owner']['user_id']);
        self::assertSame([[], [], [], []], [self::did('appoint'), self::did('ledger'), self::did('bell'), World::$audits]);
    }

    /**
     * ⭐ The first call gave the member the owner row, which counts towards
     * their own limit now. The second one must not refuse them for that.
     */
    public function testAnAppointmentThatStoppedHalfwayCanBeFinished(): void
    {
        World::$members[self::GROUP][self::MEMBER] = 'member_owner';
        World::$denied = [self::MEMBER => 'cap_reached'];

        self::assertSame(self::MEMBER, self::appoint()['owner']['user_id']);
        self::assertSame(['ledger:7:40:receive:nobody'], self::did('ledger'), 'and the wait starts now');
        self::assertSame(['bell:7:40'], self::did('bell'));
        self::assertCount(1, World::$audits);
    }

    /** @return array<string, array{string, string, list<int>}> the writer's answer, the code, what it removed */
    public static function unconfirmed(): array
    {
        return [
            'a step failed, rows went'     => ['unavailable', 'bcc_unavailable', [self::GONE]],
            'a role changed at that moment' => ['conflict', 'bcc_conflict', []],
        ];
    }

    /**
     * ⭐ Recorded with the rows that went, and the administrator is told to look, then try again.
     *
     * @param list<int> $removed
     */
    #[DataProvider('unconfirmed')]
    public function testWhatIsNotCertainIsRecordedAndSaid(string $outcome, string $code, array $removed): void
    {
        World::$members[self::GROUP][self::GONE] = 'member_owner';
        World::$outcome = $outcome;

        $result = self::appoint();

        self::assertSame([$code, 'unconfirmed'], [$result['error'], $result['data']['reason']]);
        self::assertStringContainsString('Reload the list. If the community is still there, try again.', $result['message']);
        self::assertSame([['admin_community_owner_unconfirmed', 40, ['group_id' => 40, 'owner_id' => 7, 'removed_owner_ids' => $removed], 'group', self::ADMIN]], World::$audits);
        self::assertSame([[], []], [self::did('ledger'), self::did('bell')], 'the member hears nothing that may not be true');
    }

    /** ⭐ A second owner landed during the call: the owner field names the member, and it is still not "done". */
    public function testASecondOwnerIsNotTakenForAConfirmation(): void
    {
        World::$outcomeLost = true;
        World::$accounts[]  = 70;
        World::$members[self::GROUP][70] = 'member_manager';
        World::$onWritten = static function (): void {
            World::$members[self::GROUP][70] = 'member_owner';
        };

        self::assertSame('unconfirmed', self::appoint()['data']['reason']);
        self::assertSame('admin_community_owner_unconfirmed', World::$audits[0][0]);
        self::assertSame([], self::did('ledger'));
    }

    /** ⭐ Otherwise the next call would find it complete, and the wait would never start. */
    public function testAnOwnerWhoIsThereAfterAllIsRecordedNow(): void
    {
        World::$outcomeLost = true;

        self::assertSame(self::MEMBER, self::appoint()['owner']['user_id']);
        self::assertSame(['ledger:7:40:receive:nobody'], self::did('ledger'));
        self::assertSame(['bell:7:40'], self::did('bell'));
        self::assertSame('admin_community_owner_appointed', World::$audits[0][0]);
    }

    /** ⭐ Written, but no read could confirm it: the attempt is recorded, and the next call says it is done. */
    public function testAfterAnAnswerThatWasNotCertainTheNextCallSaysItIsDone(): void
    {
        World::$outcomeLost = true;
        World::$fails       = ['ownersOrUnknown#3']; // before the password, under the locks, after the write

        $first = self::appoint();
        self::assertSame(['bcc_unavailable', 'unconfirmed'], [$first['error'], $first['data']['reason']]);
        self::assertStringContainsString('try again', $first['message']);
        self::assertSame(['admin_community_owner_unconfirmed'], array_column(World::$audits, 0));

        World::$log = [];
        self::assertSame([50], array_column((new Service())->withoutOwner(0, 20)['items'], 'id'), 'no longer in the list');
        self::assertSame(['group_id' => 40, 'owner' => self::person(self::MEMBER), 'audit_degraded' => false], self::appoint());
        self::assertSame([], self::did('appoint'), 'nothing is written again');
        self::assertCount(1, World::$audits);
    }

    public function testAMemberTheWriterRefusesIsIneligible(): void
    {
        World::$outcome = 'refused';
        $result = self::appoint();
        self::assertSame(['bcc_forbidden', 'receiver_ineligible'], [$result['error'], $result['data']['reason']]);
        self::assertSame([[], []], [self::did('ledger'), World::$audits]);
        self::assertSame('refused_by_writer', World::$lines[0][1]['true_reason']);
    }

    /** The owner is appointed; what could not be recorded or read is said, or logged. */
    public function testALostRecordDoesNotHideTheAppointment(): void
    {
        World::$fails = ['logChecked', 'record', 'users'];

        self::assertSame(['group_id' => 40, 'owner' => null, 'audit_degraded' => true], self::appoint());

        self::assertSame(['error', 'error'], array_column(World::$lines, 0), 'both losses are in the error log');
        self::assertSame(self::MEMBER, World::$groups[self::GROUP]['owner_id']);
        self::assertSame(['bell:7:40'], self::did('bell'), 'the member is told all the same');
    }
}
