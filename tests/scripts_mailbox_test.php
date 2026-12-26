<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const CHECKS = 49;

$bash = needBash(CHECKS);
$d    = tmpDir('del');
$mail = "$d/vhosts";
$quar = "$d/deleted";
putFile("$mail/example.org/jan.kowalski/cur/1", 'mail one');
mkdir("$mail/example.org/ala");
putFile("$mail/other.net/bob/keep", 'bob mail');
$doveadm = putFile("$d/doveadm", "#!/bin/bash\n[ -f " . posix($d) . '/doveadm_out ] && cat ' . posix($d) . "/doveadm_out\nexit \$(cat " . posix($d) . "/doveadm_rc)\n", 0755);
$dovecot = static function (int $rc, string $out = '') use ($d): void {
    file_put_contents("$d/doveadm_rc", (string) $rc);
    $out === '' ? @unlink("$d/doveadm_out") : file_put_contents("$d/doveadm_out", $out);
};
$dovecot(67);
$script = putFile("$d/delete-user.sh", shellScript('scripts/mailpanel-delete-user.sh',
    ['BASE_DIR' => posix($mail), 'QUARANTINE_DIR' => posix($quar), 'DOVEADM' => posix($doveadm)]));
// NTFS has no POSIX modes: chmod 700 on a directory fails there, so on Windows it does nothing (through BASH_ENV).
$env = PHP_OS_FAMILY === 'Windows' ? ['BASH_ENV' => posix(putFile("$d/win_env.sh", "chmod() { :; }\n"))] : [];
$del = static fn(string ...$args): array => runProc([$bash, posix($script), ...$args], '', $env);
$box = static fn(string $path): bool => is_dir("$mail/$path");

group('mailpanel-delete-user.sh');
[$rc, $out] = $del();
ok($rc === 1 && str_contains($out, 'Invalid email format'), 'bez argumentów: 1 + "Invalid email format" (sonda panelu)');
[$rc, ] = $del('');
eq($rc, 1, 'pusty argument: 1');
[$rc, ] = $del('a@example.org', 'b@example.org');
eq($rc, 1, 'dwa argumenty: 1');
foreach (['.', '..', '...', '../x@example.org', 'a/b@example.org', 'a\\b@example.org', '@example.org', 'jan@', 'x@y@z.org', 'a b@example.org',
          '.@example.org', '..@example.org', '-rf@example.org', 'jan.@example.org', '.jan@example.org', 'jan..kowalski@example.org',
          'jan@..', 'jan@example..org', 'jan@/etc.org', 'jan@example.org/..', 'jan@-example.org', 'jan@example', "a\nb@example.org", 'jan%2f..@example.org'] as $bad) {
    [$rc, $out] = $del($bad);
    ok(in_array($rc, [1, 2], true), 'odrzucone [' . $bad . ']: kod ' . $rc . ' ' . substr($out, 0, 40));
}
ok($box('example.org/jan.kowalski') && $box('other.net/bob') && !is_dir($quar), 'po odrzuceniach nic nie ruszone');
[$rc, $out] = $del('nikt@example.org');
ok($rc === 4 && str_contains($out, 'not found'), 'brak katalogu: exit 4 (nie 0) -> ' . $rc);

$dovecot(0);
[$rc, ] = $del('jan.kowalski@example.org');
ok($rc === 6 && $box('example.org/jan.kowalski'), 'konto nadal w Dovecot: exit 6, skrzynka nietknięta');
$dovecot(1);
[$rc, ] = $del('jan.kowalski@example.org');
ok($rc === 7 && $box('example.org/jan.kowalski'), 'doveadm zwrócił błąd: exit 7 (odmowa), skrzynka nietknięta');
$dovecot(1, 'doveadm(jan.kowalski@example.org): Error: net_connect_unix(/run/dovecot/auth-userdb) failed: Connection refused');
[$rc, ] = $del('jan.kowalski@example.org');
ok($rc === 7 && $box('example.org/jan.kowalski'), 'doveadm: socket autoryzacji niedostępny (exit 1 + inny komunikat): odmowa 7, skrzynka nietknięta');
rename($doveadm, "$doveadm.off");
[$rc, ] = $del('jan.kowalski@example.org');
ok($rc === 7 && $box('example.org/jan.kowalski'), 'brak doveadm: exit 7 (odmowa)');
rename("$doveadm.off", $doveadm);
$dovecot(67);

[$rc, $out] = $del('Jan.Kowalski@Example.ORG');
ok($rc === 0 && str_contains($out, 'Success'), 'adres z wielkimi literami -> małe, skrzynka znaleziona i przeniesiona: ' . $rc . ' ' . substr($out, 0, 80));
ok(!$box('example.org/jan.kowalski'), 'skrzynka zniknęła z vhosts');
$moved = glob("$quar/example.org__jan.kowalski__*") ?: [];
ok(count($moved) === 1 && is_file("$moved[0]/cur/1") && file_get_contents("$moved[0]/cur/1") === 'mail one', 'poczta w kwarantannie (nie skasowana)');
ok($box('example.org/ala') && $box('other.net/bob'), 'inne skrzynki i domeny nietknięte');
[$rc, ] = $del('jan.kowalski@example.org');
eq($rc, 4, 'drugie usunięcie tej samej skrzynki: exit 4');

putFile("$mail/example.org/plik", 'x');
[$rc, ] = $del('plik@example.org');
eq($rc, 3, 'zwykły plik zamiast katalogu: exit 3');
$linked = @symlink("$mail/other.net/bob", "$mail/example.org/link");
if ($linked) {
    [$rc, ] = $del('link@example.org');
    ok($rc === 3 && $box('other.net/bob'), 'dowiązanie symboliczne: exit 3, cel nietknięty');
    unlink("$mail/example.org/link");
    mkdir("$d/outside/zed", 0777, true);
    symlink("$d/outside", "$mail/linked.org");
    [$rc, ] = $del('zed@linked.org');
    ok($rc === 3 && is_dir("$d/outside/zed"), 'domena będąca dowiązaniem poza vhosts: exit 3, katalog poza nietknięty');
    rmTree($quar);
    symlink("$d/outside", $quar);
    [$rc, ] = $del('ala@example.org');
    ok($rc === 8 && $box('example.org/ala'), 'kwarantanna jako dowiązanie: exit 8, skrzynka nietknięta');
    unlink($quar);
} else {
    skip('symlink() niedostępny (Windows bez uprawnień) — testy dowiązań pominięte', 3);
}
[$rc, ] = $del('ala@example.org');
ok($rc === 0 && !$box('example.org/ala'), 'kolejna skrzynka: przeniesiona (kwarantanna odtworzona)');

group('mailpanel-purge-deleted: wiek = czas usunięcia z nazwy, nie mtime');
$purge = static fn(array $more = []): array => runProc([$bash, posix(putFile("$d/purge.sh",
    shellScript('scripts/mailpanel-purge-deleted', ['QUARANTINE_DIR' => posix($quar)] + $more)))]);
$justMoved = glob("$quar/example.org__*") ?: [];
ok(count($justMoved) >= ($linked ? 1 : 2), 'skrzynki przeniesione przez delete-user są w kwarantannie (' . count($justMoved) . ')');
foreach ($justMoved as $jm) {
    touch($jm, time() - 400 * 86400);
}
mkdir("$quar/example.org__stary__20000101000000/cur", 0777, true);
mkdir("$quar/example.org__starypid__20000101000000-4242");
mkdir("$quar/reczny-katalog");
touch("$quar/reczny-katalog", time() - 400 * 86400);
[$rc, $out] = $purge();
eq($rc, 0, 'purge: exit 0');
ok(!is_dir("$quar/example.org__stary__20000101000000") && !is_dir("$quar/example.org__starypid__20000101000000-4242"), 'wpisy usunięte dawno (data w nazwie) skasowane');
ok(count(array_filter($justMoved, 'is_dir')) === count($justMoved), 'świeżo usunięte konta zostają mimo starego mtime (mv zachowuje mtime)');
ok(is_dir("$quar/reczny-katalog") && str_contains($out, 'kept (no deletion timestamp'), 'katalog bez daty w nazwie: nigdy kasowany, wypisany');
mkdir("$quar/example.org__zero__20000101000000");
[$rc, ] = $purge(['RETENTION_DAYS' => '0']);
ok($rc === 0 && is_dir("$quar/example.org__zero__20000101000000"), 'RETENTION_DAYS=0: nic nie jest kasowane');

finish(CHECKS);
