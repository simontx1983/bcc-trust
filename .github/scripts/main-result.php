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

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $needs   = json_decode((string) getenv('NEEDS'), true, 512, JSON_THROW_ON_ERROR);
    $results = array_map(static fn (array $job): string => (string) $job['result'], $needs);
    print_r($results);
    $why = bcc_ci_main_result((string) getenv('EVENT'), (string) getenv('ANSWER'), $results);
    echo $why === '' ? "Main is tested.\n" : "::error::Main is not tested: {$why}\n";
    exit($why === '' ? 0 : 1);
}
