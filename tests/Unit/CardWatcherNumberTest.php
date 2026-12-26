<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Support\PageCardPrefetcher;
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
#[CoversClass(PageCardPrefetcher::class)]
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
        unset($GLOBALS['__bcc_ccw'], $GLOBALS['wpdb']);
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

    /**
     * A list asks for the setting of all its owners at once, through the real
     * prefetcher. The memo is on, as in bcc-core: a card whose owner was asked
     * for already reads nothing, and one that was not reads for itself.
     */
    public function testAListOfSeveralOwnersReadsTheSettingOnce(): void
    {
        $owners = [8401 => 71, 8402 => 72, 8403 => 73];
        $GLOBALS['__bcc_ccw']['authors'] = $owners;
        UserMetaRepository::$memoize = true;
        UserMetaRepository::$rows[72][self::SETTING] = ['1'];

        $this->primeList(array_keys($owners));

        $shown = [];
        foreach (array_keys($owners) as $pageId) {
            $shown[$pageId] = in_array('followers', $this->statKeys($pageId), true);
        }

        self::assertSame([8401 => true, 8402 => false, 8403 => true], $shown, 'each card follows its own owner');
        self::assertSame(
            [array_values($owners)],
            array_column($this->readsOfTheSetting(), 'users'),
            'one read for all three owners, none per card'
        );
    }

    /** @return list<string> */
    private function statKeys(int $pageId = self::PAGE_ID): array
    {
        return array_column($this->pageListCard($pageId)['stats'], 'key');
    }

    /** @return list<array{users: list<int>, keys: list<string>}> */
    private function readsOfTheSetting(): array
    {
        return array_values(array_filter(
            UserMetaRepository::$reads,
            static fn (array $read): bool => in_array(self::SETTING, $read['keys'], true)
        ));
    }

    /**
     * The real prefetcher for a signed-out visitor, over a database that
     * answers every query with no rows.
     *
     * @param list<int> $pageIds
     */
    private function primeList(array $pageIds): void
    {
        require_once dirname(__DIR__) . '/Stubs/empty-database-list-stubs.php';

        PageCardPrefetcher::primeFor($pageIds, 0);
    }
}
