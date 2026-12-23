<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Trust\Core\Repositories\PhotoRepository;
use BCC\Trust\Core\Services\Feed\ViewerExclusions;
use BCC\Trust\Core\Support\PeepSoAlbumAccess;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A photo's audience that could not be read is never an answer: not "visible",
 * and not an empty list the caller could take for one. What the routes do with
 * it, on real rows, is AlbumPhotoAudienceIntegrationTest.
 */
#[CoversClass(PeepSoAlbumAccess::class)]
#[CoversClass(PhotoRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AlbumPhotoAudienceFailClosedTest extends TestCase
{
    private const OWNER  = 11;
    private const VIEWER = 22;

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/Contracts/ActivityReadFailedException.php');
        require_once CoreSibling::require('src/Feed/FeedItemNormalizer.php');
        require_once __DIR__ . '/../Stubs/album-photo-audience-unit-stubs.php';

        $GLOBALS['__album_feed_calls']   = [];
        $GLOBALS['__album_member_reads'] = 0;
        $GLOBALS['__album_reads']        = [
            'feed'    => [(object) ['act_id' => 1, 'act_external_id' => 70, 'act_time' => '2026-01-01 00:00:00']],
            'blocks'  => [],
            'nonOpen' => [[900]],
            'members' => [[]],
        ];
    }

    /** @return list<int> */
    private function sources(): array
    {
        return PeepSoAlbumAccess::visibleSourcePostIds(self::OWNER, new ViewerExclusions(self::VIEWER, [], [], []));
    }

    public function testControlEveryReadAnswers(): void
    {
        self::assertSame([PeepSoAlbumAccess::NO_SOURCE_POST, 70], $this->sources());
        self::assertCount(2, $GLOBALS['__album_feed_calls'], 'one read per tab');
        self::assertSame(2, $GLOBALS['__album_member_reads'], 'the restricted list\'s membership read and its own');
    }

    public function testAFailedFeedReadThrows(): void
    {
        $GLOBALS['__album_reads']['feed'] = new ActivityReadFailedException('x');
        $this->expectException(ActivityReadFailedException::class);
        $this->sources();
    }

    public function testAnUnreadableBlockStateThrows(): void
    {
        $GLOBALS['__album_reads']['blocks'] = null;
        $this->expectException(ActivityReadFailedException::class);
        $this->sources();
    }

    /** @return iterable<string, array{0: list<list<int>|null>}> */
    public static function unreadableMemberships(): iterable
    {
        yield 'every read'                => [[null]];
        yield 'the restricted list alone' => [[null, []]];
        yield 'its own read alone'        => [[[], null]];
    }

    /** @param list<list<int>|null> $answers */
    #[DataProvider('unreadableMemberships')]
    public function testUnreadableMembershipsThrow(array $answers): void
    {
        $GLOBALS['__album_reads']['members'] = $answers;
        $this->expectException(ActivityReadFailedException::class);
        $this->sources();
    }

    /** @return iterable<string, array{0: list<list<int>|null>}> */
    public static function unprovenGroupLists(): iterable
    {
        yield 'every read'         => [[null]];
        yield 'its own read alone' => [[[900], null]];
    }

    /** @param list<list<int>|null> $answers */
    #[DataProvider('unprovenGroupLists')]
    public function testAnUnprovenGroupListThrows(array $answers): void
    {
        $GLOBALS['__album_reads']['nonOpen'] = $answers;
        $this->expectException(ActivityReadFailedException::class);
        $this->sources();
    }

    /** The restricted list still holds a group the viewer is proven to be in: the two reads disagree. */
    public function testARestrictedListThatHoldsAProvenGroupThrows(): void
    {
        $GLOBALS['__album_reads']['members'] = [[], [900]];
        $this->expectException(ActivityReadFailedException::class);
        $this->sources();
    }

    /** A non-open group the album's own read does not prove is restricted, whatever the read before it said. */
    public function testANonOpenGroupTheLaterReadDoesNotProveIsRestricted(): void
    {
        $GLOBALS['__album_reads']['members'] = [[900], []];
        $GLOBALS['wpdb'] = new class {
            public string $posts = 'wp_posts';
            public string $postmeta = 'wp_postmeta';
            public string $last_error = '';
            /** @var list<object> */
            public array $last_result = [];

            public function prepare(string $sql, mixed ...$args): string
            {
                return $sql;
            }

            /** No unpublished Hall among the viewer's groups. */
            public function query(string $sql): int
            {
                return 0;
            }
        };
        $this->sources();

        self::assertSame([[900], 'viewer_access', []], array_slice($GLOBALS['__album_feed_calls'][1], 13, 3));
    }

    /** The groups handed to the feed are the album's own read, not the one the restricted list used. */
    public function testTheMemberGroupsAreTheAlbumsOwnRead(): void
    {
        $GLOBALS['__album_reads']['members'] = [[], [7]];
        $this->sources();

        self::assertSame([[900], 'viewer_access', [7]], array_slice($GLOBALS['__album_feed_calls'][1], 13, 3));
    }

    /** Every feed read asks for the failure, the viewer's level and the hidden list. */
    public function testEveryReadIsForThisViewerAndFailsLoudly(): void
    {
        PeepSoAlbumAccess::visibleSourcePostIds(self::OWNER, new ViewerExclusions(self::VIEWER, [], [], [5]));

        foreach ($GLOBALS['__album_feed_calls'] as $args) {
            self::assertSame([self::OWNER], $args[0]);
            self::assertSame([5], $args[6], 'the moderation-hidden list');
            self::assertSame(self::VIEWER, $args[16]);
            self::assertTrue($args[18], 'enforcePostVisibility');
            self::assertTrue($args[19], 'throwOnReadFailure');
        }
    }

    /** The photo rows themselves: a failed statement is null, never [] and never the previous rows. */
    public function testAFailedPhotoReadIsNullNotNoPhotos(): void
    {
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $last_error = '';
            /** @var list<object> */
            public array $last_result = [];

            public function prepare(string $sql, mixed ...$args): string
            {
                return $sql;
            }

            public function query(string $sql): bool
            {
                $this->last_result = [(object) ['pho_id' => 1, 'pho_album_id' => 1, 'photo_count' => 9]];

                return false;
            }
        };
        $repo = new PhotoRepository();

        self::assertNull($repo->findVisibleByAlbumId(1, self::OWNER, [70]));
        self::assertNull($repo->countVisibleByAlbum(self::OWNER, [70]));
        self::assertNull($repo->findVisibleByIds([1], self::OWNER, [70]));
    }

    public function testNoVisiblePostMeansNoStatementAndNoPhoto(): void
    {
        $repo = new PhotoRepository();

        self::assertSame([], $repo->findVisibleByAlbumId(1, self::OWNER, []));
        self::assertSame([], $repo->countVisibleByAlbum(self::OWNER, []));
        self::assertSame([], $repo->findVisibleByIds([1], self::OWNER, []));
    }
}
