<?php

declare(strict_types=1);

/**
 * Tests same-inputs.php: one case where every point holds, then one case per
 * point that must refuse. And three rules about ci.yml that keep it honest.
 *
 * Usage: php .github/scripts/same-inputs.test.php (from anywhere, no network)
 */

require_once __DIR__ . '/same-inputs.php';
require_once __DIR__ . '/main-result.php';

$failed = 0;
$check  = static function (string $name, bool $ok, string $got = '') use (&$failed): void {
    echo $ok ? 'ok   ' : 'FAIL ', $name, $ok ? '' : " (got: {$got})", "\n";
    $failed += $ok ? 0 : 1;
};

$sha  = static fn (string $c): string => str_repeat($c, 40);
$note = [
    'tree' => $sha('a'), 'core' => $sha('b'), 'image' => 'ubuntu26 20261214.36.1 x86_64',
    'php'  => '8.5.14', 'composer' => 'Composer version 2.11.4', 'extensions' => ['gmp' => '8.5.14 abc'],
];
$good = [
    'time'           => 1_800_000_000,
    'before'         => $sha('1'),
    'parents'        => [$sha('1'), $sha('2')],
    'ci_tree_now'    => $sha('c'),
    'ci_tree_before' => $sha('c'),
    // This machine has every job's extensions, a job only its own.
    'now'            => ['extensions' => ['gmp' => '8.5.14 abc', 'intl' => '8.5.14 def']] + $note,
    'run'            => [
        'url' => 'u', 'path' => '.github/workflows/ci.yml', 'event' => 'pull_request', 'head_sha' => $sha('2'),
        'head_repo' => 'simontx1983/bcc-trust', 'status' => 'completed', 'conclusion' => 'success',
        'attempt' => 1, 'started' => 1_800_000_000 - 3600, 'tested' => 't',
    ],
    'jobs'           => array_fill_keys(array_keys(BCC_CI_JOBS), 'success'),
    'notes'          => [],
];
foreach (array_filter(BCC_CI_JOBS) as $name => $key) {
    $good['notes'][$name] = [['job' => $key, 'base' => 'main', 'commit' => $sha('9')] + $note];
}

$check('everything the same', bcc_ci_compare($good) === '', bcc_ci_compare($good));

$refuse = static function (string $name, string $because, callable $change) use ($good, $check): void {
    $facts = $good;
    $change($facts);
    $got = bcc_ci_compare($facts);
    $check($name, $got !== '' && str_contains($got, $because), $got);
};
$mysql = 'PHP integration tests (MySQL)';

$refuse('a plain commit', 'not the merge of one', static function (&$f) { $f['parents'] = [$f['before']]; });
$refuse('a merge of three', 'not the merge of one', static function (&$f) use ($sha) { $f['parents'][] = $sha('3'); });
$refuse('two merges in one push', 'more than one commit', static function (&$f) use ($sha) { $f['before'] = $sha('0'); });
$refuse('the pull request changed .github/', 'changed .github/', static function (&$f) use ($sha) { $f['ci_tree_before'] = $sha('d'); });
$refuse('no run', 'no run', static function (&$f) { $f['run'] = null; });
$refuse('another workflow file', 'path is', static function (&$f) { $f['run']['path'] = '.github/workflows/other.yml'; });
$refuse('a run by hand', 'event is', static function (&$f) { $f['run']['event'] = 'workflow_dispatch'; });
$refuse('another head', 'head_sha is', static function (&$f) use ($sha) { $f['run']['head_sha'] = $sha('3'); });
$refuse('a fork', 'head_repo is', static function (&$f) { $f['run']['head_repo'] = 'someone/bcc-trust'; });
$refuse('a deleted fork', 'head_repo is', static function (&$f) { $f['run']['head_repo'] = null; });
$refuse('still running', 'status is', static function (&$f) { $f['run']['status'] = 'in_progress'; });
$refuse('red', 'conclusion is', static function (&$f) { $f['run']['conclusion'] = 'failure'; });
$refuse('green only at the second try', 'attempt is', static function (&$f) { $f['run']['attempt'] = 2; });
$refuse('older than 24 hours', 'hours old', static function (&$f) { $f['run']['started'] = $f['time'] - 24 * 3600 - 1; });
$refuse('from the future', 'hours old', static function (&$f) { $f['run']['started'] = $f['time'] + 1; });
foreach (array_keys(BCC_CI_JOBS) as $name) {
    $refuse("job missing: {$name}", 'missing', static function (&$f) use ($name) { unset($f['jobs'][$name]); });
    $refuse("job skipped: {$name}", 'is skipped', static function (&$f) use ($name) { $f['jobs'][$name] = 'skipped'; });
}
foreach (array_keys(array_filter(BCC_CI_JOBS)) as $name) {
    $refuse("no note: {$name}", '0 notes', static function (&$f) use ($name) { unset($f['notes'][$name]); });
}
$refuse('two notes in one log', '2 notes', static function (&$f) use ($mysql) { $f['notes'][$mysql][] = $f['notes'][$mysql][0]; });
$refuse('a green run into another branch, same head and tree', 'not into main', static function (&$f) {
    foreach ($f['notes'] as &$notes) { $notes[0]['base'] = 'trial-base'; }
});
$refuse('the branch not noted', 'not into main', static function (&$f) use ($mysql) { unset($f['notes'][$mysql][0]['base']); });
$refuse('no branch noted', 'not into main', static function (&$f) use ($mysql) { $f['notes'][$mysql][0]['base'] = ''; });
$refuse("another job's note", 'another job', static function (&$f) use ($mysql) { $f['notes'][$mysql][0]['job'] = 'unit'; });
foreach (['tree', 'core', 'image', 'php', 'composer'] as $what) {
    $refuse("another {$what}", "{$what} was", static function (&$f) use ($mysql, $what) { $f['notes'][$mysql][0][$what] = 'x'; });
    $refuse("{$what} not noted", "{$what} was null", static function (&$f) use ($mysql, $what) { unset($f['notes'][$mysql][0][$what]); });
    $refuse("{$what} empty on both sides", "{$what} was", static function (&$f) use ($what) {
        $f['now'][$what] = '';
        foreach ($f['notes'] as &$notes) { $notes[0][$what] = ''; }
    });
}
$refuse('another version of an extension', 'extension gmp was', static function (&$f) use ($mysql) { $f['notes'][$mysql][0]['extensions']['gmp'] = '8.5.13 abc'; });
$refuse('an extension that is gone', 'not there', static function (&$f) use ($mysql) { $f['notes'][$mysql][0]['extensions']['old'] = '1'; });
$refuse('no extensions noted', 'no PHP extensions', static function (&$f) use ($mysql) { $f['notes'][$mysql][0]['extensions'] = []; });

// Reading the note from a log.
$json = json_encode(['job' => 'unit', 'base' => 'main', 'commit' => $sha('9')] + $note, JSON_UNESCAPED_SLASHES);
$line = "2026-12-28T20:05:08.2042910Z BCC-INPUTS {$json}";
$is   = static fn (string $name, string $log, int $count) => $check($name, count(bcc_ci_notes($log)) === $count, (string) count(bcc_ci_notes($log)));
$is('the line', "2026-12-28T20:05:08.1Z one\n{$line}\n2026-12-28T20:05:08.3Z two\n", 1);
$is('the line, Windows line ends', "{$line}\r\n", 1);
$is('the printed command', "2026-12-28T20:05:08.2Z \e[36;1mphp note-inputs.php unit # BCC-INPUTS {$json}\e[0m\n", 0);
$is('the printed script', '2026-12-28T20:05:08.2Z echo "BCC-INPUTS {$line}\n";', 0);
$is('quoted inside another line', "2026-12-28T20:05:08.2Z a test says BCC-INPUTS {$json}\n", 0);
$is('without a time', "BCC-INPUTS {$json}\n", 0);
$is('short values', "2026-12-28T20:05:08.2Z BCC-INPUTS {\"job\":\"unit\",\"base\":\"main\",\"commit\":\"abc\",\"tree\":\"abc\",\"core\":\"abc\"}\n", 0);
$is('a second line later on', "{$line}\n{$line}\n", 2);

// The closing job on main.
$tests   = ['php-unit', 'php-static', 'php', 'integration-mysql', 'integration', 'mutation-controls-db', 'mutation-controls-revocation', 'integration-mariadb'];
$results = static fn (string $compare, string $rest): array => ['inputs' => 'success', 'same-inputs' => $compare] + array_fill_keys($tests, $rest);
$closing = static function (string $name, bool $green, string $event, string $answer, array $all) use ($check): void {
    $why = bcc_ci_main_result($event, $answer, $all);
    $check("closing job: {$name}", ($why === '') === $green, $why);
};
$closing('same, all skipped', true, 'push', 'same', $results('success', 'skipped'));
$closing('different, all passed', true, 'push', 'different', $results('success', 'success'));
$closing('by hand, all passed', true, 'workflow_dispatch', '', $results('skipped', 'success'));
$closing('the comparison broke, all skipped', false, 'push', '', $results('failure', 'skipped'));
$closing('the comparison broke, all passed', false, 'push', '', $results('failure', 'success'));
$closing('the comparison was skipped', false, 'push', '', $results('skipped', 'skipped'));
$closing('same, but the comparison failed', false, 'push', 'same', $results('failure', 'skipped'));
$closing('an unknown answer', false, 'push', 'maybe', $results('success', 'skipped'));
$closing('by hand, all skipped', false, 'workflow_dispatch', '', $results('skipped', 'skipped'));
$closing('no jobs reported', false, 'push', 'same', []);
foreach ($tests as $job) {
    foreach (['skipped', 'failure', 'cancelled'] as $result) {
        $closing("different, {$job} {$result}", false, 'push', 'different', [$job => $result] + $results('success', 'success'));
    }
    $closing("same, {$job} failed", false, 'push', 'same', [$job => 'failure'] + $results('success', 'skipped'));
}

// Rules about ci.yml. Read as text: PHP has no YAML reader.
$yml  = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__) . '/workflows/ci.yml'));
$jobs = preg_split('/^  (?=[a-z][a-z-]*:$)/m', explode("\njobs:\n", $yml, 2)[1] ?? '');
$name = $needs = $text = [];
foreach ($jobs === false ? [] : $jobs as $job) {
    if (preg_match('/\A([a-z-]+):\n(?:.*\n)*?    name: (.+)\n/', $job, $m) === 1) {
        $name[$m[1]]  = $m[2];
        $text[$m[1]]  = $job;
        $needs[$m[1]] = preg_match('/^    needs: \[(.+)\]$/m', $job, $n) === 1 ? explode(', ', $n[1]) : [];
    }
}
$onlyOnMain = ['same-inputs', 'main-result'];
$expected   = array_values(array_diff_key($name, array_flip($onlyOnMain)));
$known      = array_keys(BCC_CI_JOBS);
sort($expected);
sort($known);
$check('ci.yml: same-inputs.php knows every job of a pull request', $expected === $known, implode(' | ', array_merge(array_diff($expected, $known), array_diff($known, $expected))));
$listed = $needs['main-result'] ?? [];
$all    = array_values(array_diff(array_keys($name), ['main-result']));
sort($listed);
sort($all);
$check('ci.yml: the closing job waits for every other job', $all !== [] && $listed === $all, implode(' | ', array_diff($all, $listed)));
foreach (array_filter(BCC_CI_JOBS) as $jobName => $key) {
    $job  = $text[(string) array_search($jobName, $name, true)] ?? '';
    $noteAt    = strpos($job, "note-inputs.php\" {$key} ");
    $installAt = strpos($job, 'composer install');
    $check("ci.yml: {$key} notes its inputs before anything of the pull request runs", $noteAt !== false && $installAt !== false && $noteAt < $installAt);
}

// A test that behaves differently on a pull request than on main would escape
// the comparison.
$plugin = dirname(__DIR__, 2);
$files  = glob($plugin . '/phpunit*.xml*') ?: [];
foreach (['tests', 'scripts'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$plugin}/{$dir}", FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = (string) $file;
    }
}
$found = array_filter($files, static fn (string $file): bool => preg_match('/GITHUB_(EVENT|REF|HEAD_REF|BASE_REF|SHA|RUN)/', (string) file_get_contents($file)) === 1);
$check('no test or script asks which kind of run it is in (' . count($files) . ' files read)', count($files) > 1000 && $found === [], implode(' ', $found));

echo $failed === 0 ? "ALL GREEN\n" : "RED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
