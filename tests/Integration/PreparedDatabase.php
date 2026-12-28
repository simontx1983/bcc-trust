<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use mysqli;
use RuntimeException;

/**
 * The test database, back to its state after the set-up, without building it
 * again.
 *
 * A test that runs in a PHP process of its own loads the bootstrap again, and
 * the bootstrap built the whole database anew each time: more than a thousand
 * times in a run, nearly all of its duration. Now only the first process builds
 * it and keeps a master copy beside it. A later process of the SAME run compares
 * each table with the master, definition and content, and replaces those that
 * differ. A table that shouldn't be there goes.
 *
 * Anything it can't be sure about (no master of this very run, a trigger, view
 * or routine left behind, a failed statement) means: build it anew, as before.
 */
final class PreparedDatabase
{
    /** Set by the first process, inherited by those PHPUnit starts from it. */
    private const TOKEN = 'BCC_TEST_DB_PREPARED';

    /** @return bool true = the database is as after the set-up; false = build it */
    public static function restore(PreparedConnection $db, string $name): bool
    {
        $token = getenv(self::TOKEN);
        if (!is_string($token) || $token === '') {
            return false;
        }

        try {
            $master = [];
            foreach (self::rows($db, "SELECT name, token, definition, content FROM `{$name}_master`.`_tables`") as $row) {
                if ($row['token'] !== $token) {
                    return false;
                }
                $master[$row['name']] = $row;
            }
            if ($master === [] || !$db->select_db($name)) {
                return false;
            }

            foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA'] as $what => $schema) {
                if (self::rows($db, "SELECT 1 FROM information_schema.{$what} WHERE {$schema} = '{$name}' LIMIT 1") !== []) {
                    return false;
                }
            }

            $now = self::state($db, $name);
            foreach (array_keys($now) as $table) {
                if (($master[$table]['definition'] ?? null) !== $now[$table]['definition']
                    || $master[$table]['content'] !== $now[$table]['content']) {
                    self::run($db, "DROP TABLE `{$table}`");
                    unset($now[$table]);
                }
            }
            foreach ($master as $table => $row) {
                if (!isset($now[$table])) {
                    self::run($db, $row['definition']);
                    self::run($db, "INSERT INTO `{$name}`.`{$table}` SELECT * FROM `{$name}_master`.`{$table}`");
                }
            }
        } catch (RuntimeException) {
            return false;
        }

        $db->alreadyBuilt = true;

        return true;
    }

    /** After the set-up: keep the master, once per run. */
    public static function keep(PreparedConnection $db, string $name): void
    {
        if ($db->alreadyBuilt) {
            $db->alreadyBuilt = false;

            return;
        }

        $token = bin2hex(random_bytes(16));
        self::run($db, "DROP DATABASE IF EXISTS `{$name}_master`");
        self::run($db, "CREATE DATABASE `{$name}_master` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        self::run($db, "CREATE TABLE `{$name}_master`.`_tables` (name VARCHAR(64) NOT NULL PRIMARY KEY, token CHAR(32) NOT NULL, definition LONGTEXT NOT NULL, content VARCHAR(32) NOT NULL) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
        foreach (self::state($db, $name) as $table => $is) {
            self::run($db, "CREATE TABLE `{$name}_master`.`{$table}` LIKE `{$name}`.`{$table}`");
            self::run($db, "INSERT INTO `{$name}_master`.`{$table}` SELECT * FROM `{$name}`.`{$table}`");
            self::run($db, "INSERT INTO `{$name}_master`.`_tables` VALUES ('{$table}', '{$token}', '" . $db->real_escape_string($is['definition']) . "', '{$is['content']}')");
        }
        putenv(self::TOKEN . '=' . $token);
    }

    /**
     * Every table: its definition, which includes the next AUTO_INCREMENT, and a
     * checksum over its rows.
     *
     * @return array<string, array{definition: string, content: string}>
     */
    public static function state(mysqli $db, string $name): array
    {
        $state = [];
        foreach (self::rows($db, "SHOW FULL TABLES FROM `{$name}`") as $row) {
            [$table, $type] = array_values($row);
            if ($type !== 'BASE TABLE') {
                throw new RuntimeException("{$table} is a {$type}");
            }
            $state[$table] = [
                'definition' => (string) array_values(self::rows($db, "SHOW CREATE TABLE `{$name}`.`{$table}`")[0])[1],
                'content'    => '',
            ];
        }
        if ($state !== []) {
            $list = implode(', ', array_map(static fn (string $table): string => "`{$name}`.`{$table}`", array_keys($state)));
            foreach (self::rows($db, "CHECKSUM TABLE {$list}") as $row) {
                if ($row['Checksum'] === null) {
                    throw new RuntimeException("no checksum for {$row['Table']}");
                }
                $state[substr($row['Table'], strlen($name) + 1)]['content'] = (string) $row['Checksum'];
            }
        }

        return $state;
    }

    private static function run(mysqli $db, string $sql): void
    {
        if ($db->query($sql) === false) {
            throw new RuntimeException($db->error . ': ' . substr($sql, 0, 200));
        }
    }

    /** @return list<array<string, string|null>> */
    private static function rows(mysqli $db, string $sql): array
    {
        $result = $db->query($sql);
        if (!$result instanceof \mysqli_result) {
            throw new RuntimeException($db->error . ': ' . substr($sql, 0, 200));
        }

        return $result->fetch_all(MYSQLI_ASSOC);
    }
}

/**
 * While the set-up runs again over a restored database, its statements that
 * would change something are answered with "done": what they do is already there.
 * Its reads reach the server.
 */
final class PreparedConnection extends mysqli
{
    public bool $alreadyBuilt = false;

    #[\ReturnTypeWillChange]
    public function query($query, $result_mode = MYSQLI_STORE_RESULT)
    {
        if ($this->alreadyBuilt && preg_match('/^\s*(CREATE|ALTER|DROP|TRUNCATE|INSERT|REPLACE|UPDATE|DELETE)\b/i', $query) === 1) {
            return true;
        }

        return parent::query($query, $result_mode);
    }
}
