<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\NoMoreMessagesRepository;
use BCC\Trust\Core\Services\NoMoreMessagesService;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The codes of "Do not contact me again" on a real engine: the table the
 * installer makes, a second press, the order of the list and what happens
 * without the table. (NoMoreMessagesServiceTest covers the rules.)
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NoMoreMessagesIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query('DELETE FROM ' . TableRegistry::noMoreMessages());
        self::assertSame('', (string) $wpdb->last_error);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query('DELETE FROM ' . TableRegistry::noMoreMessages());
        parent::tearDown();
    }

    private static function rows(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . TableRegistry::noMoreMessages());
    }

    public function testTheTableHoldsACodeAndATimeAndNothingElse(): void
    {
        global $wpdb;

        $columns = [];
        foreach ((array) $wpdb->get_results('SHOW COLUMNS FROM ' . TableRegistry::noMoreMessages()) as $column) {
            $columns[(string) $column->Field] = strtolower((string) $column->Type);
        }

        self::assertSame(['id', 'code', 'created_at'], array_keys($columns));
        self::assertSame('char(12)', $columns['code']);
        self::assertSame('datetime', $columns['created_at']);
    }

    public function testASecondPressKeepsTheOneRowAndItsFirstTime(): void
    {
        $repository = new NoMoreMessagesRepository();

        self::assertFalse($repository->has('0123456789ab'));
        self::assertTrue($repository->add('0123456789ab', '2026-12-24 10:00:00'));
        self::assertTrue($repository->add('0123456789ab', '2026-12-25 11:00:00'));

        self::assertTrue($repository->has('0123456789ab'));
        self::assertFalse($repository->has('ba9876543210'));
        self::assertSame(1, self::rows());
        self::assertSame('2026-12-24 10:00:00', $repository->after(0, 10)[0]['created_at']);
    }

    public function testTheListKeepsTheOrderOfSavingWithinOneSecond(): void
    {
        $repository = new NoMoreMessagesRepository();
        $codes      = ['ffffffffffff', '000000000000', 'aaaaaaaaaaaa', '555555555555'];
        foreach ($codes as $code) {
            $repository->add($code, '2026-12-24 10:00:00');
        }

        $first = $repository->after(0, 2);
        $rest  = $repository->after($first[1]['id'], 10);

        self::assertSame($codes, array_column([...$first, ...$rest], 'code'));
    }

    public function testTheLimitIsReadFromTheNewestRowWithoutReadingTheTable(): void
    {
        global $wpdb;
        $repository = new NoMoreMessagesRepository();

        self::assertSame(0, $repository->highestId(), 'no rows');
        foreach (range(1, 3) as $n) {
            $repository->add(sprintf('%012x', $n), '2026-12-24 10:00:00');
        }
        self::assertSame($repository->after(0, 10)[2]['id'], $repository->highestId());

        $plan = (array) $wpdb->get_results('EXPLAIN SELECT MAX(id) AS highest FROM ' . TableRegistry::noMoreMessages());
        self::assertSame('Select tables optimized away', $plan[0]->Extra);
    }

    public function testAWriteThatFailsIsNotSaved(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/INSERT INTO `?\S*no_more_messages/i';

        self::assertFalse((new NoMoreMessagesRepository())->add('0123456789ab', '2026-12-24 10:00:00'));

        $wpdb->clearFaultInjection();
        self::assertSame(0, self::rows());
    }

    public function testAReadThatFailsIsNoAnswer(): void
    {
        global $wpdb;
        $repository = new NoMoreMessagesRepository();
        $wpdb->failQueriesMatching = '/FROM `?\S*no_more_messages/i';

        foreach ([
            static fn () => $repository->has('0123456789ab'),
            static fn () => $repository->highestId(),
            static fn () => $repository->after(0, 10),
        ] as $read) {
            try {
                $read();
                self::fail('a read that did not run must throw');
            } catch (RepositoryReadFailure) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testWithTheRealLimiterTheThirtyFirstCodeOfOneNetworkIsRefused(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Stubs/throttle-real-limiter-stub.php';
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_bcc\\_rl\\_%'");
        $service = new NoMoreMessagesService();
        $network = str_repeat('0f', 32);

        foreach (range(1, NoMoreMessagesService::PRESSES_PER_NETWORK) as $n) {
            self::assertSame(NoMoreMessagesService::SAVED, $service->save(sprintf('%012x', $n), $network), "press {$n}");
        }
        self::assertSame(NoMoreMessagesService::LIMITED, $service->save('ffffffffffff', $network));
        self::assertSame(NoMoreMessagesService::SAVED, $service->save(sprintf('%012x', 1), $network), 'one already saved');
        self::assertSame(NoMoreMessagesService::SAVED, $service->save('ffffffffffff', str_repeat('1e', 32)), 'another network');

        self::assertSame(31, self::rows());
        $names = (array) $wpdb->get_col("SELECT option_name FROM {$wpdb->options}");
        self::assertStringNotContainsString($network, implode(' ', $names), 'not even the fingerprint is stored as it is');
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_bcc\\_rl\\_%'");
    }
}
