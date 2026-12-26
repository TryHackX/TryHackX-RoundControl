<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const CHECKS = 53;

// install.php edits /etc/mailpanel/panel.env when that file exists: on such a machine it is not run.
$db = ScratchDb::create();
preg_match('/host=([^;]+)/', $db->server, $hm);
preg_match('/port=(\d+)/', $db->server, $pm);
if (is_file('/etc/mailpanel/panel.env') || !isset($hm[1])) {
    skip(isset($hm[1]) ? '/etc/mailpanel/panel.env exists: the installer would edit it' : 'MP_TEST_DB_DSN names no host=', CHECKS);
    finish(CHECKS);
}
$db->grants();
$account = $db->user('mailpanel');
$pw      = $db->password;
$host    = $hm[1] . (isset($pm[1]) ? ':' . $pm[1] : '');
$count   = $db->count(...);

/** An empty Roundcube directory for .env. */
function roundcube(string $name): string
{
    $dir = tmpDir($name);
    putFile("$dir/program/include/iniset.php", '<?php');
    return $dir;
}

/** Exit code (-1: stopped after 60 s or 200 KB, an endless question loop) and the output without colours. */
function installer(string $dir, array $answers, array $args = [], array $env = []): array
{
    $in  = putFile(tmpDir() . '/answers', implode("\n", $answers) . "\n");
    $p   = proc_open(phpCmd(ROOT . '/install.php', "--dir=$dir", ...$args), [['file', $in, 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, envWith($env + ['PANEL_DB_PASS' => '', 'ADMIN_EMAIL' => '']));
    $out = '';
    $t0  = microtime(true);
    while (!feof($pipes[1]) && strlen($out) < 200000 && microtime(true) - $t0 < 60) {
        $out .= (string) fread($pipes[1], 8192);
    }
    $runaway = !feof($pipes[1]);
    if ($runaway) {
        proc_terminate($p);
    }
    fclose($pipes[1]);
    $rc = proc_close($p);
    return [$runaway ? -1 : $rc, (string) preg_replace('/\033\[[0-9;]*m/', '', $out)];
}
$env = static fn(string $dir): string => (string) @file_get_contents("$dir/.env");

group('install.php: a new installation');
$i1 = roundcube('inst1');
[$rc, $out] = installer($i1, [$host, $db->name, $account, $pw, 'Mars/Olympus', '', 'nonsense', '203.0.113.7, 2001:db8:1::/48', 'xx', 'pl', 'y', 'not an address', 'Inst.Admin@Example.TEST',
                              'short', 'Install-Pass-123!', 'Install-Pass-124!', 'Install-Pass-123!', 'Install-Pass-123!']);
eq($rc, 0, 'exit 0');
$e1 = $env($i1);
ok(str_contains($e1, "PANEL_DB_USER=$account\n") && str_contains($e1, "PANEL_DB_PASS=$pw\n") && str_contains($e1, "APP_ENV=prod\n")
    && str_contains($e1, 'PANEL_DB_DSN="mysql:host=' . $hm[1] . (isset($pm[1]) ? ';port=' . $pm[1] : '') . ";dbname=$db->name;charset=utf8mb4\"\n"), '.env holds the tested values ("host:port" becomes host=…;port=…)');
ok(preg_match('/^PANEL_SECRET_KEY=[0-9a-f]{64}$/m', $e1) === 1, 'a secret key of 64 hexadecimal digits');
ok(str_contains($e1, 'SCAN_TRUSTED_IPS="203.0.113.7, 2001:db8:1::/48"' . "\n") && str_contains($out, 'Not an address or a network: nonsense'), 'trusted addresses are checked');
preg_match('/^Time zone \[([^\]]+)\]/m', $out, $tz);
ok(isset($tz[1]) && in_array($tz[1], DateTimeZone::listIdentifiers(), true) && str_contains($e1, 'APP_TIMEZONE=' . $tz[1] . "\n") && str_contains($out, 'Unknown time zone: Mars/Olympus'), 'an unknown time zone is asked again, Enter takes the one of the server');
eq(PHP_OS_FAMILY === 'Windows' ? 0640 : fileperms("$i1/.env") & 0777, 0640, '.env: mode 0640');
eq(glob("$i1/.env.*") ?: [], [], 'no copy and no temporary file is left');
eq($count("SELECT COUNT(*) FROM app_settings WHERE k = 'default_language' AND v = 'pl'"), 1, 'the default language is stored');
$hash = (string) $db->value("SELECT pwd_hash FROM panel_admins WHERE email = 'inst.admin@example.test'");
ok(password_verify('Install-Pass-123!', $hash) && str_starts_with($hash, '$argon2id$'), 'the administrator exists after two different entries: both questions came again (R03-25)');
ok(substr_count($out, 'The two passwords differ') === 1 && str_contains($out, 'at least 12 characters'), '... and a short password is refused by the rules of the panel');
eq($count("SELECT COUNT(*) FROM admin_audit_logs WHERE admin_email = 'root' AND action_type = 'ADMIN_ADD'"), 1, '... with an entry in the change log');
ok(!str_contains($out, 'Install-Pass') && !str_contains($out, $pw), 'no password is printed');
ok(str_contains($out, 'There is no mail domain yet') && str_contains($out, '--only=database'), 'no domain yet: the command that adds one');

group('install.php: again on the same server');
$db->domain('first.example.test');
[$rc, $out] = installer($i1, ['n', '', 'n']);
ok($rc === 0 && str_contains($out, 'The settings stay as they are') && str_contains($out, '(en/pl) [pl]') && $env($i1) === $e1, 'the settings stay, the stored language is offered, nothing is written');
ok(str_contains($out, 'Administrators: inst.admin@example.test') && str_contains($out, 'Add an administrator of the panel? (y/N)') && str_contains($out, 'Mail domains: first.example.test'), 'administrators and domains are listed, no new one by default');
putFile("$i1/.env", "# my note\nLANG_DATA_DIR=/srv/lang\n" . $e1);
[$rc, $out] = installer($i1, ['y', '', '', '', '', 'Europe/London', '198.51.100.1', '', 'n']);
$e2 = $env($i1);
ok($rc === 0 && str_starts_with($e2, "# my note\nLANG_DATA_DIR=/srv/lang\n"), 'changed settings: comments and lines it does not know stay (R03-14)');
ok(str_contains($e2, "APP_TIMEZONE=Europe/London\n") && str_contains($e2, "SCAN_TRUSTED_IPS=198.51.100.1\n") && str_contains($e2, "PANEL_DB_PASS=$pw\n"), '... Enter keeps the password');
preg_match('/^PANEL_SECRET_KEY=.*$/m', $e1, $k1);
ok(str_contains($e2, $k1[0] . "\n"), '... and the secret key never changes');
$copies = glob("$i1/.env.bak-*") ?: [];
ok(count($copies) === 1 && str_contains((string) file_get_contents($copies[0]), 'Europe/London') === false && str_contains($out, basename($copies[0])), '... with a copy of the previous file');
eq(PHP_OS_FAMILY === 'Windows' ? 0600 : fileperms($copies[0]) & 0777, 0600, '... only root can read');

group('install.php: what goes wrong');
$i2 = roundcube('inst2');
[$rc, $out] = installer($i2, [$host, $db->name, $account, 'wrong-password', '', '']);
ok($rc === 1 && str_contains($out, 'No connection to the database') && str_contains($out, 'Nothing was written') && str_contains($out, 'install.sh --only=database') && $env($i2) === '', 'a wrong password: the reason, the way out, no .env');
[$rc, $out] = installer($i2, ['db.example.org:99999', 'bad host!', $host, 'bad-name', $db->name, 'bad user', $account, $pw, '', '']);
ok(substr_count($out, 'Expected a host name') === 2 && substr_count($out, 'Letters, digits and _ only.') === 1 && substr_count($out, 'Letters, digits, dots') === 1, 'host, port, database and account name are checked');
[$rc, $out] = installer(roundcube('inst3'), [$host]);
ok($rc === 1 && str_contains($out, 'The input ended'), 'the input ends: exit 1, no endless loop');
[$rc, $out] = installer(tmpDir('nothing'), []);
ok($rc === 1 && str_contains($out, 'is not a Roundcube directory'), 'a directory without Roundcube is refused');
$i4 = roundcube('inst4');
mkdir("$i4/.env", 0700);
[$rc, $out] = installer($i4, [$host, $db->name, $account, $pw, '', '']);
ok($rc === 1 && str_contains($out, 'was not written') && !str_contains($out, 'Settings saved') && !str_contains($out, 'Language of'), '.env cannot be written: said, and nothing else is done');
$empty = $db->name . '_x';
$db->admin->exec("CREATE DATABASE `$empty`");
atExit(static fn() => $db->admin->exec("DROP DATABASE IF EXISTS `$empty`"));
[$rc, $out] = installer(roundcube('inst5'), [$host, $empty, (string) getenv('MP_TEST_DB_USER') ?: 'root', (string) getenv('MP_TEST_DB_PASS'), '', '']);
ok($rc === 1 && str_contains($out, 'has no tables of the panel') && str_contains($out, '--only=database'), 'no tables: the command that creates them; install.php itself never does');

group('install.php --yes, as install.sh runs it');
$i6 = roundcube('inst6');
$db->exec('DELETE FROM panel_admins');
putFile("$i6/.env", "PANEL_DB_DSN=\"mysql:host=$hm[1]" . (isset($pm[1]) ? ";port=$pm[1]" : '') . ";dbname=$db->name;charset=utf8mb4\"\nPANEL_DB_USER=$account\nPANEL_DB_PASS=$pw\n");
[$rc, $out] = installer($i6, [], ['--yes', '--user=nobody'], ['ADMIN_EMAIL' => 'Boss@example.test']);
ok($rc === 0 && preg_match('/^Password of boss@example\.test, shown only now: (\S{23})$/m', $out, $m) === 1, 'no question, the administrator gets a random password shown once');
ok(password_verify($m[1] ?? '', (string) $db->value("SELECT pwd_hash FROM panel_admins WHERE email = 'boss@example.test'")), '... and it works');
ok(preg_match('/^PANEL_SECRET_KEY=[0-9a-f]{64}$/m', $env($i6)) === 1 && str_contains($out, 'Settings saved'), 'an .env from an older version gets the secret key');
[$rc, $out] = installer($i6, [], ['--yes'], ['ADMIN_EMAIL' => 'boss@example.test']);
ok($rc === 0 && !str_contains($out, 'shown only now'), 'a known administrator keeps the password');
[$rc, $out] = installer(roundcube('inst7'), [], ['--yes']);
ok($rc === 1 && str_contains($out, 'No connection to the database'), 'without PANEL_DB_PASS it stops, it does not loop');

group('install.php --update: single settings, no questions');
$before = $env($i6);
[$rc, $out] = installer($i6, [], ['--update', '--dry-run', 'PANEL_URL=https://panel.example.test']);
ok($rc === 0 && trim($out) === 'added PANEL_URL' && $env($i6) === $before, '--dry-run names the change and writes nothing');
[$rc, $out] = installer($i6, [], ['--update', 'PANEL_URL=https://panel.example.test', 'MAIL_HOST=mail.example.test']);
ok($rc === 0 && $env($i6) === $before . "PANEL_URL=https://panel.example.test\nMAIL_HOST=mail.example.test\n", 'new settings go to the end, the rest stays byte for byte');
[$rc, $out] = installer($i6, [], ['--update', 'PANEL_URL=https://admin.example.test', 'MAIL_HOST=mail.example.test']);
ok(trim($out) === 'changed PANEL_URL' && str_contains($env($i6), "PANEL_URL=https://admin.example.test\nMAIL_HOST"), 'a known one is changed in its line');
[$rc, $out] = installer($i6, [], ['--update', 'MAIL_HOST=mail.example.test']);
ok($rc === 0 && trim($out) === '', 'nothing to change: no output');
[$rc, $out] = installer($i6, [], ['--update', 'PANEL_DB_PASS=x']);
ok($rc === 2 && str_contains($out, 'Unknown option or setting'), 'the password of the database cannot come from the command line: everybody on the server would see it');
ok(installer(roundcube('inst8'), [], ['--update'])[0] === 1, 'no .env: nothing to update');

group('install.php: passwords the reader of .env would change');

$tricky = $db->user('mailuser');
foreach (['"quoted"', ' space ', "'x'", 'a#b;c=d', '\\back\\'] as $i => $odd) {
    $db->admin->exec('ALTER USER ' . $db->admin->quote($tricky) . '@' . $db->admin->quote($db->host) . ' IDENTIFIED BY ' . $db->admin->quote($odd));
    $db->admin->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `$db->name`.* TO " . $db->admin->quote($tricky) . '@' . $db->admin->quote($db->host));
    $d = roundcube("odd$i");
    [$rc, ] = installer($d, [$host, $db->name, $tricky, $odd, '', '', '', 'n']);
    [, , $got] = runPhp(['-r', 'require $argv[1]; App\Support\Env::load($argv[2]); echo App\Support\Env::get("PANEL_DB_PASS");', ROOT . '/app/src/Support/Env.php', "$d/.env"]);
    ok($rc === 0 && $got === $odd, 'the panel reads [' . $odd . '] as it was typed');
}

group('app/cli/admin.php: the way in when the panel is closed');
$envFile = appEnv($db->env(['APP_ENV' => 'prod']), 'cli.env');
$cli = static fn(array $args, string $stdin = ''): array => runPhp([ROOT . '/app/cli/admin.php', ...$args], $stdin, ['MAILPANEL_ENV_FILE' => $envFile]);
$db->set(['default_language' => 'en']);
$db->exec("UPDATE panel_admins SET totp_secret = 'x', totp_last_step = 1, totp_backup = '[]'");
[$rc, $out] = $cli(['list']);
ok($rc === 0 && $out === "boss@example.test\tlast sign-in: never\tcode from the phone", 'list: who, last sign-in, code (' . $out . ')');
$db->exec("INSERT INTO throttle_events (kind, email, ip, created_at) VALUES ('admin', 'boss@example.test', INET6_ATON('203.0.113.9'), NOW())");
[$rc, , $out] = $cli(['password', 'Boss@Example.test']);
$new = trim((string) strrchr(trim($out), "\n"));
ok($rc === 0 && strlen($new) >= 20 && password_verify($new, (string) $db->value('SELECT pwd_hash FROM panel_admins')), 'password: a random one, shown once, works');
eq($count('SELECT COUNT(*) FROM throttle_events'), 0, '... and earlier wrong passwords no longer block the sign-in');
[$rc, , $out] = $cli(['password', 'boss@example.test', '-'], "Typed-Pass-2468!\n");
ok($rc === 0 && password_verify('Typed-Pass-2468!', (string) $db->value('SELECT pwd_hash FROM panel_admins')) && !str_contains($out, 'Typed-Pass'), 'password -: from standard input, never printed');
[$rc, $out] = $cli(['password', 'boss@example.test', '-'], "short\n");
ok($rc === 1 && str_contains($out, 'at least 12 characters') && password_verify('Typed-Pass-2468!', (string) $db->value('SELECT pwd_hash FROM panel_admins')), '... the rules of the panel hold here too');
[$rc, $out] = $cli(['password', 'nobody@example.test']);
ok($rc === 1 && str_contains($out, 'not an administrator') && $count('SELECT COUNT(*) FROM panel_admins') === 1, 'an unknown address: no new administrator by a typing error');
[$rc, $out] = $cli(['code-off', 'boss@example.test']);
ok($rc === 0 && $db->row('SELECT totp_secret, totp_last_step, totp_backup FROM panel_admins') === ['totp_secret' => null, 'totp_last_step' => null, 'totp_backup' => null], 'code-off: signing in without the phone');
ok($cli(['code-off', 'boss@example.test'])[0] === 0 && $cli(['code-off', 'nobody@example.test'])[0] === 1, '... a second time is fine, an unknown address is not');
eq($db->column("SELECT action_type FROM admin_audit_logs WHERE admin_email = 'root' AND details LIKE '%boss@example.test%' ORDER BY id"), ['ADMIN_ADD', 'ADMIN_PASS_CHANGE', 'ADMIN_PASS_CHANGE', 'TOTP_OFF'], 'every change stands in the change log');
$db->exec("INSERT INTO ip_blocks (ip, until_ts, reason) VALUES (INET6_ATON('203.0.113.9'), NOW() + INTERVAL 1 DAY, 'x')");
[$rc, $out] = $cli(['unban', '203.0.113.9']);
ok($count('SELECT COUNT(*) FROM ip_blocks') === 0 && str_contains($out, 'Portal: 203.0.113.9 can sign in again.'), 'unban: the ban of the portal is lifted, also when Fail2Ban does not answer');
eq([$cli([])[0], $cli(['unban', 'x'])[0], $cli(['password'])[0], $cli(['remove', 'boss@example.test'])[0]], [2, 2, 2, 2], 'wrong arguments');

finish(CHECKS);
