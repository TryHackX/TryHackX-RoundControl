<?php
declare(strict_types=1);

/** The Dovecot fragments of system/dovecot; with Dovecot 2.4 on the machine, doveconf reads them too. */

require __DIR__ . '/lib.php';

$fragments = ['postlogin', 'login', 'quota', 'sieve'];
/** Without comments, one space between words. */
$plain = static fn(string $name): string => trim((string) preg_replace(['/^\s*#.*$/m', '/\s+/'], ['', ' '], repoFile("system/dovecot/$name.conf.snippet")));

group('the Dovecot fragments');
foreach ($fragments as $f) {
    $t = $plain($f);
    ok($t !== '' && substr_count($t, '{') === substr_count($t, '}'), "$f.conf.snippet: every block is closed");
    ok(str_contains(repoFile("system/dovecot/$f.conf.snippet"), "/etc/dovecot/conf.d/99-roundcontrol-$f.conf"), '... and says where it goes');
}
foreach (['postlogin' => 'dovecot-postlogin.sh', 'quota' => 'mailpanel-quota-warning.sh'] as $f => $script) {
    ok(str_contains($plain($f), "/usr/local/bin/$script") && is_file(ROOT . "/scripts/$script"), "$f runs $script of the package");
}
$q = $plain('quota');
ok(preg_match('/warning warn-95 .*args = 95 %\{user\}.*warning warn-80 .*args = 80 %\{user\}/', $q) === 1, 'quota: 95 per cent stands before 80, only the first that fits is started');
eq(preg_match_all('/@[A-Z_]+@/', $q, $m) ? array_unique($m[0]) : [], ['@QUOTA_NAME@'], 'quota: one placeholder for install.sh');
$s = $plain('sieve');
ok(str_contains($s, 'inet_listener sieve { listen = 127.0.0.1 port = 4190 }'), 'sieve: ManageSieve listens on this server only');
ok(str_contains($s, 'sieve_max_redirects = 0') && preg_match('/sieve_extensions \{ enotify = no reject = no ereject = no \}/', $s) === 1, 'sieve: no forwarding, no notifications, no refusals to forged addresses');
foreach (['path', 'active_path', 'mail_volatile_path'] as $k) {
    ok(preg_match("#(?<![a-z_])$k = ~/sieve[a-z.]*(?= )#", $s) === 1, "sieve: $k inside the mailbox directory, without a dot at the start (Maildir++ would show it as a folder)");
}
eq(preg_match_all('/protocol (lmtp|lda) \{ mail_plugins \{ sieve = yes \} mail_volatile_path/', $s), 2, 'sieve: on for mail that arrives (lmtp, lda)');
ok(str_contains($plain('login'), 'service anvil { unix_listener anvil-auth-penalty { mode = 0 } }'), 'login: the growing pause is off');

group('doveconf reads them');
if (PHP_OS_FAMILY === 'Windows' || preg_match('/^2\.4\./', trim(runProc(['sh', '-c', 'PATH=$PATH:/usr/sbin dovecot --version'])[2])) !== 1) {
    skip('no Dovecot 2.4 on this machine', 6);
} else {
    $conf = "dovecot_config_version = 2.4.1\ndovecot_storage_version = 2.4.1\nprotocols = imap lmtp\nmail_driver = maildir\nmail_path = ~/\nquota \"User quota\" {\n  driver = count\n}\n";
    foreach ($fragments as $f) {
        $conf .= str_replace('@QUOTA_NAME@', 'User quota', repoFile("system/dovecot/$f.conf.snippet"));
    }
    [$rc, $all] = runProc(['doveconf', '-n', '-c', putFile(tmpDir('dovecot') . '/dovecot.conf', $conf, 0600)]);
    $all = (string) preg_replace('/\s+/', ' ', $all);
    ok($rc === 0, 'all four together: ' . ($rc === 0 ? 'code 0' : substr($all, 0, 300)));
    ok(str_contains($all, 'quota "User quota" { driver = count quota_warning warn-95 {'), 'the warnings join the limit that is there');
    ok(str_contains($all, 'sieve_max_redirects = 0') && preg_match('/sieve_script personal \{[^}]*active_path = ~\/sieve\.active/', $all) === 1, 'the rules in ~/sieve');
    ok(preg_match('/service managesieve-login \{[^{}]*inet_listener sieve \{[^{}]*listen = 127\.0\.0\.1/', $all) === 1, 'ManageSieve on 127.0.0.1');
    ok(preg_match('/unix_listener anvil-auth-penalty \{ mode = 00? \}/', $all) === 1, 'the pause');
    ok(substr_count($all, 'script-login /usr/local/bin/dovecot-postlogin.sh') === 2, 'the post-login script for IMAP and POP3');
}

finish();
