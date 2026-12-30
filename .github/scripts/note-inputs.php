<?php

declare(strict_types=1);

/**
 * What one job of a CI run is running on, as one line of its log:
 *
 *   BCC-INPUTS {"job":"unit","base":"main","commit":"…","tree":"…","core":"…", …}
 *
 * ci.yml runs this in every test job right after PHP is set up and BEFORE the
 * first step that runs code from the pull request. same-inputs.php reads the
 * line back from GitHub's log when the pull request has been merged.
 *
 * Every job notes its own machine, because every job has one of its own.
 *
 * Run it from an empty folder: composer loads plugins from a vendor/ beside it.
 *
 * Usage: php <…>/note-inputs.php <job> <dir of bcc-trust> <dir of bcc-core>
 */

/** @return array<string, mixed> */
function bcc_ci_inputs(string $job, string $trust, string $core): array
{
    $extensions = [];
    foreach (get_loaded_extensions() as $name) {
        // info() also names the libraries behind an extension (ICU, ImageMagick,
        // GMP), which its version does not.
        ob_start();
        (new ReflectionExtension($name))->info();
        $info = (string) ob_get_clean();
        // These two describe the moment, not the machine: who else is loaded,
        // and how full the cache is. Their version is enough.
        $extensions[$name] = (phpversion($name) ?: '-')
            . (in_array($name, ['mysqlnd', 'Zend OPcache'], true) ? '' : ' ' . substr(hash('sha256', $info), 0, 12));
    }
    ksort($extensions);

    return [
        'job'        => $job,
        // The branch the pull request goes into; empty on main itself.
        'base'       => (string) getenv('GITHUB_BASE_REF'),
        'commit'     => bcc_ci_line(['git', '-C', $trust, 'rev-parse', 'HEAD']),
        'tree'       => bcc_ci_line(['git', '-C', $trust, 'rev-parse', 'HEAD^{tree}']),
        'core'       => bcc_ci_line(['git', '-C', $core, 'rev-parse', 'HEAD']),
        'image'      => bcc_ci_env('ImageOS') . ' ' . bcc_ci_env('ImageVersion') . ' ' . php_uname('m'),
        'php'        => PHP_VERSION,
        'extensions' => $extensions,
        'composer'   => bcc_ci_line(['composer', '--version', '--no-ansi']),
    ];
}

/** @param non-empty-list<string> $command the program, then its arguments */
function bcc_ci_line(array $command): string
{
    return bcc_ci_lines($command)[0] ?? throw new RuntimeException('an empty answer from: ' . implode(' ', $command));
}

/**
 * @param non-empty-list<string> $command
 * @return list<string>
 */
function bcc_ci_lines(array $command): array
{
    exec($command[0] . ' ' . implode(' ', array_map('escapeshellarg', array_slice($command, 1))), $out, $code);
    $said = array_values(array_filter($out, static fn (string $line): bool => $line !== ''));
    if ($code !== 0) {
        throw new RuntimeException("no answer (exit {$code}) from: " . implode(' ', $command));
    }
    return $said;
}

function bcc_ci_env(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException("{$name} is not set; is this a GitHub machine?");
    }
    return $value;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    [, $job, $trust, $core] = $_SERVER['argv'];
    $line = json_encode(bcc_ci_inputs($job, $trust, $core), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    echo "BCC-INPUTS {$line}\n";
}
