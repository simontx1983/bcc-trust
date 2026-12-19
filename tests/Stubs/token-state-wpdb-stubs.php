<?php
/**
 * F-462: a `$wpdb` double for the REAL TokenStateRepository, plus the
 * bcc-core trait it uses. For TokenStateRepositoryTest and
 * TokenStatePoisonTest, and (H6) for the same read generalised in
 * bcc-core's UserMetaRepository (loaded here, the REAL class):
 * PeepSoChatPrefsTest, ChatPrefsReadFailClosedTest, ChatPrefsQueuePathTest
 * and MessagesPrefsReadFailClosedTest.
 *
 * Load this BEFORE any stub file that brings in token-state-stubs.php (the
 * stand-in): it loads the real repository, so the stand-in's
 * class_exists(…, false) guard steps aside.
 *
 * TokenStateWpdb holds usermeta rows and answers the repository's one
 * SELECT the way wpdb::query() does in each of its outcomes ($mode):
 *   - 'ok'           rows in last_result, last_error '', returns the count
 *   - 'false_early'  returns false and touches NOTHING: no flush(), so
 *                    last_result keeps the PREVIOUS query's rows and
 *                    last_error stays as it was (core's `! $this->ready`
 *                    and empty-`query`-filter paths)
 *   - 'error'        last_error set, last_result emptied, returns false
 *   - 'error_rows'   rows AND last_error, returns the count (an error the
 *                    return value doesn't show)
 * $modes overrides $mode for single queries, by 0-based position (H6: a
 * batch whose SECOND chunk fails).
 * It records every SQL string in $queries.
 *
 * The SELECT may name one user (`user_id = N`) or several
 * (`user_id IN (a, b)`), and each row carries user_id, meta_key and
 * meta_value. get_results() is core's: query(), then last_result whatever
 * query() returned. Nothing calls it; it is there so a mutation control
 * can swap trustedRows() for it and meet the pre-flush trap.
 *
 * H7: it also executes UserMetaSwapRepository's three guarded writes
 * (INSERT … WHERE NOT EXISTS, UPDATE / DELETE … AND <guard>), returning
 * MySQL's affected-row counts, and throws on any other write. putNull()
 * stores a SQL-NULL value; $beforeWrite runs before each write (another
 * request writing in between); writeVerbs() lists the writes run.
 *
 * S2: it also holds wp_options rows ($optionValues, $optionAutoload) and
 * answers TokenStateRepository's site-wide cut-off: the token-state SELECT's
 * UNION ALL half, readCutOff()'s SELECT and raiseCutOff()'s INSERT … ON
 * DUPLICATE KEY UPDATE GREATEST(…). A stored option value is read the way
 * the repository's SQL reads it (castSigned(): 1 to 18 digits and nothing
 * else, else 0); the integration test pins the real SQL. And the two
 * sign-in-holder reads: COUNT(DISTINCT user_id) and the keyset-paged
 * DISTINCT user_id list.
 */

declare(strict_types=1);

namespace BCC\Core\Observability {
    // Records each metric in $GLOBALS['__bcc_ph']['metrics'] as
    // "subsystem/event". Guarded: a suite that loads another double first
    // keeps that one.
    if (!class_exists(DegradationMetrics::class, false)) {
        final class DegradationMetrics
        {
            public static function record(string $subsystem, string $event = 'activation'): void
            {
                $GLOBALS['__bcc_ph']['metrics'][] = $subsystem . '/' . $event;
            }
        }
    }
}

namespace {
    if (!trait_exists('BCC\\Core\\Repositories\\ProbesReads', false)) {
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/ProbesReads.php');
    }
    // H6: bcc-core's guarded user-meta reader, the REAL one, over this
    // double. Required before anything asks for the class, so no test
    // double or autoloader mapping can stand in for it.
    if (!class_exists('BCC\\Core\\Repositories\\UserMetaRepository', false)) {
        // bcc-core #164 moved the read itself into the ReadsMetaRows trait
        // (shared with PostMetaRepository). Load it first when this core
        // has it; an older core keeps the read in the class.
        $readsMetaRows = \BCC\Trust\Tests\Support\CoreSibling::root() . '/src/Repositories/ReadsMetaRows.php';
        if (!trait_exists('BCC\\Core\\Repositories\\ReadsMetaRows', false) && is_file($readsMetaRows)) {
            require_once $readsMetaRows;
        }
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/UserMetaRepository.php');
    }
    // The real class, now, so the stand-in in token-state-stubs.php is skipped.
    class_exists(\BCC\Trust\Core\Repositories\TokenStateRepository::class);

    if (!function_exists('maybe_unserialize')) {
        /**
         * As core: unserialise a serialised string, anything else as given.
         *
         * @param mixed $data
         * @return mixed
         */
        function maybe_unserialize($data)
        {
            if (!is_string($data)) {
                return $data;
            }
            $trimmed = trim($data);
            if ($trimmed === 'b:0;') {
                return false;
            }
            $value = @unserialize($trimmed, ['allowed_classes' => false]);

            return $value === false ? $data : $value;
        }
    }

    if (!class_exists('TokenStateWpdb', false)) {
        final class TokenStateWpdb
        {
            public string $usermeta = 'wp_usermeta';
            public string $options = 'wp_options';
            public string $prefix = 'wp_';
            /** @var array<string, string> S2: wp_options rows, option_name => stored text */
            public array $optionValues = [];
            /** @var array<string, string> S2: option_name => autoload */
            public array $optionAutoload = [];
            public string $last_error = '';
            /** @var mixed */
            public $last_result = [];
            public string $mode = 'ok';
            /** @var array<int, string> per-query mode, by 0-based position */
            public array $modes = [];
            /** @var list<string> */
            public array $queries = [];
            /** @var list<array{umeta_id: int, user_id: int, meta_key: string, meta_value: string|null}> */
            public array $rows = [];
            /** H7: ids keep rising after a row is deleted, as AUTO_INCREMENT does. */
            private int $lastId = 0;
            /**
             * H7: runs before each write statement with its 1-based number:
             * ANOTHER REQUEST changing the row between a read and a write.
             *
             * @var (callable(int): void)|null
             */
            public $beforeWrite = null;
            private int $writes = 0;

            /** Store a value as WordPress would (serialised when not scalar). */
            public function put(int $userId, string $key, mixed $value): void
            {
                $this->rows[] = [
                    'umeta_id'   => ++$this->lastId,
                    'user_id'    => $userId,
                    'meta_key'   => $key,
                    'meta_value' => is_array($value) || is_object($value) ? serialize($value) : (string) $value,
                ];
            }

            /** H7: a row whose meta_value is SQL NULL (WordPress can store one). */
            public function putNull(int $userId, string $key): void
            {
                $this->rows[] = ['umeta_id' => ++$this->lastId, 'user_id' => $userId, 'meta_key' => $key, 'meta_value' => null];
            }

            /** @return list<string> the write statements run, by verb: insert / update / delete */
            public function writeVerbs(): array
            {
                $out = [];
                foreach ($this->queries as $sql) {
                    if (preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/', $sql, $m) === 1) {
                        $out[] = strtolower($m[1]);
                    }
                }
                return $out;
            }

            /** @param mixed ...$args */
            public function prepare(string $query, ...$args): string
            {
                $i = 0;

                return (string) preg_replace_callback('/%[ds]/', static function (array $m) use (&$i, $args): string {
                    $v = $args[$i++] ?? '';

                    return $m[0] === '%d' ? (string) (int) $v : "'" . addslashes((string) $v) . "'";
                }, $query);
            }

            /** @return int|false */
            public function query(string $sql)
            {
                $this->queries[] = $sql;
                $mode = $this->modes[count($this->queries) - 1] ?? $this->mode;
                if ($mode === 'false_early') {
                    return false;
                }
                if ($mode === 'error') {
                    $this->last_error  = 'Lost connection to MySQL server during query';
                    $this->last_result = [];

                    return false;
                }

                // flush(), as core's query() does before running a query.
                $this->last_error = '';

                if (preg_match('/^\s*INSERT INTO ' . preg_quote($this->options, '/') . '\b/', $sql) === 1) {
                    return $this->upsertOption($sql);
                }
                if (preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/', $sql, $verb) === 1) {
                    return $this->write(strtoupper($verb[1]), $sql);
                }

                $flat = (string) preg_replace('/\s+/', ' ', $sql);

                // S2: readCutOff()'s own SELECT.
                if (str_contains($flat, ' AS cut_off FROM ' . $this->options)) {
                    $name = preg_match("/option_name = '([^']*)'/", $flat, $o) === 1 ? $o[1] : '';
                    $this->last_result = isset($this->optionValues[$name])
                        ? [(object) ['cut_off' => (string) self::castSigned($this->optionValues[$name])]]
                        : [];
                    return $this->answered($mode);
                }

                // S2: the sign-in-holder reads (COUNT and keyset list).
                if (preg_match("/FROM {$this->usermeta} WHERE meta_key = '([^']*)' AND meta_value NOT IN \(([^)]*)\)/", $flat, $h) === 1) {
                    $empty = array_map(static fn(string $x): string => trim($x, " '"), explode(',', $h[2]));
                    $after = preg_match('/AND user_id > (\d+)/', $flat, $a) === 1 ? (int) $a[1] : 0;
                    $ids   = [];
                    foreach ($this->rows as $row) {
                        if ($row['meta_key'] === $h[1] && !in_array((string) $row['meta_value'], $empty, true) && $row['user_id'] > $after) {
                            $ids[$row['user_id']] = true;
                        }
                    }
                    $ids = array_keys($ids);
                    sort($ids);
                    if (str_contains($flat, 'COUNT(DISTINCT user_id) AS n')) {
                        $this->last_result = [(object) ['n' => (string) count($ids)]];
                    } else {
                        $limit = preg_match('/LIMIT (\d+)/', $flat, $l) === 1 ? (int) $l[1] : PHP_INT_MAX;
                        $this->last_result = array_map(static fn(int $id): object => (object) ['user_id' => (string) $id], array_slice($ids, 0, $limit));
                    }
                    return $this->answered($mode);
                }

                $userIds = preg_match('/user_id = (\d+)/', $sql, $u) === 1
                    ? [(int) $u[1]]
                    : (preg_match('/user_id IN \(([^)]*)\)/', $sql, $u) === 1
                        ? array_map('intval', explode(',', $u[1]))
                        : []);
                $keys   = preg_match("/meta_key IN \(([^)]*)\)/", $sql, $k) === 1
                    ? array_map(static fn(string $x): string => trim($x, " '"), explode(',', $k[1]))
                    : [];
                $limit  = preg_match('/LIMIT (\d+)/', $sql, $l) === 1 ? (int) $l[1] : PHP_INT_MAX;

                $out = [];
                foreach ($this->rows as $row) {
                    if (in_array($row['user_id'], $userIds, true) && in_array($row['meta_key'], $keys, true)) {
                        $out[] = $row;
                    }
                }
                usort($out, static fn(array $a, array $b): int => $a['umeta_id'] <=> $b['umeta_id']);
                $out = array_slice($out, 0, $limit);

                $this->last_result = array_map(static fn(array $r): object => (object) [
                    'user_id'    => (string) $r['user_id'],
                    'meta_key'   => $r['meta_key'],
                    'meta_value' => $r['meta_value'],
                ], $out);

                // S2: the token-state SELECT's second half, its one wp_options
                // row as (literal key, CAST(value AS SIGNED)).
                if (str_contains($flat, 'UNION ALL') && preg_match("/FROM {$this->options} WHERE option_name = '([^']*)'/", $flat, $o) === 1
                    && isset($this->optionValues[$o[1]])
                ) {
                    $this->last_result[] = (object) ['meta_key' => $o[1], 'meta_value' => (string) self::castSigned($this->optionValues[$o[1]])];
                }

                return $this->answered($mode);
            }

            /** The row count of last_result, with 'error_rows' adding its error. */
            private function answered(string $mode): int
            {
                if ($mode === 'error_rows') {
                    $this->last_error = 'Warning promoted to error';
                }
                return is_array($this->last_result) ? count($this->last_result) : 0;
            }

            /** S2: store an option row as WordPress would. */
            public function putOption(string $name, string $value, string $autoload = 'off'): void
            {
                $this->optionValues[$name]   = $value;
                $this->optionAutoload[$name] = $autoload;
            }

            /** TokenStateRepository's SQL for a stored cut-off, which the write must use. */
            private const STORED_VALUE_SQL = "IF(CHAR_LENGTH(option_value) BETWEEN 1 AND 18 AND option_value NOT REGEXP '[^0-9]', CAST(option_value AS SIGNED), 0)";

            /** As TokenStateRepository's STORED_CUT_OFF_SQL: 1 to 18 digits and nothing else, else 0. */
            public static function castSigned(?string $value): int
            {
                return preg_match('/^[0-9]{1,18}$/D', (string) $value) === 1 ? (int) $value : 0;
            }

            /**
             * S2: raiseCutOff()'s statement. Creates the row (with its
             * autoload) or raises it to GREATEST(stored as a number, new)
             * and sets autoload back to off, with MySQL's affected rows:
             * 1 inserted, 2 changed, 0 unchanged.
             */
            private function upsertOption(string $sql): int
            {
                $this->writes++;
                if (is_callable($this->beforeWrite)) {
                    ($this->beforeWrite)($this->writes);
                }
                $flat    = (string) preg_replace('/\s+/', ' ', $sql);
                $pattern = "~^INSERT INTO {$this->options} \(option_name, option_value, autoload\) VALUES \('([^']*)', (-?\d+), '([a-z]+)'\) "
                    . 'ON DUPLICATE KEY UPDATE option_value = GREATEST\(' . preg_quote(self::STORED_VALUE_SQL, '~') . ', (-?\d+)\), autoload = \'off\'$~';
                if (preg_match($pattern, trim($flat), $m) !== 1) {
                    throw new \LogicException('TokenStateWpdb: unrecognised options write: ' . $sql);
                }
                [$name, $value, $autoload, $greatest] = [$m[1], (int) $m[2], $m[3], (int) $m[4]];
                if (!isset($this->optionValues[$name])) {
                    $this->putOption($name, (string) $value, $autoload);
                    return 1;
                }
                $next     = (string) max(self::castSigned($this->optionValues[$name]), $greatest);
                $autoOff  = ($this->optionAutoload[$name] ?? 'off') === 'off';
                $this->optionAutoload[$name] = 'off';
                if ($next === $this->optionValues[$name] && $autoOff) {
                    return 0;
                }
                $this->optionValues[$name] = $next;
                return 2;
            }

            /**
             * H7: the three guarded statements UserMetaSwapRepository runs,
             * with MySQL's answers: INSERT … WHERE NOT EXISTS inserts only
             * when no row exists; UPDATE / DELETE touch only the rows their
             * guard matches (`meta_value <=> 'x'`, or `(meta_value = '' OR
             * meta_value IS NULL)`), and UPDATE counts only rows it CHANGED.
             * Returns the affected-row count. Anything else is a test error.
             */
            private function write(string $verb, string $sql): int
            {
                $this->writes++;
                if (is_callable($this->beforeWrite)) {
                    ($this->beforeWrite)($this->writes);
                }

                $lit = <<<'RE'
'((?:[^'\\]|\\.)*)'
RE;
                $sql = (string) preg_replace('/\s+/', ' ', $sql);

                if ($verb === 'INSERT') {
                    $pattern = '~SELECT (\d+), ' . $lit . ', ' . $lit . ' FROM DUAL WHERE NOT EXISTS \( ?SELECT 1 FROM '
                        . preg_quote($this->usermeta, '~') . ' WHERE user_id = (\d+) AND meta_key = ' . $lit . ' ?\)~';
                    if (preg_match($pattern, $sql, $m) !== 1) {
                        throw new \LogicException('TokenStateWpdb: unrecognised INSERT: ' . $sql);
                    }
                    $userId = (int) $m[1];
                    $key    = stripslashes($m[2]);
                    if ((int) $m[4] !== $userId || stripslashes($m[5]) !== $key) {
                        throw new \LogicException('TokenStateWpdb: the NOT EXISTS guard is not on the inserted pair: ' . $sql);
                    }
                    foreach ($this->rows as $row) {
                        if ($row['user_id'] === $userId && $row['meta_key'] === $key) {
                            return 0;
                        }
                    }
                    $this->put($userId, $key, stripslashes($m[3]));

                    return 1;
                }

                $set = null;
                if ($verb === 'UPDATE') {
                    if (preg_match('~ SET meta_value = ' . $lit . ' WHERE ~', $sql, $s) !== 1) {
                        throw new \LogicException('TokenStateWpdb: unrecognised UPDATE: ' . $sql);
                    }
                    $set = stripslashes($s[1]);
                }
                if (preg_match('~ WHERE user_id = (\d+) AND meta_key = ' . $lit . ' AND (.*)$~', $sql, $w) !== 1) {
                    throw new \LogicException('TokenStateWpdb: unrecognised ' . $verb . ': ' . $sql);
                }
                $userId = (int) $w[1];
                $key    = stripslashes($w[2]);
                $guard  = trim($w[3]);
                if ($guard === "(meta_value = '' OR meta_value IS NULL)") {
                    $matches = static fn(?string $v): bool => $v === null || $v === '';
                } elseif (preg_match('~^meta_value <=> ' . $lit . '$~', $guard, $g) === 1) {
                    $expected = stripslashes($g[1]);
                    $matches  = static fn(?string $v): bool => $v === $expected;
                } else {
                    throw new \LogicException('TokenStateWpdb: unrecognised guard: ' . $guard);
                }

                $affected = 0;
                foreach ($this->rows as $i => $row) {
                    if ($row['user_id'] !== $userId || $row['meta_key'] !== $key || !$matches($row['meta_value'])) {
                        continue;
                    }
                    if ($verb === 'DELETE') {
                        unset($this->rows[$i]);
                    } elseif ($row['meta_value'] === $set) {
                        continue;
                    } else {
                        $this->rows[$i]['meta_value'] = $set;
                    }
                    $affected++;
                }
                $this->rows = array_values($this->rows);

                return $affected;
            }

            /**
             * As core: run the query and hand back last_result, ignoring
             * what query() returned (H6 mutation controls only).
             *
             * @return mixed
             */
            public function get_results(string $sql)
            {
                $this->query($sql);

                return $this->last_result;
            }
        }
    }
}
