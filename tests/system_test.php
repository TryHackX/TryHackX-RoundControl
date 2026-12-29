<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\System\Fail2ban;
use App\System\LogScanner;
use App\System\Mailboxes;
use App\System\Postfix;
use App\System\Shell;

bootApp(['APP_ENV' => 'prod']);
$sys = new FakeSystem(tmpDir('system'));
$sys->install();

group('Fail2Ban: what fail2ban-client 1.1.0 answers, as the panel reads it');
eq(Fail2ban::jails(), FakeSystem::JAILS, 'the list of jails');
ok(Fail2ban::ban('dovecot', '203.0.113.7') && Fail2ban::ban('recidive', '2001:db8::7'), 'banip in two jails');
eq(array_filter((array) Fail2ban::banned()), ['dovecot' => ['203.0.113.7'], 'recidive' => ['2001:db8::7']], 'banned: every jail with its addresses');
eq([Fail2ban::banList('recidive'), Fail2ban::banList('postfix-sasl'), Fail2ban::banList('no-such-jail')], [['2001:db8::7'], [], null], 'status JAIL: the list, an empty one, a jail that does not exist');
$sys->ban('panel-tempban', '203.0.113.9', 3600);
$sys->ban('panel-permaban', '203.0.113.9');
$end = Fail2ban::endTimes('panel-tempban')['203.0.113.9'] ?? ['end' => 0, 'perm' => null];
ok(abs((int) $end['end'] - time() - 3600) <= 3 && $end['perm'] === false, 'get JAIL banip --with-time: the end of a timed ban');
eq(Fail2ban::endTimes('panel-permaban'), ['203.0.113.9' => ['end' => null, 'perm' => true]], '... and a ban for good (bantime -1, year 9999)');
eq([Fail2ban::where('203.0.113.9'), Fail2ban::where('203.0.113.200')], [['panel-permaban', 'panel-tempban'], []], 'banned IP: the jails that hold it, or none');
ok(Fail2ban::unbanEverywhere('203.0.113.9') && Fail2ban::where('203.0.113.9') === [], 'unban IP: out of every jail');
$sys->fail('fail2ban-client set recidive banip');
ok(!Fail2ban::ban('recidive', '203.0.113.1') && Fail2ban::ban('dovecot', '203.0.113.1'), 'a refused ban is reported, other jails still work');
$sys->fail('fail2ban-client');
eq([Fail2ban::banned(), Fail2ban::jails(), Fail2ban::where('203.0.113.7')], [null, null, null], 'Fail2Ban does not answer: null, not "nobody is banned"');
$sys->fail('fail2ban-client', null);
$sys->calls();
ok(!Fail2ban::ban('dovecot', 'not-an-address') && !Fail2ban::ban('dovecot; id', '203.0.113.1') && !Fail2ban::unban("dovecot\n", '203.0.113.1') && $sys->calls() === [], 'a bad address or jail name never reaches a command');

group('Postfix, Dovecot, the quarantine and the log scanner');
$limits = ['message_rate_limit' => 15, 'connection_rate_limit' => 10, 'connection_count_limit' => 10];
eq([Postfix::available(), Postfix::limits(), Postfix::submissionLimits()], [true, $limits, []], 'limits in force; none of their own for ports 587 and 465');
$own = ['message_rate_limit' => 5, 'connection_rate_limit' => 6, 'connection_count_limit' => 7];
ok(Postfix::apply($own, true)['ok'] && Postfix::submissionLimits() === $own && Postfix::limits() === $limits, 'limits for 587 and 465 leave port 25 alone');
$sys->state('quota', ['jan@example.test' => [512, 1024, 3], 'free@example.test' => [2048, 0, 9]]);
eq(Mailboxes::quota('jan@example.test'), ['used_kb' => 512, 'limit_kb' => 1024, 'pct' => 50, 'msgs' => 3], 'quota: used, limit, per cent, messages');
eq([Mailboxes::quota('free@example.test')['pct'] ?? null, Mailboxes::quota('nobody@example.test')], [0, null], 'no limit = 0 %; an unknown account = nothing');
$sys->state('mailboxes', ['jan@example.test']);
eq([Mailboxes::delete('Jan@Example.test'), Mailboxes::delete('jan@example.test')], [['ok' => true, 'code' => 0], ['ok' => true, 'code' => 4]], 'the mailbox moves to the quarantine; the second time there is none');
$q = Mailboxes::quarantine() ?? [];
eq([count($q), $q[0]['email'] ?? '', $q[0]['kb'] ?? 0], [1, 'jan@example.test', 2048], 'the quarantine list: address, time, size');
eq([Mailboxes::restore('jan@example.test', '20200101000000'), Mailboxes::restore('jan@example.test', $q[0]['stamp'] ?? ''), Mailboxes::quarantine()], [2, 0, []], 'restore by address and time');
$sys->state('who', ["jan@example.test\t2\timap\t(101 102)\t(203.0.113.5)", "janek@example.test\t1\timap\t(103)\t(203.0.113.6)"]);
eq(Mailboxes::connections('jan@example.test'), [['service' => 'imap', 'ip' => '203.0.113.5', 'count' => 2]], 'connections of this account only');
$sys->state('scan', ['ssh' => "  12 sshd 203.0.113.5\n   3 sshd 2001:db8::6\nnoise\n   9 sshd not-an-address"]);
eq(LogScanner::scan('2026-12-01', '2026-12-24', 'ssh'), ['code' => 0, 'rows' => [['ip' => '203.0.113.5', 'svc' => 'sshd', 'c' => 12], ['ip' => '2001:db8::6', 'svc' => 'sshd', 'c' => 3]], 'log_from' => null],
    'scanner lines: count, service, address; anything else is left out');
$sys->state('scan', ['ssh' => "  12 sshd 203.0.113.5\nLOG_FROM 2026-12-18", 'dovecot' => 'LOG_FROM 2026-12-18; id']);
eq([LogScanner::scan('2026-12-01', '2026-12-24', 'ssh')['log_from'], LogScanner::scan('2026-12-01', '2026-12-24', 'dovecot')['log_from']], ['2026-12-18', null], 'the first day of the journal, only when it is a date');
$sys->fail('/usr/local/bin/mailpanel-scan.sh', 124);
eq(LogScanner::scan('2026-12-01', '2026-12-24', 'ssh')['code'], 124, 'a scan that ran out of time says so');

group('Shell: real processes');
Shell::$fake = null;
if (PHP_OS_FAMILY === 'Windows') {
    ok(!Shell::enabled() && Shell::run(['id'])['code'] === -1, 'Windows: no command is ever run');
    skip('real commands run on Linux only', 6);
    finish();
}
$bin = tmpDir('bin');
putFile("$bin/sudo", "#!/bin/bash\nshift\n[ \"\$1\" = slow ] && exec sleep 5\n[ \"\$1\" = in ] && exec wc -c\necho oops >&2\nprintf '%s\\n' \"\$@\"\nexit 3\n", 0755);
putenv("PATH=$bin:" . getenv('PATH'));
ok(Shell::enabled(), 'Linux, not in dev mode: commands run');
$args = ["it's", 'a b', '$(id)', '`id`', '; id', '"', '-x', 'ą'];
eq(Shell::sudo($args), ['code' => 3, 'out' => $args], 'every argument arrives as it is, the exit code comes back');
eq(Shell::sudo(['x'], 0, true), ['code' => 3, 'out' => ['oops', 'x']], 'stderr only on request');
$t0 = microtime(true);
eq(Shell::sudo(['slow'], 1)['code'], 124, 'a command over its time is stopped');
ok(microtime(true) - $t0 < 3, '... in time');
eq(Shell::sudoPipe(['in'], str_repeat("# jail.local\n", 4000)), ['code' => 0, 'out' => "52000\n"], 'a proposal of 52 KB goes in whole on standard input');
eq(Shell::sudoPipe(['x'], 'abc')['code'], 3, '... and a refusal comes back as its exit code');

finish();
