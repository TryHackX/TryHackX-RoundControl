<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/installer.php';

const CHECKS = 18;

$box   = new InstallerBox(needBash(CHECKS));
$dir   = $box->dir;
$T     = $box->posix;
$sh    = $box->run(...);
$out   = $box->out(...);
$read  = $box->read(...);
$write = $box->write(...);
$flags = $box->flags(...);

group('fail2ban: the jail of the portal moves to jail.local with its values');
$jail = 'etc/fail2ban/jail.local';
$old  = "# my file\n[DEFAULT]\nbantime = 5m\n\n# webmail\n[roundcube-auth]\nenabled = true\nmaxretry = 4\n\n[dovecot]\nenabled = true\nmaxretry = 3\n";
$f2b  = static function (string $local, array $jails, string ...$on) use ($flags, $write, $sh, $dir, $jail): array {
    $flags('active_fail2ban', ...$on);
    foreach (array_merge(glob("$dir/etc/fail2ban/jail.d/*") ?: [], glob("$dir/etc/fail2ban/filter.d/*") ?: [], ["$dir/$jail"]) as $f) {
        @unlink($f);
    }
    if ($local !== '') {
        $write($jail, $local);
    }
    foreach ($jails as $f => $text) {
        $write("etc/fail2ban/jail.d/$f", $text);
    }
    return $sh('section_fail2ban; echo "rc=$? restart=$RESTART_PHP"');
};
[, $o] = $f2b($old, ['mailpanel-portal.local' => "[mailpanel-portal]\nenabled = true\nmaxretry = 7\nfindtime = 20m\nbantime = 2h\nignoreip = 203.0.113.9\n"]);
$now = $read($jail);
ok(preg_match('/\n\[mailpanel-portal\]\nenabled = true\nfilter = mailpanel-portal\nbackend = systemd\nport = http,https\nfindtime = 20m\nmaxretry = 7\nbantime = 2h\nignoreip = 203\.0\.113\.9\n/', $now) === 1, 'the section arrives with the values it had');
ok(str_contains($now, "\n# webmail\n[roundcube-auth]\nenabled = false\nmaxretry = 4\n") && str_starts_with($now, "# my file\n[DEFAULT]\nbantime = 5m\n"), 'the old jail of Roundcube is off, everything else and the comments stay in place');
ok(!is_file("$dir/etc/fail2ban/jail.d/mailpanel-portal.local") && $read('etc/fail2ban/jail.d/mailpanel.local') === repoFile('system/fail2ban/jail.d/mailpanel.local'), 'its old file is gone, the jails of the panel are installed');
ok(str_contains($o, 'rc=0 restart=0') && str_contains($read('calls'), 'fail2ban-client reload'), 'checked and reloaded; PHP-FPM still holds the same jail.local');
$sh('section_fail2ban');
eq($read($jail), $now, 'a second run changes nothing');
$f2b($old, ['mailpanel.local' => "[panel-permaban]\nenabled = true\n\n[mailpanel-portal]\nenabled = false\nmaxretry = 12\n", 'mine.local' => "[sshd]\nport = 2222\n\n[mailpanel-portal]\nenabled = true\n"]);
ok($read('etc/fail2ban/jail.d/mine.local') === "[sshd]\nport = 2222\n\n" && substr_count($read($jail), '[mailpanel-portal]') === 1, 'a file with other jails loses only this section');
$panelJails = $old . "\n[panel-permaban]\nenabled = true\n\n[panel-tempban]\nenabled = true\nbantime = 90d\n";
$f2b($panelJails, []);
ok(!is_file("$dir/etc/fail2ban/jail.d/mailpanel.local") && str_contains($read($jail), "[panel-tempban]\nenabled = true\nbantime = 90d\n"), 'the jails of the panel in jail.local stay there and are not doubled');
ok(str_contains($f2b(str_replace('90d', '1d', $panelJails), [])[1], 'needs bantime = 90d'), '... with a warning when their time is too short');
[, $o] = $f2b('', []);
ok(str_contains($read($jail), "[mailpanel-portal]\nenabled = true") && !preg_match('/@[A-Z_]+@/', $read($jail)) && str_contains($o, 'restart=1'), 'no jail.local: it comes from the package, and PHP-FPM has to restart to see it');
[, $o] = $f2b($old, ['mailpanel-portal.local' => "[mailpanel-portal]\nenabled = true\n"], 'f2b_refuses_new');
ok($read($jail) === $old && is_file("$dir/etc/fail2ban/jail.d/mailpanel-portal.local") && !is_file("$dir/etc/fail2ban/filter.d/dovecot.local") && str_contains($o, 'rc=1') && !str_contains($read('calls'), 'reload'), 'Fail2Ban refuses the new files: every one is back and nothing is reloaded');
[, $o] = $f2b($old, [], 'f2b_bad');
ok(str_contains($o, 'before any change') && $read($jail) === $old, 'Fail2Ban broken before: hands off');
[, $o] = $f2b($old, [], 'no_packages');
ok(str_contains($o, 'rc=1') && !str_contains($o, '✓'), 'Fail2Ban is not installed: no tick for anything');

ok(str_contains($out('bash() { printf "%s\n" "5 dovecot 192.0.2.1" "3 dovecot 192.0.2.2"; }; recent_failures'), 'they came from: 192.0.2.1 (5), 192.0.2.2 (3)'), 'before the first ban: addresses with wrong passwords of the last days are listed');

$admins = static fn(string $n): string => $out("have_settings() { :; }; change_settings() { :; }; db_value() { echo $n; }; section_settings");
ok(str_contains($admins('0'), 'no administrator yet: ADMIN_EMAIL=') && !str_contains($admins('1'), 'administrator'), 'settings that are there, but nobody who can sign in: said, with the command');

$sock = "$T/run/php/php8.6-fpm-mailweb.sock";
group('address: a certificate that covers the name');
$write('etc/letsencrypt/live/a.example.org/fullchain.pem', 'a');
$write('etc/letsencrypt/live/a.example.org/privkey.pem', 'a');
$write('etc/letsencrypt/live/b.example.org/fullchain.pem', 'b');
$write('etc/letsencrypt/live/b.example.org/privkey.pem', 'b');
$ssl = 'openssl() { case "$*" in *checkhost*) case "$3" in */b.example.org/*) echo "Hostname x does match certificate" ;; *) echo "Hostname x does NOT match certificate" ;; esac ;; *checkend*) ! flag expired ;; esac; }; ';
$flags();
eq($out($ssl . 'certificate_for panel.example.org'), "$T/etc/letsencrypt/live/b.example.org", 'found by its names, not by its directory');
$flags('expired');
ok($sh($ssl . 'certificate_for panel.example.org')[0] !== 0, 'an expired one does not count');
$page = $sh('PANEL_HOST=panel.example.org; panel_site /c/fullchain.pem /c/privkey.pem')[2];
ok(!preg_match('/@[A-Z_]+@/', $page) && str_contains($page, 'ServerName panel.example.org') && str_contains($page, "unix:$sock|") && !str_contains($page, '#   '), 'the site of the panel: every placeholder filled, instructions left out');
$write('domains_count', "example.org\nexample.net\n");
$flags();
$sh('a2enconf() { :; }; apache2ctl() { :; }; AUTOCONFIG_ROOT="$T/auto"; mkdir -p "$T/auto"; section_autoconfig', '', ['MAIL_HOST' => 'mail.example.org']);
$xml = $read('auto/config-v1.1.xml');
$doc = @simplexml_load_string($xml);
ok($doc !== false && array_map('strval', iterator_to_array($doc->emailProvider->domain, false)) === ['example.org', 'example.net'] && (string) $doc->emailProvider->incomingServer->hostname === 'mail.example.org'
    && (string) $doc->emailProvider->incomingServer->username === '%EMAILADDRESS%', 'Thunderbird: valid XML with every domain, the server and the address as the user name');

finish(CHECKS);
