<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\GroupsService;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * `permissions.can_interact` on a community's post, and the one membership
 * read it shares with the gates that hide a community's comment counts and
 * reactions from people outside.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedItemCanInteractTest extends TestCase
{
    private const VIEWER = 9;
    private const HINT   = 'Join to comment and react.';

    private const OPEN    = 100;
    private const SECOND  = 101;
    private const SECRET  = 200;
    private const UNPUBLISHED = 300;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/feed-may-interact-stubs.php';
        $GLOBALS['__bcc_ci'] = [
            'groups'   => [11 => self::OPEN, 12 => self::OPEN, 13 => self::SECOND, 21 => self::SECRET, 31 => self::UNPUBLISHED],
            'statuses' => [],
            'fails'    => false,
            'reads'    => [],
        ];
    }

    private static function resolver(): GroupContextResolver
    {
        $resolver = new GroupContextResolver();
        (new ReflectionClass($resolver))->getProperty('cache')->setValue($resolver, [
            self::OPEN        => new GroupContext(self::OPEN, GroupType::Hall, PeepSoPrivacy::Open, false, null, null, null),
            self::SECOND      => new GroupContext(self::SECOND, GroupType::User, PeepSoPrivacy::Closed, false, null, null, null),
            self::SECRET      => new GroupContext(self::SECRET, GroupType::User, PeepSoPrivacy::Secret, false, null, null, null),
            self::UNPUBLISHED => null,
        ]);

        return $resolver;
    }

    /**
     * The group stage and the two gates, in the pipeline's order.
     *
     * @param list<int> $postIds
     * @return array<int, array<string, mixed>> post id => item
     */
    private static function hydrate(array $postIds, int $viewerId): array
    {
        $class    = new ReflectionClass(FeedHydrationPipeline::class);
        $pipeline = $class->newInstanceWithoutConstructor();
        $class->getProperty('groupContextResolver')->setValue($pipeline, self::resolver());
        $class->getProperty('commentRepo')->setValue($pipeline, new CommentRepository());

        $items = array_map(static fn (int $id): array => [
            'external_id'  => $id,
            'post_kind'    => 'status',
            'permissions'  => ['can_report' => ['allowed' => true, 'unlock_hint' => null]],
            'reactions'    => ['counts' => ['fire' => 3], 'heat_stage' => 4, 'stoke_count' => 5],
            'social_proof' => ['headline' => 'Ana reacted', 'recent_reactors' => [['handle' => 'ana']]],
        ], $postIds);

        foreach (['hydrateGroupContexts', 'gateReactionSignals', 'hydrateCommentCounts'] as $stage) {
            $items = $class->getMethod($stage)->invoke($pipeline, $items, $viewerId);
        }

        return array_combine($postIds, $items);
    }

    /** @param array<string, mixed> $item */
    private static function engagementHidden(array $item): bool
    {
        $hidden = $item['comment_count'] === 0;
        // All of it or none of it: a half-hidden post is a leak.
        self::assertSame($hidden, $item['reactions']['stoke_count'] === 0);
        self::assertSame($hidden, $item['reactions']['counts'] === ['fire' => 0]);
        self::assertSame($hidden, $item['social_proof']['headline'] === null);

        return $hidden;
    }

    /** @return array<string, array{0: string|null, 1: bool, 2: string|null}> status, allowed, hint */
    public static function statuses(): array
    {
        return [
            'outsider, or someone who left' => [null, false, self::HINT],
            'invited'                       => ['pending_user', false, self::HINT],
            'left and takes no invitations' => ['block_invites', false, self::HINT],
            'asked to join, waiting'        => ['pending_admin', false, null],
            'banned'                        => ['banned', false, null],
            'a status we do not know'       => ['member_new_kind', false, null],
            'member'                        => ['member', true, null],
            'owner'                         => ['member_owner', true, null],
            'manager'                       => ['member_manager', true, null],
            'moderator'                     => ['member_moderator', true, null],
            // Known limit: the comment route refuses a read-only member.
            'read-only member'              => ['member_readonly', true, null],
        ];
    }

    #[DataProvider('statuses')]
    public function testTheEntryFollowsTheReadersStatus(?string $status, bool $allowed, ?string $hint): void
    {
        $GLOBALS['__bcc_ci']['statuses'] = $status === null ? [] : [self::OPEN => $status];

        $permissions = self::hydrate([11], self::VIEWER)[11]['permissions'];

        self::assertSame(['allowed' => $allowed, 'unlock_hint' => $hint], $permissions['can_interact']);
        self::assertTrue($permissions['can_report']['allowed'], 'the other entries stay');
    }

    /** The reaction routes ask GroupsService::resolveGroupAccess(). */
    #[DataProvider('statuses')]
    public function testTheEntryAgreesWithTheReactionRoutes(?string $status, bool $allowed): void
    {
        $row = $status === null ? [] : [self::OPEN => $status, self::SECRET => $status, self::UNPUBLISHED => $status];
        $GLOBALS['__bcc_ci']['statuses'] = $row;

        $class  = new ReflectionClass(GroupsService::class);
        $groups = $class->newInstanceWithoutConstructor();
        $class->getProperty('groupContextResolver')->setValue($groups, self::resolver());

        $items = self::hydrate([11, 21, 31], self::VIEWER);
        foreach ([11 => self::OPEN, 21 => self::SECRET, 31 => self::UNPUBLISHED] as $postId => $groupId) {
            $access = $groups->resolveGroupAccess(self::VIEWER, $groupId);
            self::assertSame(
                $access !== null && $access['isMember'],
                $items[$postId]['permissions']['can_interact']['allowed'],
                "group {$groupId}"
            );
        }
        self::assertSame($allowed, $items[11]['permissions']['can_interact']['allowed']);
    }

    /** Who sees a community's figures, and a secret community's name. */
    #[DataProvider('statuses')]
    public function testOnlyMembersSeeTheFiguresAndASecretName(?string $status, bool $allowed): void
    {
        $GLOBALS['__bcc_ci']['statuses'] = $status === null ? [] : [
            self::OPEN => $status, self::SECRET => $status, self::UNPUBLISHED => $status,
        ];

        $items = self::hydrate([11, 21, 31], self::VIEWER);

        foreach ($items as $postId => $item) {
            self::assertSame(!$allowed, self::engagementHidden($item), "post {$postId}");
        }
        self::assertSame('Group 100', $items[11]['group']['name']);
        self::assertSame($allowed, isset($items[21]['group']['name']), 'secret name');
        self::assertArrayNotHasKey('group', $items[31]);
    }

    public function testAFailedReadHidesTheFiguresAndSendsNoEntry(): void
    {
        $GLOBALS['__bcc_ci']['statuses'] = [self::OPEN => 'member', self::SECRET => 'member'];
        $GLOBALS['__bcc_ci']['fails']    = true;

        $items = self::hydrate([11, 21], self::VIEWER);

        foreach ($items as $item) {
            self::assertTrue(self::engagementHidden($item));
            self::assertArrayNotHasKey('can_interact', $item['permissions'], '"no" would tell a member to join');
        }
        self::assertArrayNotHasKey('name', $items[21]['group']);
    }

    /** Signed out is also how the shared hot page is built. */
    public function testASignedOutReaderGetsNoEntryAndCostsNoRead(): void
    {
        $GLOBALS['__bcc_ci']['statuses'] = [self::OPEN => 'member', self::SECRET => 'member'];

        $items = self::hydrate([11, 21, 31], 0);

        foreach ($items as $item) {
            self::assertTrue(self::engagementHidden($item));
            self::assertArrayNotHasKey('can_interact', $item['permissions']);
        }
        self::assertArrayNotHasKey('name', $items[21]['group']);
        self::assertSame([], $GLOBALS['__bcc_ci']['reads']);
    }

    public function testAPageWhoseOnlyCommunityIsUnpublishedStillSaysNo(): void
    {
        $GLOBALS['__bcc_ci']['statuses'] = [self::UNPUBLISHED => 'member'];

        self::assertSame(
            ['allowed' => false, 'unlock_hint' => null],
            self::hydrate([31], self::VIEWER)[31]['permissions']['can_interact']
        );
    }

    public function testASecretCommunityNeverInvitesToJoin(): void
    {
        self::assertSame(
            ['allowed' => false, 'unlock_hint' => null],
            self::hydrate([21], self::VIEWER)[21]['permissions']['can_interact']
        );
    }

    public function testAnOrdinaryPostHasNoEntry(): void
    {
        $item = self::hydrate([99, 11], self::VIEWER)[99];

        self::assertArrayNotHasKey('can_interact', $item['permissions']);
        self::assertFalse(self::engagementHidden($item));
    }

    public function testThePageAsksForTheMembershipsOnce(): void
    {
        $GLOBALS['__bcc_ci']['statuses'] = [self::OPEN => 'member'];

        self::hydrate([11, 12, 13, 21, 31], self::VIEWER);

        self::assertSame(['batch:100,101,200,300'], $GLOBALS['__bcc_ci']['reads']);
    }
}
