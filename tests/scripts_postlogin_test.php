<?php
declare(strict_types=1);

/** dovecot-postlogin.sh: whatever happens, the mail process given as the arguments has to start. */

require __DIR__ . '/lib.php';

const CHECKS = 30;

$bash   = needBash(CHECKS);
$dir    = tmpDir('postlogin');
$bin    = tmpDir('postlogin/bin');
$script = putFile("$dir/dovecot-postlogin.sh", repoFile('scripts/dovecot-postlogin.sh'), 0755);
$client = "#!/bin/bash\necho \"\$(basename \"\$0\") \$*\" > " . posix("$dir/call.new") . "\nmv " . posix("$dir/call.new") . ' ' . posix("$dir/call") . "\n[ ! -e " . posix("$dir/sql_fails") . " ] || { echo 'ERROR 2002' >&2; exit 1; }\n";
putFile("$bin/mariadb", $client, 0755);
$start = static function (array $env, bool $recorded) use ($bash, $script, $dir, $bin): array {
    @unlink("$dir/call");
    [$rc, , $out, ] = runProc([$bash, posix($script), $bash, '-c', 'echo "started $0 $1"; exit 7', 'imap', 'arg two'],
        '', $env + ['USER' => '', 'IP' => '', 'REMOTE_IP' => '', 'PATH' => posix($bin) . (PHP_OS_FAMILY === 'Windows' ? ':/usr/bin:/bin' : ':' . getenv('PATH'))]);
    for ($i = 0; $recorded && $i < 100 && !is_file("$dir/call"); $i++) {
        usleep(50000);
    }
    if (!$recorded) {
        usleep(300000);
    }
    return [[$rc, trim($out)], trim((string) @file_get_contents("$dir/call"))];
};
$started = [7, 'started imap arg two'];

group('dovecot-postlogin.sh: the sign-in is stored');
foreach ([
    'an address'                    => [['USER' => 'jan@example.org', 'IP' => '203.0.113.7'], "'jan@example.org', '203.0.113.7'"],
    'capital letters'               => [['USER' => 'Jan.K+x@Example.ORG', 'IP' => '203.0.113.7'], "'jan.k+x@example.org', '203.0.113.7'"],
    'IPv6'                          => [['USER' => 'jan@example.org', 'IP' => '2001:db8::7'], "'jan@example.org', '2001:db8::7'"],
    'IPv4 written as IPv6'          => [['USER' => 'jan@example.org', 'IP' => '::ffff:203.0.113.7'], "'jan@example.org', '203.0.113.7'"],
    'REMOTE_IP instead of IP'       => [['USER' => 'jan@example.org', 'REMOTE_IP' => '203.0.113.8'], "'jan@example.org', '203.0.113.8'"],
] as $label => [$env, $args]) {
    [$run, $call] = $start($env, true);
    eq($run, $started, "$label: the mail process starts, its arguments and exit code untouched");
    ok(str_contains($call, "CALL mailserver.sp_register_login($args);") && str_contains($call, '--defaults-extra-file=/etc/dovecot/mysql-mailpanel.cnf'), "... stored: $call");
}

group('dovecot-postlogin.sh: nothing to store, or nothing that may be stored');
foreach ([
    'the webmail, from this server'  => ['USER' => 'jan@example.org', 'IP' => '127.0.0.1'],
    '... over IPv6'                  => ['USER' => 'jan@example.org', 'IP' => '::1'],
    'a link-local address'           => ['USER' => 'jan@example.org', 'IP' => 'fe80::1'],
    'no address'                     => ['USER' => 'jan@example.org'],
    'no user'                        => ['IP' => '203.0.113.7'],
    'neither'                        => [],
    'a user without a domain'        => ['USER' => 'jan', 'IP' => '203.0.113.7'],
    'a quote in the user'            => ['USER' => "jan'@example.org", 'IP' => '203.0.113.7'],
    'SQL in the user'                => ['USER' => "x'); DROP TABLE a; --@example.org", 'IP' => '203.0.113.7'],
    'two lines in the user'          => ['USER' => "jan@example.org\nx@example.org", 'IP' => '203.0.113.7'],
    'a bad address'                  => ['USER' => 'jan@example.org', 'IP' => "203.0.113.7'"],
    'a user of 300 characters'       => ['USER' => str_repeat('a', 290) . '@example.org', 'IP' => '203.0.113.7'],
] as $label => $env) {
    [$run, $call] = $start($env, false);
    ok($run === $started && $call === '', "$label: the mail process starts, no call to the database" . ($run === $started ? '' : ' ' . show($run)));
}

group('dovecot-postlogin.sh: the database is in trouble');
touch("$dir/sql_fails");
[$run, ] = $start(['USER' => 'jan@example.org', 'IP' => '203.0.113.7'], true);
eq($run, $started, 'the client reports an error: the mail process starts');
unlink("$dir/sql_fails");
rename("$bin/mariadb", "$bin/mysql");
[$run, $call] = $start(['USER' => 'jan@example.org', 'IP' => '203.0.113.7'], true);
eq($run, $started, 'only the older name mysql is there: the mail process starts');
$real = PHP_OS_FAMILY !== 'Windows' && runProc(['sh', '-c', 'command -v mariadb'])[0] === 0;
ok($real || str_starts_with($call, 'mysql '), '... and mysql is used (' . ($real ? 'this machine has a real mariadb' : $call) . ')');
putFile("$bin/mysql", "#!/bin/bash\nsleep 30\n", 0755);
$t0 = microtime(true);
[$run, ] = $start(['USER' => 'jan@example.org', 'IP' => '203.0.113.7'], false);
$sec = microtime(true) - $t0;
eq($run, $started, 'a client that hangs: the mail process starts');
ok($sec < 9, sprintf('... at once (%.1f s), it is not waited for', $sec));
$text = repoFile('scripts/dovecot-postlogin.sh');
ok(preg_match('/\( timeout \d+ .*<\/dev\/null >\/dev\/null & \)/s', $text) === 1, 'the client has a time limit, runs in the background and holds neither the input nor the output of the session');
ok(preg_match('/exec "\$@"\s*$/D', $text) === 1 && !preg_match('/^\s*(exit|return|set -e)\b/m', $text), 'nothing in the script can end it before exec "$@"');
eq(preg_match_all('#/usr/local/bin/dovecot-postlogin\.sh#', repoFile('system/dovecot/postlogin.conf.snippet')) >= 2, true, 'the Dovecot settings name the same path');

finish(CHECKS);
