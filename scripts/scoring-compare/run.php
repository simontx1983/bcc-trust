<?php

/**
 * Do two copies of the plugin calculate the same scores?
 *
 *   php scripts/scoring-compare/run.php <old folder> <new folder>
 *   php scripts/scoring-compare/run.php --control <folder>
 *
 * The first form compares every result, type included. The second changes each
 * config number by one step, one at a time, and fails for a number whose
 * change nobody notices: either it isn't read from config, or no made-up case
 * reaches it. See README.md.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** @return array<string, string>|string results, or what went wrong */
function snapshot(string $folder, ?string $change = null): array|string
{
    $command = [PHP_BINARY, __DIR__ . '/snapshot.php', $folder];
    if ($change !== null) {
        $command[] = $change;
    }
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', $log = (string) tempnam(sys_get_temp_dir(), 'bcc'), 'w']], $pipes);
    if ($process === false) {
        return 'could not start PHP';
    }
    $json = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit   = proc_close($process);
    $errors = trim((string) file_get_contents($log));
    unlink($log);
    $results = json_decode($json, true);

    // Any warning counts: a result calculated past a warning proves nothing.
    return $exit === 0 && $errors === '' && is_array($results) && $results !== [] ? $results : "exit {$exit}: " . substr($errors . $json, 0, 600);
}

/** @return list<string> the changes to try, as "NAME=json" */
function changes(int|float|array $value, string $name): array
{
    if (!is_array($value)) {
        $step = is_int($value) ? 1 : 0.01;

        return array_map(static fn (int|float $v): string => $name . '=' . json_encode($v, JSON_PRESERVE_ZERO_FRACTION), [$value + $step, $value - $step]);
    }

    return [];
}

/**
 * Every number in the config folder: label => the changes to try for it. In a
 * list, each value is a number of its own, and so is each key that is one.
 *
 * @return array<string, list<string>>
 */
function numbers(string $folder): array
{
    $code   = 'define("ABSPATH", "x"); $before = get_defined_constants(true)["user"]; require $argv[1];'
        . 'echo json_encode(array_diff_key(get_defined_constants(true)["user"], $before), JSON_PRESERVE_ZERO_FRACTION);';
    $json   = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(str_replace('"', "'", $code)) . ' ' . escapeshellarg($folder . '/includes/config.php'));
    $config = json_decode((string) $json, true, 16, JSON_THROW_ON_ERROR);
    $found  = [];
    foreach ($config as $name => $value) {
        if (is_int($value) || is_float($value)) {
            $found[$name] = changes($value, $name);
        }
        if (!is_array($value)) {
            continue;
        }
        foreach ($value as $key => $entry) {
            if (is_int($entry) || is_float($entry)) {
                $step = is_int($entry) ? 1 : 0.01;
                foreach ([$step, -$step] as $by) {
                    $found["{$name}[{$key}]"][] = $name . '=' . json_encode(array_replace($value, [$key => $entry + $by]), JSON_PRESERVE_ZERO_FRACTION | JSON_FORCE_OBJECT);
                }
            }
            if (is_int($key) && $key > 0 && !array_is_list($value)) {
                foreach ([1, -1] as $by) {
                    $moved = [];
                    foreach ($value as $k => $v) {
                        $moved[$k === $key ? $k + $by : $k] = $v;
                    }
                    $found["{$name}: border {$key}"][] = $name . '=' . json_encode($moved, JSON_PRESERVE_ZERO_FRACTION | JSON_FORCE_OBJECT);
                }
            }
        }
    }

    return $found;
}

[$first, $second] = [$argv[1] ?? '', $argv[2] ?? ''];
if ($first === '' || $second === '') {
    fwrite(STDERR, "usage: run.php <old folder> <new folder> | run.php --control <folder>\n");
    exit(2);
}

$folder = $first === '--control' ? $second : $first;
$before = snapshot($folder);
if (is_string($before)) {
    fwrite(STDERR, "{$folder}: {$before}\n");
    exit(2);
}

if ($first !== '--control') {
    $after = snapshot($second);
    if (is_string($after)) {
        fwrite(STDERR, "{$second}: {$after}\n");
        exit(2);
    }
    $different = array_keys(array_diff_assoc($before, $after) + array_diff_key($after, $before));
    foreach (array_slice($different, 0, 20) as $label) {
        echo "DIFFERENT {$label}: " . ($before[$label] ?? 'missing') . ' -> ' . ($after[$label] ?? 'missing') . "\n";
    }
    echo count($before) . ' results, ' . count($different) . " different\n";
    exit($different === [] ? 0 : 1);
}

/** @var array<string, string> $skip name pattern => why nothing here reaches it */
$skip    = require __DIR__ . '/not-covered.php';
$used    = [];
$noticed = 0;
$missed  = [];
foreach (numbers($folder) as $label => $tries) {
    foreach (array_keys($skip) as $pattern) {
        if (fnmatch($pattern, $label, FNM_NOESCAPE)) {
            $used[$pattern] = true;
            continue 2;
        }
    }
    foreach ($tries as $change) {
        $changed = snapshot($folder, $change);
        // A crash is not a notice: it would hide a number nobody reads.
        if (is_string($changed)) {
            $missed[] = "{$label}: {$change}: {$changed}";
            continue 2;
        }
        if ($changed !== $before) {
            $noticed++;
            continue 2;
        }
    }
    $missed[] = $label;
}
foreach ($missed as $label) {
    echo "NOT NOTICED {$label}\n";
}
foreach (array_diff_key($skip, $used) as $pattern => $why) {
    $missed[] = $pattern;
    echo "NOTHING MATCHES {$pattern} in not-covered.php\n";
}
echo "{$noticed} numbers noticed, " . count($missed) . " problems\n";
exit($missed === [] && $noticed > 0 ? 0 : 1);
