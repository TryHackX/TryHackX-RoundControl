<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const CHECKS = 45;

$bash  = needBash(CHECKS);
$p     = tmpDir('pf');
$cfg   = tmpDir('pf/etc');
$bak   = $p . '/backups';
$flags = tmpDir('pf/flags');
putFile("$p/postconf", "#!/bin/bash\nF=" . posix($flags) . "\n" . <<<'SH'
[ "$1" = "-c" ] || exit 64
dir=$2; shift 2
file=$dir/main.cf
[ "$1" = "-P" ] && { file=$dir/master.cf; shift; }
mode=$1; shift
case "$mode" in
  -M) grep -E "^${1%/*} inet " "$dir/master.cf" || { echo "postconf: warning: unmatched request: \"$1\"" >&2; exit 1; } ;;
  -h) sed -n "s#^$1 = ##p" "$file" ;;
  -e)
    [ -e "$F/ro" ] && { echo "postconf: fatal: open $file.tmp: Read-only file system" >&2; exit 1; }
    [ -e "$F/stuck" ] && exit 0
    for kv in "$@"; do
      k=${kv%%=*}
      { grep -v "^$k = " "$file"; echo "$k = ${kv#*=}"; } > "$file.tmp" && mv "$file.tmp" "$file"
    done ;;
  *) exit 64 ;;
esac
SH, 0755);
putFile("$p/postfix", "#!/bin/bash\n[ \"\$1\" = -c ] && [ \"\$3\" = check ] || exit 64\n[ -e " . posix($flags) . "/check ] && { echo 'fatal: bad'; exit 1; }\nexit 0\n", 0755);
putFile("$p/systemctl", "#!/bin/bash\necho \"\$*\" >> " . posix($flags) . "/calls\n[ -e " . posix($flags) . "/reload ] && { echo 'Job failed'; exit 1; }\nexit 0\n", 0755);
$script = putFile("$p/upl.sh", shellScript('scripts/update-postfix-limits.sh', [
    'POSTCONF' => posix("$p/postconf"), 'POSTFIX' => posix("$p/postfix"), 'SYSTEMCTL' => posix("$p/systemctl"),
    'CONFIG_DIR' => posix($cfg), 'BACKUP_DIR' => posix($bak), 'KEEP_BACKUPS' => '3']));
$run = static fn(string ...$args): array => runProc([$bash, posix($script), ...$args]);

$mainCf   = "myhostname = mail.example.org\nsmtpd_client_message_rate_limit = 15\nsmtpd_client_connection_rate_limit = 10\nsmtpd_client_connection_count_limit = 10\n";
$masterCf = "smtp inet n - y - - smtpd\nsubmission inet n - y - - smtpd\nsubmissions inet n - y - - smtpd\nsubmission/inet/smtpd_recipient_limit = 50\n";
$reset = static function (string $flag = '') use ($cfg, $flags, $bak, $mainCf, $masterCf): void {
    rmTree($flags);
    rmTree($bak);
    mkdir($flags);
    file_put_contents("$cfg/main.cf", $mainCf);
    file_put_contents("$cfg/master.cf", $masterCf);
    if ($flag !== '') {
        touch("$flags/$flag");
    }
};
$file  = static fn(string $f): string => (string) file_get_contents("$cfg/$f");
$value = static fn(string $k, string $f = 'main.cf'): string => preg_match('~^' . preg_quote($k, '~') . ' = (.*)$~m', $file($f), $m) === 1 ? $m[1] : '';
$three = static fn(string $prefix, string $f): array => array_map(static fn(string $k): string => $value($prefix . 'smtpd_client_' . $k, $f), ['message_rate_limit', 'connection_rate_limit', 'connection_count_limit']);
$calls = static fn(): string => trim((string) @file_get_contents("$flags/calls"));

group('update-postfix-limits.sh: arguments');
$reset();
foreach ([[], ['submission'], ['1', '2'], ['a', '1', '1'], ['-1', '1', '1'], ['1.5', '1', '1'], ['1', '1', '1', '1'], ['', '1', '1'], ['1234567', '1', '1'], ['1; id', '1', '1'],
          ['submission', '1', '2'], ['submission', '1', '2', '3', '4'], ['submission', 'submission', '1', '2', '3'], ['submissions', '1', '2', '3'], ['1', '2', '3', 'submission']] as $bad) {
    [$rc, $out] = $run(...$bad);
    ok($rc === 1 && str_contains($out, 'Inputs must be integers'), 'refused, code 1: [' . implode(' ', $bad) . ']');
}
eq([$file('main.cf'), $file('master.cf'), $calls(), is_dir($bak)], [$mainCf, $masterCf, '', false], '... nothing changed, copied or reloaded');

group('update-postfix-limits.sh: every port (main.cf)');
[$rc, $out] = $run('20', '5', '7');
ok($rc === 0 && str_starts_with($out, 'Postfix limits updated'), "saved: code 0 ($out)");
eq([$three('', 'main.cf'), $value('myhostname'), $file('master.cf')], [['20', '5', '7'], 'mail.example.org', $masterCf], 'three values in main.cf, the rest and master.cf untouched');
eq($calls(), 'reload postfix', 'Postfix reloaded once');
$copies = glob("$bak/main.cf.*") ?: [];
eq([count($copies), (string) @file_get_contents($copies[0] ?? '')], [1, $mainCf], 'a copy of the previous main.cf');
[$rc, ] = $run('007', '0', '1');
eq([$rc, $three('', 'main.cf')], [0, ['7', '0', '1']], 'leading zeros are decimal (007 = 7)');

group('update-postfix-limits.sh submission: only 587 and 465 (master.cf)');
$reset();
[$rc, $out] = $run('submission', '30', '40', '50');
ok($rc === 0 && str_starts_with($out, 'Postfix limits updated (submission)'), "saved: code 0 ($out)");
eq([$three('submission/inet/', 'master.cf'), $three('submissions/inet/', 'master.cf')], [['30', '40', '50'], ['30', '40', '50']], 'the same values for submission and submissions');
eq([$file('main.cf'), $value('submission/inet/smtpd_recipient_limit', 'master.cf')], [$mainCf, '50'], 'main.cf (port 25) and the other options untouched');
eq(count(glob("$bak/master.cf.*") ?: []), 1, 'a copy of the previous master.cf');
file_put_contents("$cfg/master.cf", str_replace("submissions inet n - y - - smtpd\n", '', $masterCf));
[$rc, ] = $run('submission', '1', '2', '3');
eq([$rc, $three('submission/inet/', 'master.cf'), $three('submissions/inet/', 'master.cf')], [0, ['1', '2', '3'], ['', '', '']], 'without submissions only submission is set');
file_put_contents("$cfg/master.cf", "smtp inet n - y - - smtpd\n");
[$rc, $out] = $run('submission', '1', '2', '3');
ok($rc === 2 && $file('master.cf') === "smtp inet n - y - - smtpd\n", "neither of them: code 2 ($out)");

group('update-postfix-limits.sh: nothing changes when a step fails');
foreach (['main.cf' => ['20', '5', '7'], 'master.cf' => ['submission', '20', '5', '7']] as $f => $args) {
    $before = $f === 'main.cf' ? $mainCf : $masterCf;
    foreach (['ro' => 3, 'stuck' => 3, 'check' => 4] as $flag => $code) {
        $reset($flag);
        [$rc, $out] = $run(...$args);
        ok($rc === $code && !str_contains($out, 'updated') && str_contains($out, 'previous settings are in place'), "$f, $flag: code $code and no success (" . substr($out, 0, 90) . ')');
        eq([$file($f), $calls()], [$before, ''], "$f, $flag: the file byte for byte as before, no reload");
        if ($flag === 'ro') {
            ok(str_contains($out, 'ReadWritePaths='), "$f, $flag: the message names ReadWritePaths");
        }
    }
    $reset('reload');
    [$rc, $out] = $run(...$args);
    ok($rc === 5 && !str_contains($out, 'updated') && str_contains($out, 'systemctl reload postfix'), "$f: saved, not reloaded: code 5 and the command to run ($out)");
}
$reset();
file_put_contents($bak, 'not a directory');
[$rc, $out] = $run('20', '5', '7');
ok($rc === 2 && $file('main.cf') === $mainCf, "no place for the copy: code 2, nothing changed ($out)");
unlink($bak);
for ($i = 1; $i <= 5; $i++) {
    putFile("$bak/main.cf.2020010100000$i-1", "old $i");
}
putFile("$bak/main.cf.by-hand", 'mine');
$run('20', '5', '7');
$left = array_map('basename', glob("$bak/*") ?: []);
ok(count($left) === 4 && in_array('main.cf.by-hand', $left, true) && !in_array('main.cf.20200101000003-1', $left, true) && in_array('main.cf.20200101000005-1', $left, true), 'the newest KEEP_BACKUPS copies stay, foreign files too: ' . implode(', ', $left));

finish(CHECKS);
