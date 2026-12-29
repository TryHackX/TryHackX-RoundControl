<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Admin\LogRetention;

$db = ScratchDb::create();
$db->grants();
$db->mailbox('jan@example.test');
$db->mailbox('quiet@example.test');
$db->set(['default_language' => 'pl', 'log_retention_days' => '365', 'deleted_name_hold_days' => '365', 'log_retention_last_run' => '0']);
bootApp($db->env(['APP_ENV' => 'prod']));
$sys = new FakeSystem(tmpDir('system'));
$sys->install();
$pdo      = App\Support\Database::pdo();
$count    = $db->count(...);
$panelPdo = $db->connect('mailpanel');

$ago   = static fn(int $d): string => date('Y-m-d H:i:s', time() - $d * 86400);
$ip    = inet_pton('203.0.113.9');
$audit = static fn(string $action, int $days) => $db->exec("INSERT INTO admin_audit_logs (admin_email, ip, action_type, details, created_at) VALUES ('boss@example.test', ?, ?, '', ?)", [$ip, $action, $ago($days)]);
$login = static fn(string $email, int $days) => $db->exec('INSERT INTO user_login_events (email, ip, created_at) VALUES (?, ?, ?)', [$email, $ip, $ago($days)]);
$gone  = static fn(string $email, int $days) => $db->exec('INSERT INTO deleted_accounts (email, deleted_at) VALUES (?, ?)', [$email, $ago($days)]);
$audit('OLD', 400);
$audit('RECENT', 10);
foreach ([400, 10] as $d) {
    $db->exec("INSERT INTO admin_login_attempts (username, success, details, ip, created_at) VALUES ('boss@example.test', 0, '', ?, ?)", [$ip, $ago($d)]);
}
foreach ([['jan@example.test', 'success', 400], ['gone@example.test', 'success', 400], ['x@example.test', 'failed', 400], ['y@example.test', 'failed', 10]] as [$email, $status, $d]) {
    $db->exec("INSERT INTO registration_events (ip, email, status, reason, created_at) VALUES (?, ?, ?, '', ?)", [$ip, $email, $status, $ago($d)]);
}
foreach ([['jan@example.test', 500], ['jan@example.test', 400], ['jan@example.test', 5], ['quiet@example.test', 400], ['ghost2@example.test', 400]] as [$email, $d]) {
    $login($email, $d);
}
foreach ([400, 0] as $d) {
    $db->exec('INSERT INTO send_counters (email, day, cnt) VALUES (?, ?, 1)', ['jan@example.test', substr($ago($d), 0, 10)]);
}
$gone('del1@example.test', 400);
$gone('del2@example.test', 200);

foreach ([['stara', 400, 399], ['trwa', 400, null], ['swieza', 5, 4]] as [$jail, $from, $to]) {
    $db->exec("INSERT INTO ban_history (ip, jail, source, banned_at, ended_at) VALUES (?, ?, 'panel', ?, ?)", [$ip, $jail, $ago($from), $to === null ? null : $ago($to)]);
}
foreach (['stare@example.test' => 31, 'nowe@example.test' => 29] as $email => $d) {
    $db->exec("INSERT INTO pending_accounts (email, password, ip, lang, created_at) VALUES (?, 'x', ?, 'pl', ?)", [$email, $ip, $ago($d)]);
}

group('przechowywanie logów: sp_prune_logs przez konto panelu, reguły per tabela');
eq(LogRetention::days(), 365, 'okno z ustawień: 365 dni');
$_SESSION['admin_username'] = 'boss@example.test';
$n = LogRetention::run($pdo, false);
eq($n, ['audit' => 1, 'admin_logins' => 1, 'registrations' => 2, 'user_logins' => 3, 'send_counters' => 1, 'deleted_accounts' => 1, 'ban_history' => 1, 'pending_accounts' => 0],
    '365 dni: usunięte dokładnie stare wpisy (audyt 1, logowania admina 1, rejestracje 2, logowania kont 3, liczniki 1, nagrobki 1, blokady 1)');
eq([$db->column('SELECT jail FROM ban_history ORDER BY id'), $db->column('SELECT email FROM pending_accounts')], [['trwa', 'swieza'], ['nowe@example.test']],
    'a ban that still lasts stays however old; requests wait 30 days');
eq($count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'RECENT'"), 1, 'świeży wpis audytu zostaje');
eq($count("SELECT COUNT(*) FROM registration_events WHERE email = 'jan@example.test' AND status = 'success'"), 1, 'udana rejestracja istniejącego konta zostaje (mimo wieku)');
eq($count("SELECT COUNT(*) FROM user_login_events WHERE email = 'jan@example.test'"), 1, 'jan: zostaje tylko ostatnie (świeże) logowanie');
eq($count("SELECT COUNT(*) FROM user_login_events WHERE email = 'quiet@example.test'"), 1, 'konto logujące się dawno: ostatnie logowanie zostaje (kolumna "ostatnie logowanie")');
eq($count('SELECT COUNT(*) FROM send_counters WHERE day = ?', [substr($ago(0), 0, 10)]), 1, 'licznik dzisiejszy zostaje');
eq($count("SELECT COUNT(*) FROM deleted_accounts WHERE email = 'del2@example.test'"), 1, 'blokada nazwy młodsza niż okno zostaje');
eq($count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'LOG_RETENTION' AND admin_email = 'system'"), 1, 'jeden zbiorczy wpis audytu na przebieg (automatyczny: "system")');
$n = LogRetention::run($pdo, false);
ok(array_sum($n) === 0 && $count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'LOG_RETENTION'") === 1, 'przebieg bez niczego do usunięcia: zero i bez nowego wpisu audytu');
$gone('del3@example.test', 400);
$db->set(['deleted_name_hold_days' => '3650']);
LogRetention::run($pdo, false);
eq($count("SELECT COUNT(*) FROM deleted_accounts WHERE email = 'del3@example.test'"), 1, 'blokada nazw 3650 dni: wpis z 400 dni temu zostaje (ochrona przed ponowną rejestracją)');
$db->set(['deleted_name_hold_days' => '365']);

group('przechowywanie logów: bez limitu, dolna granica 90 dni');
$audit('OLD2', 800);
$db->set(['log_retention_days' => '0']);
$n = LogRetention::run($pdo, false);
ok(array_sum($n) === 0 && $count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'OLD2'") === 1, '"bez limitu": nic nie jest usuwane (wpis sprzed 800 dni zostaje)');
$audit('D50', 50);
$audit('D100', 100);
$call = static function (int $days) use ($panelPdo): array {
    $st = $panelPdo->query('CALL sp_prune_logs(' . $days . ', 5)');
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    while ($st->nextRowset()) {
    }
    $st->closeCursor();
    return $row;
};
$call(10);
ok($count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'D50'") === 1 && $count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'D100'") === 0,
    'procedura z oknem 10 dni: działa jak 90 (wpis sprzed 50 dni zostaje, sprzed 100 usunięty)');
$row = $call(0);
ok($row !== [] && array_sum(array_map('intval', $row)) === 0 && $count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'D50'") === 1, 'procedura z 0 dni: nic');
$db->denied($panelPdo, 'DELETE FROM admin_audit_logs', 'mailpanel nadal bez DELETE na admin_audit_logs (tylko procedura)');
$db->denied($panelPdo, 'DELETE FROM deleted_accounts', 'mailpanel bez DELETE na deleted_accounts');

group('co sprząta każdy przebieg, także "bez limitu"');
$db->exec("DELETE FROM deleted_accounts");
foreach ([['miesiac', 31, 1], ['wczoraj', 1, 1], ['pusty', 31, 0], ['jan', 31, 1]] as [$name, $d, $webmail]) {
    $db->exec('INSERT INTO deleted_accounts (email, deleted_at, files_left, webmail_left) VALUES (?, ?, 0, ?)', ["$name@example.test", $ago($d), $webmail]);
}
foreach (['203.0.113.31' => 31, '203.0.113.32' => 29] as $a => $d) {
    $db->exec("INSERT INTO ip_blocks (ip, until_ts, reason) VALUES (?, ?, 'x')", [inet_pton((string) $a), $ago($d)]);
}
$sys->calls();
LogRetention::run($pdo, false);
eq(array_values(preg_replace('~^.*/bin/~', '', preg_grep('~bin/deluser\\.sh~', $sys->calls()))), ['deluser.sh miesiac@example.test'],
    'webmail data goes a month after the account, but never when somebody has that address again');
eq($db->column('SELECT email FROM deleted_accounts WHERE webmail_left = 1'), ['wczoraj@example.test'], '... the rest waits its 30 days');
eq($db->column('SELECT INET6_NTOA(ip) FROM ip_blocks'), ['203.0.113.32'], 'portal bans that ended a month ago are forgotten');
$sys->fail('/usr/bin/php', 1, 'DB error');
$sys->fail('php', 1, 'DB error');
$db->exec("UPDATE deleted_accounts SET deleted_at = ? WHERE email = 'wczoraj@example.test'", [$ago(40)]);
$log = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
LogRetention::run($pdo, false);
ini_set('error_log', (string) $log);
eq($db->column('SELECT email FROM deleted_accounts WHERE webmail_left = 1'), ['wczoraj@example.test'], 'Roundcube could not remove them: tried again next time');

group('przechowywanie logów: raz na dobę');
$db->set(['log_retention_days' => '365', 'log_retention_last_run' => '0']);
$now = time();
ok(LogRetention::due($now), 'po dobie (znacznik 0): sprzątanie należne');
ok(LogRetention::claim($pdo, $now), 'pierwsze żądanie zajmuje przebieg');
ok(!LogRetention::claim($pdo, $now), 'drugie (równoległe) żądanie tej samej doby: odpuszcza');
ok(!LogRetention::claim($pdo, $now + 3600), '... i godzinę później też');
ok(!LogRetention::due($now + 3600), 'due(): nie przed upływem doby');
ok(LogRetention::due($now + 86400), 'due(): znowu po dobie');
ok(LogRetention::claim($pdo, $now + 86400), 'po dobie przebieg można zająć ponownie');
LogRetention::run($pdo, true, $now + 86400);
ok($count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'LOG_RETENTION' AND admin_email = 'boss@example.test'") === 1, 'ręczny przebieg: wpis audytu z administratorem (także gdy nic nie usunął)');
App\Settings\Settings::flush();
eq((int) $db->setting('log_retention_last_run'), $now + 86400, 'ręczny przebieg przesuwa znacznik ostatniego sprzątania');

finish();
