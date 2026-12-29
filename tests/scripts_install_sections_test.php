<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/installer.php';

const CHECKS = 56;

$box   = new InstallerBox(needBash(CHECKS));
$dir   = $box->dir;
$T     = $box->posix;
$sh    = $box->run(...);
$out   = $box->out(...);
$read  = $box->read(...);
$write = $box->write(...);
$flags = $box->flags(...);

group('database: a lost password of mailpanel, the first domain');
$flags('account_mailpanel');
[$rc, $o] = $sh('lost_panel_password; echo "[${NEW_PASSWORD[mailpanel]:-}]"', "t\n");
ok(str_ends_with($o, '[]') && $read('sql') === '', 'no .env and an answer "t", as another installer gives to everything: the password stays');
[$rc, $o] = $sh('lost_panel_password; echo "[${NEW_PASSWORD[mailpanel]:-}]"', "RESET\n");
ok(preg_match('/\[([0-9a-f]{48})\]$/', $o, $m) === 1 && str_contains($read('sql'), "ALTER USER 'mailpanel'@'localhost' IDENTIFIED BY '{$m[1]}'"), 'the whole word RESET sets a new one and keeps it for the summary');
$flags('account_mailpanel');
ok(str_contains($out('YES=1; lost_panel_password'), 'without --yes') && $read('sql') === '', '--yes never replaces it');
$write('rc/.env', "PANEL_DB_PASS=x\n");
eq($out('lost_panel_password', "RESET\n"), '', 'the panel works (.env exists): no question at all');
unlink("$dir/rc/.env");
$write('domains_count', "0\n");
$flags();
$o = $out('first_domain', '', ['MAIL_DOMAIN' => 'Example.org']);
ok(str_contains($read('sql'), "INSERT INTO mailserver.virtual_domains (name) VALUES ('example.org')") && str_contains($read('sql'), "VALUES ('registration_domains', 'example.org')"), 'an empty database: the domain is added and open for registration');
$flags();
$o = $out('first_domain; printf "%s\n" "${NEXT[@]}"', "t\n");
ok($read('sql') === '' && str_contains($o, 'MAIL_DOMAIN=example.org bash install.sh --only=database'), 'no domain given: nothing is added, the summary names the command');
$out('first_domain', '', ['MAIL_DOMAIN' => "x'); DROP TABLE a; -- "]);
eq($read('sql'), '', 'a name that is no domain never reaches the database');
$write('domains_count', "2\n");
eq($out('first_domain', "t\n", ['MAIL_DOMAIN' => 'other.org']), '', 'domains exist: no question, nothing added');

group('php: version, Apache sites, group of the socket');
foreach (['8.4', '8.6', '8.10'] as $v) {
    mkdir("$dir/etc/php/$v/fpm/pool.d", 0777, true);
}
$flags('active_php8.4-fpm', 'active_php8.6-fpm');
eq($out('detect_php_ver'), '8.6', 'two versions run: the newer one');
$flags('active_php8.6-fpm', 'active_php8.10-fpm');
eq($out('detect_php_ver'), '8.10', '8.10 is newer than 8.6');
$flags();
eq($out('detect_php_ver'), '', 'none runs and there are several: no guess');
foreach (['8.4', '8.10'] as $v) {
    rmTree("$dir/etc/php/$v");
}
eq($out('detect_php_ver'), '8.6', 'the only one is taken');
$site443 = "<IfModule mod_ssl.c>\n<VirtualHost *:443>\n    ServerName mail.example.org\n    DocumentRoot $T/rc/public_html\n    RewriteEngine on\n</VirtualHost>\n</IfModule>\n";
$site80  = "<VirtualHost *:80>\n    ServerName mail.example.org\n    DocumentRoot \"$T/rc/public_html/\"\n    # keep me\n</VirtualHost>\n";
$other   = "<VirtualHost *:443>\n    ServerName forum.example.org\n    DocumentRoot /var/www/forum\n    # SetHandler none\n</VirtualHost>\n";
$write('etc/apache2/sites-available/mail-ssl.conf', $site443);
$link = @symlink("$dir/etc/apache2/sites-available/mail-ssl.conf", "$dir/etc/apache2/sites-enabled/mail-ssl.conf");
$ssl  = $link ? 'etc/apache2/sites-available/mail-ssl.conf' : 'etc/apache2/sites-enabled/mail-ssl.conf';
$write($ssl, $site443);
$write('etc/apache2/sites-enabled/mail.conf', $site80);
$write('etc/apache2/sites-enabled/forum.conf', $other);
$sites = 'while IFS= read -r f; do rewrite "$f" < <(site_with_pool "$f"); done < <(site_files)';
$sh($sites);
$sock = "$T/run/php/php8.6-fpm-mailweb.sock";
$new  = $read($ssl);
ok(str_contains($new, 'SetHandler "proxy:unix:' . $sock . '|fcgi://localhost"') && preg_match('~</Directory>\n</VirtualHost>\n</IfModule>~', $new) === 1, 'the site on 443 sends PHP to the pool, the block stands at its end');
ok(str_contains($new, "<Directory \"$T/rc\">\n        <FilesMatch"), '... only for the files of Roundcube, not for aliases of the whole server');
ok(str_contains($read('etc/apache2/sites-enabled/mail.conf'), $sock) && str_contains($read('etc/apache2/sites-enabled/mail.conf'), "    # keep me\n"), 'the site on 80 too, its comments stay');
eq($read('etc/apache2/sites-enabled/forum.conf'), $other, 'the site of somebody else is not touched');
$sh($sites);
eq($read($ssl), $new, 'a second run changes nothing');
$sh('PHP_VER=8.7; ' . $sites);
$newer = $read($ssl);
ok(substr_count($newer, '<Directory "') === 1 && str_contains($newer, 'php8.7-fpm-mailweb.sock') && !str_contains($newer, 'php8.6'), 'another PHP version: the same block with the new socket, not a second one');
eq(substr_count($newer, '# RoundControl:'), 1, '... with one comment');
$write($ssl, str_replace('</VirtualHost>', substr($new, (int) strpos($new, '    # RoundControl:'), (int) strpos($new, '</VirtualHost>') - (int) strpos($new, '    # RoundControl:')) . '</VirtualHost>', $newer));
$sh($sites);
eq($read($ssl), $new, 'two blocks left by an older version become one');
$panelSite = "<VirtualHost *:443>\n    ServerName panel.example.org\n    DocumentRoot /var/www/roundcontrol-panel\n    SetHandler \"proxy:unix:/run/php/php8.5-fpm-mailweb.sock|fcgi://localhost\"\n</VirtualHost>\n";
$write('etc/apache2/sites-enabled/roundcontrol-panel.conf', $panelSite);
$sh($sites);
eq($read('etc/apache2/sites-enabled/roundcontrol-panel.conf'), str_replace('/run/php/php8.5-fpm-mailweb.sock', $sock, $panelSite), 'the site of the panel gets the new socket too');
eq($out('webmail_host'), 'mail.example.org', 'the name of the webmail comes from its Apache site');
$write('etc/apache2/envvars', "export APACHE_RUN_USER=www-data\nexport APACHE_RUN_GROUP=www-data\nexport LANG=C\n");
$sh('rewrite "$ETC/apache2/envvars" < <(apache_group)');
eq($read('etc/apache2/envvars'), "export APACHE_RUN_USER=www-data\nexport APACHE_RUN_GROUP=webfpm\nexport LANG=C\n", 'Apache gets the group of the socket');
$write('etc/apache2/envvars', "export LANG=C\n");
eq($sh('apache_group')[2], "export LANG=C\nexport APACHE_RUN_GROUP=webfpm\n", '... also when envvars had no such line');
$pool = $sh('fill "$SRC/system/php-fpm/roundcontrol-pool.conf" @POOL@ "$PANEL_USER" @PANEL_USER@ "$PANEL_USER" @SOCKET@ "$(pool_socket)" @SESSION_DIR@ /var/lib/php/sessions-mailweb')[2];
ok(preg_match('/@[A-Z_]+@/', $pool) === 0 && str_contains($pool, "[mailweb]\nuser = mailweb\ngroup = mailweb") && str_contains($pool, "listen = $sock\nlisten.owner = root\nlisten.group = webfpm\nlisten.mode = 0660"),
    'the pool: every placeholder filled, the socket for the group webfpm only');
$write('etc/php/8.5/fpm/pool.d/mailweb.conf', 'old');
$write('etc/systemd/system/php8.5-fpm.service.d/mailpanel.conf', 'old');
$write('etc/systemd/system/php8.6-fpm.service.d/mailpanel.conf', 'now');
$flags();
$flags('active_php8.5-fpm');
$sh('open_backup; old_php_versions; cp "$BACKUP/undo.sh" "$T/undo_php"', "y\n");
ok(!is_file("$dir/etc/php/8.5/fpm/pool.d/mailweb.conf") && !is_dir("$dir/etc/systemd/system/php8.5-fpm.service.d") && $read('etc/systemd/system/php8.6-fpm.service.d/mailpanel.conf') === 'now', 'the pool and the exception of the old version go, the present one stays');
ok(str_contains($read('undo_php'), 'systemctl restart php8.5-fpm') && str_contains($read('calls'), 'systemctl reload php8.5-fpm'), '... the old version drops its pool, and undo.sh starts it again');

group('roundcube: plugins and panel_config.php in config.inc.php');
$cfg  = 'rc/config/config.inc.php';
$hook = static function (string $php) use ($write, $read, $sh, $cfg): array {
    $write($cfg, $php);
    [$rc, $o] = $sh('hook_roundcube custom_auth password');
    return [$rc, $o, $read($cfg)];
};
[$rc, , $txt] = $hook("<?php\n\$config['plugins'] = ['archive', 'zipdownload'];\n");
$tail = "\n\nrequire_once __DIR__ . '/panel_config.php';\n";
eq($txt, "<?php\n\$config['plugins'] = ['custom_auth', 'password', 'archive', 'zipdownload'];$tail", 'both plugins in front, the settings of the panel at the end');
eq($hook($txt)[2], $txt, 'a second run changes nothing');
eq($hook("<?php\n// \$config['plugins'] = ['custom_auth'];\n\$config[\"plugins\"] = array(\"password\", \"archive\");\n")[2],
    "<?php\n// \$config['plugins'] = ['custom_auth'];\n\$config[\"plugins\"] = array('custom_auth', \"password\", \"archive\");$tail", 'double quotes and array(): only the missing one; a list in a comment does not count');
[$rc, , $txt] = $hook("<?php\n\$config['plugins'] = [\n    'archive',   // (archive folder)\n    'zipdownload',\n];\n?>\n");
ok(substr_count($txt, "'custom_auth'") === 1 && str_ends_with($txt, $tail) && !str_contains($txt, '?>') && runPhp(['-l', "$dir/$cfg"])[0] === 0, 'a list over several lines and a closing ?>: still valid PHP');
[$rc, $o, $txt] = $hook("<?php\n\$config['des_key'] = 'x';\n");
ok(str_contains($o, 'add these plugins to it by hand: custom_auth password') && str_ends_with($txt, $tail), 'no list of plugins: said clearly');
[$rc, $o, $txt] = $hook("<?php\n\$config['plugins'] = ['archive';\n");
ok($rc !== 0 && $txt === "<?php\n\$config['plugins'] = ['archive';\n" && str_contains($o, 'would not be valid PHP'), 'a broken file is left alone');
$write($cfg, "<?php\n");
$flags('account_roundcubepw');
$plugin = 'rc/plugins/password/config.inc.php';
$write($plugin, "<?php\n\$config['password_driver'] = 'ldap';\n");
[$rc, $o] = $sh('password_plugin');
ok($rc === 0 && $read($plugin) === "<?php\n\$config['password_driver'] = 'ldap';\n" && $read('sql') === '', 'settings of the password plugin that are not ours stay');
$write($plugin, "<?php\n// old\n\$config['password_db_dsn'] = 'mysql://roundcubepw:0123456789abcdef0123@localhost/mailserver';\n");
$sh('password_plugin');
ok(str_contains($read($plugin), 'roundcubepw:0123456789abcdef0123@localhost') && substr_count($read($plugin), '0123456789abcdef0123') === 1 && !str_contains($read($plugin), '// old') && !str_contains($read('sql'), 'IDENTIFIED'), 'ours are renewed and the password stays');
$write('grants_policy', "GRANT SELECT ON `mailserver`.`app_settings` TO x\nGRANT SELECT ON `mailserver`.`virtual_users` TO x\n");
$write('grants_webmail', "GRANT SELECT, UPDATE ON `mailserver`.`virtual_users` TO x\n");
$flags('account_roundcubepw', 'account_mailpolicy');
$sh('service_rights if_script_is_new');
ok(!str_contains($read('sql'), 'REVOKE'), 'narrower rights wait while the old script of the limit is installed: it reads app_settings');
$sh('service_rights now');
ok(str_contains($read('sql'), 'GRANT SELECT (email, daily_send_limit)') && str_contains((string) implode('', array_map('file_get_contents', glob("$dir/backups/*/undo.sh") ?: [])), 'service_grants_undo.sql'), '... then they come, and undo.sh gives the wide ones back');
$write('grants_policy', "GRANT SELECT (`email`, `daily_send_limit`) ON `mailserver`.`virtual_users` TO x\nGRANT SELECT ON `mailserver`.`policy_settings` TO x\n");
$write('grants_webmail', "GRANT SELECT (`email`), UPDATE (`password`) ON `mailserver`.`virtual_users` TO x\n");
$flags('account_roundcubepw', 'account_mailpolicy');
$sh('service_rights now');
eq($read('sql'), '', 'narrow rights are left alone, the limit is never without them');

group('files: logs of Roundcube');
$logDir = static function (string $line) use ($write, $out, $cfg): string {
    $write($cfg, "<?php\n$line\n");
    return $out('printf "%s|%s" "$(log_dir)" "$(own_log_dir)"');
};
eq($logDir("\$config['log_dir'] = '/var/log/roundcube/';"), '/var/log/roundcube|/var/log/roundcube', 'log_dir outside of Roundcube, with its own name');
eq($logDir("\$config[\"log_dir\"] = \"/var/log/\";"), '/var/log|', '/var/log itself is never given to the user of PHP');
eq($logDir("\$config['log_dir'] = '/var/log/roundcube/../../etc';"), "$T/rc/logs|$T/rc/logs", 'a path with .. is not used');
eq($logDir('// nothing'), "$T/rc/logs|$T/rc/logs", 'no log_dir: logs/ in Roundcube');
$write($cfg, "<?php\n\$config['log_dir'] = '$T/var/log/roundcube';\n");
mkdir("$dir/var/log/roundcube");
$write('etc/logrotate.d/roundcube-userlogins', "$T/var/log/roundcube/userlogins.log {\n  weekly\n  postrotate\n    systemctl reload apache2 >/dev/null 2>&1 || true\n  endscript\n}\n");
$sh('logrotate() { :; }; section_logs');
ok(!is_file("$dir/etc/logrotate.d/roundcube-userlogins") && str_contains($read('etc/logrotate.d/roundcontrol'), "$T/var/log/roundcube/*.log {") && !preg_match('/@[A-Z_]+@/', $read('etc/logrotate.d/roundcontrol')), 'an older entry for the same logs gives way: two for one file are an error');
unlink("$dir/etc/logrotate.d/roundcontrol");
$write('etc/logrotate.d/mixed', "$T/var/log/roundcube/errors.log /var/log/other.log {\n  weekly\n}\n");
[$rc, $o] = $sh('logrotate() { :; }; section_logs');
ok($rc !== 0 && is_file("$dir/etc/logrotate.d/mixed") && !is_file("$dir/etc/logrotate.d/roundcontrol") && str_contains($o, 'together with others'), 'an entry that also rotates other logs is left to the administrator');
unlink("$dir/etc/logrotate.d/mixed");
$sh('logrotate() { echo "error: bad file"; }; section_logs');
ok(!is_file("$dir/etc/logrotate.d/roundcontrol"), 'logrotate refuses the file: it is gone again');

group('every part: what the installer never does');
$parts = '';
foreach (array_merge([ROOT . '/install.sh'], glob(ROOT . '/installer/*.sh') ?: []) as $f) {
    $parts .= preg_replace('/^\s*#.*$/m', '', (string) file_get_contents($f)) . "\n";
}
ok(!preg_match('/^\s*(\.|source)\s+["$]?[^\s]*\.env/m', $parts), 'no .env file is ever run');
ok(!preg_match('/(grep|sed|awk|cat|file_kv)[^\n|]*(\.env\b|settings_file)/', $parts), '... and none is read by a shell command, only by install.php');
ok(!preg_match('/\b(sed|awk)\s[^\n]*\$\{?(ACCOUNT_PASSWORD|password|NEW_PASSWORD)/', $parts), 'no password in the arguments of sed or awk');
ok(!preg_match('/ALTER USER[^\n]*mailuser/', $parts), 'the password of mailuser is never replaced by name: Postfix and Dovecot use it');
ok(str_contains($parts, "ReadWritePaths=-/etc/fail2ban/jail.local -/etc/postfix\n"), 'PHP-FPM gets exactly two exceptions in /etc');
ok(!preg_match('/chown -R [^\n]*(\/app|\/panel|\/assets)/', $parts), 'code is never given to a user of PHP');
ok(!str_contains($parts, 'cron.daily') && str_contains($parts, 'enable_unit mailpanel-purge-deleted.timer'), 'jobs are timers of systemd, nothing goes to cron');
ok(!preg_match('/rm -rf[^\n]*temp/', $parts), 'temp/ of Roundcube is never emptied: attachments of messages being written lie there');
ok(!preg_match('/\bWEB_USER\b(?!=)/', $parts), 'no trace of the old variable WEB_USER, only its value for the clean-up script');
ok(!preg_match('/(?<!\|)\|\s*grep -[A-Za-z]*q/', $parts), 'no pipe ends in grep -q: with pipefail it could fail although the text was found');
ok(!preg_match('/reload\s+dovecot(?! apache2)/', $parts), 'Dovecot is never reloaded after a change of its settings');

finish(CHECKS);
