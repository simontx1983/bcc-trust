<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Disputes\Controllers\DisputeController;
use BCC\Trust\Disputes\DTO\DisputeDetailDTO;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The two dispute lists (GET /disputes/votes/:page_id and /disputes/mine)
 * send each member's name as the viewer may see it, by the shared rule
 * (PublicIdentity::visibleName()), with two reads per list.
 *
 * The real controller, UserMiniRepository, PublicIdentity and
 * PrivacySettings run.
 */
#[CoversClass(DisputeController::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DisputeVisibleNamesTest extends TestCase
{
    private const OWNER      = 5;
    private const HIDDEN     = 7;
    private const LOGIN_NAME = 8;
    private const OPEN       = 9;
    private const DELETED    = 404;

    private \BccDisputeNamesWpdb $db;

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/DTO/DTOAssert.php');
        require_once dirname(__DIR__) . '/Stubs/dispute-create-failure-stubs.php'; // WP_REST_Response
        require_once dirname(__DIR__) . '/Stubs/dispute-visible-names-stubs.php';

        $GLOBALS['__bcc_dvn'] = [
            'viewer'   => self::OWNER,
            'votes'    => [],
            'disputes' => [],
            'members'  => [
                self::OWNER      => ['login' => 'u_owner', 'name' => 'Olive Owner', 'handle' => 'owner', 'hidden' => '1'],
                self::HIDDEN     => ['login' => 'u_alice', 'name' => 'Alice Smith', 'handle' => 'alice', 'hidden' => '1'],
                self::LOGIN_NAME => ['login' => 'bobs-login', 'name' => 'bobs-login', 'handle' => 'bob'],
                self::OPEN       => ['login' => 'u_carol', 'name' => 'Carol Jones', 'handle' => 'carol'],
            ],
        ];
        $this->db        = new \BccDisputeNamesWpdb();
        $GLOBALS['wpdb'] = $this->db;
        UserMetaRepository::$memoize = true; // as in production: a primed list is read once
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__bcc_dvn']);
        parent::tearDown();
    }

    /** @return iterable<string, array{int, string}> */
    public static function voters(): iterable
    {
        yield 'a hidden name shows the handle'                    => [self::HIDDEN, '@alice'];
        yield 'a stored name equal to the sign-in name: handle'   => [self::LOGIN_NAME, 'bob'];
        yield 'any other name is unchanged'                       => [self::OPEN, 'Carol Jones'];
        yield 'the viewer\'s own name is theirs, hidden or not'   => [self::OWNER, 'Olive Owner'];
        yield 'an account that no longer exists'                  => [self::DELETED, 'Unknown'];
    }

    #[DataProvider('voters')]
    public function testTheVotesListShowsTheVisibleName(int $voter, string $expected): void
    {
        self::assertSame([$expected], array_column($this->votes([$voter]), 'voter_name'));
    }

    #[DataProvider('voters')]
    public function testMyDisputesShowsTheVisibleName(int $voter, string $expected): void
    {
        $rows = $this->mine([$voter]);

        self::assertSame([$expected], array_column($rows, 'voter_name'));
        self::assertSame(['Olive Owner'], array_column($rows, 'reporter_name'), 'the viewer filed it: their own name');
    }

    public function testAnUnreadableSettingShowsTheHandle(): void
    {
        UserMetaRepository::$unreadable = [self::OPEN => true];

        self::assertSame(['@carol'], array_column($this->votes([self::OPEN]), 'voter_name'));
        self::assertSame(['@carol'], array_column($this->mine([self::OPEN]), 'voter_name'));
    }

    /** @return iterable<string, array{string}> */
    public static function lists(): iterable
    {
        yield 'votes on a page' => ['votes'];
        yield 'my disputes'     => ['mine'];
    }

    #[DataProvider('lists')]
    public function testAListCostsTwoReadsWhateverItsLength(string $list): void
    {
        $voters = [self::HIDDEN, self::LOGIN_NAME, self::OPEN, self::HIDDEN, self::OPEN];

        $rows = $list === 'votes' ? $this->votes($voters) : $this->mine($voters);

        self::assertSame(['@alice', 'bob', 'Carol Jones', '@alice', 'Carol Jones'], array_column($rows, 'voter_name'));
        self::assertCount(1, $this->db->queries, 'one read for the members');
        self::assertCount(1, UserMetaRepository::$reads, 'one read for their settings');
    }

    public function testAnEmptyListReadsNothing(): void
    {
        self::assertSame([], $this->votes([]));
        self::assertSame([], $this->mine([]));
        self::assertSame([], $this->db->queries);
        self::assertSame([], UserMetaRepository::$reads);
    }

    // ── who gets these lists, and who may open a dispute ────────────────

    /** @return iterable<string, array{string, string}> route, code for somebody else */
    public static function ownerRoutes(): iterable
    {
        yield 'open a dispute'  => ['submit', 'not_page_owner'];
        yield 'votes on a page' => ['list_votes', 'forbidden'];
        yield 'my disputes'     => ['mine', 'forbidden'];
    }

    #[DataProvider('ownerRoutes')]
    public function testOnlyTheOwnerIsLetInAndAnUnreadOwnerIsTryAgain(string $route, string $refusal): void
    {
        $answer = function (?bool $owns, bool $admin = false) use ($route): array {
            $GLOBALS['__bcc_dvn']['owns']  = $owns;
            $GLOBALS['__bcc_dvn']['admin'] = $admin;
            $response = $this->controller()->{$route}(new \WP_REST_Request(['page_id' => 10, 'vote_id' => 1, 'reason' => 'x']));

            return [$response->get_status(), $response->get_data()['error']['code'] ?? null];
        };
        // The vote is an upvote, so opening a dispute stops at the next check.
        $past = $route === 'submit' ? [400, 'upvote_not_disputable'] : [200, null];

        self::assertSame($past, $answer(true));
        self::assertSame([403, $refusal], $answer(false));
        self::assertSame([503, 'trust_service_unavailable'], $answer(null));
        foreach ([false, null] as $owns) {
            $asAdmin = $route === 'submit' ? $answer($owns) : $past;
            self::assertSame($asAdmin, $answer($owns, true), 'an administrator reads any list, but opens no dispute for others');
        }
    }

    /**
     * @param list<int> $voters
     * @return list<array<string, mixed>>
     */
    private function votes(array $voters): array
    {
        $GLOBALS['__bcc_dvn']['votes'] = array_map(fn (int $i, int $id): array => [
            'id' => $i + 1, 'voter_user_id' => $id, 'weight' => 1.0, 'reason' => '', 'created_at' => '2026-12-01 00:00:00',
        ], array_keys($voters), $voters);

        return $this->controller()->list_votes(new \WP_REST_Request(['page_id' => 10]))->get_data()['data'];
    }

    /**
     * @param list<int> $voters
     * @return list<array<string, mixed>>
     */
    private function mine(array $voters): array
    {
        $GLOBALS['__bcc_dvn']['disputes'] = array_map(fn (int $i, int $id): DisputeDetailDTO => new DisputeDetailDTO(
            id: $i + 1,
            vote_id: $i + 1,
            page_id: 10,
            voter_id: $id,
            reporter_id: self::OWNER,
            reason: 'A reason',
            evidence_url: null,
            status: 'reviewing',
            created_at: '2026-12-01 00:00:00',
            resolved_at: null,
            page_title: 'Page 10',
            reporter_name: $this->storedName(self::OWNER),
            voter_name: $this->storedName($id),
        ), array_keys($voters), $voters);

        return $this->controller()->mine(new \WP_REST_Request([]))->get_data()['data'];
    }

    private function storedName(int $id): ?string
    {
        return $GLOBALS['__bcc_dvn']['members'][$id]['name'] ?? null;
    }

    private function controller(): DisputeController
    {
        return new DisputeController();
    }
}
