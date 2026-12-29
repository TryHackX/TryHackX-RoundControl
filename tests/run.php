<?php
declare(strict_types=1);

/**
 * Runs the suites side by side, one line for each, then the sums. Exit code 1 when anything failed.
 *
 *   php tests/run.php                     every suite
 *   php tests/run.php db http_login       the suites of an area, one suite (more of both)
 *   php tests/run.php --jobs=4            at most so many at once
 *   php tests/run.php --verbose           with the whole output of every suite
 *   php tests/run.php --list              names only
 *   php tests/run.php --serve[=SECONDS]   no tests: the test server with demo accounts, to look at the pages (default 1800)
 *
 * The database suites need MP_TEST_DB_DSN and the other variables described in tests/lib.php.
 */

require __DIR__ . '/lib.php';

Suite::$tool     = 0;
Suite::$finished = true;

$jobs    = null;
$verbose = false;
$list    = false;
$want    = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--serve(?:=(\d+))?$/D', $a, $m) === 1) {
        serve((int) ($m[1] ?? 1800));
    } elseif (preg_match('/^--jobs=(\d+)$/D', $a, $m) === 1) {
        $jobs = max(1, (int) $m[1]);
    } elseif ($a === '--verbose') {
        $verbose = true;
    } elseif ($a === '--list') {
        $list = true;
    } elseif (preg_match('~^(?:.*[/\\\\])?([a-z0-9_]+?)(?:_test)?(?:\.php)?$~D', $a, $m) === 1) {
        $want[] = $m[1];
    } else {
        usage("unknown option $a");
    }
}

$suites = array_map(static fn(string $f): string => basename($f, '_test.php'), glob(__DIR__ . '/*_test.php') ?: []);
if ($want !== []) {
    $chosen = [];
    foreach ($want as $w) {
        $hit = array_filter($suites, static fn(string $s): bool => $s === $w || str_starts_with($s, $w . '_'));
        if ($hit === []) {
            usage("no suite and no area $w");
        }
        array_push($chosen, ...$hit);
    }
    $suites = array_values(array_unique($chosen));
}
if ($list) {
    echo implode("\n", $suites), "\n";
    exit(0);
}
$order = ['scripts' => 0, 'db' => 1, 'http' => 2];
usort($suites, static fn(string $a, string $b): int => [$order[area($a)] ?? 3, $a] <=> [$order[area($b)] ?? 3, $b]);

$jobs  ??= min(12, cpus());
$t0     = microtime(true);
$failed = $empty = $sums = [];
$suite  = static function (string $s) use ($verbose, &$failed, &$empty, &$sums): Generator {
    $res = yield [$s];
    printf("%-7s %-26s %-38s %5.1f s\n", $res['state'], $s, $res['text'], $res['time']);
    foreach ($res['notes'] as $n) {
        echo '        ', $n, "\n";
    }
    foreach ($res['fails'] as $f) {
        echo "  FAIL $s: $f\n";
    }
    if ($verbose) {
        echo preg_replace('/^/m', '    ', rtrim($res['out'])), "\n";
    }
    if ($res['state'] === 'FAILED') {
        $failed[] = $s;
    } elseif ($res['state'] === 'skipped') {
        $empty[] = $s;
    }
    foreach ([0, 1, 2] as $i) {
        $sums[area($s)][$i] = ($sums[area($s)][$i] ?? 0) + $res['n'][$i];
    }
};
sideBySide(array_map(static fn(string $s): callable => static fn(): Generator => $suite($s), $suites), $jobs);

ksort($sums);
$all = [0, 0, 0];
echo "\n";
foreach ($sums as $area => $n) {
    printf("%-9s %5d passed%s%s\n", $area, $n[0], $n[1] > 0 ? ", {$n[1]} failed" : '', $n[2] > 0 ? ", {$n[2]} skipped" : '');
    $all = array_map(static fn(int $a, int $b): int => $a + $b, $all, $n);
}
$bad = $failed !== [] || Suite::$fail > 0;
printf("%s: %d suites, %d passed, %d failed, %d skipped, %.1f s\n", $bad ? 'FAILED' : 'OK', count($suites), $all[0], $all[1], $all[2], microtime(true) - $t0);
if ($empty !== []) {
    echo 'Not run: ', implode(', ', $empty), "\n";
}
if ($failed !== []) {
    echo 'Failed: ', implode(', ', $failed), "\n";
}
Suite::$tool = $bad ? 1 : 0;
exit;

/* ---------------------------------------------------------------- */

function usage(string $why): never
{
    fwrite(STDERR, "$why\nUsage: php tests/run.php [--jobs=N] [--verbose] [--list] [--serve[=SECONDS]] [suite or area ...]\n");
    Suite::$tool = 2;
    exit;
}

function area(string $suite): string
{
    return explode('_', $suite, 2)[0];
}

function serve(int $seconds): never
{
    $s    = Demo::serve();
    $stop = tmpDir() . '/STOP';
    echo "Test server: $s->url/portal.php  (database {$s->db->name}, dropped at the end)\n",
        '  administrator and mailbox, one password:   boss@example.test / ', Demo::ADMIN_PASSWORD, "\n",
        '  administrator and mailbox, two passwords:  chef@example.test / ', Demo::ADMIN_PASSWORD, ' (mailbox: ', Demo::MAILBOX_PASSWORD, ")\n",
        '  administrator without a mailbox:           ', Demo::ADMIN, ' / ', Demo::ADMIN_PASSWORD, "\n",
        '  mailbox:                                   jan@example.test / ', Demo::MAILBOX_PASSWORD, "\n",
        "Ends after $seconds s, with Ctrl+C or when the file $stop appears.\n";
    for ($until = time() + $seconds; time() < $until && !is_file($stop);) {
        sleep(1);
    }
    exit;
}
