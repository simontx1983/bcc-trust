<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardReviewsService;
use BCC\Trust\Core\Services\GroupJoinRequestService;
use BCC\Trust\Core\Services\GroupMembersService;
use BCC\Trust\Core\Services\UserViewService;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

use function BCC\Trust\Core\bcc_cpl_summary;

/**
 * A member who stands in a list although the viewer may not open their
 * profile is shown with the basics only: who they are and their standing.
 * Every other field is empty, under the same keys. The three lists that can
 * hold such a member: a Reviews tab's authors, a community's member list, and
 * its join requests and open invitations.
 *
 * The real services, basicSummary() and ProfileAccess::filterVisible() run;
 * whom PeepSo's privacy SQL admits is modelled from each person's level and
 * one block (see viewAs()).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(CardReviewsService::class)]
#[CoversClass(GroupMembersService::class)]
#[CoversClass(GroupJoinRequestService::class)]
#[CoversClass(UserViewService::class)]
final class ClosedProfilesInListsTest extends TestCase
{
    private const OPEN    = 21; // anyone may open this profile
    private const MEMBERS = 22; // "Members only"
    private const ONLY_ME = 23; // "Only me"
    private const BLOCKER = 24; // an open profile, with a block between them and VIEWER
    private const PEOPLE  = [self::OPEN, self::MEMBERS, self::ONLY_ME, self::BLOCKER];

    private const VIEWER = 31;
    private const OWNER  = 32; // owns the community; may not open ONLY_ME
    private const ADMIN  = 33;

    private const GROUP = 4300;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/filter-visible-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/closed-profile-lists-stubs.php';
        $GLOBALS['__bcc_cpl'] = [
            'people'  => self::PEOPLE,
            'gone'    => [],
            'privacy' => PeepSoPrivacy::Closed,
            'admins'  => [self::ADMIN],
            'owner'   => self::OWNER,
        ];
        $this->viewAs(self::VIEWER);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_cpl'], $GLOBALS['__bcc_fv'], $GLOBALS['__bcc_fv_viewer']);
    }

    /** @return iterable<string, array{int, list<int>}> viewer => whose profile they may open */
    public static function viewers(): iterable
    {
        yield 'signed out'             => [0, [self::OPEN, self::BLOCKER]];
        yield 'a member with a block'  => [self::VIEWER, [self::OPEN, self::MEMBERS]];
        yield 'another member'         => [self::OWNER, [self::OPEN, self::MEMBERS, self::BLOCKER]];
        yield 'the "Only me" member'   => [self::ONLY_ME, [self::OPEN, self::MEMBERS, self::ONLY_ME, self::BLOCKER]];
        yield 'an administrator'       => [self::ADMIN, self::PEOPLE];
    }

    /** @return iterable<string, array{int, list<int>}> a closed community's list is never sent signed out */
    public static function signedInViewers(): iterable
    {
        foreach (self::viewers() as $name => $case) {
            if ($case[0] > 0) {
                yield $name => $case;
            }
        }
    }

    // ── the basics ───────────────────────────────────────────────────────

    public function testTheBasicsKeepWhoAndStandingAndEmptyTheRest(): void
    {
        $full  = bcc_cpl_summary(self::OPEN);
        $basic = UserViewService::basicSummary($full);

        self::assertSame(array_keys($full), array_keys($basic), 'the same keys in the same order');
        self::assertSame([
            'id'                    => self::OPEN,
            'handle'                => 'member21',
            'display_name'          => 'Member 21',
            'avatar_url'            => 'https://example.test/a/21.png',
            'cover_photo_url'       => null,
            'joined_at'             => '',
            'reputation_tier'       => 'trusted',
            'reputation_tier_label' => 'Trusted',
            'member_state'          => 'ranked',
            'rank_label'            => 'Journeyman',
            'current_rank_label'    => 'Journeyman',
            'is_in_good_standing'   => true,
            'flags'                 => [],
            'trust_score'           => 71,
            'followers_count'       => 0,
            'following_count'       => 0,
            'primary_hall'          => null,
            'owned_pages_count'     => 0,
            'owned_pages_by_type'   => ['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0],
            'verifications'         => ['x_verified' => false, 'x_username' => null, 'github_verified' => false, 'github_username' => null, 'wallets_verified' => 0],
            'engagement'            => ['endorsements_received' => 0, 'solids_received' => 0, 'reviews_written' => 0, 'disputes_signed' => 0],
        ], $basic);
    }

    // ── reviews ──────────────────────────────────────────────────────────

    /** @param list<int> $mayOpen */
    #[DataProvider('viewers')]
    public function testAReviewsAuthorFollowsTheirProfile(int $viewer, array $mayOpen): void
    {
        $this->viewAs($viewer);

        $list = $this->reviews($viewer);

        self::assertSame(count(self::PEOPLE), $list['pagination']['total']);
        self::assertSame(self::PEOPLE, array_map(static fn (array $i): int => $i['author']['id'], $list['items']), 'every review stays');
        foreach ($list['items'] as $item) {
            self::assertSame('Review by ' . $item['author']['id'], $item['text']);
            self::assertSame(self::expected($item['author']['id'], $mayOpen), $item['author']);
        }
        self::assertOneVisibilityRead($viewer);
    }

    public function testAnAuthorWhoNoLongerExistsIsSkippedAsBefore(): void
    {
        $GLOBALS['__bcc_cpl']['gone'] = [self::ONLY_ME];

        $items = $this->reviews(self::VIEWER)['items'];

        self::assertSame([self::OPEN, self::MEMBERS, self::BLOCKER], array_map(static fn (array $i): int => $i['author']['id'], $items));
    }

    /** A check that admits nobody leaves the basics, never the full summary. */
    public function testAVisibilityReadWithNoAnswerOpensNoAuthor(): void
    {
        $GLOBALS['__bcc_fv']['visible'] = [];

        foreach ($this->reviews(self::VIEWER)['items'] as $item) {
            self::assertSame(self::expected($item['author']['id'], []), $item['author']);
        }
    }

    // ── a community's member list ────────────────────────────────────────

    /** @param list<int> $mayOpen */
    #[DataProvider('signedInViewers')]
    public function testAClosedCommunitysMemberFollowsTheirProfile(int $viewer, array $mayOpen): void
    {
        $this->viewAs($viewer);

        $list = (new GroupMembersService())->listMembers($viewer, self::GROUP, 0, 24);

        self::assertIsArray($list);
        self::assertSame(self::PEOPLE, array_column($list['items'], 'id'), 'every member stays in the list');
        foreach ($list['items'] as $item) {
            $id     = $item['id'];
            $roster = ['role' => 'member', 'role_label' => 'MEMBER'];
            if ($viewer === self::ADMIN) {
                $roster['joined_at'] = '2026-02-03T04:05:06Z'; // the community join, administrators only, as before
            }
            $card = in_array($id, $mayOpen, true) ? ['id' => $id, 'card_kind' => 'member'] : null;
            self::assertSame(array_merge(self::expected($id, $mayOpen), $roster, ['card' => $card]), $item);
        }
        self::assertOneVisibilityRead($viewer);
    }

    /** The owner of an OPEN community sees every member, so the rule is asked for them too. */
    public function testAnOpenCommunitysOwnerSeesEveryoneWithTheBasicsWhereTheProfileIsClosed(): void
    {
        $GLOBALS['__bcc_cpl']['privacy'] = PeepSoPrivacy::Open;
        $this->viewAs(self::OWNER);

        $list = (new GroupMembersService())->listMembers(self::OWNER, self::GROUP, 0, 24);

        self::assertIsArray($list);
        $byId = array_column($list['items'], null, 'id');
        self::assertSame(self::PEOPLE, array_keys($byId));
        self::assertSame('member23', $byId[self::ONLY_ME]['handle']);
        self::assertSame(0, $byId[self::ONLY_ME]['followers_count']);
        self::assertSame(12, $byId[self::OPEN]['followers_count']);
    }

    // ── join requests and open invitations ───────────────────────────────

    /** @return iterable<string, array{string, string, int, list<int>}> */
    public static function pendingLists(): iterable
    {
        foreach (['requests' => ['pending_admin', 'requested_at'], 'invitations' => ['pending_user', 'invited_at']] as $name => [$status, $dateKey]) {
            yield "{$name}, the owner"         => [$status, $dateKey, self::OWNER, [self::OPEN, self::MEMBERS, self::BLOCKER]];
            yield "{$name}, an administrator" => [$status, $dateKey, self::ADMIN, self::PEOPLE];
        }
    }

    /**
     * Everyone waiting stays listed, with name, handle, picture and date: the
     * owner must know whom they let in.
     *
     * @param list<int> $mayOpen
     */
    #[DataProvider('pendingLists')]
    public function testEveryoneWaitingIsListedAndFollowsTheirProfile(string $status, string $dateKey, int $actor, array $mayOpen): void
    {
        $this->viewAs($actor);

        $result = (new GroupJoinRequestService())->listPending($actor, self::GROUP, $status, 0, 24);

        $data = $result['data'] ?? $result;
        self::assertSame(self::PEOPLE, array_column($data['items'], 'id'), (string) json_encode($result));
        self::assertSame(count(self::PEOPLE), $data['pagination']['total']);
        foreach ($data['items'] as $item) {
            $id = $item['id'];
            self::assertSame(['member' . $id, 'Member ' . $id, 'https://example.test/a/' . $id . '.png'], [$item['handle'], $item['display_name'], $item['avatar_url']]);
            self::assertStringStartsWith('2023-11-14T22:13:20', $item[$dateKey]);
            unset($item[$dateKey]);
            self::assertSame(self::expected($id, $mayOpen), $item);
        }
        self::assertOneVisibilityRead($actor);
    }

    // ── a visibility changed between two reads ───────────────────────────

    /** @return iterable<string, array{string, list<int>}> */
    public static function listsReadTwice(): iterable
    {
        foreach (['reviews', 'members', 'requests', 'invitations'] as $list) {
            yield "{$list}, one person"      => [$list, [self::OPEN]];
            yield "{$list}, several people" => [$list, [self::MEMBERS, self::OPEN]];
        }
    }

    /**
     * The same person reads the same list again after a member closed or
     * opened their profile, with no other change in between.
     *
     * @param list<int> $people
     */
    #[DataProvider('listsReadTwice')]
    public function testAMemberWhoChangesTheirVisibilityIsShownSoAtTheNextRead(string $list, array $people): void
    {
        $GLOBALS['__bcc_cpl']['people'] = $people;
        $this->viewAs(self::OWNER);
        $full  = bcc_cpl_summary(self::OPEN);
        $basic = UserViewService::basicSummary($full);
        self::assertNotSame($full, $basic);

        self::assertSame($full, $this->memberIn($list, self::OPEN, $full), 'open');

        unset($GLOBALS['__bcc_fv']['visible'][self::OPEN]);
        self::assertSame($basic, $this->memberIn($list, self::OPEN, $full), 'closed: the basics at the next read');

        $GLOBALS['__bcc_fv']['visible'][self::OPEN] = true;
        self::assertSame($full, $this->memberIn($list, self::OPEN, $full), 'open again');
    }

    /** An open community's list leaves the member out instead, and takes them back. */
    public function testAnOpenCommunitysListFollowsAChangedVisibilityAtTheNextRead(): void
    {
        $GLOBALS['__bcc_cpl']['privacy'] = PeepSoPrivacy::Open;
        $GLOBALS['__bcc_cpl']['people']  = [self::OPEN, self::MEMBERS];
        $this->viewAs(self::VIEWER);
        $ids = static fn (): array => array_column((new GroupMembersService())->listMembers(self::VIEWER, self::GROUP, 0, 24)['items'] ?? [], 'id');

        self::assertSame([self::OPEN, self::MEMBERS], $ids());

        unset($GLOBALS['__bcc_fv']['visible'][self::OPEN]);
        self::assertSame([self::MEMBERS], $ids());

        $GLOBALS['__bcc_fv']['visible'][self::OPEN] = true;
        self::assertSame([self::OPEN, self::MEMBERS], $ids());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * One person's summary fields as the owner reads them in $list.
     *
     * @param array<string, mixed> $fields the summary's keys
     * @return array<string, mixed>
     */
    private function memberIn(string $list, int $id, array $fields): array
    {
        if ($list === 'reviews') {
            $people = array_column($this->reviews(self::OWNER)['items'], 'author');
        } elseif ($list === 'members') {
            $people = (new GroupMembersService())->listMembers(self::OWNER, self::GROUP, 0, 24)['items'] ?? [];
        } else {
            $result = (new GroupJoinRequestService())->listPending(self::OWNER, self::GROUP, $list === 'requests' ? 'pending_admin' : 'pending_user', 0, 24);
            $people = ($result['data'] ?? $result)['items'];
        }
        $person = array_column($people, null, 'id')[$id] ?? [];
        if ($list === 'members') {
            self::assertSame($person['followers_count'] > 0, $person['card'] !== null, 'the card follows the same rule');
        }

        return array_intersect_key($person, $fields);
    }

    /** Whom PeepSo's privacy SQL admits for this viewer: the level each person chose, and the one block. */
    private function viewAs(int $viewer): void
    {
        $visible = [self::OPEN => true, self::BLOCKER => $viewer !== self::VIEWER, self::MEMBERS => $viewer > 0];
        $GLOBALS['__bcc_fv']        = ['visible' => array_filter($visible), 'admin' => $viewer === self::ADMIN, 'constructed' => []];
        $GLOBALS['__bcc_fv_viewer'] = $viewer;
    }

    /** One read for the page, by profile visibility and not by the search opt-out; none for an administrator. */
    private static function assertOneVisibilityRead(int $viewer): void
    {
        $reads = $GLOBALS['__bcc_fv']['constructed'];
        self::assertCount($viewer === self::ADMIN ? 0 : 1, $reads);
        foreach ($reads as $read) {
            self::assertTrue($read['args']['_bcc_ignore_search_optout'] ?? false, 'these lists are not a search');
        }
    }

    /** @return array<string, mixed> */
    private function reviews(int $viewer): array
    {
        return (new CardReviewsService(new \BCC\Trust\Core\Repositories\VoteRepository()))->getReviews(900, $viewer);
    }

    /**
     * @param list<int> $mayOpen
     * @return array<string, mixed>
     */
    private static function expected(int $id, array $mayOpen): array
    {
        $full = bcc_cpl_summary($id);
        return in_array($id, $mayOpen, true) ? $full : UserViewService::basicSummary($full);
    }
}
