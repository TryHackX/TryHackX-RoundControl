<?php
declare(strict_types=1);

/**
 * system/sudoers.d/mailpanel, read the way sudo 1.9.16 reads it: ^regex$ has to match the whole argument string, "" means
 * no arguments, anything else is literal. The same lists were checked with the real sudo on Debian 13; visudo runs here
 * when the machine has it.
 */

require __DIR__ . '/lib.php';

use App\System\Fail2ban;
use App\System\Health;
use App\System\JailConfig;
use App\System\LogScanner;
use App\System\Mailboxes;
use App\System\Postfix;
use App\System\Shell;

$text  = (string) preg_replace('/\\\\\n\s*/', ' ', repoFile('system/sudoers.d/mailpanel'));
$lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn(string $l): bool => $l !== '' && $l[0] !== '#'));

/** @return array<int,array{0:string,1:?string}> path, arguments (null = any) */
function commands(string $list, array $aliases): array
{
    $out = [];
    foreach (preg_split('/\s*,\s*/', trim($list)) as $c) {
        if (isset($aliases[$c])) {
            array_push($out, ...commands($aliases[$c], $aliases));
        } elseif (preg_match('~^(/\S+)(?:\s+(.+))?$~', $c, $m) === 1) {
            $out[] = [$m[1], $m[2] ?? null];
        } else {
            ok(false, "neither a command nor an alias: $c");
        }
    }
    return $out;
}

$aliases = [];
$rules   = [];
$granted = [];
foreach ($lines as $l) {
    if (preg_match('/^Cmnd_Alias\s+(\w+)\s*=\s*(.+)$/', $l, $m) === 1) {
        $aliases[$m[1]] = $m[2];
    } elseif (preg_match('/^(\S+)\s+ALL=\(root\)\s+NOPASSWD:\s*(.+)$/', $l, $m) === 1) {
        $granted[$m[1]] = true;
        array_push($rules, ...commands($m[2], $aliases));
    } else {
        ok($l === 'User_Alias ROUNDCONTROL_USER = mailweb', "a line of a known kind: $l");
    }
}

function isRegex(?string $args): bool
{
    return $args !== null && strlen($args) > 1 && $args[0] === '^' && str_ends_with($args, '$');
}

function allowed(string $cmdline): bool
{
    global $rules;
    [$path, $args] = explode(' ', $cmdline, 2) + [1 => ''];
    foreach ($rules as [$p, $a]) {
        if ($p === $path && ($a === null || ($a === '""' ? $args === '' : (isRegex($a) ? preg_match('~' . $a . '~D', $args) === 1 : $a === $args)))) {
            return true;
        }
    }
    return false;
}

group('the file');
ok(count($rules) >= 20, count($rules) . ' commands');
eq(array_keys($granted), ['ROUNDCONTROL_USER'], 'every rule is for the user of the panel pool, named once; none for www-data');
ok(count(preg_grep('/^User_Alias ROUNDCONTROL_USER = mailweb$/', $lines) ?: []) === 1, 'the line install.sh replaces');
eq(array_filter(array_keys($aliases), static fn(string $a): bool => !str_starts_with($a, 'ROUNDCONTROL_')), [], 'aliases start with ROUNDCONTROL_: the same name in two files stops sudo as a whole');
foreach ($rules as [$p, $a]) {
    $label = basename($p) . ' ' . $a;
    ok($a !== null && preg_match('~^/[A-Za-z0-9/._-]+[A-Za-z0-9]$~D', $p) === 1, "a plain path with its arguments named: $label");
    ok(isRegex($a) || preg_match('/^(?:""|[A-Za-z0-9_ -]+)$/D', (string) $a) === 1, "no wildcard outside ^...\$: $label");
    ok(!isRegex($a) || (!str_contains($a, '.*') && !str_contains($a, '.+') && !str_contains((string) preg_replace('/\[[^\]]*\]/', '', $a), '.') && !str_contains($a, '\\')),
        "every character of the regex is spelled out: $label");
}
[$rc, $path] = PHP_OS_FAMILY === 'Windows' ? [1, ''] : runProc(['sh', '-c', 'PATH=$PATH:/usr/sbin command -v visudo']);
if ($rc === 0) {
    [$rc, $out] = runProc([$path, '-cf', ROOT . '/system/sudoers.d/mailpanel']);
    eq($rc, 0, "visudo -cf: $out");
} else {
    skip('no visudo on this machine', 1);
}

$F = '/usr/bin/fail2ban-client';
$D = '/usr/bin/doveadm';
$B = '/usr/local/bin';
group('allowed');
foreach ([
    "$F ping", "$F status", "$F status dovecot", "$F status panel-tempban", "$F set dovecot banip 203.0.113.7", "$F set panel-permaban banip 2001:db8::7",
    "$F set recidive unbanip 203.0.113.7", "$F get dovecot banip --with-time", "$F unban 203.0.113.7", "$F unban 2001:db8::7", "$F banned", "$F banned 2001:db8::7",
    '/usr/local/sbin/mailpanel-f2b-apply', '/usr/local/sbin/mailpanel-check run',
    "$B/update-postfix-limits.sh", "$B/update-postfix-limits.sh 100 10 5", "$B/update-postfix-limits.sh submission 100 10 5",
    "$B/mailpanel-delete-user.sh", "$B/mailpanel-delete-user.sh a@example.com", "$B/mailpanel-delete-user.sh a.b-c_d+e@sub.example.org",
    "$B/mailpanel-restore-user.sh", "$B/mailpanel-restore-user.sh list", "$B/mailpanel-restore-user.sh a.b-c_d+e@sub.example.org 20261224120000",
    "$D -f flow quota get -u user.name+tag@example.com", "$D -f tab who jan@example.org", "$D kick jan@example.org", "$D auth cache flush jan@example.org",
    "$B/mailpanel-scan.sh 2026-01-01 2026-01-31", "$B/mailpanel-scan.sh 2026-01-01 2026-01-31 ssh", "$B/mailpanel-scan.sh 2026-01-01 2026-01-31 dovecot",
    "$B/mailpanel-scan.sh 2026-01-01 2026-01-31 postfix", "$B/mailpanel-scan.sh 2026-01-01 2026-01-31 portal",
] as $c) {
    ok(allowed($c), $c);
}

group('refused');
foreach ([
    "$F", "$F reload", "$F stop", "$F start", "$F restart", "$F set loglevel 4", "$F -c /tmp/evil status", "$F ping x", "$F status dovecot x", "$F status ../x", "$F status -h", "$F status *",
    "$F unban", "$F unban --all", "$F unban *", "$F unban 1.2.3.4 5.6.7.8", "$F unban 1.2.3.4\n", "$F banned --all", "$F banned 1.2.3.4 x", "$F banned *",
    "$F set dovecot banip", "$F set dovecot banip 1.2.3.4 5.6.7.8", "$F set dovecot banip 1.2.3.4 ; id", "$F set dovecot banip 1.2.3.4\\", "$F set -x banip 1.2.3.4",
    "$F set dovecot action nftables actionban touch banip 1.2.3.4", "$F set dovecot addaction x", "$F set dovecot addlogpath /etc/shadow", "$F set panel-tempban bantime 60",
    "$F get dovecot banip", "$F get dovecot banip --with-time x", "$F get dovecot actionban",
    '/usr/local/sbin/mailpanel-f2b-apply --selftest', '/usr/local/sbin/mailpanel-check', '/usr/local/sbin/mailpanel-check run x',
    "$B/update-postfix-limits.sh 1 2", "$B/update-postfix-limits.sh 1 2 3 4", "$B/update-postfix-limits.sh -1 2 3", "$B/update-postfix-limits.sh a b c", "$B/update-postfix-limits.sh 1  2 3",
    "$B/update-postfix-limits.sh submission", "$B/update-postfix-limits.sh submission 1 2", "$B/update-postfix-limits.sh submissions 1 2 3", "$B/update-postfix-limits.sh 1 2 3; id",
    "$B/mailpanel-delete-user.sh ../x@example.com", "$B/mailpanel-delete-user.sh a@example.com b@example.com", "$B/mailpanel-delete-user.sh -rf", "$B/mailpanel-delete-user.sh User@Example.com",
    "$B/mailpanel-delete-user.sh .@example.com", "$B/mailpanel-delete-user.sh a@example.com/..", "$B/mailpanel-delete-user.sh a@-example.com", "$B/mailpanel-delete-user.sh *",
    "$B/mailpanel-restore-user.sh list x", "$B/mailpanel-restore-user.sh a@example.com", "$B/mailpanel-restore-user.sh a@example.com 2026", "$B/mailpanel-restore-user.sh a@example.com 20261224120000 x",
    "$B/mailpanel-restore-user.sh ../a@example.com 20261224120000", "$B/mailpanel-restore-user.sh a@example.com 20261224120000/..", "$B/mailpanel-restore-user.sh a@example.com ../20261224120000",
    "$D", "$D stop", "$D who a@example.org", "$D -f tab who", "$D -f tab who *", "$D -f json who a@example.org", "$D kick", "$D kick *", "$D kick *@example.org", "$D kick jan", "$D kick jan@example.org x",
    "$D kick -a /tmp/x jan@example.org", "$D auth cache flush", "$D auth cache flush jan@example.org ala@example.org", "$D -f flow quota get -A", "$D -f flow quota get -u -A",
    "$D -f flow quota get -u a@example.org -x", "$D -f flow quota recalc -u a@example.org", "$D -f json quota get -u a@example.org", "$D -f flow quota get -u a@example.org|id",
    "$B/mailpanel-scan.sh", "$B/mailpanel-scan.sh 2026-01-01", "$B/mailpanel-scan.sh *", "$B/mailpanel-scan.sh 2026-01-01 2026-01-31 all", "$B/mailpanel-scan.sh 2026-01-01 2026-01-31 ssh x",
    "$B/mailpanel-scan.sh 2026-01-01 \$(id)", "$B/mailpanel-scan.sh 2026-01-01 2026-01-31 ../../x", "$B/mailpanel-scan.sh -x 2026-01-31",
    '/bin/sh -c id', '/usr/bin/systemctl reload postfix', '/usr/sbin/postconf -e x=1',
] as $c) {
    ok(!allowed($c), $c);
}

group('every command the panel really runs through sudo has its rule');
bootApp(['APP_ENV' => 'prod', 'F2B_JAIL_LOCAL' => tmpDir() . '/jail.local']);
$seen = [];
Shell::$fake = static function (array $args, ?string $stdin) use (&$seen): array {
    if ($args[0] === 'sudo') {
        $seen[] = implode(' ', array_slice($args, 2));
    }
    return ['code' => 1, 'out' => []];
};
$ip = '2001:db8::7';
$who = 'Jan.K+x@Example.test';
Fail2ban::banned();
Fail2ban::jails();
Fail2ban::banList('panel-tempban');
Fail2ban::endTimes('panel-tempban');
Fail2ban::where($ip);
Fail2ban::unbanEverywhere($ip);
Fail2ban::ban('panel-permaban', $ip);
Fail2ban::unban('panel-permaban', $ip);
Postfix::available();
Postfix::apply(['message_rate_limit' => 15, 'connection_rate_limit' => 10, 'connection_count_limit' => 0]);
Postfix::apply(['message_rate_limit' => 15, 'connection_rate_limit' => 10, 'connection_count_limit' => 0], true);
Mailboxes::canRestore();
Mailboxes::quarantine();
Mailboxes::restore($who, '20261224120000');
Mailboxes::disconnect($who);
Mailboxes::connections($who);
Mailboxes::quota($who);
foreach (LogScanner::SOURCES as $source) {
    LogScanner::scan('2026-12-01', '2026-12-24', $source);
}
JailConfig::install("[DEFAULT]\n");
Health::run();
Shell::$fake = static function (array $args, ?string $stdin) use (&$seen): array {
    $seen[] = implode(' ', array_slice($args, 2));
    return ['code' => 0, 'out' => ['Invalid email format']];
};
Mailboxes::delete($who);
Shell::$fake = null;
$seen = array_values(array_unique(array_map(static fn(string $c): string => (string) preg_replace('/^fail2ban-client(?= |$)/', '/usr/bin/fail2ban-client', $c), $seen)));
foreach ($seen as $c) {
    ok(allowed($c), $c);
}
$used = array_unique(array_map(static fn(string $c): string => strstr("$c ", ' ', true), $seen));
eq(array_values(array_diff(array_unique(array_column($rules, 0)), $used)), [], 'and no rule is there for a program the panel does not use');
$direct = array_filter(glob(ROOT . '/app/src/System/*.php') ?: [], static fn(string $f): bool => preg_match('/[\'"]sudo\b/', (string) file_get_contents($f)) === 1 && basename($f) !== 'Shell.php');
eq(array_map('basename', array_values($direct)), [], 'sudo is called in Shell.php only');

group('mailpanel-f2b-apply accepts exactly the options of the Fail2Ban tab');
ok(preg_match('/^const ALLOWED = (\[.*?^\]);/ms', repoFile('scripts/mailpanel-f2b-apply.php'), $m) === 1, 'the list of the helper');
$helper = [];
foreach (eval('return ' . ($m[1] ?? '[]') . ';') as $section => $options) {
    foreach ($options as $o) {
        $helper[] = "$section/$o";
    }
}
$tab = array_values(array_unique(array_map(static fn(array $f): string => "$f[0]/$f[1]", JailConfig::fields())));
sort($helper);
sort($tab);
eq($helper, $tab, 'the same sections and options');
ok(!in_array('DEFAULT/enabled', $helper, true), 'never "enabled" under [DEFAULT]: it would switch on every jail there is');

finish();
