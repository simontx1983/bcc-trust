<?php

declare(strict_types=1);

/**
 * The unit tests in several parts at the same time, on ONE machine.
 *
 *     php .github/scripts/unit-tests-in-parts.php [parts, default 4]
 *
 * PHPUnit uses one processor core, and a CI machine has four. PHPUnit itself
 * says which tests there are. Whole files go to the parts, in PHPUnit's own
 * order, so a file keeps the neighbours it has today, and a new file needs no
 * entry anywhere. Afterwards the tests that ran are compared by name, data sets
 * included, with that list: a test that didn't run, or ran twice, makes the whole
 * thing red, just as a failing one does. So does a part that stops early or never
 * starts: its tests are missing.
 *
 * Where a part begins depends on how many tests the files have, so a new file can
 * move a later one into another part. A test that then turns red leans on something
 * an earlier file left behind: repair that test, not this script.
 */

$root  = dirname(__DIR__, 2);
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
    $file  = (string) $class['file'];
    $count = count($class->testMethod);
    foreach ($class->testMethod as $test) {
        $expected[] = (string) $test['id'];
    }
    // A test in a PHP process of its own takes about forty times as long.
    $source        = (string) file_get_contents($file);
    $weight[$file] = ($weight[$file] ?? 0) + $count * (str_contains($source, '#[RunTestsInSeparateProcesses]') ? 40 : 1)
        + 40 * substr_count($source, '#[RunInSeparateProcess]');
}
if ($expected === []) {
    fwrite(STDERR, "PHPUnit listed no tests.\n");
    exit(1);
}

// PHPUnit's list says nothing about a test file it finds no test in (its class
// has another name, or its only data provider breaks). A normal run is red then.
$failed = false;
foreach ((new SimpleXMLElement($root . '/phpunit.xml.dist', 0, true))->xpath('//testsuite/directory') ?: [] as $folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $entry) {
        if (str_ends_with($entry->getFilename(), 'Test.php') && !isset($weight[(string) $entry->getRealPath()])) {
            echo "NO TEST FOUND IN: {$entry->getPathname()}\n";
            $failed = true;
        }
    }
}

// ── the parts ───────────────────────────────────────────────────────────────

$files = [];
$done  = 0;
$total = max(1, array_sum($weight));
foreach ($weight as $file => $w) {
    // Relative to the plugin: hundreds of full paths don't fit on Windows.
    $files[min($parts - 1, intdiv($done * $parts, $total))][] = substr($file, strlen($root) + 1);
    $done += $w;
}
$files = array_values($files);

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

$ran     = [];
$skipped = 0;
foreach (array_keys($files) as $part) {
    $log = "{$work}/ran-{$part}.xml";
    if (!is_file($log) || filesize($log) === 0) {
        continue;
    }
    foreach ((new SimpleXMLElement($log, 0, true))->xpath('//testcase') ?: [] as $test) {
        // `testX with data set "a"` and `testX with data set #0` are `testX#a` and `testX#0` in the list.
        $ran[]    = $test['class'] . '::' . preg_replace('/^(\w+) with data set (?|"(.*)"|#(-?\d+))$/su', '$1#$2', (string) $test['name']);
        $skipped += isset($test->skipped) ? 1 : 0;
        // Red even when code after the failure ended PHP with 0.
        $failed   = $failed || isset($test->failure) || isset($test->error);
    }
}
$times = [array_count_values($expected), array_count_values($ran)];
foreach (array_keys($times[0] + $times[1]) as $name) {
    [$listed, $seen] = [$times[0][$name] ?? 0, $times[1][$name] ?? 0];
    if ($listed !== $seen) {
        echo "NOT AS LISTED: {$name} is listed {$listed} times, ran {$seen} times\n";
        $failed = true;
    }
}

printf("\n%s: %d tests listed, %d ran (%d of them skipped themselves), in %d parts, %d s\n", $failed ? 'RED' : 'GREEN', count($expected), count($ran), $skipped, count($files), microtime(true) - $began);
exit($failed ? 1 : 0);
