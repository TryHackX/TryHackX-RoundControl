<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const CHECKS = 47;

$bash = needBash(CHECKS);
$s    = tmpDir('sudo');
$dir  = "$s/sudoers.d";
// visudo -cf FILE refuses a file with the word BROKEN; plain -c (the whole configuration) fails while global_fail exists
putFile("$s/visudo", "#!/bin/bash\nf=\"\${2:-}\"\n[ \"\$1\" = \"-c\" ] && [ -e " . posix($s) . "/global_fail ] && exit 1\n[ -n \"\$f\" ] && grep -q BROKEN \"\$f\" && exit 1\nexit 0\n", 0755);
// sudo -ll -U USER: the listing in sudo.out, in the format of sudo 1.9.16
putFile("$s/sudo", "#!/bin/bash\n[ \"\$1 \$2\" = '-ll -U' ] || exit 64\necho \"User \$3 may run the following commands on mail:\"\necho\ncat " . posix("$s/sudo.out") . "\n[ ! -e " . posix("$s/sudo_fail") . " ]\n", 0755);
putFile("$s/sudo.out", '');
putFile("$s/id.sh", "id() { echo 33; }\n");
$script = putFile("$s/cleanup.sh", shellScript('scripts/mailpanel-sudoers-cleanup.sh',
    ['SUDOERS_MAIN' => posix("$s/sudoers"), 'SUDOERS_DIR' => posix($dir), 'VISUDO' => posix("$s/visudo"), 'SUDO' => posix("$s/sudo"), 'BACKUP_ROOT' => posix($s)]));
$clean = static fn(string ...$args): array => runProc([$bash, posix($script), ...$args], '', ['BASH_ENV' => posix("$s/id.sh")]);
$read  = static fn(string $f): string => (string) file_get_contents("$dir/$f");

$foreign  = "alice ALL=(ALL) NOPASSWD: /usr/bin/fail2ban-client status\n";
putFile("$s/sudoers", "Defaults env_reset\nroot ALL=(ALL:ALL) ALL\n"
    . "# mailpanel (1.0)\nwww-data ALL=(root) NOPASSWD: /usr/bin/fail2ban-client set * banip *\n"
    . "www-data ALL=(root) NOPASSWD: /usr/bin/doveadm -f flow quota get -u *\n" . $foreign);
$aliasMix = "Cmnd_Alias PANELX = /usr/bin/doveadm -f flow quota get -u *\nCmnd_Alias OTHERX = /usr/bin/apt-get update\nwww-data ALL=(root) NOPASSWD: PANELX, OTHERX\n";
foreach ([
    'mailpanel'       => "www-data ALL=(root) NOPASSWD: /usr/local/sbin/mailpanel-f2b-apply \"\"\n",
    'mailpanel-quota' => "www-data ALL=(root) NOPASSWD: /usr/bin/doveadm -f flow quota get -u *\n",
    'mailpanel-scan'  => "# scan\nwww-data ALL=(root) NOPASSWD: /usr/local/bin/mailpanel-scan.sh *\n",
    'oldalias'        => "Cmnd_Alias MAILPANEL = /usr/bin/fail2ban-client set * banip *, /usr/bin/fail2ban-client status *\nwww-data ALL=(root) NOPASSWD: MAILPANEL\n",
    'unrelated'       => "www-data ALL=(root) NOPASSWD: /usr/bin/apt-get update\n",
    'ignored.bak'     => "www-data ALL=(root) NOPASSWD: /usr/bin/fail2ban-client set * banip *\n",
    'multi'           => "www-data ALL=(root) NOPASSWD: /usr/bin/fail2ban-client set * banip *, /usr/bin/systemctl restart nginx\n",
    'mailpanel-f2b'   => "# 1.0.1\nCmnd_Alias MAILPANEL_F2B = /usr/bin/fail2ban-client ping, \\\n    /usr/bin/fail2ban-client ^set [A-Za-z0-9_-]+ bantime -?[0-9]+\$, \\\n"
        . "    /usr/local/sbin/mailpanel-f2b-apply\nwww-data ALL=(root) NOPASSWD: MAILPANEL_F2B\n",
    'aliasmix'        => $aliasMix,
] as $name => $rules) {
    putFile("$dir/$name", $rules);
}

group('mailpanel-sudoers-cleanup.sh');
[$rc, $out] = $clean();
eq($rc, 1, 'tryb próbny: exit 1 (są stare reguły)');
foreach (['sudoers:', 'mailpanel-quota:', 'mailpanel-scan:', 'oldalias:', 'multi:', 'mailpanel-f2b:2-4:', 'mailpanel-f2b:5:', 'aliasmix:3:'] as $needle) {
    ok(str_contains($out, $needle), "tryb próbny wymienia $needle");
}
ok(!str_contains($out, 'unrelated') && !str_contains($out, 'ignored.bak') && !str_contains($out, 'alice'), 'tryb próbny pomija cudze reguły, pliki z kropką i własny plik');
ok(str_contains($out, 'also grants other commands'), 'wiersz z innym poleceniem oznaczony do ręcznej edycji');
ok(str_contains($read('mailpanel-quota'), 'quota get -u *'), 'tryb próbny nic nie zmienia');

[$rc, $out] = $clean('--apply');
eq($rc, 2, '--apply: exit 2 (plik "multi" wymaga ręcznej edycji)');
ok(str_starts_with($read('mailpanel-quota'), '# [RoundControl ') && str_contains($read('mailpanel-quota'), 'removed]'), 'mailpanel-quota: reguła zakomentowana');
$main = (string) file_get_contents("$s/sudoers");
ok(str_contains($main, '# [RoundControl') && str_contains($main, "\n" . $foreign), 'sudoers: stare reguły www-data zakomentowane, reguła innego użytkownika nietknięta');
ok(substr_count($read('oldalias'), '# [RoundControl') === 2, 'alias i reguła, która go używa, zakomentowane razem');
eq($read('unrelated'), "www-data ALL=(root) NOPASSWD: /usr/bin/apt-get update\n", 'niezwiązana reguła nietknięta');
ok(str_contains($read('multi'), 'fail2ban-client set * banip *, /usr/bin/systemctl'), 'wiersz z wieloma poleceniami nietknięty');
ok(count(glob("$s/sudoers-backup-*/mailpanel-quota") ?: []) === 1, 'kopia oryginału w sudoers-backup-*');
ok(!is_file("$dir/mailpanel-quota.new"), 'brak plików tymczasowych *.new');
$lines = array_filter(explode("\n", $read('mailpanel-f2b')), static fn(string $l): bool => $l !== '');
ok(array_filter($lines, static fn(string $l): bool => $l[0] !== '#') === [], 'wieloliniowy alias (MAILPANEL_F2B): KAŻDA linia zakomentowana, także kontynuacje');
ok(array_filter($lines, static fn(string $l): bool => (bool) preg_match('/\\\\\s*$/', $l)) === [], 'zakomentowane linie nie kończą się "\\" (nic nie przechodzi do następnej linii)');
eq($read('aliasmix'), $aliasMix, 'reguła z cudzym aliasem: nietknięta (do ręcznej edycji)');

$broken = "www-data ALL=(root) NOPASSWD: /usr/bin/doveadm -f flow quota get -u *\n# BROKEN\n";
putFile("$dir/broken", $broken);
[$rc, ] = $clean('--apply');
eq($read('broken'), $broken, 'visudo odrzuca zmianę: oryginał zostaje');
eq($rc, 2, 'visudo odrzuca zmianę: exit 2');
array_map('unlink', ["$dir/broken", "$dir/multi", "$dir/aliasmix"]);

$late = "www-data ALL=(root) NOPASSWD: /usr/local/bin/mailpanel-scan.sh *\n";
putFile("$dir/late", $late);
touch("$s/global_fail");
[$rc, $out] = $clean('--apply');
ok($rc === 2 && str_contains($out, 'restored'), 'visudo -c (całość) zawodzi: exit 2 i przywrócenie (' . substr($out, -80) . ')');
eq($read('late'), $late, 'visudo -c (całość) zawodzi: plik wrócił do oryginału');
array_map('unlink', ["$s/global_fail", "$dir/late"]);

[$rc, $out] = $clean();
eq($rc, 0, 'po sprzątaniu: exit 0');
ok(str_contains($out, 'No leftover'), 'po sprzątaniu: komunikat "No leftover"');

group('mailpanel-sudoers-cleanup.sh: what only sudo itself knows (groups, lists, aliases, ALL)');
$sudo = static function (string $file, string ...$commands) use ($s): void {
    file_put_contents("$s/sudo.out", $commands === [] ? '' : "Sudoers entry: $file\n    RunAsUsers: root\n    Options: !authenticate\n    Commands:\n\t" . implode("\n\t", $commands) . "\n");
};
$other = '/etc/sudoers.d/other';
foreach ([
    'ALL'                                             => 'every command',
    '/usr/local/bin/*'                                => 'a pattern instead of one program',
    '/usr/local/sbin/'                                => 'a pattern instead of one program',
    '^/usr/bin/(id|sh)$'                              => 'a pattern instead of one program',
    '/usr/bin/doveadm'                                => 'a command of the panel',
    '/usr/bin/fail2ban-client set * banip *'          => 'a command of the panel',
    '/usr/local/bin/mailpanel-restore-user.sh list'   => 'a command of the panel',
    '/usr/local/bin/update-postfix-limits.sh 1 2 3'   => 'a command of the panel',
    '/usr/bin/systemctl restart *'                    => 'a wildcard in the arguments',
] as $command => $why) {
    $sudo($other, $command);
    [$rc, $out] = $clean();
    ok($rc === 1 && str_contains($out, "$other: $command    <== $why") && !str_contains($out, 'No leftover'), "found, code 1: $command ($why)");
}
[$rc, $out] = $clean('--apply');
ok($rc === 2 && str_contains($out, "$other: /usr/bin/systemctl restart *"), '--apply cannot edit a rule for a group or a list: code 2 and the place');
$sudo($other, '/usr/bin/systemctl reload tracker', '/usr/local/sbin/tracker-prune ^--days [0-9]+$', '!/usr/bin/systemctl *', 'sudoedit /etc/tracker.conf', '/usr/local/bin/backup ""');
[$rc, $out] = $clean();
ok($rc === 0 && str_contains($out, 'No leftover'), 'exact rules of another program are its own business (' . $out . ')');
$sudo(posix($dir) . '/mailpanel', '/usr/bin/doveadm ^kick [a-z]+$', '/usr/local/sbin/mailpanel-f2b-apply ""');
[$rc, ] = $clean();
eq($rc, 0, 'the file of the panel itself is left out');
$sudo('');
touch("$s/sudo_fail");
[$rc, $out] = $clean();
ok($rc === 2 && str_contains($out, 'could not list') && !str_contains($out, 'No leftover'), 'sudo does not answer: code 2, never "No leftover"');
unlink("$s/sudo_fail");
[$rc, $out] = runProc([$bash, posix($script)], '', ['BASH_ENV' => putFile("$s/noid.sh", "id() { return 1; }\n"), 'WEB_USER' => 'nobody-here']);
eq($rc, 0, 'a user that does not exist has no rights');
foreach (['a b', 'x;id', '-l', ''] as $bad) {
    [$rc, ] = runProc([$bash, posix($script)], '', ['WEB_USER' => $bad]);
    ok($bad === '' ? $rc === 0 : $rc === 2, $bad === '' ? 'an empty WEB_USER means www-data' : "WEB_USER '$bad': refused");
}

finish(CHECKS);
