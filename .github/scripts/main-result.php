<?php

declare(strict_types=1);

/**
 * Is main tested? The last job of a run on main; see `main-result` in ci.yml.
 * Green in two cases only: every job ran and passed, or the comparison said
 * "same" and every test job was skipped. Tested by same-inputs.test.php.
 */

/**
 * @param array<string, string> $results job id => success|failure|cancelled|skipped
 * @return string '' = green, otherwise why not
 */
function bcc_ci_main_result(string $event, string $answer, array $results): string
{
    $same = $event === 'push' && $answer === 'same';
    if (!$same && !($event === 'push' && $answer === 'different') && !($event === 'workflow_dispatch' && $answer === '')) {
        return "no usable answer from the comparison (event \"{$event}\", answer \"{$answer}\")";
    }
    if (count($results) < 10) {
        return 'only ' . count($results) . ' jobs reported';
    }
    foreach ($results as $job => $result) {
        $must = match (true) {
            $job === 'inputs'      => 'success',
            $job === 'same-inputs' => $event === 'push' ? 'success' : 'skipped',
            default                => $same ? 'skipped' : 'success',
        };
        if ($result !== $must) {
            return "{$job} is {$result}, must be {$must}";
        }
    }
    return '';
}

/**
 * "Re-run failed jobs" keeps the bcc-core commit that the first attempt read. So
 * a repeated run counts only while bcc-core's main is still there.
 *
 * @return string '' = still there, otherwise why not
 */
function bcc_ci_core_moved(string $used): string
{
    exec('git ls-remote https://github.com/simontx1983/bcc-core.git refs/heads/main', $out, $code);
    $now = substr($out[0] ?? '', 0, 40);
    if ($code !== 0 || strlen($now) !== 40) {
        return "could not read bcc-core's main";
    }
    return $now === $used ? '' : 'bcc-core has moved since this run began, use "Re-run all jobs"';
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $needs   = json_decode((string) getenv('NEEDS'), true, 512, JSON_THROW_ON_ERROR);
    $results = array_map(static fn (array $job): string => (string) $job['result'], $needs);
    print_r($results);
    $why = bcc_ci_main_result((string) getenv('EVENT'), (string) getenv('ANSWER'), $results);
    if ($why === '' && getenv('GITHUB_RUN_ATTEMPT') !== '1') {
        $why = bcc_ci_core_moved((string) ($needs['inputs']['outputs']['core'] ?? ''));
    }
    echo $why === '' ? "Main is tested.\n" : "::error::Main is not tested: {$why}\n";
    exit($why === '' ? 0 : 1);
}
