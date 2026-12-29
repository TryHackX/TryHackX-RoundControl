<?php
declare(strict_types=1);

/** mailpanel-scan.sh on journal lines of Debian 13 (Dovecot 2.4.1, Postfix 3.10, OpenSSH 10): tests/probki/*.txt. */

require __DIR__ . '/lib.php';

const CHECKS = 29;

$bash = needBash(CHECKS);
$dir  = tmpDir('scan');
$log  = "$dir/calls";
putFile("$dir/journalctl", "#!/bin/bash\nprintf '%s\\n' \"\$*\" >> '" . posix($log) . "'\nS='" . posix(ROOT . '/tests/probki') . "'\nF='" . posix($dir) . "'\n" . <<<'SH'
case "$1" in
  --unit=ssh) n=ssh ;;
  --unit=dovecot) n=dovecot ;;
  --unit='postfix*') n=postfix ;;
  --identifier=mailpanel) n=portal ;;
  --system) [ -e "$F/first" ] || exit 0
     read -r first < "$F/first"; echo "$first"
     for ((i = 0; i < 9000; i++)); do echo "2026-12-23T10:00:00+0100 mail systemd[1]: a later line of the journal"; done; exit 0 ;;
  *) exit 64 ;;
esac
[ -e "$F/fail_$n" ] && { echo "Failed to open the journal" >&2; exit 1; }
[ -e "$F/empty" ] && exit 0
[ -e "$F/many" ] && { for ((i = 0; i < 700; i++)); do echo "auth-failure ip=10.0.$((i / 250)).$((i % 250)) kind=admin user=x"; done; exit 0; }
cat "$S/$n.txt"
SH, 0755);
$script = putFile("$dir/scan.sh", shellScript('scripts/mailpanel-scan.sh', ['JOURNALCTL' => posix("$dir/journalctl")]));
$scan = static function (string ...$args) use ($bash, $script): array {
    [$rc, , $out, $err] = runProc([$bash, posix($script), ...$args]);
    return [$rc, $out === '' ? [] : explode("\n", rtrim($out, "\n")), $err];
};
$from = '2026-12-01';
$to   = '2026-12-24';

group('mailpanel-scan.sh: the address the program wrote, never one from the typed name');
$want = [
    'ssh'     => ['8 ssh 203.0.113.7', '1 ssh 2001:db8::7'],
    'dovecot' => ['10 dovecot 203.0.113.7', '1 dovecot 2001:db8::7'],
    'postfix' => ['5 postfix 203.0.113.7', '1 postfix 2001:db8::7'],
    'portal'  => ['2 portal 203.0.113.7', '1 portal 2001:db8::7'],
];
foreach ($want as $source => $lines) {
    [$rc, $got, ] = $scan($from, $to, $source);
    eq([$rc, $got], [0, $lines], "$source: failed sign-ins only; not 198.51.100.50 (a typed name) and not 203.0.113.99 (signed in, no attempt, Dovecot away, a confirmation window)");
}
@unlink($log);
[$rc, $got, ] = $scan($from, $to);
$all = array_merge(...array_values($want));
sort($all);
$sorted = $got;
sort($sorted);
eq([$rc, $sorted], [0, $all], 'without a source: all four together');
eq($got[0] ?? '', '10 dovecot 203.0.113.7', '... the busiest first');
$calls = array_filter(explode("\n", (string) @file_get_contents($log)));
ok(count($calls) === 5 && count(array_filter($calls, static fn(string $c): bool => str_contains($c, "--since $from --until $to 23:59:59 --quiet --no-pager --output=cat"))) === 4,
    'the last day is read to its end, the lines without a prefix');

group('mailpanel-scan.sh: "nothing found" and "could not look" are two answers');
touch("$dir/empty");
eq($scan($from, $to, 'ssh'), [0, [], ''], 'an empty journal: code 0, no lines');
unlink("$dir/empty");
touch("$dir/fail_dovecot");
[$rc, $got, $err] = $scan($from, $to, 'dovecot');
ok($rc === 2 && $got === [] && str_contains($err, 'dovecot could not be read'), 'journalctl fails: code 2');
[$rc, $got, ] = $scan($from, $to);
ok($rc === 2 && count($got) === 6, 'one of four fails: code 2, the other three are listed');
unlink("$dir/fail_dovecot");
touch("$dir/many");
[$rc, $got, ] = $scan($from, $to, 'portal');
eq([$rc, count($got)], [0, 500], 'more than 500 addresses: 500 lines and still code 0');
unlink("$dir/many");

group('mailpanel-scan.sh: the day the journal begins');
$first = static fn(string $line): array => [file_put_contents("$dir/first", "$line\n"), $scan($from, $to, 'ssh')][1];
eq($first('2026-12-18T23:39:47+0100 mail sshd[1]: x'), [0, [...$want['ssh'], 'LOG_FROM 2026-12-18'], ''], 'later than the first day asked for: named in the last line, code 0, no noise');
eq($first('2026-12-01T00:00:01+0100 mail sshd[1]: x')[1], $want['ssh'], 'on that very day: nothing to say');
eq($first('2026-11-02T08:00:00+0100 mail sshd[1]: x')[1], $want['ssh'], 'earlier: nothing to say');
eq($first('-- No entries --')[1], $want['ssh'], 'no date in the line: nothing to say');
$first('2027-01-05T08:00:00+0100 mail sshd[1]: x');
eq($scan($from, $to)[1][6 + 2] ?? '', 'LOG_FROM 2027-01-05', 'later than the last day: named too, once for all four sources');
touch("$dir/fail_ssh");
eq(array_slice($scan($from, $to, 'ssh'), 0, 2), [2, []], 'a source that could not be read: only code 2');
unlink("$dir/fail_ssh");
unlink("$dir/first");

group('mailpanel-scan.sh: arguments');
@unlink($log);
foreach ([[], [$from], [$from, $to, 'all'], [$from, $to, ''], [$from, $to, 'ssh', 'x'], [$from, $to, '../ssh'], ['2026-13-01', $to], ['2026-02-30', '2026-03-01'],
          [$to, $from], ["$from; id", $to], ['yesterday', 'today']] as $bad) {
    [$rc, $got, ] = $scan(...$bad);
    ok($rc === 1 && preg_match('/^ERR_(DATE|SRC)$/D', implode('', $got)) === 1, 'refused, code 1: [' . implode(' ', $bad) . ']');
}
ok(!is_file($log), '... without touching the journal');

finish(CHECKS);
