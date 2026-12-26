<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const CHECKS = 146;

// On Linux the helper insists on a root-owned jail.local, also on the scratch one: run this suite as root there.
if (PHP_OS_FAMILY !== 'Windows' && !isRoot()) {
    skip('not root: the helper refuses a jail.local that does not belong to root', CHECKS);
    finish(CHECKS);
}

$h    = tmpDir('f2b');
$live = "$h/jail.local";
$bak  = "$h/backups";
$fake = putFile("$h/fake_f2b.php", '<?php
$d = ' . var_export($h, true) . ';
file_put_contents("$d/calls.log", implode(" ", array_slice($argv, 1)) . "\n", FILE_APPEND);
$cmd = $argv[1] ?? "";
$rcFile = "$d/" . ($cmd === "-t" ? "t_rc" : "reload_rc");
$rc = is_file($rcFile) ? (int) trim((string) file_get_contents($rcFile)) : 0;
echo $rc === 0 ? "OK" : "ERROR: simulated failure of $cmd";
exit($rc);
');
$prepend = static fn(string $file, string $backups, string $more = ''): string => putFile("$h/$file", '<?php define("LIVE", ' . var_export($live, true) . '); define("BAK", ' . var_export($backups, true)
    . '); define("F2B", ' . var_export(phpShell($fake), true) . '); define("KEEP_BACKUPS", 3); ' . $more);
$usual = $prepend('prepend.php', $bak);

$base = "[DEFAULT]\nbantime = 10m\nfindtime = 10m\nmaxretry = 5\nignoreip = 127.0.0.1/8 ::1 203.0.113.9\nbantime.increment = true\naction = %(action_)s\n\n"
      . "[sshd]\nenabled = true\nmaxretry = 3\n\n[dovecot]\nenabled = true\nfindtime = 10m\nmaxretry = 5\nbantime = 1h\n";
$helper = static function (string $proposal, string ...$args) use (&$usual): array {
    return runPhp(['-d', 'auto_prepend_file=' . $usual, ROOT . '/scripts/mailpanel-f2b-apply.php', ...$args], $proposal);
};
$reset = static function (string $content) use ($live, $bak, $h): void {
    @chmod($live, 0644);
    file_put_contents($live, $content);
    rmTree($bak);
    foreach (['calls.log', 't_rc', 'reload_rc'] as $f) {
        @unlink("$h/$f");
    }
};
$backups = static fn(): array => glob("$bak/jail.local.*") ?: [];
$calls   = static fn(): array => is_file("$h/calls.log") ? (file("$h/calls.log", FILE_IGNORE_NEW_LINES) ?: []) : [];

function replaceLine(string $content, string $from, string $to): string
{
    $n = str_replace($from, $to, $content, $cnt);
    if ($cnt !== 1) {
        throw new RuntimeException("fixture: '$from' x$cnt");
    }
    return $n;
}

group('mailpanel-f2b-apply.php: zapis w miejscu');
$reset($base);
[$rc, $out] = $helper($base);
eq([$rc, $out], [0, 'unchanged'], 'niezmieniona propozycja -> "unchanged", exit 0');
eq(file_get_contents($live), $base, 'bez zmian: plik nietknięty');
eq($backups(), [], 'bez zmian: bez kopii zapasowej');
ok($calls() === [], 'bez zmian: fail2ban-client nie wywołany');
[$rc, $out] = $helper(replaceLine($base, "maxretry = 3\n", "maxretry =   3\n"));
eq([$rc, $out], [0, 'unchanged'], 'zmiana samego odstępu -> "unchanged"');

$new = replaceLine($base, "[dovecot]\nenabled = true\nfindtime = 10m\nmaxretry = 5", "[dovecot]\nenabled = true\nfindtime = 10m\nmaxretry = 7");
$reset($base);
[$rc, $out] = $helper($new);
eq($rc, 0, 'prawidłowa zmiana: exit 0');
ok(str_starts_with($out, 'saved and reloaded (1 changes)'), 'prawidłowa zmiana: komunikat ("' . $out . '")');
eq(file_get_contents($live), $new, 'plik w miejscu == propozycja');
eq(count($backups()), 1, 'powstała jedna kopia zapasowa');
eq(file_get_contents($backups()[0] ?? $live), $base, 'kopia zapasowa == oryginał');
eq($calls(), ['-t', 'reload'], 'fail2ban-client: najpierw -t, potem reload');

$shorter = replaceLine($base, 'ignoreip = 127.0.0.1/8 ::1 203.0.113.9', 'ignoreip = 127.0.0.1/8');
$reset($base);
[$rc, ] = $helper($shorter);
eq($rc, 0, 'krótszy plik: exit 0');
eq(file_get_contents($live), $shorter, 'krótszy plik: brak ogona starej treści (ftruncate)');
clearstatcache();
ok(filesize($live) === strlen($shorter), 'krótszy plik: rozmiar == długość propozycji');
$longer = replaceLine($base, 'ignoreip = 127.0.0.1/8 ::1 203.0.113.9', 'ignoreip = 127.0.0.1/8 ::1 203.0.113.9 198.51.100.0/24 2001:db8::/32');
$reset($base);
[$rc, ] = $helper($longer);
eq([$rc, file_get_contents($live)], [0, $longer], 'dłuższy plik zapisany w całości');

group('mailpanel-f2b-apply.php: odrzucone propozycje');
$dovecot = "findtime = 10m\nmaxretry = 5\nbantime = 1h";
foreach ([
    'opcja spoza listy sekcji [sshd]'         => replaceLine($base, "[sshd]\nenabled = true\nmaxretry = 3", "[sshd]\nenabled = true\nmaxretry = 1"),
    'opcja [DEFAULT] action'                  => replaceLine($base, 'action = %(action_)s', 'action = nftables-allports[name=x]'),
    'zła wartość maxretry'                    => replaceLine($base, $dovecot, "findtime = 10m\nmaxretry = abc\nbantime = 1h"),
    'wstrzyknięcie w bantime'                 => replaceLine($base, "maxretry = 5\nbantime = 1h", "maxretry = 5\nbantime = 1h; touch /tmp/x"),
    'zły ignoreip (maska /99)'                => replaceLine($base, '203.0.113.9', '203.0.113.9/99'),
    'ignoreip z poleceniem'                   => replaceLine($base, '203.0.113.9', '`id`'),
    'enabled = true w [DEFAULT] (linia nowa)' => replaceLine($base, 'action = %(action_)s', 'enabled = true'),
    'nowy nagłówek zamiast linii'             => replaceLine($base, 'action = %(action_)s', '[evil]'),
    'zmieniony nagłówek sekcji'               => replaceLine($base, '[sshd]', '[dovecot]'),
    'inna liczba linii'                       => $base . "extra = 1\n",
    'inna opcja w tej samej linii'            => replaceLine($base, "findtime = 10m\nmaxretry = 5\nignoreip", "findtime = 10m\nbantime = 5\nignoreip"),
    'ignoreip 0.0.0.0/0 (cały internet)'      => replaceLine($base, '203.0.113.9', '0.0.0.0/0'),
    'ignoreip ::/0'                           => replaceLine($base, '203.0.113.9', '::/0'),
    'ignoreip 10.0.0.0/4 (szersza niż /8)'    => replaceLine($base, '203.0.113.9', '10.0.0.0/4'),
    'ignoreip 2001::/16 (szersza niż /32)'    => replaceLine($base, '203.0.113.9', '2001::/16'),
    'ignoreip zła nazwa hosta'                => replaceLine($base, '203.0.113.9', 'bad_name..example'),
    'maxretry 0'                              => replaceLine($base, $dovecot, "findtime = 10m\nmaxretry = 0\nbantime = 1h"),
    'maxretry 101'                            => replaceLine($base, $dovecot, "findtime = 10m\nmaxretry = 101\nbantime = 1h"),
    'maxretry 999999'                         => replaceLine($base, "bantime = 10m\nfindtime = 10m\nmaxretry = 5", "bantime = 10m\nfindtime = 10m\nmaxretry = 999999"),
    'bantime 1 (sekunda)'                     => replaceLine($base, "maxretry = 5\nbantime = 1h", "maxretry = 5\nbantime = 1"),
    'findtime 30s w [DEFAULT]'                => replaceLine($base, "bantime = 10m\nfindtime = 10m", "bantime = 10m\nfindtime = 30s"),
    'findtime -1'                             => replaceLine($base, "bantime = 10m\nfindtime = 10m", "bantime = 10m\nfindtime = -1"),
    'bantime ponad rok'                       => replaceLine($base, "maxretry = 5\nbantime = 1h", "maxretry = 5\nbantime = 53w"),
] as $label => $prop) {
    $reset($base);
    [$rc, $out] = $helper($prop);
    ok($rc === 1 && str_starts_with($out, 'refused:'), "odrzucone ($label): exit 1, komunikat [" . substr($out, 0, 70) . ']');
    eq(file_get_contents($live), $base, "odrzucone ($label): plik nietknięty");
    ok($calls() === [], "odrzucone ($label): fail2ban-client nie wywołany");
}
$reset($base);
[$rc, $out] = $helper('');
ok($rc === 1 && str_contains($out, 'empty'), 'pusta propozycja -> odrzucone');
[$rc, $out] = $helper(str_repeat("# x\n", 20000));
ok($rc === 1 && str_contains($out, 'too large'), 'propozycja > 64 KiB -> odrzucone');
[$rc, ] = $helper($base . "\0");
ok($rc === 1, 'bajt zerowy -> odrzucone');

group('mailpanel-f2b-apply.php: przyjęte granice zakresów');
foreach ([
    'ignoreip 10.0.0.0/8 i 2001:db8::/32'     => replaceLine($base, '203.0.113.9', '10.0.0.0/8 2001:db8::/32'),
    'ignoreip z nazwą hosta (dynamiczny DNS)' => replaceLine($base, '203.0.113.9', '203.0.113.9 home.example.net'),
    'maxretry 1'                              => replaceLine($base, $dovecot, "findtime = 10m\nmaxretry = 1\nbantime = 1h"),
    'maxretry 100'                            => replaceLine($base, $dovecot, "findtime = 10m\nmaxretry = 100\nbantime = 1h"),
    'bantime -1 (na stałe)'                   => replaceLine($base, "maxretry = 5\nbantime = 1h", "maxretry = 5\nbantime = -1"),
    'bantime 1h30m'                           => replaceLine($base, "maxretry = 5\nbantime = 1h", "maxretry = 5\nbantime = 1h30m"),
    'findtime 60 i 365d'                      => replaceLine($base, "bantime = 10m\nfindtime = 10m", "bantime = 365d\nfindtime = 60"),
] as $label => $prop) {
    $reset($base);
    [$rc, $out] = $helper($prop);
    ok($rc === 0 && str_starts_with($out, 'saved and reloaded'), "przyjęte ($label): exit 0 [" . substr($out, 0, 70) . ']');
    eq(file_get_contents($live), $prop, "przyjęte ($label): plik == propozycja");
}

group('mailpanel-f2b-apply.php: a refusal names the section and the option');
$portal = "[mailpanel-portal]\nenabled = yes\nfindtime = 10m\nmaxretry = 10\nbantime = 1h\n\n";
$full   = replaceLine($base, "[dovecot]\n", $portal . "[roundcube-auth]\nenabled = false\n\n[dovecot]\n");
foreach ([
    '[mailpanel-portal] maxretry = 0 (a number from 1 to 100)'           => ["maxretry = 10\n", "maxretry = 0\n"],
    '[mailpanel-portal] enabled = maybe (true or false)'                 => ["enabled = yes\n", "enabled = maybe\n"],
    '[dovecot] bantime = 1 year (a time from 60 seconds'                 => ["maxretry = 5\nbantime = 1h", "maxretry = 5\nbantime = 1 year"],
    '[DEFAULT] ignoreip = 127.0.0.1/8 ::1 0.0.0.0/0 (0.0.0.0/0 is not'   => ['203.0.113.9', '0.0.0.0/0'],
    '[sshd] maxretry = 1 (the panel does not edit this option)'          => ["maxretry = 3\n", "maxretry = 1\n"],
    '[roundcube-auth] enabled = true (the panel does not edit'           => ["enabled = false\n", "enabled = true\n"],
] as $want => [$x, $y]) {
    $reset($full);
    [$rc, $out] = $helper(replaceLine($full, $x, $y));
    ok($rc === 1 && str_starts_with($out, 'refused: ' . $want) && file_get_contents($live) === $full, "code 1, nothing written: $out");
}

group('mailpanel-f2b-apply.php: yes, 1 and on mean true, as in Fail2Ban');
$words = strtr($full, ["bantime.increment = true" => 'bantime.increment = Yes', "[sshd]\nenabled = true" => "[sshd]\nenabled = on", "[dovecot]\nenabled = true" => "[dovecot]\nenabled = 1"]);
$panel = strtr($words, ['bantime.increment = Yes' => 'bantime.increment = true', 'enabled = yes' => 'enabled = true', "[dovecot]\nenabled = 1" => "[dovecot]\nenabled = true"]);
$reset($words);
eq($helper($panel)[1], 'unchanged', 'the form saved without a change: nothing to do');
eq([file_get_contents($live), $calls()], [$words, []], '... the file stays as it was written by hand');
[$rc, $out] = $helper(replaceLine($panel, "maxretry = 10\n", "maxretry = 20\n"));
eq([$rc, file_get_contents($live)], [0, replaceLine($words, "maxretry = 10\n", "maxretry = 20\n")], 'one real change: only that line is written, the other words stay');
$reset($words);
[$rc, ] = $helper(replaceLine($panel, "[dovecot]\nenabled = true", "[dovecot]\nenabled = false"));
eq([$rc, file_get_contents($live)], [0, replaceLine($words, "[dovecot]\nenabled = 1", "[dovecot]\nenabled = false")], 'switching a jail off is a change');

group('mailpanel-f2b-apply.php: an unusual entry of ignoreip passes only when it is there already');
$odd = replaceLine($base, 'ignoreip = 127.0.0.1/8 ::1 203.0.113.9', "ignoreip = 127.0.0.1/8, ::1 localhost\n           fe80::/10");
$reset($odd);
[$rc, $out] = $helper(replaceLine($odd, 'ignoreip = 127.0.0.1/8, ::1 localhost', 'ignoreip = localhost fe80::/10 198.51.100.7'));
eq($rc, 0, "localhost and fe80::/10 (from the second line) stay, a new address joins them ($out)");
$reset($odd);
foreach (['fc00::/7', '0.0.0.0/0', 'localhost2'] as $entry) {
    [$rc, $out] = $helper(replaceLine($odd, 'ignoreip = 127.0.0.1/8, ::1 localhost', "ignoreip = localhost $entry"));
    ok($rc === 1 && str_contains($out, "($entry is not") && file_get_contents($live) === $odd, "$entry is new: refused");
}

group('mailpanel-f2b-apply.php: a read-only file under PHP-FPM: which of the two reasons');
if (PHP_OS_FAMILY === 'Windows' || !isRoot() || runProc(['unshare', '-m', 'true'])[0] !== 0) {
    skip('needs root and unshare', 12);
} else {
    foreach ([
        'a file put in place after the start' => ['-/etc/x ' . $live . ' -/etc/postfix', 5, 'replaced: '],
        '... written with a minus'            => ["-$live", 5, 'replaced: '],
        'no ReadWritePaths at all'            => ['', 4, 'read-only: '],
        'ReadWritePaths of something else'    => ["-$live.old /etc/postfix", 4, 'read-only: '],
    ] as $label => [$paths, $code, $start]) {
        $reset($base);
        $systemctl = putFile("$h/systemctl", "#!/bin/sh\n[ \"\$*\" = 'show -p ReadWritePaths --value -- php8.4-fpm.service' ] && echo '$paths'\n", 0755);
        $file = $prepend('prepend_ro.php', $bak, 'define("SYSTEMCTL", ' . var_export($systemctl, true) . '); define("CGROUP", ' . var_export(putFile("$h/cgroup", "0::/system.slice/php8.4-fpm.service\n"), true) . ');');
        [$rc, $out] = runProc(['unshare', '-m', 'sh', '-c', 'mount --bind "$0" "$0" && mount -o remount,ro,bind "$0" && exec "$@"', $live,
            ...phpCmd('-d', 'auto_prepend_file=' . $file, ROOT . '/scripts/mailpanel-f2b-apply.php')], $new);
        ok($rc === $code && str_starts_with($out, $start), "$label: code $code ($out)");
        ok(str_contains($out, 'php8.4-fpm.service'), '... names the service');
        eq([file_get_contents($live), $calls()], [$base, []], '... nothing changed');
    }
}

group('mailpanel-f2b-apply.php: przywracanie, brak fałszywego sukcesu');
$reset($base);
file_put_contents("$h/t_rc", '1');
[$rc, $out] = $helper($new);
ok($rc === 1 && str_contains($out, 'restored'), 'błąd fail2ban -t: exit 1 i "przywrócono" (' . substr($out, 0, 90) . ')');
eq(file_get_contents($live), $base, 'błąd fail2ban -t: plik == oryginał (przywrócony w miejscu)');
eq(count($backups()), 1, 'błąd fail2ban -t: kopia zapasowa zostaje');
eq($calls(), ['-t'], 'błąd fail2ban -t: reload nie wywołany');
$reset($base);
file_put_contents("$h/reload_rc", '1');
[$rc, $out] = $helper($new);
ok($rc === 2 && str_contains($out, 'the reload failed'), 'błąd reload: exit 2 (' . substr($out, 0, 90) . ')');
ok(!str_contains($out, 'saved and reloaded'), 'błąd reload: NIE raportuje sukcesu');
eq(file_get_contents($live), $new, 'błąd reload: nowa treść zostaje (przeszła -t)');
if (isRoot()) {
    skip('uruchomiono jako root — test read-only pominięty', 2);
} else {
    $reset($base);
    chmod($live, 0444);
    [$rc, $out] = $helper($new);
    ok($rc !== 0 && !str_contains($out, 'saved and reloaded'), 'jail.local read-only: exit != 0 i brak fałszywego sukcesu (' . substr($out, 0, 80) . ')');
    eq(file_get_contents($live), $base, 'jail.local read-only: plik nietknięty');
    chmod($live, 0644);
}
unlink($live);
[$rc, ] = $helper($new);
ok($rc === 1 && !is_file($live), 'brak jail.local: odmowa i plik NIE został utworzony');
$reset($base);
$usual = $prepend('prepend_badbak.php', putFile("$h/afile", 'x') . '/sub');
[$rc, $out] = $helper($new);
ok($rc === 1 && str_starts_with($out, 'refused:'), 'katalog kopii niedostępny: odmowa (' . substr($out, 0, 70) . ')');
eq(file_get_contents($live), $base, 'katalog kopii niedostępny: plik nietknięty');
$usual = "$h/prepend.php";
$reset($base);
for ($i = 1; $i <= 6; $i++) {
    putFile("$bak/jail.local.2020010100000$i-1", "old$i");
}
[$rc, ] = $helper($new);
eq($rc, 0, 'przycinanie kopii: zapis OK');
eq(count($backups()), 3, 'przycinanie kopii: zostały 3 najnowsze');
$reset($base);
[$rc, $out] = $helper('', '--selftest');
eq([$rc, $out], [0, 'selftest ok'], '--selftest: ok');
eq(file_get_contents($live), $base, '--selftest: nic nie zmienia');

$src = repoFile('scripts/mailpanel-f2b-apply.php');
ok(str_contains($src, "PHP_SAPI !== 'cli'"), 'helper: strażnik CLI');
ok(!preg_match('/\brename\(|LIVE \. \'\.new\'/', $src), 'helper: brak tmp + rename (nie działa pod ProtectSystem=full)');
ok(str_contains($src, "fopen(LIVE, 'c+')") && str_contains($src, 'LOCK_EX') && str_contains($src, 'ftruncate'), 'helper: fopen c+ / flock / ftruncate');

finish(CHECKS);
