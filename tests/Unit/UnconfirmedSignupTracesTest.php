<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every column of our tables that names a member is either in
 * UnconfirmedSignupRepository::traces(), so a row there keeps an account from
 * the clean-up of unconfirmed sign-ups, or left out here with its reason.
 * Compared table by table: the same column name in another table is no answer.
 */
final class UnconfirmedSignupTracesTest extends TestCase
{
    /** table => member columns that don't count, and why. */
    private const LEFT_OUT = [
        // Every account gets these without doing anything.
        'bcc_attestor_reliability_cache'       => ['user_id'],
        'bcc_trust_rank_events'                => ['subject_user_id', 'relationship_user_id'],
        'bcc_trust_rank_pending'               => ['user_id'],
        'bcc_trust_rank_state'                 => ['user_id'],
        'bcc_trust_tier_days'                  => ['user_id'],
        'bcc_trust_user_info'                  => ['user_id'],
        'bcc_trust_digest_sends'               => ['user_id'],
        // The security log, device checks and what the fraud checks worked out.
        'bcc_trust_activity'                   => ['user_id'],
        'bcc_trust_device_fingerprints'        => ['user_id'],
        'bcc_trust_patterns'                   => ['user_id'],
        'bcc_trust_fraud_analysis'             => ['user_id'],
        // Asked in hasTrace(), through its own repository.
        'bcc_validator_relationship_log'       => ['subject_user_id', 'actor_user_id'],
        // Asked in hasSignedIn().
        'bcc_trust_login_days'                 => ['user_id'],
        // The reason a score moved; what was done is in the table of the deed.
        'bcc_trust_score_events'               => ['actor_user_id'],
    ];

    private const NAMES_A_MEMBER = '/(^|_)(user_id|owner_id|voter_id|reporter_id|reported_id)$|^(set|ended|last_try|verified|invited|suspended|unsuspended|decided|issued|resolved|done)_by$/';

    public function testEveryColumnThatNamesAMemberIsDecided(): void
    {
        $listed = self::listed();
        self::assertGreaterThan(30, count($listed));
        $tables = self::tablesWithMembers();
        self::assertGreaterThan(40, count($tables));

        self::assertSame([], self::undecided($tables, $listed), 'add these columns to UnconfirmedSignupRepository::traces(), or leave them out here with the reason');
        self::assertSame([], array_diff(array_keys(self::LEFT_OUT), array_keys($tables)), 'left out here, but there is no such table');
    }

    /** The most common case: a table whose only member column is user_id, like many that are listed. */
    public function testATableThatIsMissingFromTheListIsSeen(): void
    {
        $listed = self::listed();
        self::assertSame(['user_id'], $listed['bcc_trust_stokes']);
        unset($listed['bcc_trust_stokes']);

        self::assertSame(['bcc_trust_stokes' => ['user_id']], self::undecided(self::tablesWithMembers(), $listed));
    }

    /**
     * @param array<string, list<string>> $tables
     * @param array<string, list<string>> $listed
     * @return array<string, list<string>>
     */
    private static function undecided(array $tables, array $listed): array
    {
        $open = [];
        foreach ($tables as $table => $members) {
            $missing = array_values(array_diff($members, $listed[$table] ?? [], self::LEFT_OUT[$table] ?? []));
            if ($missing !== []) {
                $open[$table] = $missing;
            }
        }

        return $open;
    }

    /** @return array<string, list<string>> our tables in traces() */
    private static function listed(): array
    {
        $listed = [];
        preg_match_all('/^ {12}(\S.*?)\s*=> \[(\'[^\]]+)\],$/m', self::source('app/Domain/Core/Repositories/UnconfirmedSignupRepository.php'), $lines, PREG_SET_ORDER);
        foreach ($lines as [, $table, $columns]) {
            if (str_starts_with($table, '$')) {
                continue; // WordPress's and PeepSo's
            }
            preg_match_all("/'([a-z_]+)'/", $columns, $names);
            $listed[self::tableName($table)] = $names[1];
        }

        return $listed;
    }

    /** @return array<string, list<string>> every table of ours with a column that names a member */
    private static function tablesWithMembers(): array
    {
        $root  = dirname(__DIR__, 2);
        $files = [
            ...array_map(static fn (string $file): string => 'includes/database/' . basename($file), (array) glob($root . '/includes/database/schema-*.php')),
            'app/Domain/Disputes/Repositories/DisputeRepository.php',
            'app/Domain/Onchain/Repositories/SignalRepository.php',
        ];
        $found = [];
        foreach ($files as $file) {
            $source = self::source($file);
            preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+\{?(\$\w+)\}? \((.*?)\n\s*\)\s/s', $source, $tables, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($tables as $table) {
                preg_match_all('/^\s*`?([a-z_0-9]+)`?\s+(?:BIGINT|INT)\b/mi', $table[2][0], $columns);
                $members = array_values(array_filter($columns[1], static fn (string $c): bool => preg_match(self::NAMES_A_MEMBER, $c) === 1));
                if ($members === []) {
                    continue;
                }
                // The last time the variable got a value before this statement.
                preg_match_all('/' . preg_quote($table[1][0], '/') . '\s*=\s*([^;]+);/', substr($source, 0, $table[0][1]), $values);
                self::assertNotSame([], $values[1], "{$file}: where does {$table[1][0]} come from?");
                $found[self::tableName((string) end($values[1]), basename($file, '.php'))] = $members;
            }
        }

        return $found;
    }

    /** The table an expression means, without the prefix: a name, or a function that returns one. */
    private static function tableName(string $expression, string $class = ''): string
    {
        if (preg_match('/prefix \. \'(\w+)\'/', $expression, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/\bDB::table\(\'(\w+)\'\)/', $expression, $m) === 1) {
            return 'bcc_' . $m[1]; // bcc-core's prefix
        }
        self::assertSame(1, preg_match('/(?:(\w+)::)?(\w+)\(\)$/', trim($expression), $m), "can't read the table name in: {$expression}");
        $class = in_array($m[1], ['self', 'static'], true) ? $class : $m[1];
        foreach (self::namedTables() as [$file, $function, $returns]) {
            if ($function === $m[2] && ($class === '' || $class === $file)) {
                return self::tableName($returns, $file);
            }
        }
        self::fail("no function found that gives the table name in: {$expression}");
    }

    /** @return list<array{string, string, string}> file, function and what it returns */
    private static function namedTables(): array
    {
        static $all = null;
        if ($all !== null) {
            return $all;
        }
        $all   = [];
        $root  = dirname(__DIR__, 2);
        $files = [...(array) glob($root . '/includes/database/schema-*.php'), ...(array) glob($root . '/app/Domain/*/Repositories/*.php'), $root . '/app/Domain/Core/Database/TableRegistry.php'];
        foreach ($files as $file) {
            preg_match_all('/function (\w+)\(\): string\s*\{\s*(?:global \$wpdb;\s*)?return ([^;]+);/', str_replace("\r", '', (string) file_get_contents((string) $file)), $functions, PREG_SET_ORDER);
            foreach ($functions as [, $function, $returns]) {
                $all[] = [basename((string) $file, '.php'), $function, $returns];
            }
        }

        return $all;
    }

    private static function source(string $file): string
    {
        return str_replace("\r", '', (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file));
    }
}
