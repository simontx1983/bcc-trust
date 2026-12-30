<?php

declare(strict_types=1);

// CLI only. The plugin deploys ship scripts/ (scripts/.htaccess denies web
// access), so a request for this file must never run it.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

/**
 * The unit tests in several parts at the same time, on ONE machine.
 *
 *     php scripts/unit-tests-in-parts.php [parts, default 4]
 *
 * PHPUnit uses one processor core, and a CI machine has four. PHPUnit itself
 * says which tests there are. Whole files go to the parts, in PHPUnit's own
 * order, so a file keeps the neighbours it has today. Afterwards the tests that
 * ran are compared file by file with that list: a test that didn't run, or ran
 * twice, makes the whole thing red, just as a failing one does.
 */

$root  = dirname(__DIR__);
$parts = max(1, (int) ($argv[1] ?? 4));
$work  = sys_get_temp_dir() . '/bcc-unit-parts-' . bin2hex(random_bytes(6));
mkdir($work);
register_shutdown_function(static function () use ($work): void {
    $all = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($all as $entry) {
        $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }
    @rmdir($work);
});

$phpunit = [PHP_BINARY, $root . '/vendor/phpunit/phpunit/phpunit', '-c', $root . '/phpunit.xml.dist', '--colors=never'];

/** @param list<string> $command @param array<string, string> $env @return resource */
$start = static function (array $command, string $output, array $env = []) use ($root) {
    $process = proc_open($command, [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', $output, 'w'], ['redirect', 1]], $pipes, $root, $env + getenv());
    if (!is_resource($process)) {
        fwrite(STDERR, "Could not start PHPUnit.\n");
        exit(1);
    }

    return $process;
};

// ── which tests there are ───────────────────────────────────────────────────

$list = $work . '/list.xml';
if (proc_close($start([...$phpunit, '--list-tests-xml', $list], $work . '/list.txt')) !== 0 || !is_file($list)) {
    echo file_get_contents($work . '/list.txt');
    fwrite(STDERR, "PHPUnit could not list the tests.\n");
    exit(1);
}

$expected = [];
$weight   = [];
foreach ((new SimpleXMLElement($list, 0, true))->tests->testClass as $class) {
    $file            = (string) $class['file'];
    $expected[$file] = ($expected[$file] ?? 0) + count($class->testMethod);
    // A test in a PHP process of its own takes about forty times as long.
    $source        = (string) file_get_contents($file);
    $weight[$file] = $expected[$file] * (str_contains($source, '#[RunTestsInSeparateProcesses]') ? 40 : 1)
        + 40 * substr_count($source, '#[RunInSeparateProcess]');
}

// ── the parts ───────────────────────────────────────────────────────────────

$files = [];
$done  = 0;
foreach ($weight as $file => $w) {
    $files[min($parts - 1, intdiv($done * $parts, max(1, array_sum($weight))))][] = $file;
    $done += $w;
}

$running = [];
$began   = microtime(true);
foreach ($files as $part => $of) {
    $temp = "{$work}/temp-{$part}";
    mkdir($temp);
    $running[$part] = $start(
        [...$phpunit, "--cache-directory={$work}/cache-{$part}", "--log-junit={$work}/ran-{$part}.xml", ...$of],
        "{$work}/{$part}.txt",
        ['TMPDIR' => $temp, 'TMP' => $temp, 'TEMP' => $temp]
    );
}

$failed = false;
while ($running !== []) {
    foreach ($running as $part => $process) {
        $status = proc_get_status($process);
        if ($status['running']) {
            continue;
        }
        unset($running[$part]);
        proc_close($process);
        printf("\n── part %d of %d: %d files, %d s, exit code %d\n", $part + 1, count($files), count($files[$part]), microtime(true) - $began, $status['exitcode']);
        readfile("{$work}/{$part}.txt");
        $failed = $failed || $status['exitcode'] !== 0;
    }
    usleep(200_000);
}

// ── did every test run, once? ───────────────────────────────────────────────

$ran = [];
foreach (array_keys($files) as $part) {
    $log = "{$work}/ran-{$part}.xml";
    if (!is_file($log) || filesize($log) === 0) {
        continue;
    }
    // The class's own suite names its file; a test case names the file its method
    // is written in, which can be a shared one.
    foreach ((new SimpleXMLElement($log, 0, true))->xpath('//testsuite[@file]') ?: [] as $class) {
        $file       = (string) $class['file'];
        $ran[$file] = ($ran[$file] ?? 0) + count($class->xpath('.//testcase') ?: []);
    }
}
foreach ($expected + $ran as $file => $_) {
    if (($expected[$file] ?? 0) !== ($ran[$file] ?? 0)) {
        printf("NOT AS LISTED: %s has %d tests, %d ran\n", $file, $expected[$file] ?? 0, $ran[$file] ?? 0);
        $failed = true;
    }
}

printf("\n%s: %d tests listed, %d ran, in %d parts, %d s\n", $failed ? 'RED' : 'GREEN', array_sum($expected), array_sum($ran), count($files), microtime(true) - $began);
exit($failed || $expected === [] ? 1 : 0);
