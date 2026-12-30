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
 * The proof must not be something the tested code can write. So it is read from
 * GitHub's own records and job logs, never from a file or artifact, and a pull
 * request that touches .github/ (this script, ci.yml) always gets the full run.
 *
 * bcc_ci_compare() decides and is what same-inputs.test.php tests;
 * bcc_ci_gather() only collects.
 */

require_once __DIR__ . '/note-inputs.php';

const BCC_CI_REPO    = 'simontx1983/bcc-trust';
const BCC_CI_MAX_AGE = 24 * 3600;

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

/** @return array<string, mixed> */
function bcc_ci_gather(string $trust, string $core, string $before): array
{
    $git     = static fn (string ...$a): string => bcc_ci_line(['git', '-C', $trust, ...$a]);
    $parents = explode(' ', $git('rev-list', '--parents', '-n1', 'HEAD'));
    array_shift($parents);

    $facts = [
        'time'           => time() + (int) getenv('PROOF_AHEAD'), // PROOF
        'before'         => $before,
        'parents'        => $parents,
        'ci_tree_now'    => $git('rev-parse', 'HEAD:.github'),
        'ci_tree_before' => $parents === [] ? '' : $git('rev-parse', $parents[0] . ':.github'),
        'now'            => bcc_ci_inputs('main', $trust, $core),
        'run'            => null,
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
 */
function bcc_ci_command(string $path, bool $log): string
{
    return 'gh api ' . ($log ? '--allow-escape-sequences ' : '') . escapeshellarg($path);
}

/** @return ($log is true ? string|null : array<string, mixed>) */
function bcc_ci_github(string $path, bool $log = false): array|string|null
{
    $command = bcc_ci_command($path, $log);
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
        $text = "Tested again in full, because: {$reason}\n";
    }
    echo $text;
    file_put_contents((string) getenv('GITHUB_STEP_SUMMARY'), $text, FILE_APPEND);
    file_put_contents((string) getenv('GITHUB_OUTPUT'), 'answer=' . ($reason === '' ? 'same' : 'different') . "\n", FILE_APPEND);
}
