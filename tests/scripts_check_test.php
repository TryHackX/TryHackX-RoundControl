<?php
declare(strict_types=1);

/**
 * mailpanel-check.sh in a made-up server: every program it asks is a shell function (tests/fakes_check.sh), the default
 * server is healthy, and each case breaks one thing in it.
 */

require __DIR__ . '/lib.php';

$bash   = needBash(1);
$dir    = tmpDir('check');
$etc    = "$dir/etc";
$python = null;
foreach (['python3', 'python'] as $p) {
    $found = PHP_OS_FAMILY === 'Windows' ? trim((string) strtok(runProc(['where', $p])[2], "\r\n")) : trim(runProc(['sh', '-c', "command -v $p"])[2]);
    if ($found !== '' && !str_contains($found, 'WindowsApps') && runProc([$found, '-I', '-c', 'import ast'])[0] === 0) {
        $python = $found;
        break;
    }
}
if ($python === null) {
    skipSuite('no python');
}

putFile("$etc/mailpanel/panel.env", "APP_ENV=prod\n# PANEL_URL=https://old.example.org\nPANEL_URL = \"https://panel.example.org/\"\nWEBMAIL_URL=https://mail.example.org\n");
putFile("$etc/php/8.4/fpm/pool.d/www.conf", "[www]\nuser = www-data\nlisten = /run/php/php8.4-fpm.sock\n");
putFile("$etc/php/8.4/fpm/pool.d/mailweb.conf", "[mailweb]\nuser = mailweb\nlisten = /run/php/php8.4-fpm-mailweb.sock\nlisten.group = webfpm\nlisten.mode = 0660\n");
putFile("$etc/fail2ban/jail.local", "[DEFAULT]\nbantime = 10m\n\n[dovecot]\nenabled = true\n");
putFile("$etc/postfix/main.cf", "myhostname = mail.example.org\n");
foreach (['policy', 'postlogin'] as $f) {
    putFile("$dir/$f", "#!/bin/sh\n", 0755);
}
putFile("$dir/fromcheck", "#!/bin/bash\n. \"\$FAKE_DIR/from\"\n", 0755);
$script = putFile("$dir/check.sh", shellScript('scripts/mailpanel-check.sh', ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'ETC' => posix($etc), 'RESULT_DIR' => posix("$dir/result"), 'SECOND_LOOK_BEFORE' => '100000',
    'POLICY' => posix("$dir/policy"), 'POSTLOGIN' => posix("$dir/postlogin"), 'FROM_CHECK' => posix("$dir/fromcheck")]));

$full = (string) file_get_contents($script);
$few  = (string) preg_replace('/^CHECKS=\\([^)]*\\)$/m', 'CHECKS=(database dovecot fail2ban milters check-job)', $full, -1, $n);
eq($n, 1, 'the list of checks stands in one place');

// Many cases in one shell, each in a subshell of its own: starting a shell for each takes a minute on Windows.
[$functions, $main] = explode("\nRUN=0\n", $full, 2);
ok(preg_match('/^PANEL_USER=.*?(?=^look )/ms', $main, $where) === 1, 'the part that finds the panel');
$loop = $functions . "\nTMP=\"\$FAKE_DIR/tmp\"\nmkdir -p -- \"\$TMP\"\n" . ($where[0] ?? '') . <<<'SH'
while IFS=$'\t' read -r number name world; do
    (
        export WORLD=$world
        break_server "$world"
        echo "== $number"
        if [ "$name" != all ]; then
            look "$name"
            print_result "$name"
            exit
        fi
        look "${CHECKS[@]}"
        SCREEN=en
        print_result "${CHECKS[@]}"
        echo "== $number pl"
        SCREEN=pl
        print_result "${CHECKS[@]}"
    ) </dev/null
done <"$FAKE_DIR/cases"
SH;

/**
 * Plays stories side by side; the steps of one story follow each other on the same server.
 *
 * @param array<int|string,array{0:string,1:array<int,array{0:string[],1:string,2?:string}>}> $stories script, steps (arguments, what is broken, language)
 * @return array<int|string,array<int,array{rc:int,out:string,err:string,mails:array<int,array{0:string,1:string}>,json:?array<string,mixed>}>>
 */
$play = static function (array $stories) use ($bash, $dir, $python): array {
    $done    = [];
    $running = [];
    $begin   = static function (int|string $k, int $step) use (&$stories, &$running, $bash, $dir, $python): void {
        $base = tmpDir("check/story_$k");
        [$text, $steps] = $stories[$k];
        if ($step === 0) {
            putFile("$base/check.sh", str_replace(posix("$dir/result"), posix("$base/result"), $text), 0755);
        }
        [$args, $world] = $steps[$step];
        $env = ['BASH_ENV' => posix(ROOT . '/tests/fakes_check.sh'), 'FAKE_DIR' => posix($base), 'FAKE_PYTHON' => posix($python), 'WORLD' => $world,
            'LC_ALL' => '', 'LC_MESSAGES' => '', 'LANG' => $steps[$step][2] ?? 'en_US.UTF-8'];
        $p = proc_open([$bash, posix("$base/check.sh"), ...$args], [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', "$base/out", 'w'], ['file', "$base/err", 'w']], $pipes, null, envWith($env));
        $running[$k] = [$p, $base, $step];
    };
    $waiting = array_keys($stories);
    while ($waiting !== [] || $running !== []) {
        while ($waiting !== [] && count($running) < 14) {
            $begin(array_shift($waiting), 0);
        }
        foreach ($running as $k => [$p, $base, $step]) {
            $state = proc_get_status($p);
            if ($state['running']) {
                continue;
            }
            proc_close($p);
            $mails = [];
            foreach (glob("$base/sent.*") ?: [] as $f) {
                [$h, $b] = explode("\n\n", (string) file_get_contents($f), 2) + [1 => ''];
                $mails[] = [$h, (string) base64_decode($b)];
                unlink($f);
            }
            $done[$k][$step] = ['rc' => $state['exitcode'], 'out' => (string) file_get_contents("$base/out"), 'err' => (string) file_get_contents("$base/err"), 'mails' => $mails,
                'json' => is_file("$base/result/check.json") ? json_decode((string) file_get_contents("$base/result/check.json"), true) : null];
            unset($running[$k]);
            if (isset($stories[$k][1][$step + 1])) {
                $begin($k, $step + 1);
            }
        }
        usleep(5000);
    }
    return $done;
};
/** @return array{0:string,1:string,2:string} state, sentence, command */
$read = static function (string $name, string $out): array {
    if (preg_match('/^\[ ?(ok|WARN|FAIL|skip) ?\] (\S+)\s+(.*)$/m', $out, $m) !== 1 || $m[2] !== $name) {
        return ['?', trim($out), ''];
    }
    return [strtolower($m[1]), $m[3], preg_match('/^\s+-> (.*)$/m', $out, $f) === 1 ? $f[1] : ''];
};
$failed = static fn(string $out): array => preg_match_all('/^\[FAIL\] (\S+)/m', $out, $m) ? $m[1] : [];

$U = static fn(string $unit, string $what, string $value): string => "U[$unit.$what]='$value'";
$stop = static fn(string $unit): string => "U[$unit.ActiveState]=inactive";
$gone = static fn(string $unit): string => "U[$unit.LoadState]=not-found";
$cases = [
    // name, what is broken, state, part of the sentence, command (null = none, '~...' = contains)
    ['postfix', $stop('postfix'), 'fail', 'no mail goes out or comes in', 'systemctl restart postfix'],
    ['postfix', 'BANNER[25]=', 'fail', 'no mail goes out', 'systemctl restart postfix'],
    ['postfix', $U('postfix', 'UnitFileState', 'disabled'), 'warn', 'will not start after the server restarts: Postfix.', 'systemctl enable postfix'],
    ['postfix', $gone('postfix'), 'skip', 'no Postfix', null],
    ['dovecot', $stop('dovecot'), 'fail', 'nobody can read their mail', 'systemctl restart dovecot'],
    ['dovecot', 'BANNER[143]=', 'fail', 'nobody can read their mail', 'systemctl restart dovecot'],
    ['dovecot', 'unset "LISTEN[143]"', 'ok', 'Dovecot is running', null],
    ['dovecot', 'unset "LISTEN[143]"; CERT[993]=', 'fail', 'nobody can read', 'systemctl restart dovecot'],
    ['dovecot', $gone('dovecot'), 'skip', 'no Dovecot', null],
    ['dovecot', "U[dovecot.UnitFileState]=disabled; U[dovecot.TriggeredBy]=dovecot.socket; U[dovecot.socket.UnitFileState]=enabled", 'ok', 'Dovecot is running', null],
    ['database', 'SQL_ERROR="ERROR 2002 (HY000): Can not connect"', 'fail', 'nobody can sign in', 'systemctl restart mariadb'],
    ['database', 'SQL_ERROR="ERROR 1045 (28000): Access denied for user root"', 'ok', 'The database is running', null],
    ['database', 'SQL_ERROR=x; ' . $gone('mariadb'), 'skip', 'no database', null],
    ['fail2ban', 'F2B_DOWN=1', 'fail', 'nobody is banned', 'systemctl restart fail2ban'],
    ['fail2ban', $gone('fail2ban'), 'skip', 'no Fail2Ban', null],
    ['jails', 'F2B_TEST=255', 'fail', 'have an error', 'fail2ban-client -t'],
    ['jails', 'F2B_TEST_TEXT="WARNING Wrong value for maxretry"', 'fail', 'have an error', 'fail2ban-client -t'],
    ['jails', 'RUNNING="dovecot postfix-sasl mailpanel-portal"', 'fail', 'do not run: recidive.', 'fail2ban-client reload'],
    ['jails', 'REGEX_COUNT[dovecot]=1', 'warn', 'old settings of these jails: dovecot.', 'fail2ban-client reload'],
    ['jails', 'DUMP=', 'warn', 'none of its jails is switched on', null],
    ['dovecot-ban', 'MATCHED=0', 'fail', 'look at the file /etc/fail2ban/filter.d/dovecot.local', null],
    ['dovecot-ban', 'JOURNAL=10 MATCHED=8', 'fail', 'does not recognise wrong passwords for mailboxes', null],
    ['dovecot-ban', 'JOURNAL=10 MATCHED=9', 'ok', 'recognises wrong passwords', null],
    ['dovecot-ban', 'RUNNING="postfix-sasl"', 'warn', 'this Fail2Ban jail is off: dovecot.', null],
    ['postfix-ban', 'MATCHED=0', 'fail', 'when mail is sent', null],
    ['postfix-ban', 'RUNNING="dovecot"', 'warn', 'jail is off: postfix-sasl.', null],
    ['portal-ban', 'MATCHED=0', 'fail', 'on the sign-in page', null],
    ['portal-ban', 'RUNNING="dovecot"', 'skip', 'jail is off: mailpanel-portal.', null],
    ['firewall', 'BANNED="{\'dovecot\': [\'203.0.113.7\']}" RULES="elements = { 203.0.113.7 }"', 'ok', 'stops banned addresses', null],
    ['firewall', 'BANNED="{\'dovecot\': [\'203.0.113.7\']}, {\'sshd\': [\'2001:db8::7\']}" RULES="elements = { 2001:db8::7, 203.0.113.77 }"', 'fail', 'banned in these Fail2Ban jails: dovecot.', 'systemctl restart fail2ban'],
    ['firewall', 'BANNED="{\'mailing\': [\'203.0.113.7\']}" ACTIONS=mail', 'ok', 'stops banned addresses', null],
    ['accounts', 'DOVEADM=75', 'fail', 'cannot read the accounts', '~journalctl -u dovecot'],
    ['accounts', 'ACCOUNT=', 'skip', 'no mailbox yet', null],
    ['accounts', 'SQL_ERROR=x', 'skip', 'Root cannot read the database', null],
    ['maps', 'BROKEN_MAP=maps.cf', 'fail', 'takes in no mail', 'postmap -q x mysql:/etc/postfix/maps.cf'],
    ['maps', 'EMPTY_MAP=domains.cf', 'fail', 'takes in no mail', 'postmap -q x mysql:/etc/postfix/domains.cf'],
    ['maps', 'EMPTY_MAP=aliases.cf', 'ok', 'reads accounts and aliases', null],
    ['maps', 'MAIN[virtual_mailbox_domains]=hash:/x MAIN[virtual_mailbox_maps]= MAIN[virtual_alias_maps]=', 'skip', 'does not read accounts from the database', null],
    ['settings', 'POSTFIX_CHECK=1', 'fail', 'have an error', 'postfix check'],
    ['settings', 'SUB[submission/smtpd_recipient_limit]=1000', 'warn', 'lack protections of the panel: smtpd_recipient_limit.', 'postconf -P -e submission/inet/smtpd_recipient_limit=50 && systemctl reload postfix'],
    ['settings', 'MAIN[smtpd_policy_service_default_action]="451 4.3.5 x"', 'warn', 'smtpd_policy_service_default_action.', "postconf -e 'smtpd_policy_service_default_action = DUNNO' && systemctl reload postfix"],
    ['limit', 'unset "SUB[submission/smtpd_data_restrictions]"', 'fail', 'not switched on in Postfix', "postconf -P -e 'submission/inet/smtpd_data_restrictions=\$mua_data_restrictions' && systemctl reload postfix"],
    ['limit', 'POLICY_ENTRY=', 'fail', 'not switched on in Postfix', null],
    ['limit', 'POLICY_ANSWER=', 'fail', 'does not answer Postfix', '~--selftest'],
    ['limit', 'POLICY_SELFTEST=1', 'fail', 'cannot use the database', '~--selftest'],
    ['limit', 'LIMIT_MISSED=3', 'warn', 'not applied this many times: 3.', '~journalctl -t mailpanel-policy'],
    ['limit', 'SERVICES=', 'skip', 'on the ports 587 and 465', null],
    ['sender', 'SUB[submissions/smtpd_sender_restrictions]=reject_non_fqdn_sender', 'fail', "from somebody else's address", "postconf -P -e 'submissions/inet/smtpd_sender_restrictions=\$mua_sender_restrictions' && systemctl reload postfix"],
    ['sender', 'SUB[submissions/smtpd_sender_login_maps]=', 'fail', "from somebody else's address", null],
    ['sender', 'BROKEN_MAP=senders.cf', 'fail', 'refuses mail from mail programs', 'postmap -q x mysql:/etc/postfix/senders.cf'],
    ['from-check', 'FROM="exit 2"', 'fail', 'is not checked', 'systemctl restart mailpanel-from-check'],
    ['from-check', 'FROM="echo accepted; exit 1"', 'fail', 'lets impersonation through', '~journalctl -u mailpanel-from-check'],
    ['from-check', 'SUB[submission/smtpd_milters]=inet:localhost:8891', 'fail', 'does not use the check', "postconf -P -e 'submission/inet/smtpd_milters=\$mua_milters' && systemctl reload postfix"],
    ['from-check', 'FROM_MISSED=4', 'warn', 'without that check this many times: 4.', '~NOT CHECKED'],
    ['from-check', $gone('mailpanel-from-check'), 'skip', 'no check of the From field', null],
    ['milters', 'unset "OPEN[8891]"', 'fail', 'cannot reach this program: inet:localhost:8891.', 'systemctl restart opendkim'],
    ['milters', 'unset "OPEN[8891]"; ' . $gone('opendkim'), 'fail', 'cannot reach this program', null],
    ['milters', 'MAIN[smtpd_milters]= MAIN[non_smtpd_milters]= SUB[submission/smtpd_milters]= SUB[submissions/smtpd_milters]=', 'skip', 'no programs that sign', null],
    ['certificate', 'CERT[443]=$((NOW + 5 * 86400))', 'warn', '.example.org was not renewed and ends on ', 'certbot renew'],
    ['certificate', 'CERT[993]=$((NOW - 86400)) CERT[143]=$((NOW - 86400)) DISK=0', 'fail', 'refuse the certificate used by Dovecot', 'certbot renew'],
    ['certificate', 'CERT[465]=$((NOW + 20 * 86400))', 'warn', 'these programs still use the old one: postfix.', 'systemctl reload postfix'],
    ['certificate', 'CERT[465]=$((NOW - 86400))', 'fail', 'used by Postfix, because it ended', 'systemctl reload postfix'],
    ['certificate', 'CERT=()', 'skip', 'uses no certificates', null],
    ['portal', 'PAGE=500', 'fail', 'the code the server answers: 500.', '~error.log'],
    ['portal', 'PAGE=200 PAGE_TEXT="<html>half"', 'fail', 'the code the server answers: 500.', '~error.log'],
    ['portal', 'PAGE=503', 'fail', 'answers: 503.', 'systemctl restart php8.4-fpm'],
    ['portal', 'PAGE=503 AGAIN=30', 'fail', 'cannot reach its database, look at PANEL_DB_USER and PANEL_DB_PASS in the file ', null],
    ['portal', 'PAGE=000', 'fail', 'answers: -.', 'systemctl restart apache2'],
    ['portal', 'PAGE=403', 'skip', 'extra protection', null],
    ['portal', 'DOOR=https://mail.example.org/portal.php', 'ok', 'The sign-in page opens.', null],
    ['portal', 'DOOR=https://mail.example.org/portal.php PAGE=503', 'fail', 'answers: 503.', 'systemctl restart php8.4-fpm'],
    ['portal', 'DOOR=https://elsewhere.example.org/portal.php', 'fail', 'answers: 302.', null],
    ['schema', 'MISSING=ban_history.ended_by', 'fail', 'missing: ban_history.ended_by.', null],
    ['schema', 'SQL_ERROR=x', 'skip', 'Root cannot read', null],
    ['panel-write', 'READ_ONLY=jail.local U[php8.4-fpm.ReadWritePaths]="-/etc/fail2ban/jail.local -/etc/postfix"', 'fail', 'until PHP starts again: Fail2Ban.', 'systemctl restart php8.4-fpm'],
    ['panel-write', 'READ_ONLY="jail.local main.cf" U[php8.4-fpm.ReadWritePaths]=', 'fail', 'settings of these programs: Fail2Ban, Postfix.', '~ReadWritePaths=-/etc/fail2ban/jail.local -/etc/postfix'],
    ['panel-write', 'U[php8.4-fpm.MainPID]=0', 'skip', 'cannot be checked', null],
    ['panel-access', 'SOCKET="660 webfpm" MEMBER=webfpm', 'warn', 'read its passwords', 'gpasswd -d www-data webfpm && systemctl restart apache2 php8.4-fpm'],
    ['panel-access', 'SOCKET="666 webfpm"', 'warn', 'read its passwords', 'systemctl restart php8.4-fpm'],
    ['panel-access', 'SOCKET="660 www-data"', 'warn', 'read its passwords', 'systemctl restart php8.4-fpm'],
    ['panel-access', 'SOCKET=none', 'skip', 'does not run', null],
    ['logins', 'LOGIN_WIRED=0', 'warn', 'Dovecot does not start the script', null],
    ['logins', 'GRANTS="ERROR 1045"', 'warn', 'cannot use the database', '~mysql-mailpanel.cnf'],
    ['minute-job', $stop('mailpanel-tempban-expire.timer'), 'fail', 'timed bans do not end on their own', 'systemctl enable --now mailpanel-tempban-expire.timer && systemctl restart mailpanel-tempban-expire.timer'],
    ['minute-job', 'U[mailpanel-tempban-expire.timer.Last]=$((NOW - 1000))', 'fail', 'does not run', '~systemctl enable --now'],
    ['minute-job', $U('mailpanel-tempban-expire.service', 'Result', 'exit-code'), 'fail', 'ends with an error', '~journalctl -u mailpanel-tempban-expire'],
    ['minute-job', $U('mailpanel-tempban-expire.service', 'Result', 'exit-code') . '; STARTED="U[mailpanel-tempban-expire.service.Result]=success"', 'ok', 'every-minute job of the panel runs', null],
    ['minute-job', $U('mailpanel-tempban-expire.service', 'ConditionResult', 'no'), 'fail', 'ends with an error', '~journalctl'],
    ['minute-job', $gone('mailpanel-tempban-expire.timer'), 'skip', 'does not have', null],
    ['purge-job', $U('mailpanel-purge-deleted.timer', 'UnitFileState', 'disabled'), 'fail', 'take up space', 'systemctl enable --now mailpanel-purge-deleted.timer'],
    ['purge-job', $U('mailpanel-purge-deleted.service', 'Result', 'exit-code'), 'fail', 'ends with an error', '~systemctl start mailpanel-purge-deleted; '],
    ['check-job', $stop('mailpanel-check.timer'), 'warn', 'no e-mail will tell you', 'systemctl enable --now mailpanel-check.timer'],
    ['queue', 'QUEUE="25 5"', 'warn', 'this many are waiting: 25.', 'postqueue -p | tail -n 40'],
    ['queue', 'QUEUE="24 900"', 'ok', 'this many messages are waiting: 924.', null],
    ['queue', 'QUEUE="0 0 60"', 'ok', 'this many messages are waiting: 0.', null],
    ['queue', 'QUEUE=broken', 'fail', 'cannot be read', 'postqueue -p'],
    ['disk', 'DF="/ 40 /var 91"', 'warn', 'The disk /var is running out of space, used: 91%.', 'du -xh --max-depth=2 /var | sort -h | tail -n 20'],
    ['disk', 'DF="/ 40 /var 97"', 'fail', 'The disk /var has no space left and mail may stop working, used: 97%.', '~du -xh'],
    ['clock', 'CLOCK=no', 'warn', 'codes from the phone may stop working', 'timedatectl set-ntp true'],
    ['clock', 'CLOCK=no CAN=no', 'warn', 'codes from the phone', 'apt install systemd-timesyncd'],
    ['clock', 'VIRT=lxc', 'skip', 'the machine this server runs on', null],
];
$dkim    = 'unset "OPEN[8891]"';
$noTimer = $stop('mailpanel-check.timer');
$worlds  = ['', 'SQL_ERROR=x', 'F2B_DOWN=1', 'POSTFIX_CHECK=1 MATCHED=0 DOVEADM=1 POLICY_ANSWER= PAGE=500 MISSING=x QUEUE="30 0" DF="/ 98" CLOCK=no'];
$stories = [
    'healthy'  => [$full, [[[], '']]],
    'database' => [$full, [[[], 'SQL_ERROR="ERROR 2002" BANNER[143]= PAGE=503 U[mailpanel-tempban-expire.service.Result]=exit-code']]],
    'fail2ban' => [$full, [[[], 'F2B_DOWN=1']]],
    'policy'   => [str_replace(posix("$dir/policy"), posix("$dir/no-policy"), $full), [[['limit'], 'POLICY_ENTRY=']]],
    'panel'    => [$full, [[['run'], ''], [['run'], 'READ_ONLY=jail.local U[php8.4-fpm.ReadWritePaths]=']]],
    'mails'    => [$few, [[['run'], $dkim], [['run'], $dkim], [['run'], "$dkim; $noTimer"], [['run'], $noTimer], [['run'], "SQL_ERROR=x; $noTimer"], [['run'], ''], [['run'], '']]],
    'milder'   => [$few, [[['run'], 'U[fail2ban.UnitFileState]=disabled'], [['run'], 'F2B_DOWN=1']]],
    'second'   => [$few, [[['run'], "$dkim; NOTIFY=outside@example.net"], [['run'], ''], [['run'], "$dkim; NOTIFY='x y; id'"]]],
    'admin'    => [$few, [[['run'], "$dkim; ALIAS="]]],
    'unsent'   => [$few, [[['run'], "$dkim; SENDMAIL=75"], [['run'], $dkim]]],
    'dovecot'  => [$few, [[['run'], 'U[dovecot.ActiveState]=inactive BANNER[143]= SLEPT="U[dovecot.ActiveState]=active; BANNER[143]=\"* OK\""']]],
    'restart'  => [$full, [[['run'], 'SQL_ERROR=x SLEPT="SQL_ERROR="']]],
    'polish'   => [$few, [[['dovecot'], '', 'pl_PL.UTF-8']]],
    'names'    => [$few, [[['dovecot', 'milters'], ''], [['nothing'], ''], [['run', 'x'], ''], [['--help'], ''], [['dovecot', '../x'], ''], [[''], ''], [[], 'ROOT_ID=1000']]],
    'blocked'  => [(string) preg_replace('/^RESULT_DIR=.*$/m', 'RESULT_DIR="' . posix(putFile("$dir/a-file", 'x')) . '"', $few), [[['run'], '']]],
];
$lines = [];
foreach ($worlds as $i => $world) {
    $lines[] = ["text$i\tall\t$world"];
}
foreach ($cases as $i => $c) {
    $lines[count($worlds) + $i % 9][] = "case$i\t$c[0]\t$c[1]";
}
foreach ($lines as $k => $l) {
    putFile("$dir/story_batch$k/cases", implode("\n", $l) . "\n");
    $stories["batch$k"] = [$loop, [[[], '']]];
}
$r       = $play($stories);
$printed = [];
foreach (array_keys($lines) as $k) {
    foreach (preg_split('/^== /m', $r["batch$k"][0]['out'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
        [$number, $out] = explode("\n", $part, 2) + [1 => ''];
        $printed[$number] = $out;
    }
    if (trim($r["batch$k"][0]['err']) !== '') {
        ok(false, "batch $k: " . $r["batch$k"][0]['err']);
    }
}

group('a healthy server');
$first = $r['healthy'][0];
preg_match_all('/^\[ ?(ok|WARN|FAIL|skip) ?\] (\S+)/m', $first['out'], $m);
$names = $m[2];
eq([$first['rc'], trim($first['err'])], [0, ''], 'code 0 and no error messages');
eq(array_values(array_diff_key($names, array_flip(array_keys($m[1], 'ok', true)))), ['firewall'], count($names) . ' checks, all fine, only the firewall is left out: nobody is banned');
ok(count($names) >= 25 && count(array_unique($names)) === count($names), 'each name once');

group('one thing is broken');
foreach ($cases as $i => [$name, $world, $state, $text, $fix]) {
    [$s, $sentence, $command] = $read($name, $printed["case$i"] ?? '');
    $fixOk = $fix === null ? $command === '' : ($fix[0] === '~' ? str_contains($command, substr($fix, 1)) : $command === $fix);
    $good  = $s === $state && str_contains($sentence, $text) && $fixOk;
    ok($good, "$name, $world: $state, \"$text\", " . ($fix ?? 'no command') . ($good ? '' : " (got [$s] $sentence -> $command)"));
}
eq($read('limit', $r['policy'][0]['out'])[0], 'skip', 'limit, neither the script nor its line in master.cf: left out');
eq(array_values(array_diff($names, array_column($cases, 0))), [], 'every check has a case that breaks it');

group('one cause is reported once');
eq([$r['database'][0]['rc'], $failed($r['database'][0]['out'])], [1, ['database']], 'the database is down: one failure');
ok(substr_count($r['database'][0]['out'], 'Not checked, because the database does not work.') >= 8, 'what depends on it is left out');
eq($failed($r['fail2ban'][0]['out']), ['fail2ban'], 'Fail2Ban is down: one failure');

group('sentences');
$texts = [];
foreach (['' => 'English', ' pl' => 'Polish'] as $end => $lang) {
    $texts[$lang] = [];
    foreach (array_keys($worlds) as $i) {
        preg_match_all('/^\[....\] \S+\s+(.*)$/m', $printed["text$i$end"] ?? '', $m);
        array_push($texts[$lang], ...$m[1]);
    }
    $bad = array_filter($texts[$lang], static fn(string $t): bool => preg_match('/^\p{Lu}.*\.$/u', $t) !== 1 || mb_strlen($t) > 210);
    ok(count($texts[$lang]) === 4 * count($names) && $bad === [], "$lang: one sentence each, a capital letter and a full stop " . show(array_values($bad)));
}
eq(array_values(array_intersect($texts['English'], $texts['Polish'])), [], 'no sentence is the same in both languages');
ok(str_contains($r['polish'][0]['out'], 'Dovecot działa') && str_contains($r['names'][0]['out'], 'Dovecot is running'), 'LANG=pl_PL prints Polish, anything else English');
ok(!preg_match('/\bban(ów|y|em|uje|owan)/iu', $full), 'no "ban" in Polish texts');

group('run: the file for the panel');
[$good, $bad] = $r['panel'];
eq([$good['rc'], $good['out'], $good['mails']], [0, '', []], 'all fine: code 0, nothing printed, no e-mail');
ok(($good['json']['ok'] ?? null) === true && abs($good['json']['at'] - time()) < 300 && array_column($good['json']['items'], 'id') === $names, 'check.json: the time, ok = true, every check');
ok(array_filter($good['json']['items'] ?? [], static fn(array $i): bool => array_keys($i) !== ['id', 'state', 'text', 'fix'] || array_keys($i['text']) !== ['pl', 'en'] || $i['text']['pl'] === '' || $i['text']['en'] === '') === [],
    'each with id, state, both texts and the command');
$item = array_column($bad['json']['items'] ?? [], null, 'id')['panel-write'] ?? [];
ok($bad['rc'] === 1 && $bad['json']['ok'] === false && ($item['state'] ?? '') === 'fail' && str_contains($item['fix'] ?? '', "printf '[Service]\\nReadWritePaths="), 'a failure: code 1, ok = false, a command with quotes and backslashes survives');
eq(count(glob("$dir/story_panel/result/*.new") ?: []), 0, 'no unfinished file is left');
bootApp(['APP_ENV' => 'prod']);
App\System\Health::$file = "$dir/story_panel/result/check.json";
$report = App\System\Health::report();
eq([$report['state'], $report['items'][0]['id'] ?? ''], ['fail', 'panel-write'], 'the panel reads it and puts the failure first');

group('run: one e-mail when it breaks, one when it works again');
$subject = static fn(array $step): string => iconv_mime_decode_headers($step['mails'][0][0] ?? '', 0, 'UTF-8')['Subject'] ?? '';
$body    = static fn(array $step): string => $step['mails'][0][1] ?? '';
$m       = $r['mails'];
eq(array_map(static fn(array $step): int => count($step['mails']), $m), [1, 0, 1, 1, 1, 1, 0], 'broken, still broken, one more, the first repaired, the database too, all repaired, fine');
ok($m[0]['rc'] === 1 && str_contains($m[0]['mails'][0][0], "\nTo: postmaster\n") && str_contains($m[0]['mails'][0][0], "\nAuto-Submitted: auto-generated")
    && str_contains($m[0]['mails'][0][0], '[args -i -f postmaster -- postmaster]'), 'to postmaster, marked as automatic');
eq($subject($m[0]), 'Serwer poczty: coś nie działa / Mail server: something does not work', 'the subject in both languages');
ok(str_contains($body($m[0]), 'Poczta może wychodzić bez podpisu') && str_contains($body($m[0]), 'Mail may go out without a signature') && substr_count($body($m[0]), '    systemctl restart opendkim') === 2, 'the sentence and the command, in both languages');
ok(str_contains($body($m[2]), 'This check does not run on its own') && !str_contains($body($m[2]), 'signature'), 'one more thing: only that one is in the e-mail');
ok(str_contains($body($m[3]), "This works again:\n- The programs that sign and check mail answer.") && !str_contains($body($m[3]), 'stopped working') && str_contains($subject($m[3]), 'repaired'), 'the first one is repaired: an e-mail about it alone');
ok(str_contains($body($m[5]), 'The database is running.') && str_contains($body($m[5]), 'This check runs on its own'), 'all repaired at once: one e-mail with both');
[$warning, $failure] = $r['milder'];
eq([$warning['rc'], $subject($warning)], [0, 'Serwer poczty: coś wymaga uwagi / Mail server: something needs attention'], 'only a warning: code 0 and a milder subject');
ok($failure['rc'] === 1 && count($failure['mails']) === 1 && str_contains($body($failure), 'nobody is banned'), 'the warning turns into a failure: an e-mail');

group('run: to whom, and what if it cannot be sent');
eq(array_map(static fn(array $step): int => count($step['mails']), $r['second']), [2, 1, 1], 'notify_email set in the panel: postmaster and that address; a value that is no address is left out');
ok(str_contains($r['admin'][0]['mails'][0][0] ?? '', "\nTo: admin@example.org\n"), 'postmaster ends nowhere: the administrator of the panel gets it');
[$no, $yes] = $r['unsent'];
ok($no['rc'] === 1 && $no['mails'] === [] && str_contains($no['err'], 'could not be sent') && count($yes['mails']) === 1, 'sendmail fails: said in the journal and tried again at the next run');

group('run: a second look before the alarm');
eq([$r['dovecot'][0]['rc'], $r['dovecot'][0]['mails']], [0, []], 'Dovecot was only restarting: no alarm');
$left = array_column(array_filter($r['restart'][0]['json']['items'] ?? [], static fn(array $i): bool => $i['state'] !== 'ok'), 'id');
eq([$r['restart'][0]['rc'], $r['restart'][0]['mails'], $left], [0, [], ['firewall']], 'the database was only restarting: no alarm, and what depended on it was looked at again');

group('arguments');
$a = $r['names'];
ok($a[0]['rc'] === 0 && substr_count($a[0]['out'], "\n") === 2 && str_contains($a[0]['out'], 'dovecot') && str_contains($a[0]['out'], 'milters'), 'names: only these checks');
foreach (array_slice($stories['names'][1], 1, 5, true) as $i => [$args]) {
    ok($a[$i]['rc'] === 2 && str_contains($a[$i]['err'], 'usage: mailpanel-check'), 'code 2: [' . implode(' ', $args) . ']');
}
ok($a[6]['rc'] === 2 && str_contains($a[6]['err'], 'by root'), 'not root: code 2');
eq($r['blocked'][0]['rc'], 2, 'the result cannot be stored: code 2');

group('the unit and the timer');
$unit = repoFile('system/systemd/mailpanel-check.service');
ok(str_contains($unit, "ExecStart=/usr/local/sbin/mailpanel-check run\n") && str_contains($unit, "SuccessExitStatus=1\n"), 'code 1 (something is broken) is not a failure of the unit');
ok(preg_match('/^OnCalendar=.*\n(?:.*\n)*Persistent=true$/m', repoFile('system/systemd/mailpanel-check.timer')) === 1, 'daily, a missed run follows');

finish();
