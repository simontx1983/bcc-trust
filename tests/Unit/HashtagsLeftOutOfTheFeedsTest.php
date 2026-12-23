<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PublicExclusionRepository;
use BCC\Trust\Core\REST\HashtagsEndpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What GET /hashtags/trending tells bcc-core the feeds leave out. That the
 * count follows it is PublicTrendingHashtagsIntegrationTest's.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HashtagsLeftOutOfTheFeedsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/hashtags-left-out-stubs.php';
    }

    /** @return array{author_ids: list<int>, activity_ids: list<int>}|null */
    private static function leftOut(): ?array
    {
        $rule = new \ReflectionMethod(HashtagsEndpoint::class, 'leftOutOfTheFeeds');
        $rule->setAccessible(true);

        return $rule->invoke(null);
    }

    public function testItIsWhatASignedOutReadersFeedsLeaveOut(): void
    {
        Plugin::$suspended = [8, 9, 99];
        PublicExclusionRepository::$offPublic = [9, 12];

        self::assertSame(['author_ids' => [7, 8, 9, 99, 12], 'activity_ids' => [41, 42]], self::leftOut(), 'each author once');
        self::assertSame([true, true], Plugin::$fresh, 'the two cached lists are read for this call');
    }

    /** @return iterable<string, array{0: string}> */
    public static function lists(): iterable
    {
        yield 'the hidden posts'          => ['hidden'];
        yield 'the limited-reach authors' => ['limited'];
        yield 'the suspended members'     => ['suspended'];
        yield 'the accounts staff keep off public surfaces' => ['offPublic'];
    }

    /** Never an older list, never "nobody": bcc-core keeps the ranking it has. */
    #[DataProvider('lists')]
    public function testOneListThatCouldNotBeReadIsNoAnswer(string $list): void
    {
        self::assertNotNull(self::leftOut(), 'all four readable');
        if ($list === 'offPublic') {
            PublicExclusionRepository::$offPublic = null;
        } else {
            Plugin::${$list} = null;
        }

        self::assertNull(self::leftOut());
    }
}
