<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\PageFollowRepository;
use BCC\Trust\Core\Services\UserLifecycleService;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Tests\Support\WatcherTables;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The watches of pages go with the member who watched, and with the page, on
 * a real database: exactly those rows, and only when the account is proven
 * gone.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(UserLifecycleService::class)]
#[CoversClass(PageFollowRepository::class)]
final class PageWatchesDeletionIntegrationTest extends TestCase
{
    private const ALICE = 989101;
    private const BOB   = 989102;
    private const PAGE  = 989201;
    private const OTHER = 989202;
    private const POST  = 989203;

    private string $answer = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/deleted-member-watch-details-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/page-delete-plugin-stubs.php';
        require_once dirname(__DIR__) . '/Support/WatcherTables.php';
        global $wpdb;
        $wpdb->clearFaultInjection();
        WatcherTables::ensure();
        $this->removeRows();
        foreach ([self::ALICE => 'alice', self::BOB => 'bob'] as $id => $login) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => $login]), $wpdb->last_error);
        }
        foreach ([self::PAGE => 'peepso-page', self::OTHER => 'peepso-page', self::POST => 'peepso-post'] as $id => $type) {
            self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => $id, 'post_type' => $type]), $wpdb->last_error);
        }
        foreach ([[self::ALICE, self::PAGE], [self::ALICE, self::OTHER], [self::BOB, self::PAGE], [self::BOB, self::POST]] as [$user, $page]) {
            $this->watch($user, $page);
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->removeRows();
    }

    public function testAMembersWatchesGoWithTheAccountAndThePagesAreCountedAgain(): void
    {
        $this->deleteAccount(self::ALICE);

        self::assertSame([[self::BOB, self::PAGE], [self::BOB, self::POST]], $this->watches());
        self::assertSame([self::PAGE, self::OTHER], $this->pagesToCount());
        self::assertSame('done', $this->answer);
    }

    public function testMoreThanOneBatchGoes(): void
    {
        global $wpdb;
        $rows = implode(',', array_map(static fn (int $i): string => '(' . self::ALICE . ',' . (989300 + $i) . ",'validator')", range(1, 2 * PageFollowRepository::DELETE_BATCH)));
        self::assertNotFalse($wpdb->query('INSERT INTO ' . TableRegistry::pageFollows() . " (user_id, page_id, card_kind) VALUES {$rows}"), $wpdb->last_error);

        $this->deleteAccount(self::ALICE, 0.0);
        self::assertSame('more', $this->answer, 'the time is up after one batch');
        self::assertCount(PageFollowRepository::DELETE_BATCH + 4, $this->watches());

        self::assertSame('done', $this->service()->removePageWatchesOf(self::ALICE, INF));
        self::assertSame([[self::BOB, self::PAGE], [self::BOB, self::POST]], $this->watches());
    }

    public function testNothingGoesWhileTheAccountIsThere(): void
    {
        self::assertSame('failed', $this->service()->removePageWatchesOf(self::ALICE, INF));

        self::assertCount(4, $this->watches());
    }

    public function testNothingGoesWhenTheLookupOfTheAccountFailed(): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->users, ['ID' => self::ALICE]);
        $wpdb->failQueriesMatching = '/FROM ' . preg_quote($wpdb->users, '/') . ' /';

        self::assertSame('failed', $this->service()->removePageWatchesOf(self::ALICE, INF));

        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertCount(4, $this->watches());
    }

    /** @return iterable<string, array{string}> */
    public static function statements(): iterable
    {
        yield 'the read'   => ['/^SELECT id, page_id FROM .*page_follows/'];
        yield 'the delete' => ['/^\s*DELETE FROM .*page_follows/'];
    }

    #[DataProvider('statements')]
    public function testAFailureIsNoAnswerAndNothingIsCounted(string $statement): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = $statement;

        $this->deleteAccount(self::ALICE);

        self::assertSame(1, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertCount(4, $this->watches());
        self::assertSame([], $this->pagesToCount());
        self::assertSame('failed', $this->answer);
    }

    public function testAPagesWatchesGoWithThePage(): void
    {
        $this->service()->onPageDelete(self::PAGE);

        self::assertSame([[self::ALICE, self::OTHER], [self::BOB, self::POST]], $this->watches());
    }

    /** Nobody tries again for a page, so the log has to say it. */
    public function testReviewsOfAPageThatCouldNotBeEndedAreLogged(): void
    {
        global $wpdb;
        $said = static fn (): int => count(array_filter(Logger::$lines, static fn (array $line): bool => $line['level'] === 'error' && str_contains($line['message'], 'reviews of a deleted page')));
        Logger::reset();
        $wpdb->failQueriesMatching = '/^UPDATE ' . preg_quote(TableRegistry::votes(), '/') . ' SET status/';
        $this->service()->onPageDelete(self::PAGE);

        self::assertSame(1, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame(1, $said());
        self::assertSame([[self::ALICE, self::OTHER], [self::BOB, self::POST]], $this->watches(), 'the rest of the page still goes');

        $this->service()->onPageDelete(self::PAGE);
        self::assertSame(1, $said(), 'nothing to say when they ended');
    }

    public function testADeletedPostThatIsNoPageEndsNoWatch(): void
    {
        $this->service()->onPageDelete(self::POST);

        self::assertCount(4, $this->watches());
    }

    private function service(): UserLifecycleService
    {
        return (new \ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor();
    }

    /** The account goes, then the step; MemberErasureSteps takes an exception for "failed", too. */
    private function deleteAccount(int $userId, float $deadline = INF): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->users, ['ID' => $userId]);
        try {
            $this->answer = $this->service()->removePageWatchesOf($userId, $deadline);
        } catch (RepositoryReadFailure) {
            $this->answer = 'failed';
        }
    }

    private function watch(int $user, int $page): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(TableRegistry::pageFollows(), ['user_id' => $user, 'page_id' => $page, 'card_kind' => 'validator']), $wpdb->last_error);
    }

    /** @return list<array{int, int}> member, page */
    private function watches(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT user_id, page_id FROM ' . TableRegistry::pageFollows() . ' WHERE user_id IN (' . self::ALICE . ',' . self::BOB . ') ORDER BY user_id, page_id');

        return array_map(static fn (object $row): array => [(int) $row->user_id, (int) $row->page_id], $rows);
    }

    /** @return list<int> */
    private function pagesToCount(): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col('SELECT page_id FROM ' . TableRegistry::dirtyQueue() . ' WHERE page_id BETWEEN ' . self::PAGE . ' AND ' . self::POST . ' ORDER BY page_id'));
    }

    private function removeRows(): void
    {
        global $wpdb;
        foreach ([
            $wpdb->users                 => 'ID BETWEEN ' . self::ALICE . ' AND ' . self::BOB,
            $wpdb->posts                 => 'ID BETWEEN ' . self::PAGE . ' AND ' . self::POST,
            TableRegistry::pageFollows() => 'user_id BETWEEN ' . self::ALICE . ' AND ' . self::BOB,
            TableRegistry::dirtyQueue()  => 'page_id BETWEEN ' . self::PAGE . ' AND 990000',
        ] as $table => $rows) {
            self::assertNotFalse($wpdb->query("DELETE FROM {$table} WHERE {$rows}"), $wpdb->last_error);
        }
    }
}
