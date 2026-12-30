<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\FeedbackRepository;
use BCC\Trust\Core\Repositories\RetentionHealthRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\CronService;
use BCC\Trust\Core\Services\UserLifecycleService;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Feedback on a real database: saving, reading for the mail, and the two ways
 * a row goes (with its member, or after twelve months), each through the hook
 * or job that really runs it.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(FeedbackRepository::class)]
final class FeedbackIntegrationTest extends TestCase
{
    private const ALICE = 988101;
    private const BOB   = 988102;
    private const GONE  = 988103;

    private const TEXT = "Line one\nßäö 🔧 5 < 6 & 100% \"quoted\" 'single'";

    private object $database;

    protected function setUp(): void
    {
        $this->database = $GLOBALS['wpdb'];
        require_once __DIR__ . '/feedback-clean-up-stubs.php';
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query('DELETE FROM ' . TableRegistry::feedback());
        foreach ([self::ALICE => 'alice', self::BOB => 'bob'] as $id => $login) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => $login]), $wpdb->last_error);
        }
        $GLOBALS['__feedback_hooks'] = [];
        Logger::reset();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query('DELETE FROM ' . TableRegistry::feedback());
        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID IN (" . self::ALICE . ',' . self::BOB . ')');
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private static function entry(array $change = []): array
    {
        return array_merge([
            'user_id'             => self::ALICE,
            'client_key'          => '3f0c6f0e-7a51-4c52-9a52-0d6a6c0f1a11',
            'kind'                => 'ugly',
            'message'             => self::TEXT,
            'follow_up'           => 'On every page',
            'may_message'         => 1,
            'page_kind'           => 'validator',
            'page_path'           => '/v/some-validator',
            'device'              => 'phone',
            'browser'             => 'safari',
            'browser_version'     => 19,
            'window_width'        => 390,
            'window_height'       => 840,
            'theme'               => 'dark',
            'site_version'        => '51e91abf73b0',
            'runs_validator_page' => 0,
            'sent_at'             => gmdate('Y-m-d H:i:s'),
        ], $change);
    }

    private static function key(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    /** @param array<string, mixed> $change */
    private static function add(int $n, array $change = []): int
    {
        return (new FeedbackRepository())->add(self::entry(['client_key' => self::key($n)] + $change))['id'];
    }

    /** @return list<int> */
    private static function ids(): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col('SELECT id FROM ' . TableRegistry::feedback() . ' ORDER BY id'));
    }

    private static function logged(): string
    {
        return (string) json_encode(Logger::$lines, JSON_UNESCAPED_UNICODE);
    }

    private static function lifecycle(): void
    {
        (new \ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor()->register();
    }

    /** As WordPress: the row goes, then the event. */
    private static function deleteAccount(int $userId): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->users, ['ID' => $userId]);
        \do_action('deleted_user', $userId);
    }

    public function testEveryValueIsStoredAsItWasGiven(): void
    {
        global $wpdb;
        $saved = (new FeedbackRepository())->add(self::entry());

        self::assertTrue($saved['created']);
        $row = (array) $wpdb->get_row('SELECT * FROM ' . TableRegistry::feedback());
        self::assertSame($saved['id'], (int) $row['id']);
        foreach (self::entry(['sent_at' => $row['sent_at']]) as $column => $value) {
            self::assertSame((string) $value, (string) $row[$column], $column);
        }
        self::assertNull($row['mailed_at']);
        self::assertNull($row['done_at']);
        self::assertNull($row['done_by']);
    }

    public function testWhatIsNotKnownIsStoredAsNull(): void
    {
        global $wpdb;
        $unknown = array_fill_keys([
            'follow_up', 'page_path', 'device', 'browser', 'browser_version', 'window_width',
            'window_height', 'theme', 'site_version', 'runs_validator_page',
        ], null);
        (new FeedbackRepository())->add(self::entry($unknown));

        $row = (array) $wpdb->get_row('SELECT * FROM ' . TableRegistry::feedback());
        foreach (array_keys($unknown) as $column) {
            self::assertNull($row[$column], $column);
        }
        self::assertSame(self::TEXT, $row['message']);
    }

    public function testTheSameMessageSentTwiceStaysOneRowWithItsFirstText(): void
    {
        global $wpdb;
        $repository = new FeedbackRepository();
        $first      = $repository->add(self::entry());
        self::add(2);
        $again = $repository->add(self::entry(['message' => 'something else']));

        self::assertFalse($again['created']);
        self::assertSame($first['id'], $again['id']);
        self::assertCount(2, self::ids());
        self::assertSame(self::TEXT, $wpdb->get_var($wpdb->prepare('SELECT message FROM ' . TableRegistry::feedback() . ' WHERE id = %d', $first['id'])));
    }

    public function testTheSameKeyFromAnotherMemberIsAnotherMessage(): void
    {
        $repository = new FeedbackRepository();

        self::assertTrue($repository->add(self::entry())['created']);
        self::assertTrue($repository->add(self::entry(['user_id' => self::BOB]))['created']);
    }

    public function testAMessageThatWasNotSavedThrowsAndLeavesItsTextNowhere(): void
    {
        global $wpdb;
        $flag = null;
        $wpdb->failQueriesMatching  = '/INSERT INTO \S*bcc_feedback/';
        $wpdb->injectedErrorMessage = 'Incorrect string value near ' . self::TEXT;
        $wpdb->suppress_errors(false);

        try {
            (new FeedbackRepository())->add(self::entry());
            self::fail('a message that was not saved must not look saved');
        } catch (RepositoryException $e) {
            $flag = $wpdb->suppress_errors(false);
            self::assertStringNotContainsString('Line one', (string) $e);
            self::assertStringNotContainsString('INSERT', (string) $e);
        }

        self::assertFalse($flag, 'the setting is put back as it was');
        self::assertStringNotContainsString('Line one', self::logged());
        self::assertSame([], self::ids());
    }

    public function testTheDatabaseIsToldNotToPrintTheStatementThatCarriesTheText(): void
    {
        $spy = new class () {
            public string $prefix     = 'wp_';
            public string $last_error = 'x';
            public int $insert_id     = 0;
            public bool $quiet        = false;
            public ?bool $during      = null;

            public function prepare(string $sql, mixed ...$args): string
            {
                return $sql;
            }

            public function suppress_errors(bool $to = true): bool
            {
                [$before, $this->quiet] = [$this->quiet, $to];

                return $before;
            }

            public function query(string $sql): bool
            {
                $this->during = $this->quiet;

                return false;
            }
        };
        $GLOBALS['wpdb'] = $spy;

        try {
            (new FeedbackRepository())->add(self::entry());
            self::fail('not saved');
        } catch (RepositoryException) {
            self::assertTrue($spy->during);
            self::assertFalse($spy->quiet);
        } finally {
            $GLOBALS['wpdb'] = $this->database;
        }
    }

    public function testTheMailGetsTheTextAndNothingAboutTheMember(): void
    {
        $id = self::add(1);

        self::assertSame([
            'id'        => (string) $id,
            'kind'      => 'ugly',
            'message'   => self::TEXT,
            'follow_up' => 'On every page',
            'page_kind' => 'validator',
            'page_path' => '/v/some-validator',
        ], (array) (new FeedbackRepository())->findToMail($id));
    }

    public function testThereIsNothingToMailOnceItWasMailed(): void
    {
        global $wpdb;
        $id = self::add(1);
        $wpdb->update(TableRegistry::feedback(), ['mailed_at' => '2026-12-28 10:00:00'], ['id' => $id]);

        self::assertNull((new FeedbackRepository())->findToMail($id));
    }

    public function testAMailStillWaitingFindsNothingAfterItsMemberDeletedTheAccount(): void
    {
        self::lifecycle();
        $alices = self::add(1);
        $bobs   = self::add(2, ['user_id' => self::BOB]);

        self::deleteAccount(self::ALICE);

        $repository = new FeedbackRepository();
        self::assertNull($repository->findToMail($alices));
        self::assertNotNull($repository->findToMail($bobs));
        self::assertSame([$bobs], self::ids(), 'only the member\'s own rows go');
    }

    public function testNothingIsMailedForADeletedMemberEvenWhenTheRowCouldNotBeRemoved(): void
    {
        global $wpdb;
        self::lifecycle();
        $id = self::add(1);
        $wpdb->failQueriesMatching = '/^\s*DELETE FROM \S*bcc_feedback/';

        self::deleteAccount(self::ALICE);
        $wpdb->clearFaultInjection();

        self::assertSame([$id], self::ids());
        self::assertNull((new FeedbackRepository())->findToMail($id));
        self::assertStringContainsString('feedback was not removed', self::logged());

        self::assertSame(1, (new FeedbackRepository())->cleanUp(), 'the daily clean-up takes it');
        self::assertSame([], self::ids());
    }

    public function testAReadThatDidNotRunIsNotNothingToMail(): void
    {
        global $wpdb;
        $id = self::add(1);
        $wpdb->failQueriesMatching = '/FROM \S*bcc_feedback/';

        $this->expectException(RepositoryReadFailure::class);
        (new FeedbackRepository())->findToMail($id);
    }

    public function testTheDailyJobRemovesWhatIsOverAYearOldDoneOrNot(): void
    {
        global $wpdb;
        $old  = (new \DateTimeImmutable('-12 months -1 hour', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $kept = (new \DateTimeImmutable('-12 months +1 hour', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        self::add(1, ['sent_at' => $old]);
        $done = self::add(2, ['sent_at' => $old]);
        $wpdb->update(TableRegistry::feedback(), ['done_at' => $kept, 'done_by' => self::BOB], ['id' => $done]);
        $young = self::add(3, ['sent_at' => $kept]);
        self::add(4, ['user_id' => self::GONE]);

        $cron  = new \ReflectionClass(CronService::class);
        $job   = $cron->newInstanceWithoutConstructor();
        $cron->getProperty('voteRepo')->setValue($job, new VoteRepository());
        $job->dailyCleanup();

        self::assertSame([$young], self::ids());
    }

    public function testMoreThanOneBatchGoes(): void
    {
        global $wpdb;
        $table = TableRegistry::feedback();
        $rows  = [];
        for ($n = 1; $n <= 1001; $n++) {
            $rows[] = '(' . self::ALICE . ", '" . self::key($n) . "', 'good', 'x', 'other', '2020-01-01 00:00:00')";
        }
        self::assertSame(1001, $wpdb->query("INSERT INTO {$table} (user_id, client_key, kind, message, page_kind, sent_at) VALUES " . implode(',', $rows)));

        self::assertSame(1001, (new FeedbackRepository())->cleanUp());
        self::assertSame([], self::ids());
    }

    public function testACleanUpThatFailsIsLoggedAndStops(): void
    {
        global $wpdb;
        self::add(1, ['sent_at' => '2020-01-01 00:00:00']);
        $wpdb->failQueriesMatching = '/^\s*DELETE FROM \S*bcc_feedback/';

        self::assertSame(0, (new FeedbackRepository())->cleanUp());
        self::assertSame(2, $wpdb->injectedFailures, 'one try for each of the two rules');
        self::assertStringContainsString('feedback clean-up failed', self::logged());
    }

    public function testTheHealthPageWatchesTheTable(): void
    {
        self::add(1);
        self::add(2);

        self::assertSame(2, (new RetentionHealthRepository())->rowCounts()['feedback']);
    }

    /** A clean-up or a list that has to read the whole table would get slow. */
    public function testTheIndexesTheStatementsNeedAreThere(): void
    {
        global $wpdb;
        $keys = [];
        foreach ($wpdb->get_results('SHOW INDEX FROM ' . TableRegistry::feedback()) as $row) {
            $keys[$row->Key_name][] = $row->Column_name;
        }

        self::assertSame([
            'PRIMARY'       => ['id'],
            'member_key'    => ['user_id', 'client_key'],
            'idx_kind_done' => ['kind', 'done_at'],
            'idx_done'      => ['done_at'],
            'idx_sent'      => ['sent_at'],
        ], array_replace(array_flip(['PRIMARY', 'member_key', 'idx_kind_done', 'idx_done', 'idx_sent']), $keys));
    }
}
