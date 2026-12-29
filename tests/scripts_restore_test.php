<?php
declare(strict_types=1);

/** mailpanel-restore-user.sh: the way back from the quarantine of mailpanel-delete-user.sh, with the same care. */

require __DIR__ . '/lib.php';

const CHECKS = 47;

$bash = needBash(CHECKS);
$d    = tmpDir('restore');
$mail = "$d/vhosts";
$quar = "$d/deleted";
putFile("$d/doveadm", "#!/bin/bash\n[ \"\$1\" = user ] || exit 0\necho \"\$*\" >> " . posix($d) . "/asked\n[ -f " . posix($d) . "/doveadm_out ] && cat " . posix($d) . "/doveadm_out\nexit \$(cat " . posix($d) . "/doveadm_rc)\n", 0755);
$paths = ['BASE_DIR' => posix($mail), 'QUARANTINE_DIR' => posix($quar), 'DOVEADM' => posix("$d/doveadm")];
$restoreFile = putFile("$d/restore.sh", shellScript('scripts/mailpanel-restore-user.sh', $paths + ['PURGE_SCRIPT' => posix("$d/purge")]));
$deleteFile  = putFile("$d/delete.sh", shellScript('scripts/mailpanel-delete-user.sh', $paths));
// NTFS has no POSIX modes and owners: there chmod and chown do nothing
$env     = PHP_OS_FAMILY === 'Windows' ? ['BASH_ENV' => posix(putFile("$d/win.sh", "chmod() { :; }\nchown() { :; }\n"))] : [];
$restore = static fn(string ...$args): array => runProc([$bash, posix($restoreFile), ...$args], '', $env);
$delete  = static fn(string $email): array => runProc([$bash, posix($deleteFile), $email], '', $env);
$dovecot = static function (int $code, string $out = '') use ($d): void {
    file_put_contents("$d/doveadm_rc", (string) $code);
    $out === '' ? @unlink("$d/doveadm_out") : file_put_contents("$d/doveadm_out", $out);
};
$fresh = static function () use ($mail, $quar, $dovecot): void {
    rmTree($mail);
    rmTree($quar);
    putFile("$mail/example.org/jan.kowalski/cur/1", 'mail one');
    putFile("$mail/example.org/jan.kowalski/sieve/roundcube.sieve", 'keep;');
    putFile("$mail/example.org/a__b/cur/1", 'two underscores');
    putFile("$mail/example.org/ala/cur/1", 'ala');
    $dovecot(67);
};
putFile("$d/purge", "#!/bin/bash\n# RETENTION_DAYS=99 in a comment\nRETENTION_DAYS=30\n");

group('mailpanel-restore-user.sh list');
rmTree($quar);
eq($restore('list')[0], 0, 'no quarantine yet: code 0');
eq($restore('list')[2], '', '... and an empty list');
$fresh();
eq([$delete('jan.kowalski@example.org')[0], $delete('a__b@example.org')[0]], [0, 0], 'two accounts deleted');
putFile("$quar/example.org__old__20200101120000/cur/1", 'old');
mkdir("$quar/example.org__twice__20210101120000-4242");
mkdir("$quar/by-hand");
mkdir("$quar/example.org__BIG__20210101120000");
putFile("$quar/example.org__file__20210101120000", 'a file');
[$rc, , $out] = $restore('list');
$rows = array_map(static fn(string $l): array => explode("\t", $l), explode("\n", trim($out)));
eq([$rc, array_column($rows, 0)], [0, array_merge($rows[0][0] === 'a__b@example.org' ? ['a__b@example.org', 'jan.kowalski@example.org'] : ['jan.kowalski@example.org', 'a__b@example.org'], ['twice@example.org', 'old@example.org'])],
    'every mailbox, the newest first, a name with two underscores too; other files and names left out');
ok(array_filter($rows, static fn(array $r): bool => count($r) !== 4 || preg_match('/^\d{14}$/D', $r[1]) !== 1 || !ctype_digit($r[2]) || !ctype_digit($r[3])) === [], 'four fields: address, time, KB, epoch');
$old = $rows[3];
$tz  = trim(runProc([$bash, '-c', "date -d '2020-01-31 12:00:00' +%s"])[2]);
eq([$old[1], $old[3]], ['20200101120000', $tz], 'the last field: 30 days (RETENTION_DAYS of the purge script) after the deletion');
file_put_contents("$d/purge", "RETENTION_DAYS=0\n");
eq(array_unique(array_map(static fn(string $l): string => explode("\t", $l)[3], explode("\n", trim($restore('list')[2])))), ['0'], 'RETENTION_DAYS=0: never');
unlink("$d/purge");
ok(str_contains($restore('list')[2], "20200101120000\t" . $old[2] . "\t$tz"), 'no purge script: 30 days');

group('mailpanel-restore-user.sh: there and back');
$stamp = $rows[$rows[0][0] === 'jan.kowalski@example.org' ? 0 : 1][1];
ok(!is_dir("$mail/example.org/jan.kowalski"), 'the mailbox is in the quarantine');
[$rc, $out] = $restore('jan.kowalski@example.org', $stamp);
eq($rc, 0, "back: code 0 ($out)");
eq([@file_get_contents("$mail/example.org/jan.kowalski/cur/1"), @file_get_contents("$mail/example.org/jan.kowalski/sieve/roundcube.sieve")], ['mail one', 'keep;'], 'the messages and the filters are there');
ok(!is_dir("$quar/example.org__jan.kowalski__$stamp") && is_dir("$quar/example.org__old__20200101120000"), 'only this entry left the quarantine');
eq(@file_get_contents("$mail/example.org/ala/cur/1"), 'ala', 'other mailboxes untouched');
[$rc, ] = $restore('jan.kowalski@example.org', $stamp);
eq($rc, 2, 'a second time: code 2, not in the quarantine');
[$rc, ] = $restore('a__b@example.org', $rows[$rows[0][0] === 'a__b@example.org' ? 0 : 1][1]);
ok($rc === 0 && is_file("$mail/example.org/a__b/cur/1"), 'a name with two underscores');
[$rc, ] = $restore('twice@example.org', '20210101120000');
ok($rc === 0 && is_dir("$mail/example.org/twice"), 'an entry with a number after the time');
rmTree("$mail/example.org");
[$rc, ] = $restore('old@example.org', '20200101120000');
ok($rc === 0 && is_file("$mail/example.org/old/cur/1"), 'the directory of the domain is gone: created again');

group('mailpanel-restore-user.sh: refusals leave everything as it is');
$entry = static function () use ($fresh, $quar): string {
    $fresh();
    putFile("$quar/example.org__jan__20261224120000/cur/1", 'jan');
    return "$quar/example.org__jan__20261224120000";
};
$e = $entry();
eq($restore('jan@example.org', '20261224120001')[0], 2, 'another time: code 2');
eq($restore('jan@example.com', '20261224120000')[0], 2, 'another domain: code 2');
mkdir("$mail/example.org/jan");
eq([$restore('jan@example.org', '20261224120000')[0], is_file("$e/cur/1")], [4, true], 'the directory exists, even empty: code 4');
$e = $entry();
$dovecot(0, 'field value');
eq([$restore('jan@example.org', '20261224120000')[0], is_file("$e/cur/1")], [6, true], 'the account exists in Dovecot: code 6');
foreach (['an error' => [1, ''], 'the socket is closed' => [75, 'Error: net_connect_unix(/run/dovecot/auth-userdb) failed: Connection refused']] as $label => [$code, $out]) {
    $dovecot($code, $out);
    eq([$restore('jan@example.org', '20261224120000')[0], is_file("$e/cur/1")], [7, true], "Dovecot does not answer ($label): code 7");
}
$dovecot(67, "field value\nuserdb lookup: user jan@example.org doesn't exist");
rename("$d/doveadm", "$d/doveadm.off");
eq($restore('jan@example.org', '20261224120000')[0], 7, 'no doveadm: code 7');
rename("$d/doveadm.off", "$d/doveadm");
@unlink("$d/asked");
foreach ([[], ['jan@example.org'], ['list', 'x'], ['jan@example.org', '20261224120000', 'x'], ['jan@example.org', '2026'], ['jan@example.org', '20261224120000/..'], ['jan@example.org', '../../../etc/x'],
          ['../jan@example.org', '20261224120000'], ['jan@../..', '20261224120000'], ['jan/x@example.org', '20261224120000'], ['.jan@example.org', '20261224120000'], ['jan..x@example.org', '20261224120000'],
          ['Jan@example.org', '20261224120000'], ['*@example.org', '20261224120000'], ['jan@example', '20261224120000'], ["jan@example.org\n", '20261224120000'], ['-rf', '20261224120000'], ['', '']] as $bad) {
    [$rc, $out] = $restore(...$bad);
    ok($rc === 1 && str_contains($out, 'Invalid arguments'), 'code 1: [' . implode(' ', $bad) . ']');
}
ok(is_file("$e/cur/1") && !is_dir("$mail/example.org/jan") && !is_file("$d/asked"), '... nothing moved, Dovecot not even asked');

if (@symlink("$mail/example.org/ala", "$d/probe-link")) {
    $e = $entry();
    symlink("$mail/example.org/ala", "$quar/example.org__link__20261224120000");
    eq($restore('link@example.org', '20261224120000')[0], 3, 'a symbolic link in the quarantine: code 3');
    ok(!str_contains($restore('list')[2], 'link@'), '... and it is not listed');
    mkdir("$d/outside");
    rmTree("$mail/example.org");
    symlink("$d/outside", "$mail/example.org");
    eq([$restore('jan@example.org', '20261224120000')[0], is_file("$e/cur/1")], [3, true], 'the directory of the domain is a link to somewhere else: code 3');
    unlink("$mail/example.org");
    rename($quar, "$d/real-quarantine");
    symlink("$d/real-quarantine", $quar);
    eq([$restore('jan@example.org', '20261224120000')[0], $restore('list')[0]], [3, 3], 'the quarantine itself is a link: code 3, for the list too');
    unlink($quar);
} else {
    skip('symlink() needs a right Windows does not give', 4);
}

finish(CHECKS);
