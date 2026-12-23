<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\UserAlbumsEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** GET /users/{slug}/albums says so when the albums could not be read. */
#[CoversClass(UserAlbumsEndpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UserAlbumsReadFailureTest extends TestCase
{
    private const OWNER = 41;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/user-albums-read-stubs.php';
        require_once __DIR__ . '/../Stubs/push-delete-and-list-cache-stubs.php';
        $GLOBALS['__bcc_albums']              = null;
        $GLOBALS['__bcc_albums_asked']        = [];
        $GLOBALS['__bcc_albums_log']          = [];
        $GLOBALS['__bcc_albums_profile_open'] = true;
    }

    private static function albumsFor(int $viewerId): \WP_REST_Response
    {
        $GLOBALS['__bcc_pdl']['user_id'] = $viewerId;

        return (new UserAlbumsEndpoint())->getList(new \WP_REST_Request(['slug' => 'pat']));
    }

    /** @return array<string, array{int}> */
    public static function viewers(): array
    {
        return ['signed out' => [0], 'another member' => [77], 'the owner' => [self::OWNER]];
    }

    /** ⭐ Never "no albums", and not kept by the browser: a success is `max-age=30`. */
    #[DataProvider('viewers')]
    public function testAFailedReadIsA503NoCacheKeeps(int $viewerId): void
    {
        $response = self::albumsFor($viewerId);

        self::assertSame(503, $response->get_status());
        self::assertSame('bcc_unavailable', $response->get_data()['error']['code']);
        self::assertSame('Albums are temporarily unavailable. Please try again.', $response->get_data()['error']['message']);
        self::assertSame('private, no-store', $response->get_headers()['Cache-Control'] ?? null);
        self::assertSame([self::OWNER], $GLOBALS['__bcc_albums_asked']);
        self::assertSame(
            [['[UserAlbumsEndpoint] albums unreadable; answering 503', ['owner_id' => self::OWNER]]],
            $GLOBALS['__bcc_albums_log']
        );
    }

    /** Control: a member with no albums is still an empty list. */
    #[DataProvider('viewers')]
    public function testNoAlbumsIsStillAnEmptyList(int $viewerId): void
    {
        $GLOBALS['__bcc_albums'] = [];

        $response = self::albumsFor($viewerId);

        self::assertSame([200, ['items' => []]], [$response->get_status(), $response->get_data()['data']]);
        self::assertSame('private, max-age=30', $response->get_headers()['Cache-Control'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_albums_log']);
    }

    /** Control: a profile this viewer may not see answers as before, without an album read. */
    public function testAClosedProfileAnswersBeforeTheRead(): void
    {
        $GLOBALS['__bcc_albums_profile_open'] = false;

        self::assertSame(403, self::albumsFor(77)->get_status());
        self::assertSame([], $GLOBALS['__bcc_albums_asked']);
    }
}
