<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\ProfilePostRepository;
use BCC\Trust\Core\Repositories\StokeRepository;
use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\REST\ProfilePostsEndpoint;
use BCC\Trust\Core\Services\ProfilePostService;
use BCC\Trust\Core\Services\UserViewService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The doors to "Posts from others": who gets in, and with which status. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ProfilePostsEndpoint::class)]
final class ProfilePostsEndpointTest extends TestCase
{
    private const OWNER  = 11;
    private const WRITER = 12;
    private const READER = 13;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/profile-posts-endpoint-stubs.php';
        \ProfilePostWorld::reset([self::OWNER, self::WRITER, self::READER]);
        \ProfilePostWorld::actAs(self::WRITER);
    }

    /** @param array<string, mixed> $params */
    private static function call(string $method, array $params = []): \WP_REST_Response
    {
        $service  = new ProfilePostService(new ProfilePostRepository(), new PeepSoActivityWriter(), new UserMiniRepository(), new UserViewService(), new CommentRepository(), new StokeRepository());
        $response = (new ProfilePostsEndpoint($service))->{$method}(new \WP_REST_Request($params + ['slug' => 'mara', 'limit' => 10]));
        self::assertSame('private, no-store', $response->get_headers()['Cache-Control'] ?? null);

        return $response;
    }

    public function testWritingReadingAndDeleting(): void
    {
        $written = self::call('create', ['body' => 'hello']);
        self::assertSame(201, $written->get_status());
        $id = $written->get_data()['data']['post']['id'];

        $page = self::call('list', ['post' => $id])->get_data()['data'];
        self::assertSame($id, $page['linked_post']['id']);
        self::assertSame([], $page['items']);

        $deleted = self::call('delete', ['id' => $id]);
        self::assertSame(200, $deleted->get_status());
        self::assertSame(['deleted' => true], $deleted->get_data()['data']);
    }

    public function testSignedOutNothingAnswers(): void
    {
        $id = \ProfilePostWorld::seed(self::WRITER, self::OWNER);
        \ProfilePostWorld::actAs(0);

        foreach (['list' => [], 'create' => ['body' => 'x'], 'delete' => ['id' => $id]] as $method => $params) {
            $response = self::call($method, $params);
            self::assertSame(401, $response->get_status(), $method);
            self::assertArrayNotHasKey('data', $response->get_data(), $method);
        }
    }

    public function testAClosedProfileAnswersLikeTheRestOfTheProfile(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'][self::OWNER] = 40;

        foreach (['list' => [], 'create' => ['body' => 'x']] as $method => $params) {
            $response = self::call($method, $params);
            self::assertSame(403, $response->get_status(), $method);
            self::assertSame('profile_private', $response->get_data()['error']['data']['reason'] ?? null, $method);
        }
        self::assertSame([], \ProfilePostWorld::$posts);
    }

    public function testAnUnknownMemberIs404(): void
    {
        self::assertSame(404, self::call('list', ['slug' => 'nobody'])->get_status());
        self::assertSame(404, self::call('create', ['slug' => 'nobody', 'body' => 'x'])->get_status());
    }

    public function testARefusalCarriesItsReasonAndStatus(): void
    {
        \ProfilePostWorld::$ownerSetting[self::OWNER] = '40';
        $closed = self::call('create', ['body' => 'x']);
        self::assertSame(403, $closed->get_status());
        self::assertSame('owner_closed', $closed->get_data()['error']['data']['reason_code']);

        \ProfilePostWorld::$ownerSetting = [];
        \ProfilePostWorld::$fails        = ['blocks'];
        self::assertSame(503, self::call('create', ['body' => 'x'])->get_status());
        self::assertSame(400, self::call('create', ['body' => ' '])->get_status());
    }
}
