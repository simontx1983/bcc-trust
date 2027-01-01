<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PeepSoGroupPrivacy;
use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\REST\GroupsDetailEndpoint;
use BCC\Trust\Core\REST\GroupsDiscoveryEndpoint;
use BCC\Trust\Core\REST\HallsEndpoint;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\GroupsService;
use BCC\Trust\Core\Services\HallsService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A community page, a Hall page and the community list say "try again" when a
 * read did not run, and never tell more than that. The real endpoints,
 * services and resolver run on doubles of bcc-core's reads.
 */
#[CoversClass(GroupsDetailEndpoint::class)]
#[CoversClass(GroupsDiscoveryEndpoint::class)]
#[CoversClass(HallsEndpoint::class)]
#[CoversClass(GroupsService::class)]
#[CoversClass(HallsService::class)]
#[CoversClass(GroupContextResolver::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommunityReadFailureTest extends TestCase
{
    private const VIEWER = 77;
    private const GROUP  = 42;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/community-read-failure-stubs.php';
        PostMetaRepository::reset();
        PeepSoGroupPrivacy::reset();
        PeepSoGroupPrivacy::$answers[self::GROUP] = PeepSoGroupPrivacy::OPEN;

        $resolver = new GroupContextResolver();
        $class    = new \ReflectionClass(GroupsService::class);
        $groups   = $class->newInstanceWithoutConstructor();
        $class->getProperty('groupContextResolver')->setValue($groups, $resolver);

        $GLOBALS['__bcc_halls_cache'] = [
            'viewer_id' => 0,
            'browsable' => [],
            'resolver'  => $resolver,
            'groups'    => $groups,
            'service'   => (new \ReflectionClass(HallsService::class))->newInstanceWithoutConstructor(),
            'reads'     => ['browse' => [self::GROUP], 'mine' => [self::GROUP], 'slug' => ['the-club' => (object) [
                'id' => (string) self::GROUP, 'post_name' => 'the-club', 'post_title' => 'The Club', 'post_content' => '', 'member_count' => '3',
            ]]],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_halls_cache']);
        parent::tearDown();
    }

    /** @return array<string, array{int}> */
    public static function viewers(): array
    {
        return ['signed out' => [0], 'signed in' => [self::VIEWER]];
    }

    /**
     * ⭐ A community whose kind can't be read may be a secret one. It gets the
     * answer for a community that doesn't exist, to the last header.
     */
    #[DataProvider('viewers')]
    public function testAnUnreadableKindAnswersLikeACommunityThatDoesNotExist(int $viewer): void
    {
        $GLOBALS['__bcc_halls_cache']['viewer_id'] = $viewer;
        PostMetaRepository::$failAll = true;

        $there = $this->page('the-club');

        self::assertCount(1, PostMetaRepository::$calls, 'it was found, and its kind was asked for');
        self::assertSame(404, $there[0]);
        self::assertSame($this->page('no-such-club'), $there);
    }

    /** ⭐ The look-up fails alike for both, so 503 tells nothing either. */
    #[DataProvider('viewers')]
    public function testAFailedLookupIsTryAgainForEverySlug(int $viewer): void
    {
        $GLOBALS['__bcc_halls_cache']['viewer_id']     = $viewer;
        $GLOBALS['__bcc_halls_cache']['reads']['slug'] = false;

        $there = $this->page('the-club');

        self::assertSame([503, 'bcc_unavailable', 'This community is temporarily unavailable. Please try again.', ['Cache-Control' => 'private, no-store']], $there);
        self::assertSame($this->page('no-such-club'), $there);

        $hall = $this->answer((new HallsEndpoint())->showBySlug(new \WP_REST_Request(['slug' => 'the-hall'])));
        self::assertSame([503, 'bcc_unavailable', 'This Hall is temporarily unavailable. Please try again.', ['Cache-Control' => 'private, no-store']], $hall);
    }

    /** Control: looked up and not there is still "not found". */
    public function testNotThereIsStillNotFound(): void
    {
        self::assertSame([404, 'bcc_not_found', 'Group not found.'], array_slice($this->page('no-such-club'), 0, 3));
        self::assertSame(
            [404, 'bcc_not_found', 'Hall not found.'],
            array_slice($this->answer((new HallsEndpoint())->showBySlug(new \WP_REST_Request(['slug' => 'no-such-hall']))), 0, 3)
        );
    }

    /** @return iterable<string, array{string, int, int}> what fails, viewer, mine */
    public static function listReads(): iterable
    {
        foreach (['browse', 'kind', 'privacy', 'names'] as $read) {
            yield "{$read}, signed out" => [$read, 0, 0];
            yield "{$read}, signed in" => [$read, self::VIEWER, 0];
        }
        yield 'my communities' => ['mine', self::VIEWER, 1];
    }

    /**
     * ⭐ Never an empty or shorter list, and never kept by a cache: the
     * signed-out success is `public, max-age=60`.
     */
    #[DataProvider('listReads')]
    public function testAListThatCannotBeReadIsA503NoCacheKeeps(string $read, int $viewer, int $mine): void
    {
        $GLOBALS['__bcc_halls_cache']['viewer_id'] = $viewer;
        match ($read) {
            'kind'    => PostMetaRepository::$failAll = true,
            'privacy' => PeepSoGroupPrivacy::$failAll = true,
            default   => $GLOBALS['__bcc_halls_cache']['reads'][$read] = null,
        };

        self::assertSame(
            [503, 'bcc_unavailable', 'Communities are temporarily unavailable. Please try again.', ['Cache-Control' => 'private, no-store']],
            $this->answer((new GroupsDiscoveryEndpoint())->getList(new \WP_REST_Request(['mine' => $mine])))
        );
    }

    /** Controls: no communities, or one whose kind rows disagree, is an empty list. */
    public function testAnEmptyListThatWasReadStaysA200(): void
    {
        PostMetaRepository::$answers[self::GROUP] = ['_bcc_group_kind' => ['holders', 'hall']];
        self::assertSame(200, (new GroupsDiscoveryEndpoint())->getList(new \WP_REST_Request(['kind' => 'user']))->get_status());

        $GLOBALS['__bcc_halls_cache']['reads']['browse'] = [];
        self::assertSame(200, (new GroupsDiscoveryEndpoint())->getList(new \WP_REST_Request([]))->get_status());
    }

    /** @return array{int, string|null, string|null, array<string, string>} */
    private function page(string $slug): array
    {
        return $this->answer((new GroupsDetailEndpoint())->show(new \WP_REST_Request(['slug' => $slug])));
    }

    /** @return array{int, string|null, string|null, array<string, string>} */
    private function answer(\WP_REST_Response $response): array
    {
        $error = $response->get_data()['error'] ?? [];

        return [$response->get_status(), $error['code'] ?? null, $error['message'] ?? null, $response->get_headers()];
    }
}
