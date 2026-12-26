<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$db = ScratchDb::create();
$db->grants('panel_grants.sql', 'postlogin_grants.sql');
$count = $db->count(...);
$domId = $db->domain('example.test');
$db->mailbox('old.user@example.test', 'DevTest123!');

group('schemat: idempotentny import, szerokość kolumny, granty');
$db->run(repoFile('sql/panel_schema.sql'));
ok(true, 'ponowny import schematu bez błędu');
$col = $db->value("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'virtual_users' AND COLUMN_NAME = 'password'");
eq((int) $col, 255, 'virtual_users.password: VARCHAR(255)');
$long = '$6$rounds=100000$' . str_repeat('a', 16) . '$' . str_repeat('b', 86);
ok(strlen($long) > 106 && strlen($long) <= 255, 'hash z rounds= jest dłuższy niż 106 znaków (' . strlen($long) . ')');
$db->exec('UPDATE virtual_users SET password = ? WHERE email = ?', [$long, 'old.user@example.test']);
eq($db->value("SELECT password FROM virtual_users WHERE email = 'old.user@example.test'"), $long, 'długi hash zapisany bez obcięcia');

$panelPdo = $db->connect('mailpanel');
$panelPdo->prepare('CALL sp_register_login(?, ?)')->execute(['probe@example.test', '203.0.113.1']);
ok(true, 'po PONOWNYM imporcie schematu mailpanel nadal może wywołać sp_register_login (granty zachowane)');
$db->grants('panel_grants.sql', 'postlogin_grants.sql');
$panelPdo->prepare('CALL sp_register_login(?, ?)')->execute(['probe@example.test', '203.0.113.1']);
ok(true, 'po ponownym nałożeniu grantów (idempotentnie) nadal działa');

$db->denied($panelPdo, "INSERT INTO virtual_aliases (domain_id, source, destination) VALUES ($domId, 'evil@example.test', 'x@y.z')", 'mailpanel: INSERT virtual_aliases');
$db->denied($panelPdo, "UPDATE virtual_aliases SET destination='x@y.z'", 'mailpanel: UPDATE virtual_aliases');
$db->denied($panelPdo, 'DELETE FROM admin_audit_logs', 'mailpanel: DELETE admin_audit_logs');
$db->denied($panelPdo, 'DELETE FROM admin_login_attempts', 'mailpanel: DELETE admin_login_attempts');
$db->denied($panelPdo, 'DELETE FROM registration_events', 'mailpanel: DELETE registration_events');
$db->denied($panelPdo, 'DELETE FROM panel_admins', 'mailpanel: DELETE panel_admins');
$db->denied($panelPdo, 'DROP TABLE virtual_users', 'mailpanel: DROP');
$db->denied($panelPdo, "INSERT INTO user_login_events (email, ip, created_at) VALUES ('x', 'y', NOW())", 'mailpanel: INSERT user_login_events (tylko procedura)');

$db->denied($panelPdo, "UPDATE pending_accounts SET password = 'x'", 'mailpanel: UPDATE pending_accounts');
$db->denied($panelPdo, 'DELETE FROM ban_history', 'mailpanel: DELETE ban_history');
$db->denied($panelPdo, 'DELETE FROM deleted_accounts', 'mailpanel: DELETE deleted_accounts');
$db->denied($panelPdo, "DELETE FROM app_settings WHERE k = 'daily_send_limit'", 'mailpanel: DELETE app_settings');
foreach (["INSERT INTO pending_accounts (email, password, ip, lang, created_at) VALUES ('p@example.test', 'x', '1', 'pl', NOW())", 'DELETE FROM pending_accounts',
          "INSERT INTO ban_history (ip, jail, source, banned_at) VALUES ('1', 'portal', 'panel', NOW())", "UPDATE ban_history SET ended_at = NOW(), ended_by = 'panel'",
          "INSERT INTO registration_events (ip, email, status, rules_version, created_at) VALUES ('1', 'p@example.test', 'pending', '2026-12-24', NOW())",
          'UPDATE panel_admins SET totp_secret = NULL, totp_last_step = NULL, totp_backup = NULL', 'UPDATE deleted_accounts SET webmail_left = 0'] as $sql) {
    eq($panelPdo->exec($sql) !== false, true, 'mailpanel: ' . substr($sql, 0, 60));
}

$loginPdo = $db->connect('mailpostlogin', false);
$loginPdo->prepare("CALL `$db->name`.sp_register_login(?, ?)")->execute(['dove@example.test', '203.0.113.2']);
eq($count('SELECT COUNT(*) FROM user_login_events WHERE email = ?', ['dove@example.test']), 1, 'mailpostlogin: CALL sp_register_login działa bez domyślnej bazy i zapisuje zdarzenie');
$db->denied($loginPdo, "SELECT * FROM `$db->name`.virtual_users", 'mailpostlogin: SELECT virtual_users');
$db->denied($loginPdo, "DELETE FROM `$db->name`.user_login_events", 'mailpostlogin: DELETE user_login_events');

group('the default settings of the schema and of the application are the same');
require_once ROOT . '/app/src/Users/Accounts.php';
require_once ROOT . '/app/src/Settings/Settings.php';
$stored = $db->admin->query('SELECT k, v FROM app_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$differ = array_filter(array_intersect_key(App\Settings\Settings::DEFAULTS, $stored), static fn(string $v, string $k): bool => $v !== $stored[$k], ARRAY_FILTER_USE_BOTH);
unset($differ['registration_domains']);
eq($differ, ['registration_mode' => 'closed'], 'every value, except registration_mode: approval in a new database, closed when the row is missing');
eq($stored['reserved_local_parts'], App\Users\Accounts::DEFAULT_EXTRA, 'reserved_local_parts');

group('sp_register_login: five connections at once store a new address once');
$parallel = static function (string $email, string $ip) use ($db): void {
    $code  = '$p = new PDO(' . var_export($db->dsn(), true) . ', ' . var_export($db->user('mailpanel'), true) . ', ' . var_export($db->password, true) . ');'
        . '$p->prepare("CALL sp_register_login(?, ?)")->execute([' . var_export($email, true) . ', ' . var_export($ip, true) . ']);';
    $file  = putFile(tmpDir() . '/login.php', "<?php $code");
    $procs = [];
    for ($i = 0; $i < 5; $i++) {
        $procs[] = proc_open(phpCmd($file), [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', tmpDir() . "/login.$i", 'w'], ['file', tmpDir() . "/login.$i", 'a']], $pipes);
    }
    array_map('proc_close', $procs);
};
$lost = [];
for ($i = 0; $i < 6; $i++) {
    $e = "par$i@example.test";
    $db->exec("INSERT INTO user_login_events (email, ip, created_at) VALUES (?, INET6_ATON('198.51.100.1'), NOW() - INTERVAL 5 DAY), (?, INET6_ATON('198.51.100.2'), NOW() - INTERVAL 2 DAY)", [$e, $e]);
    $parallel($e, '203.0.113.9');
    $got = $db->value('SELECT GROUP_CONCAT(INET6_NTOA(ip) ORDER BY id) FROM user_login_events WHERE email = ?', [$e]);
    if ($got !== '198.51.100.1,198.51.100.2,203.0.113.9') {
        $lost[] = "$e: $got";
    }
}
eq($lost, [], 'the previous address stays for each of 6 accounts');
try {
    $panelPdo->prepare('CALL sp_register_login(?, ?)')->execute(['par0@example.test', 'not an address']);
    ok(false, 'a bad address has to be an error');
} catch (PDOException $e) {
    eq((int) $db->value("SELECT IS_FREE_LOCK(CONCAT('rc_login_', MD5('par0@example.test')))"), 1, 'an error inside the procedure releases its lock');
}

finish();
