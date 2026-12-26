<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\WatchMetaRepository;
use BCC\Trust\Core\Services\UserLifecycleService;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * When an account is deleted, the details of the watches it made or got go
 * too, on a real database and through the hooks that register() sets.
 *
 * The details are found through PeepSo's follow rows. bcc-core removes those
 * rows on the same hook at priority 20; coreRemovesFollows() stands in for it.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(UserLifecycleService::class)]
#[CoversClass(WatchMetaRepository::class)]
final class DeletedMemberWatchDetailsIntegrationTest extends TestCase
{
    private const ALICE = 987101;
    private const BOB   = 987102;
    private const CAROL = 987103;

    private string $follows;
    /** @var list<int> */
    private array $purges = [];

    protected function setUp(): void
    {
        require_once __DIR__ . '/deleted-member-watch-details-stubs.php';
        require_once dirname(__DIR__, 2) . '/includes/database/schema-watch-meta.php';
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->follows = $wpdb->prefix . 'peepso_user_followers';
        $wpdb->query("DROP TABLE IF EXISTS `{$this->follows}`");
        self::assertNotFalse($wpdb->query("CREATE TABLE `{$this->follows}` (
            uf_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            uf_passive_user_id BIGINT UNSIGNED NOT NULL,
            uf_active_user_id BIGINT UNSIGNED NOT NULL,
            uf_follow TINYINT(1) NOT NULL DEFAULT 1
        )"), $wpdb->last_error);
        $wpdb->query('DROP TABLE IF EXISTS `' . TableRegistry::watchMeta() . '`');
        \bcc_trust_create_watch_meta_table();
        foreach ([self::ALICE => 'alice', self::BOB => 'bob', self::CAROL => 'carol'] as $id => $login) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => $login]), $wpdb->last_error);
        }

        $GLOBALS['__watch_details_hooks'] = [];
        (new \ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor()->register();
        \add_action('litespeed_purge', function (): void {
            $this->purges[] = 1;
        });
        Logger::reset();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query("DROP TABLE IF EXISTS `{$this->follows}`");
        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID IN (" . implode(',', [self::ALICE, self::BOB, self::CAROL]) . ')');
    }

    private function watch(int $by, int $whom, int $follow = 1): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($this->follows, ['uf_active_user_id' => $by, 'uf_passive_user_id' => $whom, 'uf_follow' => $follow]), $wpdb->last_error);
        $id = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert(TableRegistry::watchMeta(), ['follow_id' => $id, 'tier_at_watch' => 'neutral']), $wpdb->last_error);

        return $id;
    }

    /** @return list<int> */
    private static function details(): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col('SELECT follow_id FROM ' . TableRegistry::watchMeta() . ' ORDER BY follow_id'));
    }

    private function followRows(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->follows}");
    }

    private function coreRemovesFollows(): void
    {
        \add_action('deleted_user', function (int $userId): void {
            global $wpdb;
            $wpdb->query($wpdb->prepare("DELETE FROM {$this->follows} WHERE uf_active_user_id = %d OR uf_passive_user_id = %d", $userId, $userId));
        }, 20);
    }

    /** As WordPress: the row goes, then the event. */
    private static function deleteAccount(int $userId): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->users, ['ID' => $userId]);
        \do_action('deleted_user', $userId);
    }

    /**
     * About the details. The pages a member watched have a hook and a test of
     * their own (PageWatchesDeletionIntegrationTest).
     *
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private static function warnings(): array
    {
        return array_values(array_filter(Logger::$lines, static fn (array $line): bool => $line['level'] === 'warning' && str_contains($line['message'], 'watch details')));
    }

    /** @return iterable<string, array{bool}> */
    public static function coreSide(): iterable
    {
        yield 'with bcc-core removing the follow rows after it' => [true];
        yield 'with a bcc-core that does not do that yet'       => [false];
    }

    #[DataProvider('coreSide')]
    public function testTheDetailsOfBothSidesGoAndNobodyElses(bool $coreRemovesFollows): void
    {
        $this->watch(self::ALICE, self::BOB);
        $this->watch(self::CAROL, self::ALICE);
        $this->watch(self::ALICE, self::CAROL, 0); // stopped watching, the row is still there
        $others = $this->watch(self::BOB, self::CAROL);
        if ($coreRemovesFollows) {
            $this->coreRemovesFollows();
        }

        self::deleteAccount(self::ALICE);

        self::assertSame([$others], self::details());
        self::assertSame($coreRemovesFollows ? 1 : 4, $this->followRows(), 'the follow rows are bcc-core\'s to remove');
        self::assertSame([], self::warnings());
        self::assertCount(1, $this->purges);
    }

    public function testMoreThanOneBatchGoes(): void
    {
        global $wpdb;
        $rows = implode(',', array_map(static fn (int $i): string => '(' . self::ALICE . ',' . (2_000_000 + $i) . ')', range(1, 1003)));
        self::assertNotFalse($wpdb->query("INSERT INTO {$this->follows} (uf_passive_user_id, uf_active_user_id) VALUES {$rows}"), $wpdb->last_error);
        self::assertNotFalse($wpdb->query('INSERT INTO ' . TableRegistry::watchMeta() . " (follow_id) SELECT uf_id FROM {$this->follows}"), $wpdb->last_error);

        self::deleteAccount(self::ALICE);

        self::assertSame([], self::details());
        self::assertSame([], self::warnings());
    }

    public function testABatchIsNeverLargerThanTheLimit(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $i <= 4 ? $this->watch(self::ALICE, 2_000_000 + $i) : $this->watch(2_000_000 + $i, self::ALICE);
        }
        $repository = new WatchMetaRepository();

        $left = [];
        for ($i = 0; $i < 4; $i++) {
            $left[] = [$repository->deleteForMember(self::ALICE, 3), count(self::details())];
        }

        self::assertSame([[3, 4], [3, 1], [1, 0], [0, 0]], $left);
    }

    public function testNothingGoesWhileTheAccountIsThere(): void
    {
        $details = [$this->watch(self::ALICE, self::BOB)];

        \do_action('deleted_user', self::ALICE);

        self::assertSame($details, self::details());
        self::assertSame([['answer' => 'refused']], array_column(self::warnings(), 'context'));
    }

    public function testNothingGoesWhenTheLookupOfTheAccountFailed(): void
    {
        global $wpdb;
        $details = [$this->watch(self::ALICE, self::BOB)];
        $wpdb->delete($wpdb->users, ['ID' => self::ALICE]);
        $wpdb->failQueriesMatching = '/FROM ' . preg_quote($wpdb->users, '/') . ' /';

        \do_action('deleted_user', self::ALICE);

        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame($details, self::details());
        self::assertSame([['answer' => 'refused']], array_column(self::warnings(), 'context'));
    }

    /** @return iterable<string, array{string}> */
    public static function statements(): iterable
    {
        yield 'the read'   => ['/^\s*\(SELECT f\.uf_id/'];
        yield 'the delete' => ['/^DELETE FROM .*watch_meta/'];
    }

    #[DataProvider('statements')]
    public function testAFailureIsLoggedWithoutANumberAndStopsNothing(string $statement): void
    {
        global $wpdb;
        $details = [$this->watch(self::ALICE, self::BOB)];
        $this->coreRemovesFollows();
        $wpdb->failQueriesMatching = $statement;

        self::deleteAccount(self::ALICE);

        self::assertSame(1, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame($details, self::details());
        self::assertSame(0, $this->followRows(), 'what comes after it still ran');
        self::assertSame([['answer' => 'failed']], array_column(self::warnings(), 'context'));
        self::assertStringNotContainsString((string) self::ALICE, (string) json_encode(Logger::$lines));
    }

    #[DataProvider('statements')]
    public function testAStatementThatDidNotRunIsNoAnswer(string $statement): void
    {
        global $wpdb;
        $this->watch(self::ALICE, self::BOB);
        $wpdb->failSilentlyMatching = $statement;

        $this->expectException(RepositoryReadFailure::class);
        (new WatchMetaRepository())->deleteForMember(self::ALICE, 3);
    }
}
