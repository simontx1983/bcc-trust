<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\HallsEndpoint;
use BCC\Trust\Core\Services\AdminHallsService;
use BCC\Trust\Core\Services\FeedColdStartService;
use BCC\Trust\Core\Services\HallsService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * One rule for a single Hall, on its page, on join and on leave: a secret
 * Hall is there for its members and for the people invited to it. Everybody
 * else gets the answer of a Hall that does not exist, to the last header.
 * The real endpoint, service, bcc-core reads and rows.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(HallsEndpoint::class)]
#[CoversClass(HallsService::class)]
#[CoversClass(AdminHallsService::class)]
final class HallAnswersForOutsidersIntegrationTest extends TestCase
{
    private const OPEN    = 995101;
    private const CLOSED  = 995102;
    private const SECRET  = 995103;
    private const UNKNOWN = 995199;

    private const OUTSIDER = 995501;
    private const MEMBER   = 995502;
    private const INVITED  = 995503;
    private const BANNED   = 995504;
    private const ASKED    = 995505;

    /** @var array<int, array{int, string}> user => [group, status] */
    private const ROWS = [
        self::MEMBER  => [self::SECRET, 'member'],
        self::INVITED => [self::SECRET, 'pending_user'],
        self::BANNED  => [self::SECRET, 'banned'],
        self::ASKED   => [self::SECRET, 'pending_admin'],
    ];

    protected function setUp(): void
    {
        global $wpdb;
        require_once __DIR__ . '/hall-answers-integration-stubs.php';
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_group_members` (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_user_id BIGINT UNSIGNED NOT NULL,
                gm_group_id BIGINT UNSIGNED NOT NULL,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (gm_id)
            )"
        ), $wpdb->last_error);
        $wpdb->clearFaultInjection();
        $this->purge();
        foreach ([self::OPEN => '0', self::CLOSED => '1', self::SECRET => '2'] as $id => $privacy) {
            self::assertNotFalse($wpdb->insert($wpdb->posts, [
                'ID' => $id, 'post_title' => 'Hall ' . $id, 'post_name' => 'hall-' . $id, 'post_type' => 'peepso-group', 'post_status' => 'publish',
            ]), $wpdb->last_error);
            foreach (['_bcc_group_kind' => 'hall', 'peepso_group_privacy' => $privacy] as $key => $value) {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
            }
        }
        foreach (self::ROWS as $user => [$group, $status]) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', [
                'gm_user_id' => $user, 'gm_group_id' => $group, 'gm_user_status' => $status,
            ]), $wpdb->last_error);
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
    }

    /** @return array{int, mixed, array<string, string>} status, body, headers */
    private static function answer(string $door, int $hall, int $viewer): array
    {
        $GLOBALS['__bcc_susp_fixture'] = ['user_id' => $viewer, 'suspended' => false, 'throttled' => false, 'user_meta' => []];
        // A request of its own: nothing remembered from the one before.
        (new \ReflectionClass(Plugin::class))->getProperty('hallsService')
            ->setValue(Plugin::instance(), new HallsService(new \BCC\Trust\Core\Services\GroupContextResolver()));

        $request  = new \WP_REST_Request(['slug' => 'hall-' . $hall, 'id' => $hall]);
        $response = (new HallsEndpoint())->{$door}($request);

        return [$response->get_status(), $response->get_data(), $response->get_headers()];
    }

    /** @return iterable<string, array{string, int}> door, viewer */
    public static function outsiders(): iterable
    {
        $people = ['never a member' => self::OUTSIDER, 'banned' => self::BANNED, 'only asked to join' => self::ASKED];
        foreach (['showBySlug', 'join', 'leave'] as $door) {
            foreach ($people as $who => $viewer) {
                yield "{$door}, {$who}" => [$door, $viewer];
            }
        }
        yield 'showBySlug, signed out' => ['showBySlug', 0];
    }

    #[DataProvider('outsiders')]
    public function testAnOutsiderGetsTheAnswerOfAHallThatDoesNotExist(string $door, int $viewer): void
    {
        $before = $this->rows();
        $secret = self::answer($door, self::SECRET, $viewer);

        self::assertSame(404, $secret[0]);
        self::assertSame(['bcc_not_found', 'Hall not found.'], [$secret[1]['error']['code'], $secret[1]['error']['message']]);
        self::assertSame(self::answer($door, self::UNKNOWN, $viewer), $secret);
        self::assertSame($before, $this->rows(), 'nothing written');
    }

    /** Control: the other Halls answer an outsider as they did. */
    public function testAnOpenAndAClosedHallAnswerAsBefore(): void
    {
        foreach ([0, self::OUTSIDER] as $viewer) {
            self::assertSame(200, self::answer('showBySlug', self::OPEN, $viewer)[0]);
            self::assertSame(200, self::answer('showBySlug', self::CLOSED, $viewer)[0]);
        }
        $closed = self::answer('join', self::CLOSED, self::OUTSIDER);
        self::assertSame([403, 'hall_not_open'], [$closed[0], $closed[1]['error']['data']['reason_code']]);
        self::assertSame(200, self::answer('join', self::OPEN, self::OUTSIDER)[0]);
        self::assertSame(200, self::answer('leave', self::OPEN, self::OUTSIDER)[0]);
    }

    public function testMembersAndInvitedPeopleSeeTheHallAndItsDoorStaysClosed(): void
    {
        foreach ([self::MEMBER, self::INVITED] as $viewer) {
            $page = self::answer('showBySlug', self::SECRET, $viewer);
            self::assertSame([200, self::SECRET], [$page[0], $page[1]['data']['id']]);
            self::assertSame('private, no-store', $page[2]['Cache-Control'] ?? null);

            $join = self::answer('join', self::SECRET, $viewer);
            self::assertSame([403, 'hall_not_open'], [$join[0], $join[1]['error']['data']['reason_code']]);
        }
    }

    public function testAMemberCanLeaveAndIsAnOutsiderAfterwards(): void
    {
        self::assertSame(200, self::answer('leave', self::SECRET, self::MEMBER)[0]);
        self::assertSame(404, self::answer('showBySlug', self::SECRET, self::MEMBER)[0]);
        self::assertSame(self::answer('leave', self::UNKNOWN, self::MEMBER), self::answer('leave', self::SECRET, self::MEMBER));
    }

    /** @return iterable<string, array{string, string, int}> door, fault, viewer */
    public static function failedLookups(): iterable
    {
        foreach (['showBySlug', 'join', 'leave'] as $door) {
            foreach (['failQueriesMatching', 'failSilentlyMatching'] as $fault) {
                foreach (['outsider' => self::OUTSIDER, 'member' => self::MEMBER] as $who => $viewer) {
                    yield "{$door}, {$fault}, {$who}" => [$door, $fault, $viewer];
                }
            }
        }
    }

    /** Try again: never "no such Hall", never a way in, and alike for every Hall. */
    #[DataProvider('failedLookups')]
    public function testALookupThatDidNotRunIsTryAgainForEveryHall(string $door, string $fault, int $viewer): void
    {
        global $wpdb;
        $before = $this->rows();
        $wpdb->{$fault} = '/pm_kind/';
        $answers = array_map(static fn (int $hall): array => self::answer($door, $hall, $viewer), [self::SECRET, self::OPEN, self::UNKNOWN]);
        $fired   = $wpdb->injectedFailures + $wpdb->silentFailures;
        $wpdb->clearFaultInjection();

        self::assertGreaterThanOrEqual(3, $fired, 'the fault must actually have fired');
        self::assertSame([503, 'bcc_unavailable'], [$answers[0][0], $answers[0][1]['error']['code']]);
        self::assertSame([$answers[0], $answers[0], $answers[0]], $answers);
        self::assertSame($before, $this->rows(), 'nothing written');
    }

    /** The Hall was found, whether it is open was not: try again, and no membership. */
    #[DataProvider('unreadContexts')]
    public function testAnUnreadableKindOrPrivacyIsTryAgainOnJoin(string $match): void
    {
        global $wpdb;
        $before = $this->rows();
        $wpdb->failQueriesMatching = $match;
        $open = self::answer('join', self::OPEN, self::OUTSIDER);
        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $secret  = self::answer('join', self::SECRET, self::OUTSIDER);
        $unknown = self::answer('join', self::UNKNOWN, self::OUTSIDER);
        $wpdb->clearFaultInjection();

        self::assertSame([503, 'bcc_unavailable'], [$open[0], $open[1]['error']['code']]);
        self::assertSame([404, 'bcc_not_found'], [$secret[0], $secret[1]['error']['code']]);
        self::assertSame($unknown, $secret);
        self::assertSame($before, $this->rows(), 'nothing written');
    }

    /** @return array<string, array{string}> */
    public static function unreadContexts(): array
    {
        return ['the kind' => ['/_bcc_trust_weighting_enabled/'], 'the privacy' => ['/SELECT post_id, MAX\(CASE/']];
    }

    /** The administrators' list holds every published Hall; no other list does. */
    public function testOnlyTheAdminListHoldsTheSecretHall(): void
    {
        $GLOBALS['__bcc_susp_fixture'] = ['user_id' => self::MEMBER, 'user_meta' => []];
        $public = Plugin::instance()->hallsService()->getHalls(self::MEMBER, 1, 50, null);
        $admin  = (new AdminHallsService())->list(1, 50, null, null, '');

        self::assertSame([self::OPEN, self::CLOSED], array_column($public['items'], 'id'));
        self::assertSame(2, $public['pagination']['total']);
        self::assertSame([self::OPEN, self::CLOSED, self::SECRET], array_column($admin['items'], 'id'));
        self::assertSame(3, $admin['pagination']['total']);
        self::assertSame([self::OPEN, self::CLOSED], array_map(static fn (object $row): int => (int) $row->id, FeedColdStartService::hallRows(null, 50)));
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        global $wpdb;
        return array_map(
            static fn (object $row): array => (array) $row,
            $wpdb->get_results("SELECT gm_user_id, gm_group_id, gm_user_status FROM `{$wpdb->prefix}peepso_group_members` WHERE gm_user_id BETWEEN 995500 AND 995599 ORDER BY gm_id LIMIT 50")
        );
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id BETWEEN 995100 AND 995199");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID BETWEEN 995100 AND 995199");
        $wpdb->query("DELETE FROM `{$wpdb->prefix}peepso_group_members` WHERE gm_user_id BETWEEN 995500 AND 995599");
    }
}
