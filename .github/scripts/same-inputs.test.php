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
    'head'           => $sha('e'),
    'parents'        => [$sha('1'), $sha('2')],
    'ci_tree_now'    => $sha('c'),
    'ci_tree_before' => $sha('c'),
    'ci_tree_head'   => $sha('c'),
    'ci_trees_main'  => [$sha('c'), $sha('8')],
    // This machine has every job's extensions, a job only its own.
    'now'            => ['extensions' => ['gmp' => '8.5.14 abc', 'intl' => '8.5.14 def']] + $note,
    'run'            => [
        'url' => 'u', 'path' => '.github/workflows/ci.yml', 'event' => 'pull_request', 'head_sha' => $sha('2'),
        'head_repo' => 'simontx1983/bcc-trust', 'status' => 'completed', 'conclusion' => 'success',
        'attempt' => 1, 'started' => 1_800_000_000 - 3600, 'tested' => 't',
    ],
    'pulls'          => ['total' => 1, 'list' => [
        ['number' => 7, 'base' => 'main', 'created' => 1_800_000_000 - 100 * 3600, 'merge' => $sha('e'), 'moved' => false],
    ]],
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
$refuse('its branch has a .github/ of its own', 'main never had', static function (&$f) use ($sha) { $f['ci_tree_head'] = $sha('d'); });
$refuse('its branch has none', 'main never had', static function (&$f) { $f['ci_tree_head'] = ''; });
$behind = $good;
$behind['ci_tree_head'] = $sha('8');
$check('its branch has an older .github/ of main', bcc_ci_compare($behind) === '', bcc_ci_compare($behind));
$refuse('no run', 'no run', static function (&$f) { $f['run'] = null; });
$refuse('another workflow file', 'path is', static function (&$f) { $f['run']['path'] = '.github/workflows/other.yml'; });
$refuse('a run by hand', 'event is', static function (&$f) { $f['run']['event'] = 'workflow_dispatch'; });
$refuse('another head', 'head_sha is', static function (&$f) use ($sha) { $f['run']['head_sha'] = $sha('3'); });
$refuse('a fork', 'head_repo is', static function (&$f) { $f['run']['head_repo'] = 'someone/bcc-trust'; });
$refuse('a deleted fork', 'head_repo is', static function (&$f) { $f['run']['head_repo'] = null; });
$refuse('still running', 'status is', static function (&$f) { $f['run']['status'] = 'in_progress'; });
$refuse('red', 'conclusion is', static function (&$f) { $f['run']['conclusion'] = 'failure'; });
$refuse('green only at the second try', 'attempt is', static function (&$f) { $f['run']['attempt'] = 2; });
$refuse('no pull request of that branch', '0 pull requests', static function (&$f) { $f['pulls'] = ['total' => 0, 'list' => []]; });
$refuse('more pull requests than one page', '21 pull requests', static function (&$f) { $f['pulls']['total'] = 21; });
$refuse('the pull request went into another branch', 'goes into "trial"', static function (&$f) { $f['pulls']['list'][0]['base'] = 'trial'; });
$refuse('its target was changed', 'from the start', static function (&$f) { $f['pulls']['list'][0]['moved'] = true; });
$second = static fn (array $change): callable => static function (&$f) use ($change, $sha) {
    $f['pulls']['total']  = 2;
    $f['pulls']['list'][] = $change + ['number' => 8, 'merge' => $sha('f')] + $f['pulls']['list'][0];
};
$refuse('a second one of that branch, into another branch', '8 of the run', $second(['base' => 'trial']));
$refuse('a second one of that branch, its target changed', '8 of the run', $second(['moved' => true]));
$refuse('the run is of another branch than the merged pull request', '0 pull requests of the run', static function (&$f) use ($sha) { $f['pulls']['list'][0]['merge'] = $sha('f'); });
$refuse('merge not recorded yet', '0 pull requests of the run', static function (&$f) { $f['pulls']['list'][0]['merge'] = ''; });
$refuse('the pull request is younger than the run', 'younger', static function (&$f) { $f['pulls']['list'][0]['created'] = $f['run']['started'] + 1; });
$older = $good;
$second(['created' => 1_700_000_000])($older);
$check('an earlier pull request of that branch, also into main', bcc_ci_compare($older) === '', bcc_ci_compare($older));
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

// Without the option, newer versions of gh refuse a log because of its colour
// codes, and every merge would get the full run.
$check('a log is asked for with its colour codes', str_starts_with(bcc_ci_command('x/logs', true), 'gh api --allow-escape-sequences '));
$check('a record is asked for plainly', bcc_ci_command('x', false) === 'gh api ' . escapeshellarg('x'));

$check('a field is sent as plain text', bcc_ci_command('graphql', false, ['branch' => '@a']) === 'gh api ' . escapeshellarg('graphql') . ' -f ' . escapeshellarg('branch=@a'));

// GitHub's answer about the pull requests, shortened from a real one.
$pull   = static fn (string $merge, string $events): string => '{"number":7,"baseRefName":"main","createdAt":"2026-12-29T22:48:55Z","mergeCommit":' . $merge . ',"timelineItems":{"nodes":[' . $events . ']}}';
$answer = static fn (string $nodes): array => bcc_ci_pulls(json_decode('{"data":{"repository":{"pullRequests":{"totalCount":3,"nodes":[' . $nodes . ']}}}}', true));
$check('a pull request as GitHub sends it', $answer($pull('{"oid":"abc"}', '')) === ['total' => 3, 'list' => [['number' => 7, 'base' => 'main', 'created' => 1798584535, 'merge' => 'abc', 'moved' => false]]], (string) json_encode($answer($pull('{"oid":"abc"}', ''))));
$check('one whose target was changed, not merged', array_intersect_key($answer($pull('null', '{"__typename":"BaseRefChangedEvent"}'))['list'][0], ['merge' => 0, 'moved' => 0]) === ['merge' => '', 'moved' => true]);
$check('the question asks for every change of the target', str_contains(BCC_CI_PULLS, '[BASE_REF_CHANGED_EVENT,AUTOMATIC_BASE_CHANGE_SUCCEEDED_EVENT]'));

// What a note or a branch name contains never begins a line or a command.
$check('a reason stays one plain line', bcc_ci_plain("a\r\n::b ##[c]\e[1m \u{202E}— d") === 'a ::b # [c] [1m  — d', bcc_ci_plain("a\r\n::b ##[c]\e[1m \u{202E}— d"));
$check('a reason with broken characters', bcc_ci_plain("a\xFF\n::b") === 'the reason can\'t be printed');
$check('the reason is printed plain', str_contains((string) file_get_contents(__DIR__ . '/same-inputs.php'), "'Tested again in full, because: ' . bcc_ci_plain(\$reason)"));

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
$closing('an unknown answer, all passed', false, 'push', 'maybe', $results('success', 'success'));
$closing('by hand, all skipped', false, 'workflow_dispatch', '', $results('skipped', 'skipped'));
$closing('no jobs reported', false, 'push', 'same', []);
foreach ($tests as $job) {
    foreach (['skipped', 'failure', 'cancelled'] as $result) {
        $closing("different, {$job} {$result}", false, 'push', 'different', [$job => $result] + $results('success', 'success'));
    }
    $closing("same, {$job} failed", false, 'push', 'same', [$job => 'failure'] + $results('success', 'skipped'));
}

// The script itself: what decides is how it ends. bcc-core is a small local
// repository here, so nothing asks the network.
$core = sys_get_temp_dir() . '/bcc-core-' . bin2hex(random_bytes(6));
bcc_ci_line(['git', 'init', '--initial-branch=main', $core]);
bcc_ci_line(['git', '-C', $core, '-c', 'user.name=t', '-c', 'user.email=t@localhost', '-c', 'commit.gpgsign=false', 'commit', '--allow-empty', '-m', 'one']);
$at   = bcc_ci_line(['git', '-C', $core, 'rev-parse', 'HEAD']);
$ends = static function (string $name, int $exit, string $says, string $attempt, string $used, array $all, string $from) use ($check): void {
    $needs = array_map(static fn (string $result): array => ['result' => $result, 'outputs' => []], $all);
    $needs['inputs']['outputs'] = ['core' => $used];
    $env = [
        'EVENT' => 'push', 'ANSWER' => 'same', 'NEEDS' => (string) json_encode($needs), 'GITHUB_RUN_ATTEMPT' => $attempt,
        'GIT_CONFIG_COUNT' => '1', 'GIT_CONFIG_KEY_0' => "url.{$from}.insteadOf", 'GIT_CONFIG_VALUE_0' => 'https://github.com/simontx1983/bcc-core.git',
    ] + getenv();
    $process = proc_open([PHP_BINARY, __DIR__ . '/main-result.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);
    $said    = $process === false ? '' : (string) stream_get_contents($pipes[1]);
    $code    = $process === false ? -1 : proc_close($process);
    $check("main-result.php: {$name}", $code === $exit && str_contains($said, $says), "exit {$code}: {$said}");
};
$same = $results('success', 'skipped');
$ends('green ends with 0', 0, 'Main is tested.', '1', $sha('b'), $same, $core);
$ends('red ends with 1', 1, 'php is failure', '1', $at, ['php' => 'failure'] + $same, $core);
$ends('repeated, bcc-core still there', 0, 'Main is tested.', '2', $at, $same, $core);
$ends('repeated, bcc-core has moved', 1, 'Re-run all jobs', '2', $sha('b'), $same, $core);
$ends("repeated, bcc-core can't be read", 1, 'could not read', '2', $at, $same, $core . '-nowhere');

// Which .github/ main has had, in a small repository: "own" is a change that
// main got only together with the commit that takes it back.
$repo = sys_get_temp_dir() . '/bcc-trust-' . bin2hex(random_bytes(6));
bcc_ci_line(['git', 'init', '--initial-branch=main', $repo]);
$in  = static fn (string ...$a): array => bcc_ci_lines(['git', '-C', $repo, '-c', 'user.name=t', '-c', 'user.email=t@localhost', '-c', 'commit.gpgsign=false', '-c', 'core.autocrlf=false', ...$a]);
$put = static function (string $text) use ($repo, $in): string {
    is_dir("{$repo}/.github") || mkdir("{$repo}/.github");
    file_put_contents("{$repo}/.github/x", $text);
    $in('add', '.');
    $in('commit', '-m', $text);
    return $in('rev-parse', 'HEAD')[0];
};
$in('commit', '--allow-empty', '-m', 'none yet');
$bare  = $in('rev-parse', 'HEAD')[0];
$old   = $put('old');
$today = $put('today');
$in('checkout', '-b', 'branch');
$own = $put('own');
$put('today');
$in('checkout', 'main');
$in('merge', '--no-ff', '-m', 'merge', 'branch');
$had = bcc_ci_trees($repo, $in('rev-list', '--first-parent', 'main', '--', '.github'));
$of  = static fn (string $commit): string => bcc_ci_trees($repo, [$commit])[0] ?? '';
$check('.github/ of main: today\'s and the old one', count($had) === 2 && in_array($of($today), $had, true) && in_array($of($old), $had, true), (string) json_encode($had));
$check('.github/ of main: not the one of a branch', $of($own) !== '' && !in_array($of($own), $had, true));
$check('.github/ of a commit without one', $of($bare) === '');
try {
    $got = json_encode(bcc_ci_trees($repo, [$sha('0')]));
} catch (RuntimeException $e) {
    $got = 'refused';
}
$check('a command that failed is never an answer', $got === 'refused', (string) $got);
$check('the history is asked for along main only', substr_count((string) file_get_contents(__DIR__ . '/same-inputs.php'), "'rev-list', '--first-parent', \$parents[0], '--', '.github'") === 1);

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
// The conditions themselves. A required check that is skipped counts as passed at
// GitHub, so each of these lines, changed a little, could let untested code pass.
$has = static function (string $id, string $what, string $line) use (&$text, $check): void {
    $check("ci.yml: {$id}: {$what}", substr_count("\n" . ($text[$id] ?? ''), "\n{$line}\n") === 1);
};
$run      = "(github.event_name != 'push' || needs.same-inputs.outputs.answer == 'different') }}";
$required = [
    'php'         => ['PHP — PHPStan L8 · PHPUnit · guardrails', 'same-inputs, php-unit, php-static',
        '          if [ "$UNIT" != "success" ] || [ "$STATIC" != "success" ]; then',
        ['UNIT' => 'php-unit', 'STATIC' => 'php-static']],
    'integration' => ['PHP integration (MySQL)', 'same-inputs, integration-mysql',
        '          [ "$MYSQL" = "success" ] || { echo "::error::It must end in success. See that job."; exit 1; }',
        ['MYSQL' => 'integration-mysql']],
];
foreach ($required as $id => [$jobName, $waitsFor, $must, $env]) {
    $has($id, 'carries the required name', "    name: {$jobName}");
    $has($id, 'always runs on a pull request', "    if: \${{ always() && {$run}");
    $has($id, 'waits for its tests', "    needs: [{$waitsFor}]");
    $has($id, 'accepts only success', $must);
    foreach ($env as $variable => $from) {
        $has($id, "reads the result of {$from}", "          {$variable}: \${{ needs.{$from}.result }}");
    }
}
$has('main-result', 'always runs on main', "    if: \${{ always() && github.event_name != 'pull_request' }}");
$has('main-result', 'reads all results', '          NEEDS: ${{ toJSON(needs) }}');
$has('main-result', 'reads the answer', '          ANSWER: ${{ needs.same-inputs.outputs.answer }}');
$has('main-result', 'decides with its script', '        run: php .github/scripts/main-result.php');
$has('same-inputs', "has main's whole history", '          fetch-depth: 0');
$has('same-inputs', 'compares only on a push to main', "    if: github.event_name == 'push'");
foreach (array_filter(BCC_CI_JOBS) as $jobName => $key) {
    $id = (string) array_search($jobName, $name, true);
    $has($id, 'runs on a pull request, whatever happened before it', "    if: \${{ !cancelled() && {$run}");
    $has($id, 'waits for the bcc-core commit', '    needs: [inputs, same-inputs]');
    $has($id, "never falls back to bcc-core's main", "          ref: \${{ needs.inputs.outputs.core || 'bcc-core-commit-unknown' }}");
}
// The closing jobs have no step that may be skipped, and none that refuses softly.
foreach (['php', 'integration', 'main-result'] as $id) {
    $job = $text[$id] ?? '';
    $check("ci.yml: {$id}: every step runs, and a refusal is exit 1", $job !== ''
        && preg_match_all('/^\s*(?:- )?if:/m', $job) === 1
        && !str_contains($job, 'exit 0') && !str_contains($job, '|| true')
        && ($id === 'main-result' || substr_count($job, 'exit 1') === 1));
}
$check('ci.yml: nothing is allowed to fail quietly', !str_contains($yml, 'continue-on-error'));
$check('ci.yml: only the comparison may read other runs', substr_count($yml, 'actions: read') === 1 && substr_count($yml, 'pull-requests: read') === 1 && !str_contains($yml, ': write'));
$has('inputs', 'a run by hand is for main only', '          if [ "$GITHUB_EVENT_NAME" = workflow_dispatch ] && [ "$GITHUB_REF" != refs/heads/main ]; then');
$check('ci.yml: inputs: a run by hand elsewhere is red, not skipped', str_contains($text['inputs'] ?? '', 'by its pull request"; exit 1') && !str_contains($text['inputs'] ?? '', ' if: '));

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
