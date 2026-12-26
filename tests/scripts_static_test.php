<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

/** Runs up to 8 commands at once; name => [exit code, output]. */
function parallel(array $commands): array
{
    $dir  = tmpDir('parallel');
    $left = $commands;
    $done = $running = [];
    $n    = 0;
    while ($left !== [] || $running !== []) {
        while ($left !== [] && count($running) < 8) {
            $name = (string) array_key_first($left);
            $log  = "$dir/" . ++$n;
            $proc = proc_open($left[$name], [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', $log, 'w'], ['redirect', 1]], $pipes);
            $running[$name] = [$proc, $log];
            unset($left[$name]);
        }
        foreach ($running as $name => [$proc, $log]) {
            $st = proc_get_status($proc);
            if (!$st['running']) {
                proc_close($proc);
                $done[$name] = [$st['exitcode'], trim((string) file_get_contents($log))];
                unset($running[$name]);
            }
        }
        usleep(5000);
    }
    return $done;
}

group('kontrole statyczne: składnia');
$php = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT, FilesystemIterator::SKIP_DOTS)) as $f) {
    $path = str_replace('\\', '/', (string) $f);
    if (str_ends_with($path, '.php') && !str_contains($path, '/.git/') && !str_contains($path, '/vendor/')) {
        $php[] = $path;
    }
}
$cmds = [];
foreach ($php as $f) {
    $cmds[$f] = phpCmd('-d', 'display_errors=1', '-d', 'log_errors=0', '-l', $f);
}
$bad = [];
foreach (parallel($cmds) as $f => [$rc, $out]) {
    if ($rc !== 0 || !str_starts_with($out, 'No syntax errors detected')) {
        $bad[] = "$f: $out";
    }
}
ok($bad === [], 'php -l: ' . count($php) . ' plików' . ($bad !== [] ? ' — ' . implode('; ', $bad) : ''));
$bash = bashPath();
if ($bash !== null) {
    $cmds = [];
    foreach (array_merge(glob(ROOT . '/scripts/*.sh') ?: [], glob(ROOT . '/installer/*.sh') ?: [], glob(ROOT . '/tests/server/*.sh') ?: [], [ROOT . '/install.sh', ROOT . '/scripts/mailpanel-purge-deleted']) as $f) {
        $cmds[$f] = [$bash, '-n', posix($f)];
    }
    $bad = array_filter(parallel($cmds), static fn(array $r): bool => $r[0] !== 0);
    ok($bad === [], 'bash -n: ' . count($cmds) . ' skryptów' . ($bad !== [] ? ' — ' . json_encode($bad) : ''));
} else {
    skip('no bash — bash -n of the shell scripts not run', 1);
}

group('kontrole statyczne: czego nie ma w kodzie aplikacji');
$app = '';
foreach ($php as $f) {
    if (str_contains($f, '/app/') || str_contains($f, '/panel/') || str_ends_with($f, '/portal.php')) {
        foreach (token_get_all((string) file_get_contents($f)) as $tok) {
            if (!is_array($tok) || !in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $app .= is_array($tok) ? $tok[1] : $tok;
            }
        }
        $app .= "\n";
    }
}
ok(!preg_match('/\b(u?sleep)\s*\(/', $app), 'kod aplikacji: brak sleep()/usleep() (nie wiesza wątków FPM)');
ok(!str_contains($app, 'secureSleep'), 'kod aplikacji: brak secureSleep');
ok(!preg_match('/DELETE FROM admin_login_attempts/', $app), 'kod aplikacji: nie kasuje wierszy admin_login_attempts');
foreach (['scripts/mailpanel-f2b-apply.php', 'scripts/mailpanel-policy-daily.php'] as $f) {
    ok(str_contains(repoFile($f), "PHP_SAPI !== 'cli'"), "$f: strażnik CLI");
}

group('kontrole statyczne: czyszczenie kwarantanny, .htaccess');
ok(!str_contains(repoFile('scripts/mailpanel-purge-deleted'), '-mtime'), 'purge: wiek z nazwy, nie z mtime (mv zachowuje mtime skrzynki)');
$htaccess = repoFile('.htaccess');
foreach (['scripts', 'sql_backup', '_legacy', 'tests', 'install\\.(php|sh)', '\\.env'] as $needle) {
    ok(str_contains($htaccess, $needle), ".htaccess blokuje $needle");
}

finish();
