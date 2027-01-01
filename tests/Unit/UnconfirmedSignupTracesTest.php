<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every column of our tables that names a member is either in
 * UnconfirmedSignupRepository::traces(), so a row there keeps an account from
 * the clean-up of unconfirmed sign-ups, or left out here with its reason.
 */
final class UnconfirmedSignupTracesTest extends TestCase
{
    /** file => member columns that don't count, and why. */
    private const LEFT_OUT = [
        // Every account gets these without doing anything.
        'schema-attestor-reliability-cache.php' => ['user_id'],
        'schema-rank-events.php'                => ['subject_user_id', 'relationship_user_id'],
        'schema-rank-pending.php'               => ['user_id'],
        'schema-rank-state.php'                 => ['user_id'],
        'schema-tier-days.php'                  => ['user_id'],
        'schema-user-info.php'                  => ['user_id'],
        'schema-digest-sends.php'               => ['user_id'],
        // Asked in hasTrace(), through its own repository.
        'schema-validator-relationship-log.php' => ['subject_user_id', 'actor_user_id'],
        // Asked in hasSignedIn().
        'schema-login-days.php'                 => ['user_id'],
        // The reason a score moved; what was done is in the table of the deed.
        'schema-score-events.php'               => ['actor_user_id'],
    ];

    /** In schema-core.php: the security log, device checks and what the fraud checks worked out. */
    private const CORE_TABLES_LEFT_OUT = ['$activity_table', '$fingerprints_table', '$patterns_table', '$fraud_analysis_table'];

    private const NAMES_A_MEMBER = '/(^|_)(user_id|owner_id|voter_id|reporter_id|reported_id)$|^(set|ended|last_try|verified|invited|suspended|unsuspended|decided|issued|resolved|done)_by$/';

    public function testEveryColumnThatNamesAMemberIsDecided(): void
    {
        $root    = dirname(__DIR__, 2);
        $source  = (string) file_get_contents($root . '/app/Domain/Core/Repositories/UnconfirmedSignupRepository.php');
        $listed  = [];
        preg_match_all('/^ {12}\S.*=> \[(\'[^\]]+)\],\r?$/m', $source, $lines);
        foreach ($lines[1] as $line) {
            preg_match_all("/'([a-z_]+)'/", $line, $names);
            sort($names[1]);
            $listed[] = implode(',', $names[1]);
        }
        self::assertGreaterThan(40, count($listed));

        $files = [...(array) glob($root . '/includes/database/schema-*.php'), $root . '/app/Domain/Disputes/Repositories/DisputeRepository.php', $root . '/app/Domain/Onchain/Repositories/SignalRepository.php'];
        $seen  = 0;
        foreach ($files as $file) {
            $name = basename((string) $file);
            preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+(\S+) \((.*?)\n\s*\)\s/s', str_replace("\r", '', (string) file_get_contents((string) $file)), $tables, PREG_SET_ORDER);
            foreach ($tables as [, $table, $body]) {
                if (in_array($table, self::CORE_TABLES_LEFT_OUT, true)) {
                    continue;
                }
                preg_match_all('/^\s*`?([a-z_0-9]+)`?\s+(?:BIGINT|INT)\b/mi', $body, $columns);
                $members = array_values(array_filter($columns[1], static fn (string $c): bool => preg_match(self::NAMES_A_MEMBER, $c) === 1));
                sort($members);
                $left = self::LEFT_OUT[$name] ?? [];
                sort($left);
                if ($members === [] || $members === $left) {
                    continue;
                }
                $seen++;
                self::assertContains(implode(',', $members), $listed, "{$name} {$table}: add its member columns to UnconfirmedSignupRepository::traces(), or leave them out here with the reason.");
            }
        }
        self::assertGreaterThan(30, $seen);
    }
}
