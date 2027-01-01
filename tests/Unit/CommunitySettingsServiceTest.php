<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\CommunitySettingsService as Service;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SettingsWorld as World;

/**
 * Staff edit an ordinary community. Pins who may, which communities exist for them, the rules for a
 * text and for a stricter privacy, what each answer of bcc-core's door becomes, and what is recorded.
 */
#[CoversClass(Service::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommunitySettingsServiceTest extends TestCase
{
    private const GROUP     = 40;
    private const ADMIN     = 1;
    private const MEMBER    = 7;
    private const NOT_FOUND = ['error' => 'bcc_not_found', 'message' => 'Community not found.'];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/community-settings-stubs.php';
        World::$admins = [self::ADMIN];
        self::group();
        $this->newRequest();
    }

    /** What a request keeps in memory starts empty. */
    private function newRequest(): void
    {
        foreach (['groupContextResolver' => new GroupContextResolver(), 'feedRankingService' => new FeedRankingService()] as $name => $service) {
            (new \ReflectionProperty(Plugin::class, $name))->setValue(Plugin::instance(), $service);
        }
    }

    private static function group(?int $privacy = 0, ?GroupType $kind = GroupType::User, string $status = 'publish'): void
    {
        World::$groups[self::GROUP] = ['name' => 'Old name', 'text' => str_repeat('Old text. ', 60), 'status' => $status, 'privacy' => $privacy, 'kind' => $kind];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function edit(array $input, int $actor = self::ADMIN, int $group = self::GROUP): array
    {
        return (new Service())->edit($actor, $group, $input);
    }

    /** @return array<string, array<string, mixed>> the answer of each action */
    private static function all(int $actor = self::ADMIN, int $group = self::GROUP): array
    {
        return [
            'read'  => (new Service())->settings($actor, $group),
            'edit'  => self::edit(['name' => 'New name'], $actor, $group),
            'cover' => (new Service())->removeCover($actor, $group),
        ];
    }

    /** @param array<string, mixed> $result */
    private static function assertRefused(string $code, ?string $reason, array $result, string $what = ''): void
    {
        self::assertSame([$code, $reason], [$result['error'] ?? null, $result['data']['reason'] ?? null], $what);
        self::assertSame([], World::$doors, 'nothing was written');
        self::assertSame([], World::$audits);
        self::assertSame(0, World::$feedResets);
    }

    // ── Who, and which community ─────────────────────────────────────────

    public function testOnlyAnAdministratorWhoIsNotSuspendedGetsIn(): void
    {
        World::$suspended = [self::ADMIN, 2];
        foreach ([0, self::MEMBER, 2, self::ADMIN] as $actor) {
            foreach (self::all($actor) as $what => $result) {
                self::assertRefused('bcc_forbidden', null, $result, "{$what} by {$actor}");
            }
        }
        self::assertSame([], World::$calls, 'not even a read');
    }

    /** "Suspended" would be a false statement, and "go on" a risk: it says try again. */
    public function testAnAccountThatCannotBeCheckedIsAskedToTryAgain(): void
    {
        World::$unreadable = [self::ADMIN, self::MEMBER];
        foreach (self::all() as $what => $result) {
            self::assertRefused('bcc_unavailable', null, $result, $what);
        }
        foreach (self::all(self::MEMBER) as $what => $result) {
            self::assertRefused('bcc_forbidden', null, $result, "{$what} by a member");
        }
        self::assertSame([], World::$calls, 'not even a read');
        self::assertFalse(Service::canEdit(self::ADMIN, new GroupContext(self::GROUP, GroupType::User, PeepSoPrivacy::Open, false, null, null, null)));
    }

    /** @return array<string, array{int|null, GroupType|null, string}> */
    public static function hidden(): array
    {
        return [
            'secret'                 => [2, GroupType::User, 'publish'],
            'a privacy unreadable'   => [null, GroupType::User, 'publish'],
            'a kind unreadable'      => [0, null, 'publish'],
            'a secret Hall'          => [2, GroupType::Hall, 'publish'],
            'unpublished'            => [0, GroupType::User, 'draft'],
            'an unpublished Hall'    => [0, GroupType::Hall, 'draft'],
        ];
    }

    /** One answer, whatever the reason: that of a community that does not exist. */
    #[DataProvider('hidden')]
    public function testACommunityHiddenFromStaffIsNotFound(?int $privacy, ?GroupType $kind, string $status): void
    {
        self::group($privacy, $kind, $status);
        foreach ([self::GROUP, 999, 0, -4] as $id) {
            foreach (self::all(self::ADMIN, $id) as $result) {
                self::assertSame(self::NOT_FOUND, $result);
            }
        }
        self::assertSame([], World::$doors);
        self::assertSame([], World::$audits);
    }

    /** The context may come from a cache. Whether the community is published is read from the table. */
    public function testACommunityThatWentOfflineIsNotFoundWhateverTheCacheSays(): void
    {
        self::assertNotNull(Plugin::instance()->groupContextResolver()->forGroup(self::GROUP));
        World::$groups[self::GROUP]['status'] = 'unpublish';
        foreach (self::all() as $result) {
            self::assertSame(self::NOT_FOUND, $result);
        }
        self::assertSame([], World::$doors);
    }

    public function testOnlyAnOrdinaryCommunityCanBeEdited(): void
    {
        foreach (GroupType::cases() as $kind) {
            if ($kind === GroupType::User) {
                continue;
            }
            self::group(0, $kind);
            $this->newRequest();
            foreach (self::all() as $what => $result) {
                self::assertRefused('bcc_invalid_request', 'kind_not_supported', $result, "{$what}: {$kind->value}");
            }
        }
    }

    public function testAReadThatFailedWritesNothing(): void
    {
        World::$fails = ['findPublishedIdentitiesOrUnknown'];
        foreach (self::all() as $result) {
            self::assertRefused('bcc_unavailable', null, $result);
        }
        World::$fails = ['get_post'];
        self::assertSame('bcc_unavailable', (new Service())->settings(self::ADMIN, self::GROUP)['error'] ?? null);
    }

    public function testCanEditIsTrueExactlyWhereTheToolsWork(): void
    {
        $context = static fn (GroupType $type, PeepSoPrivacy $privacy): GroupContext => new GroupContext(self::GROUP, $type, $privacy, false, null, null, null);
        foreach (GroupType::cases() as $type) {
            foreach (PeepSoPrivacy::cases() as $privacy) {
                self::assertSame($type === GroupType::User && $privacy !== PeepSoPrivacy::Secret, Service::canEdit(self::ADMIN, $context($type, $privacy)));
                self::assertFalse(Service::canEdit(self::MEMBER, $context($type, $privacy)));
                self::assertFalse(Service::canEdit(0, $context($type, $privacy)));
            }
        }
        World::$suspended = [self::ADMIN];
        self::assertFalse(Service::canEdit(self::ADMIN, $context(GroupType::User, PeepSoPrivacy::Open)));
    }

    // ── The form's values ────────────────────────────────────────────────

    public function testTheFormGetsTheWholeText(): void
    {
        World::$meta[self::GROUP]['group_cover_photo'] = ['https://old.test/wp-content/peepso/groups/40/a-cover.jpg'];
        self::assertSame([
            'id'              => 40,
            'slug'            => 'g-40',
            'name'            => 'Old name',
            'description'     => str_repeat('Old text. ', 60),
            'privacy'         => 'open',
            'privacy_options' => [
                ['value' => 'closed', 'allowed' => true, 'reason_code' => null],
                ['value' => 'secret', 'allowed' => true, 'reason_code' => null],
            ],
            'cover_url'       => 'https://example.test/wp-content/peepso/groups/40/a-cover.jpg',
            'links'           => ['self' => '/communities/g-40'],
        ], (new Service())->settings(self::ADMIN, self::GROUP));
    }

    /** @return array<string, array{int, string, int, list<string>, array<string, string|null>}> */
    public static function options(): array
    {
        return [
            'open'                            => [0, '', 0, [], ['closed' => null, 'secret' => null]],
            'closed'                          => [1, '', 0, [], ['secret' => null]],
            'open, with old requests'         => [0, '', 2, [], ['closed' => null, 'secret' => 'open_requests']],
            'closed, with requests'           => [1, '', 1, [], ['secret' => 'open_requests']],
            'a trust minimum'                 => [0, '50', 0, [], ['closed' => 'trust_minimum', 'secret' => 'trust_minimum']],
            'an unusable trust minimum'       => [0, 'fifty', 0, [], ['closed' => 'unavailable', 'secret' => 'unavailable']],
            'an unreadable trust minimum'     => [0, '', 0, ['_bcc_trust_gate_min'], ['closed' => 'unavailable', 'secret' => 'unavailable']],
            'requests that cannot be counted' => [1, '', 0, ['countPendingMembers'], ['secret' => 'unavailable']],
        ];
    }

    /**
     * The form offers exactly what the edit accepts, with the same reason.
     *
     * @param list<string>               $fails
     * @param array<string, string|null> $options privacy => why not
     */
    #[DataProvider('options')]
    public function testOnlyAStricterPrivacyIsOffered(int $privacy, string $minimum, int $requests, array $fails, array $options): void
    {
        self::group($privacy);
        World::$meta[self::GROUP]['_bcc_trust_gate_min'] = [$minimum];
        World::$requests[self::GROUP]                    = $requests;
        World::$fails                                    = $fails;

        $offered = (new Service())->settings(self::ADMIN, self::GROUP)['privacy_options'] ?? [];
        self::assertSame($options, array_column($offered, 'reason_code', 'value'));
        foreach ($offered as $option) {
            self::assertSame($option['reason_code'] === null, $option['allowed']);
        }

        foreach ($options as $value => $why) {
            World::$groups[self::GROUP]['privacy'] = $privacy;
            World::$doors                          = [];
            $this->newRequest();
            $result = self::edit(['privacy' => $value, 'name' => 'New name']);
            if ($why === null) {
                self::assertContains('privacy', $result['changed'] ?? []);
                continue;
            }
            self::assertSame($why === 'unavailable' ? ['bcc_unavailable', null] : ['bcc_conflict', $why], [$result['error'] ?? null, $result['data']['reason'] ?? null]);
            self::assertSame([], World::$doors, 'and the name is not stored either');
        }
    }

    // ── The edit ─────────────────────────────────────────────────────────

    public function testAnEditAnswersWithTheNewValuesAndIsRecorded(): void
    {
        $result = self::edit(['name' => '  New <b>name</b> ', 'description' => " Tom & Jerry <em>x</em><script> \n", 'privacy' => 'closed']);

        self::assertSame([['edit', self::GROUP, ['name' => 'New name', 'description' => 'Tom &amp; Jerry <em>x</em>', 'privacy' => 1]]], World::$doors);
        self::assertSame(['name', 'description', 'privacy'], $result['changed']);
        self::assertSame(['New name', 'Tom &amp; Jerry <em>x</em>', 'closed', ['secret']], [
            $result['settings']['name'], $result['settings']['description'], $result['settings']['privacy'], array_column($result['settings']['privacy_options'], 'value'),
        ]);
        self::assertSame([40, false, 0, false], [$result['group_id'], $result['now_hidden'], $result['open_requests_left'], $result['audit_degraded']]);
        self::assertSame(1, World::$feedResets);
        self::assertSame([[
            'admin_community_edited', self::GROUP,
            ['group_id' => 40, 'changed' => ['name', 'description', 'privacy'], 'privacy_from' => 'open', 'privacy_to' => 'closed'],
            'group', self::ADMIN,
        ]], World::$audits, 'and no text');
    }

    public function testOnlyWhatIsSentIsChanged(): void
    {
        self::assertSame(['description'], self::edit(['name' => null, 'description' => '', 'privacy' => null])['changed']);
        self::assertSame([['edit', self::GROUP, ['description' => '']]], World::$doors);
        self::assertSame(['group_id' => 40, 'changed' => ['description']], World::$audits[0][2]);
    }

    public function testNothingNewIsASuccessWithoutARecord(): void
    {
        $result = self::edit(['name' => 'Old name', 'privacy' => 'open']);
        self::assertSame([], $result['changed']);
        self::assertSame('Old name', $result['settings']['name']);
        self::assertFalse($result['audit_degraded']);
        self::assertSame([[], 0], [World::$audits, World::$feedResets]);
    }

    public function testAfterSecretTheCommunityIsOutOfReach(): void
    {
        // Somebody asks to join between the check and the write.
        self::group(1);
        World::$waited = static fn () => World::$requests[self::GROUP] = 2;

        $result = self::edit(['privacy' => 'secret']);
        self::assertSame(
            ['group_id' => 40, 'changed' => ['privacy'], 'settings' => null, 'now_hidden' => true, 'open_requests_left' => 2, 'audit_degraded' => false],
            $result
        );
        self::assertSame(['closed', 'secret'], [World::$audits[0][2]['privacy_from'], World::$audits[0][2]['privacy_to']]);

        $this->newRequest();
        self::assertSame(self::NOT_FOUND, self::edit(['privacy' => 'closed']), 'there is no way back');
    }

    /** Two staff at once: the answer shows the community as it is now, not as it was before the lock. */
    public function testTheAnswerKnowsWhatAColleagueDidMeanwhile(): void
    {
        World::$waited = static fn () => World::$groups[self::GROUP]['privacy'] = 1;
        $result         = self::edit(['name' => 'New name']);
        self::assertSame(['closed', ['secret']], [$result['settings']['privacy'], array_column($result['settings']['privacy_options'], 'value')]);
        self::assertSame([['name'], false, 0], [$result['changed'], $result['now_hidden'], $result['open_requests_left']]);
    }

    /** A colleague makes it secret while the edit waits. To staff it is a missing one, and nothing is written. */
    public function testACommunityThatBecomesSecretMeanwhileIsNotChanged(): void
    {
        World::$meta[self::GROUP]['group_cover_photo'] = ['https://example.test/wp-content/a-cover.jpg'];
        World::$waited = static fn () => World::$groups[self::GROUP]['privacy'] = 2;
        foreach ([['name' => 'New name'], ['name' => 'Old name'], ['privacy' => 'closed'], ['privacy' => 'secret']] as $input) {
            self::group();
            $this->newRequest();
            self::assertSame(self::NOT_FOUND, self::edit($input));
        }
        self::group();
        $this->newRequest();
        self::assertSame(self::NOT_FOUND, (new Service())->removeCover(self::ADMIN, self::GROUP));

        self::assertCount(5, World::$doors, 'each was refused by the door');
        self::assertSame(['Old name', true], [World::$groups[self::GROUP]['name'], isset(World::$meta[self::GROUP]['group_cover_photo'])]);
        self::assertSame([[], 0], [World::$audits, World::$feedResets]);
    }

    /** It becomes secret right after the write. The change stands, the texts are not shown. */
    public function testACommunityThatBecomesSecretAfterwardsIsNotShown(): void
    {
        World::$requests[self::GROUP] = 3;
        World::$after                 = static fn () => World::$groups[self::GROUP]['privacy'] = 2;
        self::assertSame(
            ['group_id' => 40, 'changed' => ['name'], 'settings' => null, 'now_hidden' => true, 'open_requests_left' => null, 'audit_degraded' => false],
            self::edit(['name' => 'New name'])
        );
    }

    /** The record names the privacy that the edit found, not the one from before it waited. */
    public function testTheRecordHasTheTrueOldPrivacy(): void
    {
        World::$waited = static fn () => World::$groups[self::GROUP]['privacy'] = 1;
        self::edit(['privacy' => 'secret']);
        self::assertSame(['group_id' => 40, 'changed' => ['privacy'], 'privacy_from' => 'closed', 'privacy_to' => 'secret'], World::$audits[0][2]);
    }

    public function testAPrivacyThatCannotBeReadAfterwardsHidesTheText(): void
    {
        World::$fails = ['privacyForGroup'];
        $result       = self::edit(['name' => 'New name', 'privacy' => 'closed']);
        self::assertSame([['name', 'privacy'], null, true, null], [$result['changed'], $result['settings'], $result['now_hidden'], $result['open_requests_left']]);
    }

    /** B's form is older than A's edit. Sending only the description must not bring the old name back. */
    public function testAFieldThatIsNotSentKeepsAColleaguesEdit(): void
    {
        World::$admins = [self::ADMIN, 2];
        self::assertSame('Old name', (new Service())->settings(2, self::GROUP)['name'] ?? null);
        self::edit(['name' => 'Clean name']);
        self::edit(['description' => 'New text'], 2);

        self::assertSame(['Clean name', 'New text'], [World::$groups[self::GROUP]['name'], World::$groups[self::GROUP]['text']]);
        self::assertSame(['description' => 'New text'], World::$doors[1][2], 'the door is not even given the name');
    }

    public function testRequestsThatCannotBeCountedAfterwardsAreUnknown(): void
    {
        World::$fails = ['countPendingMembers#2'];
        self::assertNull(self::edit(['privacy' => 'secret'])['open_requests_left']);
    }

    public function testMoreOpenIsRefused(): void
    {
        self::group(1);
        self::assertRefused('bcc_conflict', 'privacy_cannot_open', self::edit(['name' => 'New name', 'privacy' => 'open']));
    }

    /** @return array<string, array{array<string, mixed>, string|null, string|null}> field and rule */
    public static function badInput(): array
    {
        return [
            'nothing'                       => [[], null, null],
            'only what is not a field'      => [['slug' => 'x'], null, null],
            'a short name'                  => [['name' => 'ab'], 'name', 'min_length'],
            'a name of tags and spaces'     => [['name' => ' <b>a</b>   '], 'name', 'min_length'],
            'a long name'                   => [['name' => str_repeat('é', 101)], 'name', 'max_length'],
            'a long text'                   => [['description' => str_repeat('é', 2001)], 'description', 'max_length'],
            'a text too long once cleaned'  => [['description' => str_repeat('&', 401)], 'description', 'max_length'],
            'a name that is a list'         => [['name' => ['New name']], 'name', 'format'],
            'a text that is a number'       => [['description' => 7], 'description', 'format'],
            'a privacy with a trust minimum' => [['privacy' => 'trust'], 'privacy', 'enum'],
            'a privacy by number'           => [['privacy' => 1], 'privacy', 'enum'],
            'a good name and a bad text'    => [['name' => 'New name', 'description' => str_repeat('a', 2001)], 'description', 'max_length'],
        ];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('badInput')]
    public function testAValueThatCannotBeUsedIsNamed(array $input, ?string $field, ?string $rule): void
    {
        $result = self::edit($input);
        self::assertRefused('bcc_invalid_request', $field === null ? 'nothing_sent' : 'invalid_value', $result);
        self::assertSame([$field, $rule], [$result['data']['field'] ?? null, $result['data']['rule'] ?? null]);
    }

    public function testTheLimitsThemselvesAreFine(): void
    {
        self::assertSame(['name'], self::edit(['name' => 'abc'])['changed'] ?? null);
        self::assertSame(['name', 'description'], self::edit(['name' => str_repeat('é', 100), 'description' => str_repeat('é', 2000)])['changed'] ?? null);
    }

    // ── What the door answers ────────────────────────────────────────────

    /** @return array<string, array{string, string, string|null}> the door's reason => code and reason */
    public static function refusals(): array
    {
        return [
            'gone'            => ['no_such_group', 'bcc_not_found', null],
            'a kind by now'   => ['not_ordinary', 'bcc_invalid_request', 'kind_not_supported'],
            'secret by now'   => ['is_secret', 'bcc_not_found', null],
            'stricter by now' => ['privacy_cannot_open', 'bcc_conflict', 'privacy_cannot_open'],
            'an empty name'   => ['bad_value', 'bcc_invalid_request', 'invalid_value'],
        ];
    }

    #[DataProvider('refusals')]
    public function testARefusalOfTheDoorIsNeverASuccess(string $reason, string $code, ?string $public): void
    {
        World::$answer = ['outcome' => 'refused', 'reason' => $reason];
        $result        = self::edit(['name' => 'New name']);
        self::assertSame([$code, $public], [$result['error'] ?? null, $result['data']['reason'] ?? null]);
        self::assertSame([[], 0], [World::$audits, World::$feedResets], 'nothing was written');
    }

    public function testAnEditThatCannotBeConfirmedSaysWhatIsStored(): void
    {
        World::$answer = ['outcome' => 'unconfirmed', 'changed' => ['privacy'], 'privacy_from' => 0];
        $result        = self::edit(['name' => 'New name', 'privacy' => 'closed']);

        self::assertSame(['bcc_unavailable', ['reason' => 'unconfirmed', 'changed' => ['privacy']]], [$result['error'] ?? null, $result['data'] ?? null]);
        self::assertSame(1, World::$feedResets, 'the shared feed must not keep what a stricter privacy hides');
        self::assertSame([[
            'admin_community_edit_unconfirmed', self::GROUP,
            ['group_id' => 40, 'changed' => ['privacy'], 'privacy_from' => 'open', 'privacy_to' => 'closed', 'requested' => ['name', 'privacy']],
            'group', self::ADMIN,
        ]], World::$audits);
    }

    /** Busy, or a read that failed before the write. There is nothing to record and nothing to reload. */
    public function testWhenNothingWasWrittenTheAnswerSaysSo(): void
    {
        World::$answer = ['outcome' => 'unavailable'];
        foreach ([self::edit(['name' => 'New name', 'privacy' => 'closed']), (new Service())->removeCover(self::ADMIN, self::GROUP)] as $result) {
            self::assertSame(['error' => 'bcc_unavailable', 'message' => "This community couldn't be changed just now. Nothing was saved; try again."], $result);
        }
        self::assertCount(2, World::$doors);
        self::assertSame([[], 0], [World::$audits, World::$feedResets]);
    }

    /** bcc-core's two doors don't answer "conflict" today. If they ever do, it is not a success. */
    public function testAnAnswerThatIsNotExpectedIsNotASuccess(): void
    {
        World::$answer = ['outcome' => 'conflict'];
        foreach ([self::edit(['name' => 'New name']), (new Service())->removeCover(self::ADMIN, self::GROUP)] as $result) {
            self::assertSame(['bcc_unavailable', 'unconfirmed'], [$result['error'] ?? null, $result['data']['reason'] ?? null]);
        }
    }

    public function testAMissingRecordIsSaid(): void
    {
        World::$fails = ['logChecked'];
        $result       = self::edit(['name' => 'Secret plans']);
        self::assertSame([['name'], true], [$result['changed'], $result['audit_degraded']]);
        self::assertCount(1, World::$errors);
        self::assertStringNotContainsString('Secret plans', World::$errors[0]);
    }

    // ── The cover ────────────────────────────────────────────────────────

    public function testTheCoverIsTakenDownOnceAndRecorded(): void
    {
        World::$meta[self::GROUP]['group_cover_photo'] = ['https://example.test/wp-content/a-cover.jpg'];
        self::assertSame(['group_id' => 40, 'removed' => true, 'audit_degraded' => false], (new Service())->removeCover(self::ADMIN, self::GROUP));
        self::assertSame(['group_id' => 40, 'removed' => false, 'audit_degraded' => false], (new Service())->removeCover(self::ADMIN, self::GROUP));
        self::assertSame([['admin_community_cover_removed', self::GROUP, ['group_id' => 40], 'group', self::ADMIN]], World::$audits);
        self::assertNull((new Service())->settings(self::ADMIN, self::GROUP)['cover_url'] ?? null);
    }

    public function testACoverThatMayStillBeThereIsNotASuccess(): void
    {
        World::$answer = ['outcome' => 'unconfirmed'];
        self::assertSame('unconfirmed', (new Service())->removeCover(self::ADMIN, self::GROUP)['data']['reason'] ?? null);
        self::assertSame('admin_community_cover_unconfirmed', World::$audits[0][0]);

        World::$answer = ['outcome' => 'refused', 'reason' => 'no_such_group'];
        self::assertSame(self::NOT_FOUND, (new Service())->removeCover(self::ADMIN, self::GROUP));
        self::assertCount(1, World::$audits);
    }

    public function testAMissingRecordOfACoverIsSaid(): void
    {
        World::$meta[self::GROUP]['group_cover_photo'] = ['https://example.test/wp-content/a-cover.jpg'];
        World::$fails                                  = ['logChecked'];
        self::assertTrue((new Service())->removeCover(self::ADMIN, self::GROUP)['audit_degraded'] ?? null);
    }

    public function testEveryAuditNameFitsItsColumn(): void
    {
        foreach ([Service::AUDIT_EDITED, Service::AUDIT_EDIT_UNCONFIRMED, Service::AUDIT_COVER_REMOVED, Service::AUDIT_COVER_UNCONFIRMED] as $name) {
            self::assertLessThanOrEqual(50, strlen($name));
        }
    }
}
