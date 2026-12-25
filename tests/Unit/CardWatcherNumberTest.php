<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Tests\Support\PageListCardHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A page card names how many people watch the page. When the owner hides
 * that number, the card leaves it out: a 0 would be a false number.
 */
#[Group('unit')]
#[CoversClass(CardViewService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CardWatcherNumberTest extends TestCase
{
    use PageListCardHarness;

    private const PAGE_ID = 8301;

    /** `post_author` of every page in the harness. */
    private const OWNER = 77;

    private const SETTING = 'bcc_privacy_follower_count_hidden';

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/card-cover-wiring-stubs.php';

        $GLOBALS['__bcc_ccw'] = ['covers' => []];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_ccw']);
        parent::tearDown();
    }

    public function testTheNumberIsOnTheCardAlsoWhenNobodyWatches(): void
    {
        self::assertSame(['trust', 'followers', 'reviews', 'endorsements'], $this->statKeys());
    }

    public function testAHiddenNumberIsLeftOutAndTheOthersStay(): void
    {
        UserMetaRepository::$rows[self::OWNER][self::SETTING] = ['1'];

        self::assertSame(['trust', 'reviews', 'endorsements'], $this->statKeys());
    }

    public function testASettingThatCannotBeReadHidesTheNumber(): void
    {
        UserMetaRepository::$unreadable[self::OWNER] = true;

        self::assertSame(['trust', 'reviews', 'endorsements'], $this->statKeys());
    }

    /** @return list<string> */
    private function statKeys(): array
    {
        return array_column($this->pageListCard(self::PAGE_ID)['stats'], 'key');
    }
}
