<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\REST\PhotoAltEndpoint;
use BCC\Trust\Core\REST\UserAlbumPhotosEndpoint;
use BCC\Trust\Core\Services\PostsService;
use BCC\Trust\Core\Services\VoteService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * PeepSo numbers photos from 4000000000000000000. A JSON number that large
 * is rounded by its reader, so every photo id leaves as text, and the one
 * route that takes a photo id reads all of its digits.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PhotoIdAsTextTest extends TestCase
{
    private const ID = '4000000000000000007';

    /** What a reader that keeps numbers as doubles, as a browser does, gets back. */
    private static function asReadByABrowser(mixed $payload): mixed
    {
        $json = (string) json_encode($payload);
        $json = (string) preg_replace('/:(\d{16,})(?=[,}])/', ':$1.0', $json);

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testControlABrowserRoundsTheSameIdSentAsANumber(): void
    {
        self::assertSame(
            self::asReadByABrowser(['id' => 4000000000000000007]),
            self::asReadByABrowser(['id' => 4000000000000000008])
        );
    }

    public function testANewPhotoPostNamesItsPhotoInText(): void
    {
        require_once __DIR__ . '/../Stubs/writer-parity-stubs.php';
        $GLOBALS['__bcc_puball_fixture'] = ['groups' => [], 'admins' => [], 'writer_calls' => []];

        $result = (new PostsService(new VoteService(), new VoteRepository()))
            ->createPhotoPost(7, ['tmp_name' => 'x', 'name' => 'x.jpg'], 'cap');

        self::assertSame(self::ID, self::asReadByABrowser($result)['photo_id']);
        self::assertSame(202, $result['act_id'] ?? null, 'the other ids stay numbers');
    }

    public function testAnAlbumPhotoIsNamedInText(): void
    {
        define('WP_CONTENT_URL', 'https://wp.example/wp-content');
        $compose = new \ReflectionMethod(UserAlbumPhotosEndpoint::class, 'composeItem');
        $item    = $compose->invoke(new UserAlbumPhotosEndpoint(), (object) [
            'pho_id'              => self::ID,
            'pho_post_id'         => '0',
            'pho_owner_id'        => '7',
            'pho_filesystem_name' => '',
            'pho_ext'             => null,
            'pho_token'           => null,
            'pho_stored'          => '0',
        ]);

        self::assertSame(self::ID, self::asReadByABrowser($item)['id']);
    }

    /** @param array<string, mixed> $json */
    private function setAlt(string $pathId, array $json): \WP_REST_Response
    {
        require_once __DIR__ . '/../Stubs/photo-alt-endpoint-stubs.php';

        return (new PhotoAltEndpoint())->patch(new \WP_REST_Request(['pho_id' => $pathId], $json));
    }

    public function testADescriptionIsSavedToTheExactPhoto(): void
    {
        $response = $this->setAlt(self::ID, ['alt' => 'A rig']);

        self::assertSame(200, $response->get_status());
        self::assertSame(
            ['pho_id' => self::ID, 'alt' => 'A rig'],
            self::asReadByABrowser($response->get_data())['data']
        );
        [$owner, $save] = $GLOBALS['wpdb']->statements;
        self::assertStringContainsString('WHERE pho_id = ' . self::ID . ' ', $owner);
        self::assertStringContainsString('VALUES (' . self::ID . ', 7,', $save);
        self::assertSame(['photo_alt_gen:' . self::ID], $GLOBALS['__bumped']);
    }

    public function testADescriptionIsClearedOnTheExactPhoto(): void
    {
        $response = $this->setAlt(self::ID, ['alt' => '']);

        self::assertSame(['pho_id' => self::ID, 'alt' => null], $response->get_data()['data']);
        self::assertSame('DELETE wp_bcc_photo_alts ' . self::ID, $GLOBALS['wpdb']->statements[1]);
    }

    /** The path names the photo; a number in the body, a float by then, does not. */
    public function testABodyFieldCannotReplaceThePathsPhoto(): void
    {
        $response = $this->setAlt(self::ID, ['alt' => 'A rig', 'pho_id' => 4.0e18]);

        self::assertSame(self::ID, $response->get_data()['data']['pho_id']);
        self::assertStringContainsString('VALUES (' . self::ID . ', 7,', $GLOBALS['wpdb']->statements[1]);
    }

    /** @return array<string, array{string}> */
    public static function notAPhotoId(): array
    {
        return [
            'zero'                          => ['0'],
            'past what the server can hold' => ['9223372036854775808'],
            'much longer'                   => ['99999999999999999999999'],
        ];
    }

    #[DataProvider('notAPhotoId')]
    public function testAnIdThatIsNotExactIsRefusedNotAdjusted(string $pathId): void
    {
        $response = $this->setAlt($pathId, ['alt' => 'A rig']);

        self::assertSame(400, $response->get_status());
        self::assertSame([], $GLOBALS['wpdb']->statements, 'no photo was touched');
    }

    public function testTheLargestIdTheServerHoldsIsAccepted(): void
    {
        self::assertSame('9223372036854775807', $this->setAlt('9223372036854775807', ['alt' => 'A'])->get_data()['data']['pho_id']);
    }
}
