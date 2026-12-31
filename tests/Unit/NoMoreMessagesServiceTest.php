<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\NoMoreMessagesRepository;
use BCC\Trust\Core\Services\NoMoreMessagesService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What is saved, when "saved" may be said, the limits and their order, and
 * how the list is paged. The table itself: NoMoreMessagesIntegrationTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NoMoreMessagesServiceTest extends TestCase
{
    private const CODE    = '0123456789ab';
    private const NETWORK = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/no-more-messages-stubs.php';
        $GLOBALS['__bcc_nmm'] = ['log' => [], 'asked' => [], 'refuse' => [], 'transients' => []];
    }

    /** @param list<string> $codes */
    private static function repository(array $codes = [], ?int $count = null, string $fails = ''): NoMoreMessagesRepository
    {
        return new class ($codes, $count, $fails) extends NoMoreMessagesRepository {
            /** @var list<array{id: int, code: string, created_at: string}> */
            public array $rows = [];
            public int $lastLimit = 0;

            /** @param list<string> $codes */
            public function __construct(public array $codes, private readonly ?int $count, private readonly string $fails)
            {
            }

            public function has(string $code): bool
            {
                $this->failAt('has');
                return in_array($code, $this->codes, true);
            }

            public function highestId(): int
            {
                $this->failAt('highestId');
                return $this->count ?? count($this->codes);
            }

            public function add(string $code, string $utcTime): bool
            {
                if ($this->fails === 'add') {
                    return false;
                }
                $this->codes[] = $code;
                return true;
            }

            public function after(int $afterId, int $limit): array
            {
                $this->lastLimit = $limit;
                return array_slice(array_values(array_filter($this->rows, static fn (array $r): bool => $r['id'] > $afterId)), 0, $limit);
            }

            private function failAt(string $method): void
            {
                if ($this->fails === $method) {
                    throw new \RuntimeException('near ' . NoMoreMessagesServiceTest::code());
                }
            }
        };
    }

    public static function code(): string
    {
        return self::CODE;
    }

    /** @return list<string> */
    private static function logged(): array
    {
        return array_map(static fn (array $line): string => $line[0] . ' ' . $line[1], $GLOBALS['__bcc_nmm']['log']);
    }

    /** @return list<string> */
    private static function bucketsAsked(): array
    {
        return array_column($GLOBALS['__bcc_nmm']['asked'], 0);
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function codes(): iterable
    {
        yield 'twelve characters'  => ['0123456789ab', true];
        yield 'eleven'             => ['0123456789a', false];
        yield 'thirteen'           => ['0123456789abc', false];
        yield 'upper case'         => ['0123456789AB', false];
        yield 'another letter'     => ['0123456789ag', false];
        yield 'a line break after' => ["0123456789ab\n", false];
        yield 'empty'              => ['', false];
        yield 'a list'             => [['0123456789ab'], false];
        yield 'a number'           => [123456789012, false];
        yield 'nothing'            => [null, false];
    }

    #[DataProvider('codes')]
    public function testWhatACodeIs(mixed $value, bool $expected): void
    {
        self::assertSame($expected, NoMoreMessagesService::isCode($value));
    }

    public function testOnePressSavesOneCodeAndASecondOneNothingMore(): void
    {
        $repository = self::repository();
        $service    = new NoMoreMessagesService($repository);

        self::assertSame(NoMoreMessagesService::SAVED, $service->save(self::CODE, self::NETWORK));
        self::assertSame(NoMoreMessagesService::SAVED, $service->save(self::CODE, self::NETWORK));

        self::assertSame([self::CODE], $repository->codes);
        self::assertSame([], $GLOBALS['__bcc_nmm']['log']);
    }

    public function testTheVisitorsLimitIsAskedBeforeTheOneForEverybody(): void
    {
        (new NoMoreMessagesService(self::repository()))->save(self::CODE, self::NETWORK);

        self::assertSame([
            ['no_more_messages_network_' . self::NETWORK, 30, 3600, false],
            ['no_more_messages_everybody', 300, 3600, false],
        ], $GLOBALS['__bcc_nmm']['asked']);
    }

    public function testOneNetworkOverItsLimitDoesNotUseUpTheHourForEverybody(): void
    {
        $GLOBALS['__bcc_nmm']['refuse'] = ['no_more_messages_network_'];
        $repository = self::repository();

        self::assertSame(NoMoreMessagesService::LIMITED, (new NoMoreMessagesService($repository))->save(self::CODE, self::NETWORK));

        self::assertSame([], $repository->codes);
        self::assertSame(['no_more_messages_network_' . self::NETWORK], self::bucketsAsked());
    }

    public function testVisitorsWithoutAKnownNetworkShareOneLimit(): void
    {
        (new NoMoreMessagesService(self::repository()))->save(self::CODE, '');

        self::assertSame('no_more_messages_network_unknown', self::bucketsAsked()[0]);
    }

    public function testTheLimitForEverybodySavesNothingAndIsLoggedOncePerHour(): void
    {
        $GLOBALS['__bcc_nmm']['refuse'] = ['no_more_messages_everybody'];
        $repository = self::repository();
        $service    = new NoMoreMessagesService($repository);

        self::assertSame(NoMoreMessagesService::LIMITED, $service->save(self::CODE, self::NETWORK));
        self::assertSame(NoMoreMessagesService::LIMITED, $service->save('ba9876543210', self::NETWORK));

        self::assertSame([], $repository->codes);
        self::assertCount(1, self::logged());
        self::assertStringContainsString('hourly limit for everybody', self::logged()[0]);
    }

    public function testACodeAlreadySavedIsDoneEvenOverEveryLimit(): void
    {
        $GLOBALS['__bcc_nmm']['refuse'] = ['no_more_messages_'];

        $answer = (new NoMoreMessagesService(self::repository([self::CODE], NoMoreMessagesService::MOST_CODES)))->save(self::CODE, self::NETWORK);

        self::assertSame(NoMoreMessagesService::SAVED, $answer);
        self::assertSame([], $GLOBALS['__bcc_nmm']['asked']);
    }

    public function testAFullListSavesNothingAndSaysSo(): void
    {
        $repository = self::repository([], NoMoreMessagesService::MOST_CODES);

        self::assertSame(NoMoreMessagesService::UNAVAILABLE, (new NoMoreMessagesService($repository))->save(self::CODE, self::NETWORK));

        self::assertSame([], $repository->codes);
        self::assertStringContainsString('the list is full', self::logged()[0]);
        self::assertNotContains('no_more_messages_everybody', self::bucketsAsked());
    }

    public function testTheLastFreePlaceIsUsed(): void
    {
        $repository = self::repository([], NoMoreMessagesService::MOST_CODES - 1);

        self::assertSame(NoMoreMessagesService::SAVED, (new NoMoreMessagesService($repository))->save(self::CODE, self::NETWORK));
        self::assertSame([self::CODE], $repository->codes);
    }

    public function testAListThatFillsUpIsLoggedAsANumber(): void
    {
        (new NoMoreMessagesService(self::repository([], 7998)))->save(self::CODE, self::NETWORK);
        self::assertSame([], $GLOBALS['__bcc_nmm']['log'], 'the 7,999th code');

        (new NoMoreMessagesService(self::repository([], 7999)))->save(self::CODE, self::NETWORK);
        self::assertSame([['warning', '[NoMoreMessages] the list is filling up', ['stored' => 8000, 'most' => 100000]]], $GLOBALS['__bcc_nmm']['log']);
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'looking for the code' => ['has'];
        yield 'counting'             => ['highestId'];
        yield 'writing'              => ['add'];
    }

    #[DataProvider('failures')]
    public function testADatabaseThatDoesNotAnswerIsNeverSavedAndNoCodeIsLogged(string $where): void
    {
        $repository = self::repository([], null, $where);

        self::assertSame(NoMoreMessagesService::UNAVAILABLE, (new NoMoreMessagesService($repository))->save(self::CODE, self::NETWORK));

        self::assertSame([], $repository->codes);
        self::assertCount(1, self::logged());
        $log = (string) json_encode($GLOBALS['__bcc_nmm']['log']);
        self::assertStringNotContainsString(self::CODE, $log);
        self::assertStringNotContainsString(self::NETWORK, $log);
    }

    /** @return array{id: int, code: string, created_at: string} */
    private static function row(int $id, int $secondsAgo): array
    {
        return ['id' => $id, 'code' => sprintf('%012x', $id), 'created_at' => gmdate('Y-m-d H:i:s', time() - $secondsAgo)];
    }

    public function testTheListIsPagedByFiveHundred(): void
    {
        $repository = self::repository();
        foreach (range(1, 1000) as $id) {
            $repository->rows[] = self::row($id, 3600); // all in the same second
        }
        $service = new NoMoreMessagesService($repository);

        $first = $service->page(0);
        self::assertCount(500, $first['items']);
        self::assertSame('500', $first['next']);
        self::assertSame(501, $repository->lastLimit);

        $second = $service->page((int) $first['next']);
        self::assertCount(500, $second['items']);
        self::assertSame('', $second['next'], 'nothing behind the 1,000th');

        $codes = array_column([...$first['items'], ...$second['items']], 'code');
        self::assertSame(array_map(static fn (int $id): string => sprintf('%012x', $id), range(1, 1000)), $codes);
    }

    public function testARowShowsItsTimeInUtc(): void
    {
        $repository       = self::repository();
        $repository->rows = [['id' => 7, 'code' => self::CODE, 'created_at' => '2026-12-24 10:00:00']];

        self::assertSame(
            ['items' => [['code' => self::CODE, 'at' => '2026-12-24T10:00:00Z']], 'next' => ''],
            (new NoMoreMessagesService($repository))->page(0)
        );
    }

    public function testNothingIsListedFromTheFirstRowThatIsStillFresh(): void
    {
        $repository       = self::repository();
        // The third was saved earlier than the second, but got the later id.
        $repository->rows = [self::row(1, 60), self::row(2, 5), self::row(3, 15)];
        $service          = new NoMoreMessagesService($repository);

        self::assertSame(['000000000001'], array_column($service->page(0)['items'], 'code'));
        self::assertSame('', $service->page(0)['next']);
    }

    public function testAnEmptyListIsAnEmptyList(): void
    {
        self::assertSame(['items' => [], 'next' => ''], (new NoMoreMessagesService(self::repository()))->page(0));
    }
}
