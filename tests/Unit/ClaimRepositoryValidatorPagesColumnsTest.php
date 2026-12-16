<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The owner's dashboard read now selects the validator columns the shared
 * signals composer reads. Still one query, owner-scoped, bounded and explicit.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ClaimRepository::class)]
final class ClaimRepositoryValidatorPagesColumnsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/DB/DB.php');
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $posts = 'wp_posts';
            public string $postmeta = 'wp_postmeta';
            /** @var list<string> */
            public array $queries = [];
            public function prepare(string $sql, mixed ...$args): string
            {
                foreach ($args as $value) {
                    $sql = (string) preg_replace('/%[ds]/', is_string($value) ? "'" . $value . "'" : (string) $value, $sql, 1);
                }
                return $sql;
            }
            /** @return list<object> */
            public function get_results(string $sql): array
            {
                $this->queries[] = $sql;
                return [];
            }
        };
    }

    public function testOneOwnerScopedBoundedQueryWithTheSignalColumns(): void
    {
        self::assertSame([], ClaimRepository::listVerifiedValidatorPagesForUser(7, 100));

        $queries = $GLOBALS['wpdb']->queries;
        self::assertCount(1, $queries);
        $sql = $queries[0];
        foreach (['v.status         AS status', 'v.uptime_30d', 'v.commission_rate', 'v.voting_power_rank', 'v.total_stake', 'v.self_stake',
            'v.delegator_count', 'v.jailed_count', 'v.fetched_at', 'v.last_indexed_at', 'v.chain_id',
            // Without these the served rule reads every owned Cosmos figure as unmeasured.
            'v.uptime_at', 'v.uptime_window_blocks', 'v.uptime_missed_blocks', 'c.chain_type     AS chain_type'] as $column) {
            self::assertStringContainsString($column, $sql);
        }
        self::assertStringContainsString('cl.user_id     = 7', $sql);
        self::assertStringContainsString("cl.entity_type = 'validator'", $sql);
        self::assertStringContainsString("cl.claim_role  = 'operator'", $sql);
        self::assertStringContainsString("cl.status      = 'verified'", $sql);
        self::assertStringContainsString('LIMIT 100', $sql);
        self::assertStringNotContainsString('SELECT *', $sql);
    }

    public function testTheLimitIsClampedAndABadUserReadsNothing(): void
    {
        ClaimRepository::listVerifiedValidatorPagesForUser(7, 5000);
        self::assertStringContainsString('LIMIT 200', $GLOBALS['wpdb']->queries[0]);

        self::assertSame([], ClaimRepository::listVerifiedValidatorPagesForUser(0, 100));
        self::assertCount(1, $GLOBALS['wpdb']->queries, 'no query for user 0');
    }
}
