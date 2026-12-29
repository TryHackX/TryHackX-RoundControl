<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/installer.php';

const CHECKS = 22;

$box   = new InstallerBox(needBash(CHECKS));
$dir   = $box->dir;
$T     = $box->posix;
$sh    = $box->run(...);
$out   = $box->out(...);
$read  = $box->read(...);
$write = $box->write(...);
$flags = $box->flags(...);

$cfg = 'rc/config/config.inc.php';

group('postfix: rules for senders');
$map = "user = mailuser\npassword = pw#with&odd|chars\nhosts = 127.0.0.1\ndbname = mailserver\nquery = SELECT 1 FROM virtual_users WHERE email='%s'\n";
$pf  = static function (string $main, string $master, string $body, string ...$on) use ($write, $sh, $flags): array {
    $flags(...$on);
    $write('etc/postfix/main.cf', $main);
    $write('etc/postfix/master.cf', $master);
    return $sh($body);
};
$main   = "virtual_mailbox_maps = proxy:mysql:$T/etc/postfix/boxes.cf\nsmtpd_milters = inet:localhost:8891\n";
$master = "smtp inet n - y - - smtpd\nsubmission inet n - y - - smtpd\nsubmissions inet n - y - - smtpd\n";
$write('etc/postfix/boxes.cf', $map);
eq(explode("\n", $pf($main, $master, 'sending_services')[1]), ['submission', 'submissions'], 'the services people send through');
$pf($main, $master, 'sender_map');
$made = $read('etc/postfix/mysql-sender-login-maps.cf');
ok(str_contains($made, "user = mailuser\npassword = pw#with&odd|chars\nhosts = 127.0.0.1\ndbname = mailserver\nquery = SELECT email FROM virtual_users WHERE email='%s' UNION SELECT destination FROM virtual_aliases WHERE source='%s'"), 'the map of senders uses the database access of the other maps');
$pf($main, $master, 'wire_postfix submission submissions; CHANGED=0; wire_postfix submission submissions; postfix_state submission submissions');
$m1 = $read('etc/postfix/main.cf');
$m2 = $read('etc/postfix/master.cf');
ok(str_contains($m1, 'mua_milters = { inet:127.0.0.1:8892, connect_timeout=5s, command_timeout=10s, content_timeout=30s, default_action=accept }, inet:localhost:8891')
    && str_contains($m1, "smtpd_policy_service_default_action = DUNNO\n") && str_contains($m1, 'mua_sender_restrictions = reject_non_fqdn_sender, reject_authenticated_sender_login_mismatch'), 'main.cf: the check of From before OpenDKIM, a broken limit lets mail through');
ok(substr_count($m2, 'smtpd_recipient_limit = 50') === 2 && substr_count($m2, 'smtpd_sender_login_maps = mysql:') === 2 && substr_count($m2, 'policy-daily unix') === 1, 'master.cf: both services, each setting once, also after a second run');
eq(substr_count($read('calls'), 'systemctl reload postfix'), 1, 'only the first run reloads Postfix');
[, $o] = $pf($main, $master . "submission/inet/smtpd_sender_restrictions = permit\nsubmission/inet/smtpd_recipient_limit = 20\n", 'wire_postfix submission');
ok(str_contains($o, 'Add this to it: reject_authenticated_sender_login_mismatch') && !str_contains($read('etc/postfix/master.cf'), 'smtpd_recipient_limit = 50'), 'settings of the administrator stay, a missing rule is named');
[$rc, $o] = $pf($main, $master, 'wire_postfix submission', 'postfix_refuses_new');
ok($rc !== 0 && $read('etc/postfix/main.cf') === $main && $read('etc/postfix/master.cf') === $master && str_contains($o, 'are back'), 'postfix check fails: both files are back');
[, $o] = $pf("$main", $master, 'postfix_state submission');
ok(str_contains($o, 'submission without smtpd_recipient_limit') && str_contains($o, 'policy-daily is not in master.cf') && !str_contains($o, '✓'), 'every missing piece is named');
[$rc, $o] = $pf($main, "smtp inet n - y - - smtpd\n", 'section_postfix');
ok($rc !== 0 && str_contains($o, 'neither submission'), 'no port for people: said, nothing changed');

group('dovecot: files of their own, back again on any error');
$dc   = "protocols = imap lmtp\nquota \"My quota\" {\n  driver = count\n}\n";
$dove = static function (string $conf, string ...$on) use ($write, $sh, $flags, $dir): array {
    $flags('account_mailpostlogin', ...$on);
    foreach (glob("$dir/etc/dovecot/conf.d/*") ?: [] as $f) {
        unlink($f);
    }
    $write('etc/dovecot/dovecot.conf', $conf);
    $write('etc/dovecot/mysql-mailpanel.cnf', "[client]\nuser=mailpostlogin\npassword=0123456789abcdef0123\n");
    return $sh('section_dovecot; echo "rc=$?"');
};
$write($cfg, "<?php\n\$config['plugins'] = [];\n");
[, $o] = $dove($dc);
$confs = array_map('basename', glob("$dir/etc/dovecot/conf.d/*") ?: []);
eq($confs, ['99-roundcontrol-postlogin.conf', '99-roundcontrol-quota.conf', '99-roundcontrol-sieve.conf'], 'the files, without the one that needs the Fail2Ban filter');
ok(str_contains($read('etc/dovecot/conf.d/99-roundcontrol-quota.conf'), 'quota "My quota" {'), 'the warning joins the quota that is there');
eq($read('etc/dovecot/dovecot.conf'), $dc . "\n!include_try conf.d/99-roundcontrol-*.conf\n", 'dovecot.conf did not read conf.d: one line is added');
ok(preg_match('/systemctl stop dovecot\nsystemctl start dovecot\n/', $read('calls')) === 1 && !str_contains($read('calls'), 'reload dovecot'), 'Dovecot stops and starts, a reload can crash it');
ok(str_contains($read($cfg), "['managesieve']") && is_file("$dir/rc/config/managesieve.inc.php"), 'the filters get their page in the webmail');
touch("$dir/etc/fail2ban/filter.d/dovecot.local");
touch("$dir/run/dovecot/anvil-auth-penalty");
$dove("!include conf.d/*.conf\n" . $dc);
ok(is_file("$dir/etc/dovecot/conf.d/99-roundcontrol-login.conf") && $read('etc/dovecot/dovecot.conf') === "!include conf.d/*.conf\n" . $dc, 'with the filter: no growing pause; conf.d is read already, so no new line');
ok(!is_file("$dir/run/dovecot/anvil-auth-penalty"), '... and its old socket goes while Dovecot is stopped, or every sign-in would log an error');
$dove($dc . "executable = script-login $T/usr/local/bin/dovecot-postlogin.sh\n");
ok(!is_file("$dir/etc/dovecot/conf.d/99-roundcontrol-postlogin.conf"), 'the script stands in dovecot.conf already: not a second time');
[, $o] = $dove($dc, 'dove_refuses_new');
ok((glob("$dir/etc/dovecot/conf.d/*") ?: []) === [] && $read('etc/dovecot/dovecot.conf') === $dc && str_contains($o, 'rc=1') && str_contains($o, 'are back'), 'doveconf refuses the new files: all of them are gone again');
[, $o] = $dove($dc, 'dove_bad');
ok(str_contains($o, 'before any change') && (glob("$dir/etc/dovecot/conf.d/*") ?: []) === [], 'Dovecot broken before: hands off');
[, $o] = $dove($dc, 'no_user_vmail');
ok(str_contains($o, 'no account vmail') && (glob("$dir/etc/dovecot/conf.d/*") ?: []) === [], 'no vmail: nothing is written');
[, $o] = $dove("protocols = imap\n");
ok(str_contains($o, 'Dovecot has no quota') && !is_file("$dir/etc/dovecot/conf.d/99-roundcontrol-quota.conf"), 'no quota in Dovecot: said, because sizes set in the panel do nothing then');
[, $o] = $dove($dc, 'port_open');
ok(str_contains($o, 'only on 127.0.0.1:4190, now: 0.0.0.0:4190'), 'the port for filters open to the world is reported');

finish(CHECKS);
