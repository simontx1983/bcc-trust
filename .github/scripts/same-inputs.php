<?php

declare(strict_types=1);

/**
 * Was this merge already tested, with exactly these inputs, by the run of its
 * pull request? Runs on main after a push; see the job `same-inputs` in ci.yml.
 *
 *   answer=same       every point below holds: main doesn't repeat the tests
 *   answer=different  a point doesn't hold, or can't be shown (GitHub gives no
 *                     answer, a log is gone): the full run
 *   (no answer)       this script itself broke: the run ends red, nothing deploys
 *
 * The proof is read from GitHub's own records and job logs, never from a file or
 * artifact. Which branch the run was for comes from GitHub's record of the pull
 * request; the note in the log only has to agree.
 *
 * A pull request that touches .github/ gets the full run. This script says so
 * itself, so a change in .github/ stands or falls with its review.
 *
 * bcc_ci_compare() decides and is what same-inputs.test.php tests;
 * bcc_ci_gather() only collects.
 */

require_once __DIR__ . '/note-inputs.php';

const BCC_CI_REPO    = 'simontx1983/bcc-trust';
const BCC_CI_MAX_AGE = 24 * 3600;
const BCC_CI_PULLS   = 'query($branch:String!){repository(owner:"simontx1983",name:"bcc-trust"){pullRequests(headRefName:$branch,first:20){totalCount '
    . 'nodes{number baseRefName createdAt mergeCommit{oid} '
    . 'timelineItems(first:1,itemTypes:[BASE_REF_CHANGED_EVENT,AUTOMATIC_BASE_CHANGE_SUCCEEDED_EVENT]){nodes{__typename}}}}}}';

/** Every job a pull request's run must have: name => key of its note, null = has no machine to compare. */
const BCC_CI_JOBS = [
    'Which bcc-core'                                         => null,
    'PHP unit tests'                                         => 'unit',
    'PHP static checks and controls'                         => 'static',
    'PHP integration tests (MySQL)'                          => 'mysql',
    'Verified-operator resolver mutation controls (MySQL)'   => 'controls-db',
    'NFT membership revocation mutation controls (MySQL)'    => 'controls-revocation',
    'PHP integration (MariaDB 11.8 — production engine)'     => 'mariadb',
    'PHP — PHPStan L8 · PHPUnit · guardrails'                => null,
    'PHP integration (MySQL)'                                => null,
];

/**
 * @param array<string, mixed> $f what bcc_ci_gather() found
 * @return string '' when every point holds, otherwise the first that doesn't
 */
function bcc_ci_compare(array $f): string
{
    $now = $f['now'];
    if (count($f['parents']) !== 2) {
        return 'this commit is not the merge of one pull request';
    }
    if ($f['parents'][0] !== $f['before']) {
        return 'more than one commit went into main at once';
    }
    if ($f['ci_tree_before'] !== $f['ci_tree_now']) {
        return 'the pull request changed .github/';
    }
    // The run used the .github/ of its own branch, merged with main's.
    if (!in_array($f['ci_tree_head'], $f['ci_trees_main'], true)) {
        return 'the pull request\'s branch has a .github/ that main never had';
    }

    $run = $f['run'];
    if ($run === null) {
        return 'no run of the pull request for the merged head';
    }
    $must = [
        'path'       => '.github/workflows/ci.yml',
        'event'      => 'pull_request',
        'head_sha'   => $f['parents'][1],
        'head_repo'  => BCC_CI_REPO,
        'status'     => 'completed',
        'conclusion' => 'success',
        'attempt'    => 1,
    ];
    foreach ($must as $key => $value) {
        if ($run[$key] !== $value) {
            return "the pull request's run: {$key} is " . json_encode($run[$key]) . ', must be ' . json_encode($value);
        }
    }
    $wrong = bcc_ci_target($f['pulls'], $f['head'], $run['started']);
    if ($wrong !== '') {
        return $wrong;
    }
    $age = $f['time'] - $run['started'];
    if ($age < 0 || $age > BCC_CI_MAX_AGE) {
        return 'the pull request\'s run is ' . round($age / 3600, 1) . ' hours old, the limit is ' . BCC_CI_MAX_AGE / 3600;
    }

    foreach (BCC_CI_JOBS as $name => $key) {
        if (($f['jobs'][$name] ?? null) !== 'success') {
            return "the pull request's run: job \"{$name}\" is " . ($f['jobs'][$name] ?? 'missing') . ', must be success';
        }
        if ($key === null) {
            continue;
        }
        $notes = $f['notes'][$name] ?? [];
        if (count($notes) !== 1) {
            return "job \"{$name}\" has " . count($notes) . ' notes of its inputs, must be one';
        }
        $note = $notes[0];
        foreach (['tree', 'core', 'image', 'php', 'composer'] as $what) {
            if (!is_string($note[$what] ?? null) || $note[$what] === '' || $note[$what] !== $now[$what]) {
                return "job \"{$name}\": {$what} was " . json_encode($note[$what] ?? null) . ', is now ' . json_encode($now[$what]);
            }
        }
        // A run of a pull request into another branch (a trial of many together)
        // proves nothing for main, even with the same head or the same tree.
        if (!in_array($note['base'] ?? null, ['proof/main-same', 'proof/main-red', 'proof/main-forged'], true)) { // PROOF
            return "job \"{$name}\": the pull request went into " . json_encode($note['base'] ?? null) . ', not into main';
        }
        if (($note['job'] ?? null) !== $key) {
            return "job \"{$name}\": the note belongs to another job";
        }
        if (!is_array($note['extensions'] ?? null) || $note['extensions'] === []) {
            return "job \"{$name}\": no PHP extensions noted";
        }
        foreach ($note['extensions'] as $extension => $version) {
            if (($now['extensions'][$extension] ?? null) !== $version) {
                return "job \"{$name}\": PHP extension {$extension} was {$version}, is now "
                    . ($now['extensions'][$extension] ?? 'not there');
            }
        }
    }

    return '';
}

/**
 * Was the run for main? Its record names only its own branch, so every pull
 * request that branch ever had must go into main and must have done so from the
 * start, and the one merged here must be older than the run.
 *
 * @param array{total: int, list: list<array{number: int, base: string, created: int, merge: string, moved: bool}>} $pulls
 * @param string $head the merge that is on main now
 */
function bcc_ci_target(array $pulls, string $head, int $started): string
{
    if ($pulls['list'] === [] || $pulls['total'] !== count($pulls['list'])) {
        return "GitHub shows {$pulls['total']} pull requests of the run's branch, " . count($pulls['list']) . ' of them readable';
    }
    $merged = 0;
    foreach ($pulls['list'] as $pull) {
        if ($pull['base'] !== 'proof/main-same') { // PROOF
            return "pull request {$pull['number']} of the run's branch goes into " . json_encode($pull['base']) . ', not into main';
        }
        if ($pull['moved']) {
            return "pull request {$pull['number']} of the run's branch did not go into main from the start";
        }
        if ($pull['merge'] === $head) {
            $merged++;
            if ($pull['created'] > $started) {
                return "pull request {$pull['number']} is younger than the run";
            }
        }
    }
    return $merged === 1 ? '' : "{$merged} pull requests of the run's branch were merged here, must be one";
}

/**
 * GitHub's answer to BCC_CI_PULLS.
 *
 * @param array<string, mixed> $answer
 * @return array{total: int, list: list<array{number: int, base: string, created: int, merge: string, moved: bool}>}
 */
function bcc_ci_pulls(array $answer): array
{
    $found = $answer['data']['repository']['pullRequests'];
    return ['total' => $found['totalCount'], 'list' => array_map(static fn (array $pull): array => [
        'number'  => $pull['number'],
        'base'    => $pull['baseRefName'],
        'created' => (int) strtotime($pull['createdAt']),
        'merge'   => (string) ($pull['mergeCommit']['oid'] ?? ''),
        'moved'   => $pull['timelineItems']['nodes'] !== [],
    ], $found['nodes'])];
}

/** One plain line for the log, whatever a note or a branch name contained. */
function bcc_ci_plain(string $text): string
{
    // "##[" begins a command to GitHub's machine, anywhere in a line.
    return str_replace('##[', '# [', preg_replace('/[^\x20-\x7E—·]+/u', ' ', $text) ?? 'the reason can\'t be printed');
}

/**
 * The notes in a job's log. Only a whole output line counts: GitHub also prints
 * the command itself, and a log can quote the line. A second one makes the
 * proof worthless, so all are returned.
 *
 * @return list<array<string, mixed>>
 */
function bcc_ci_notes(string $log): array
{
    preg_match_all('/^\x{FEFF}?\d{4}-\d\d-\d\dT[\d:.]+Z BCC-INPUTS (\{"job":"[a-z-]+","base":"[^"]*","commit":"[0-9a-f]{40}","tree":"[0-9a-f]{40}","core":"[0-9a-f]{40}",.*\})\r?$/mu', $log, $m);
    $notes = [];
    foreach ($m[1] as $json) {
        $note = json_decode($json, true);
        $notes[] = is_array($note) ? $note : [];
    }
    return $notes;
}

/**
 * The .github/ of each commit. A commit without one is left out.
 *
 * @param list<string> $commits
 * @return list<string>
 */
function bcc_ci_trees(string $trust, array $commits): array
{
    $trees = [];
    foreach ($commits as $commit) {
        array_push($trees, ...bcc_ci_lines(['git', '-C', $trust, 'ls-tree', '--object-only', $commit, '.github']));
    }
    return $trees;
}

/** @return array<string, mixed> */
function bcc_ci_gather(string $trust, string $core, string $before): array
{
    $git     = static fn (string ...$a): string => bcc_ci_line(['git', '-C', $trust, ...$a]);
    $parents = explode(' ', $git('rev-list', '--parents', '-n1', 'HEAD'));
    array_shift($parents);

    $facts = [
        'time'           => time() + (int) getenv('PROOF_AHEAD'), // PROOF
        'before'         => $before,
        'head'           => $git('rev-parse', 'HEAD'),
        'parents'        => $parents,
        'ci_tree_now'    => $git('rev-parse', 'HEAD:.github'),
        'ci_tree_before' => $parents === [] ? '' : $git('rev-parse', $parents[0] . ':.github'),
        'ci_tree_head'   => count($parents) !== 2 ? '' : bcc_ci_trees($trust, [$parents[1]])[0] ?? '',
        'ci_trees_main'  => count($parents) !== 2 ? [] : bcc_ci_trees($trust, bcc_ci_lines(
            ['git', '-C', $trust, 'rev-list', '--first-parent', $parents[0], '--', '.github']
        )),
        'now'            => bcc_ci_inputs('main', $trust, $core),
        'run'            => null,
        'pulls'          => ['total' => 0, 'list' => []],
        'jobs'           => [],
        'notes'          => [],
    ];
    if (count($parents) !== 2) {
        return $facts;
    }

    // The newest run for that head, green or not: an older green one doesn't
    // speak for a head that failed afterwards.
    $repo = 'repos/' . BCC_CI_REPO;
    $list = bcc_ci_github("{$repo}/actions/workflows/ci.yml/runs?event=pull_request&head_sha={$parents[1]}&per_page=1");
    $run  = $list['workflow_runs'][0] ?? null;
    if ($run === null) {
        return $facts;
    }
    $facts['run'] = [
        'url'        => (string) $run['html_url'],
        'path'       => $run['path'],
        'event'      => $run['event'],
        'head_sha'   => $run['head_sha'],
        'head_repo'  => $run['head_repository']['full_name'] ?? null,
        'status'     => $run['status'],
        'conclusion' => $run['conclusion'],
        'attempt'    => $run['run_attempt'],
        'started'    => (int) strtotime((string) $run['created_at']),
        'tested'     => $run['created_at'],
    ];
    $facts['pulls'] = bcc_ci_pulls(bcc_ci_github('graphql', false, ['branch' => (string) $run['head_branch'], 'query' => BCC_CI_PULLS]));

    $jobs = bcc_ci_github("{$repo}/actions/runs/{$run['id']}/jobs?per_page=100");
    foreach ($jobs['jobs'] as $job) {
        $facts['jobs'][$job['name']] = $job['conclusion'] ?? $job['status'];
        if ((BCC_CI_JOBS[$job['name']] ?? null) !== null && $job['conclusion'] === 'success') {
            // No log (too old, removed) is no proof, not a failure of GitHub.
            $log = bcc_ci_github("{$repo}/actions/jobs/{$job['id']}/logs", true);
            $facts['notes'][$job['name']] = $log === null ? [] : bcc_ci_notes($log);
        }
    }
    return $facts;
}

/** Something that would prove it can't be read. Not a fault of ours: the full run. */
final class BccCiNoProof extends RuntimeException
{
}

/**
 * A log has colour codes, and newer versions of gh refuse to pass those on, also
 * into a pipe. Here only this script reads them, so gh is told to allow it.
 *
 * @param array<string, string> $fields
 */
function bcc_ci_command(string $path, bool $log, array $fields = []): string
{
    $command = 'gh api ' . ($log ? '--allow-escape-sequences ' : '') . escapeshellarg($path);
    foreach ($fields as $key => $value) {
        $command .= ' -f ' . escapeshellarg("{$key}={$value}"); // -f: plain text, never a file
    }
    return $command;
}

/**
 * @param array<string, string> $fields
 * @return ($log is true ? string|null : array<string, mixed>)
 */
function bcc_ci_github(string $path, bool $log = false, array $fields = []): array|string|null
{
    $command = bcc_ci_command($path, $log, $fields);
    for ($try = 1; $try <= 3; $try++) {
        $pipes   = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', $error = (string) tempnam(sys_get_temp_dir(), 'gh'), 'w']], $pipes);
        $out     = $process === false ? '' : (string) stream_get_contents($pipes[1]);
        $code    = $process === false ? 1 : proc_close($process);
        $said    = (string) file_get_contents($error);
        unlink($error);
        if ($code === 0 && $log) {
            return $out;
        }
        if ($code === 0 && is_array($json = json_decode($out, true))) {
            return $json;
        }
        if ($log && preg_match('/HTTP (404|410)/', $said) === 1) {
            return null;
        }
        sleep($try);
    }
    throw new BccCiNoProof('GitHub gave no answer for ' . strtok($path, '?') . ': ' . trim($said));
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    [, $trust, $core, $before] = $_SERVER['argv'];
    try {
        $facts  = bcc_ci_gather($trust, $core, $before);
        $reason = bcc_ci_compare($facts);
    } catch (BccCiNoProof $e) {
        $reason = $e->getMessage();
    }

    if ($reason === '') {
        $text = "NOT TESTED AGAIN. Same inputs as the pull request's run, tested {$facts['run']['tested']}: {$facts['run']['url']}\n\n"
            . "tree {$facts['now']['tree']}, bcc-core {$facts['now']['core']}, {$facts['now']['image']}, "
            . "PHP {$facts['now']['php']}, {$facts['now']['composer']}, "
            . count($facts['now']['extensions']) . " PHP extensions\n";
    } else {
        $text = 'Tested again in full, because: ' . bcc_ci_plain($reason) . "\n";
    }
    echo $text;
    file_put_contents((string) getenv('GITHUB_STEP_SUMMARY'), $text, FILE_APPEND);
    file_put_contents((string) getenv('GITHUB_OUTPUT'), 'answer=' . ($reason === '' ? 'same' : 'different') . "\n", FILE_APPEND);
}
