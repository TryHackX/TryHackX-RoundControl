<?php
declare(strict_types=1);

/**
 * The Fail2Ban filters and jail files of system/fail2ban, on log lines of Debian 13 (tests/probki). The expressions are
 * read as Fail2Ban 1.1.0 reads them; where fail2ban-regex is installed, it has to agree.
 */

require __DIR__ . '/lib.php';

const HOST = '(?:::f{4,6}:)?(?P<host>(?:\d{1,3}\.){3}\d{1,3}|(?:[0-9a-fA-F]{1,4}::?|::){1,7}(?:[0-9a-fA-F]{1,4}|(?<=:):))';

/** The failregex lines of a filter file; %(known/failregex)s, the lines of the distribution, left out. @return string[] */
function failregex(string $file): array
{
    $text = (string) preg_replace('/^[#;].*$/m', '', repoFile('system/fail2ban/filter.d/' . $file));
    if (preg_match('/^failregex\s*=(.*?)(?=^\S|\z)/ms', $text, $m) !== 1) {
        throw new RuntimeException("$file: no failregex");
    }
    $lines = array_filter(array_map('trim', explode("\n", $m[1])), static fn(string $l): bool => $l !== '' && $l !== '%(known/failregex)s');
    return array_map(static fn(string $l): string => '~' . str_replace(['~', '<F-USER>', '</F-USER>', '<HOST>'], ['\~', '(?P<user>', ')', HOST], $l) . '~D', array_values($lines));
}

function banned(array $regexes, string $line): ?string
{
    foreach ($regexes as $re) {
        $r = preg_match($re, $line, $m);
        if ($r === false) {
            ok(false, 'not a regular expression: ' . $re);
        } elseif ($r === 1) {
            return $m['host'];
        }
    }
    return null;
}

/** @return string[] */
function sample(string $name): array
{
    return explode("\n", trim(repoFile("tests/probki/$name.txt")));
}

$real = PHP_OS_FAMILY !== 'Windows' && runProc(['sh', '-c', 'command -v fail2ban-regex'])[0] === 0;

/** What the installed fail2ban-regex finds: address => lines. A copy of /etc/fail2ban/filter.d with ours on top. */
function fail2banRegex(string $filter, array $lines): array
{
    $dir = tmpDir('fail2ban');
    runProc(['cp', '-r', '/etc/fail2ban/filter.d', '/etc/fail2ban/fail2ban.conf', $dir]);
    foreach (glob(ROOT . '/system/fail2ban/filter.d/*') ?: [] as $f) {
        copy($f, "$dir/filter.d/" . basename($f));
    }
    $log = putFile("$dir/log", implode("\n", array_map(static fn(string $l): string => 'Dec 24 21:38:04 mail ' . $l, $lines)) . "\n");
    [, $out] = runProc(['fail2ban-regex', '-c', $dir, '--print-all-matched', '-v', $log, $filter]);
    preg_match_all('/^\|\s+([0-9a-f.:]+)\s+\w{3} \w{3} \d/m', $out, $m);
    $n = array_count_values($m[1]);
    ksort($n);
    return $n;
}

group('dovecot.local: failed sign-ins as Dovecot 2.4 writes them');
$re = failregex('dovecot.local');
ok(str_contains(repoFile('system/fail2ban/filter.d/dovecot.local'), 'failregex = %(known/failregex)s'), 'the expressions of the distribution stay');
$counted = [];
foreach (sample('dovecot') as $line) {
    [$program, $message] = explode(': ', $line, 2);
    $want = str_contains($message, '(auth failed') ? (str_contains($line, 'rip=2001:db8::7') ? '2001:db8::7' : '203.0.113.7') : null;
    $got  = banned($re, $message);
    eq($got, $want, "$program: " . substr($message, 0, 170));
    if ($got !== null) {
        $counted[$got] = ($counted[$got] ?? 0) + 1;
    }
}
$t0 = microtime(true);
foreach (['Login aborted: ' . str_repeat('a() ', 20000), 'Login aborted: x (auth failed, 1 attempts in 2 secs) (auth_failed): user=<' . str_repeat('>, rip=1.1.1.1', 4000)] as $evil) {
    @preg_match($re[0], $evil);
}
ok(microtime(true) - $t0 < 1, sprintf('a made-up line of 80 KB costs no time (%.2f s)', microtime(true) - $t0));
if ($real) {
    ksort($counted);
    eq(fail2banRegex('dovecot', array_map(static fn(string $l): string => "dovecot[2119]: $l", sample('dovecot'))), $counted, 'fail2ban-regex finds the same');
} else {
    skip('no fail2ban-regex on this machine', 1);
}

group('mailpanel-portal.conf: the lines of the portal');
$re = failregex('mailpanel-portal.conf');
$found = array_map(static fn(string $l): ?string => banned($re, "mail mailpanel[7]: $l"), sample('portal'));
eq($found, ['203.0.113.7', '2001:db8::7', '203.0.113.7', null], 'wrong passwords count, a wrong password in a confirmation window does not');
eq(banned($re, 'mail mailpanel[7]: auth-failure ip=203.0.113.7 kind=admin user=x ip=198.51.100.50 kind=admin user=y'), null, 'a line the portal cannot have written');
eq(banned($re, 'mail other[7]: auth-failure ip=203.0.113.7 kind=admin user=x'), null, 'another program');
if ($real) {
    eq(fail2banRegex('mailpanel-portal', array_map(static fn(string $l): string => "mailpanel[7]: $l", sample('portal'))), ['2001:db8::7' => 1, '203.0.113.7' => 2], 'fail2ban-regex finds the same');
} else {
    skip('no fail2ban-regex on this machine', 1);
}
foreach (['panel-permaban.conf', 'panel-tempban.conf'] as $f) {
    $hits = array_filter(array_merge(sample('dovecot'), sample('portal'), sample('ssh'), sample('postfix')), static fn(string $l): bool => banned(failregex($f), $l) !== null);
    eq($hits, [], "$f matches nothing: that jail is filled by the panel only");
}

group('the jail files');
/** @return array<string,array<string,string>> */
$ini = static function (string $file): array {
    $out = [];
    $sec = '';
    foreach (explode("\n", repoFile('system/fail2ban/' . $file)) as $l) {
        if (preg_match('/^\[([^\]]+)\]$/', $l, $m) === 1) {
            $sec = $m[1];
            $out[$sec] = [];
        } elseif (preg_match('/^([a-z.]+) = (.*)$/', $l, $m) === 1) {
            $out[$sec][$m[1]] = $m[2];
        } elseif ($l !== '' && $l[0] !== '#') {
            ok(false, "$file: a line that is neither an option nor a comment: $l");
        }
    }
    return $out;
};
$local = $ini('jail.local.example');
$own   = $ini('jail.d/mailpanel.local');
eq(array_keys($local), ['DEFAULT', 'mailpanel-portal', 'dovecot', 'postfix-sasl', 'recidive'], 'jail.local: [DEFAULT] and the four jails of the Fail2Ban tab');
eq(array_keys($own), ['panel-permaban', 'panel-tempban'], 'jail.d/mailpanel.local: only the two jails nobody edits, so that an update may replace it');
eq([$local['mailpanel-portal']['enabled'], $local['mailpanel-portal']['filter'], $local['mailpanel-portal']['backend'], $local['mailpanel-portal']['maxretry'],
    $local['mailpanel-portal']['findtime'], $local['mailpanel-portal']['bantime']], ['true', 'mailpanel-portal', 'systemd', '10', '10m', '1h'], 'the portal jail: on, ten attempts in ten minutes, an hour');
eq([$own['panel-tempban']['bantime'], $own['panel-tempban']['bantime.increment'], $own['panel-permaban']['bantime']], ['90d', 'false', '-1'], 'panel-tempban keeps 90 days, panel-permaban has no end');
foreach (['mailpanel-portal' => $local, 'panel-permaban' => $own, 'panel-tempban' => $own] as $jail => $file) {
    ok(is_file(ROOT . '/system/fail2ban/filter.d/' . $file[$jail]['filter'] . '.conf'), "[$jail] has its filter in the package");
}
ok(!isset($local['DEFAULT']['enabled']), 'no "enabled" under [DEFAULT]: it would switch on every jail there is');
preg_match_all('/@[A-Z_]+@/', repoFile('system/fail2ban/jail.local.example'), $m);
eq(array_values(array_unique($m[0])), ['@MAIL_BACKEND@'], 'one placeholder for install.sh');

finish();
