<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The one-off that drops every member's cached wp_users row, so
 * get_userdata() reads the stored display name again: only the `users`
 * entries (the cache is shared), in bounded batches, only once PeepSo's name
 * option is held at 0, and a second time ten minutes after the first pass.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ForgetCachedMemberRowsTest extends TestCase
{
    private const FIRST_PASS = 'bcc_trust_forget_member_rows_first_pass';

    protected function setUp(): void
    {
        parent::setUp();
        eval(<<<'PHP'
            define('BCC_TRUST_MIGRATION_COMPLETE', 'complete');
            define('BCC_TRUST_MIGRATION_INCOMPLETE', 'incomplete');
            define('BCC_TRUST_MIGRATION_MORE', 'more');
            define('BCC_TRUST_MIGRATION_WAITING', 'waiting');
            function get_option(string $k, $d = false) { return $GLOBALS['__fm']['options'][$k] ?? $d; }
            function update_option(string $k, $v, $a = null): bool { $GLOBALS['__fm']['options'][$k] = $v; return true; }
            function delete_option(string $k): bool { unset($GLOBALS['__fm']['options'][$k]); return true; }
            function apply_filters(string $hook, $value)
            {
                return $hook === 'peepso_filter_get_option_use_name_everywhere' && $GLOBALS['__fm']['held'] ? 0 : $value;
            }
            function wp_cache_delete_multiple(array $keys, string $group = ''): array
            {
                $GLOBALS['__fm']['deleted'][$group] = array_merge($GLOBALS['__fm']['deleted'][$group] ?? [], $keys);
                return array_fill_keys($keys, true);
            }
            function wp_cache_flush(): bool { throw new \LogicException('the cache is shared: never flushed'); }
            PHP);
        require_once __DIR__ . '/../../includes/database/flush-object-cache-display-names.php';
        $GLOBALS['wpdb'] = new class {
            public string $users = 'wp_users';
            public string $last_error = '';
            public int $reads = 0;

            /** @return array{string, list<int>} */
            public function prepare(string $sql, int ...$args): array
            {
                return [$sql, array_values($args)];
            }

            /**
             * @param array{string, list<int>} $query
             * @return list<string>
             */
            public function get_col(array $query): array
            {
                $this->reads++;
                if ($GLOBALS['__fm']['fail_on_read'] === $this->reads) {
                    $this->last_error = 'simulated';
                    return [];
                }
                [$after, $limit] = $query[1];
                $ids = array_filter($GLOBALS['__fm']['members'], static fn (int $id): bool => $id > $after);
                return array_map('strval', array_slice(array_values($ids), 0, $limit));
            }
        };
    }

    /** @param list<int> $members */
    private static function world(array $members, bool $held = true, int $failOnRead = 0): void
    {
        $GLOBALS['__fm'] = ['options' => [], 'members' => $members, 'held' => $held, 'fail_on_read' => $failOnRead, 'deleted' => []];
    }

    /** Moves the end of the first pass $seconds into the past. */
    private static function firstPassWasSecondsAgo(int $seconds): void
    {
        self::assertArrayHasKey(self::FIRST_PASS, $GLOBALS['__fm']['options']);
        $GLOBALS['__fm']['options'][self::FIRST_PASS] = time() - $seconds;
    }

    public function testEveryMembersEntryIsDroppedAtOnceAndNothingElse(): void
    {
        $members = array_merge(range(1, 700), [5000, 9001]);
        self::world($members);

        self::assertSame('waiting', bcc_trust_forget_cached_member_rows(), 'the second pass is still to come');

        self::assertSame(['users' => $members], $GLOBALS['__fm']['deleted']);
        self::assertSame(2, $GLOBALS['wpdb']->reads, 'one read for each 500');
    }

    /** A request that began on the previous code cached a row again. */
    public function testEverythingIsDroppedOnceMoreWhenNoOlderRequestCanBeRunning(): void
    {
        self::world([1, 2]);
        bcc_trust_forget_cached_member_rows();
        $GLOBALS['__fm']['deleted'] = [];

        self::firstPassWasSecondsAgo(590);
        self::assertSame('waiting', bcc_trust_forget_cached_member_rows());
        self::assertSame([], $GLOBALS['__fm']['deleted'], 'too early');

        self::firstPassWasSecondsAgo(601);
        self::assertSame('complete', bcc_trust_forget_cached_member_rows());
        self::assertSame(['users' => [1, 2]], $GLOBALS['__fm']['deleted']);
        self::assertSame([], $GLOBALS['__fm']['options'], 'no progress mark is left behind');
    }

    public function testExactlyOneFullBatchEnds(): void
    {
        self::world(range(1, 500));

        self::assertSame('waiting', bcc_trust_forget_cached_member_rows());
        self::assertCount(500, $GLOBALS['__fm']['deleted']['users']);
    }

    public function testAManyMembersRunIsCutAndGoesOnWhereItStopped(): void
    {
        self::world(range(1, 10_300));

        self::assertSame('more', bcc_trust_forget_cached_member_rows());
        self::assertCount(10_000, $GLOBALS['__fm']['deleted']['users']);
        self::assertSame('waiting', bcc_trust_forget_cached_member_rows());
        self::assertSame(range(1, 10_300), $GLOBALS['__fm']['deleted']['users'], 'each once');
    }

    public function testAFailedReadIsNotDoneAndTheNextRunGoesOn(): void
    {
        self::world(range(1, 700), true, 2);

        self::assertSame('incomplete', bcc_trust_forget_cached_member_rows());

        $GLOBALS['wpdb']->last_error = '';
        self::assertSame('waiting', bcc_trust_forget_cached_member_rows());
        self::assertSame(range(1, 700), $GLOBALS['__fm']['deleted']['users']);
    }

    public function testItWaitsWhileTheOptionIsNotHeld(): void
    {
        self::world([1, 2], false);

        self::assertSame('waiting', bcc_trust_forget_cached_member_rows());
        self::assertSame([], $GLOBALS['__fm']['deleted']);
        self::assertSame([], $GLOBALS['__fm']['options'], 'and no time is counted yet');
    }

    public function testItIsInTheListOfOneOffs(): void
    {
        self::world([]);
        require_once __DIR__ . '/../../includes/database/migration-runner.php';

        $entries = array_values(array_filter(
            bcc_trust_pending_migrations(),
            static fn (array $m): bool => $m['callback'] === 'bcc_trust_forget_cached_member_rows'
        ));
        self::assertCount(1, $entries);
        self::assertTrue(is_callable($entries[0]['callback']));
    }
}
