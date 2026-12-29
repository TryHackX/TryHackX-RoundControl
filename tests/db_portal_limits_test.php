<?php
declare(strict_types=1);

/** Limits and failures of the portal: long locks, busy sign-in, a registration that fails half way, questions to the CAPTCHA provider. */

require __DIR__ . '/lib.php';

use App\Security\Password;
use App\Security\RateLimiter;
use App\Settings\Settings;
use App\Support\Database;

const ADMIN_PASSWORD = 'Admin-Pass-12345!';
const TRUSTED        = '198.51.100.99';

$db = ScratchDb::create();
$db->grants();
$db->mailbox('jan@example.test', 'DevTest123!');
$db->administrator('boss@example.test', ADMIN_PASSWORD);
$db->set(['default_language' => 'pl', 'registration_mode' => 'open', 'registration_domains' => 'example.test', 'register_min_interval_seconds' => '0']);
bootApp($db->env(['SCAN_TRUSTED_IPS' => TRUSTED]));
$sys = new FakeSystem(tmpDir('system'));
$sys->install();
$limiter = new RateLimiter(Database::pdo());
$bin     = static fn(string $ip): string => (string) inet_pton($ip);

group('adres ze spacją i z polską literą');
foreach (['józek@example.test', 'łukasz@example.test', 'jan kowalski@example.test'] as $a) {
    $r = portal('check_identity', ['email' => $a], '203.0.113.1');
    ok(empty($r['ok']) && says($r['msg'], 'portal.err.email_format'), "$a: " . ($r['msg'] ?? ''));
}
$r = portal('check_identity', ['email' => '  Jan@Example.test '], '203.0.113.1');
ok(!empty($r['ok']) && $r['email'] === 'jan@example.test', 'spacje na brzegach i duze litery');

group('rejestracja z zablokowanego adresu');
(new App\Panel\BanRepository(Database::pdo()))->ban($bin('203.0.113.2'), 60, 'test');
$r = portal('register', ['local' => 'ktos', 'domain' => 'example.test', 'password' => 'Silne-Haslo-99!', 'password2' => 'Silne-Haslo-99!'], '203.0.113.2');
ok(empty($r['ok']) && says($r['msg'], 'rate.ip_blocked'), 'odmowa');
eq($db->column("SELECT CONCAT(email, '/', status, '/', reason) FROM registration_events"), ['ktos@example.test/blocked/blocked'], 'jeden wpis blocked');

group('blokada na tydzień: przetrwa sprzątanie, komunikat z liczbą minut');
$db->set(['admin_lock_minutes' => '10080', 'admin_lock_threshold' => '5']);
for ($i = 0; $i < 5; $i++) {
    $db->exec("INSERT INTO throttle_events (kind, email, ip, created_at) VALUES ('webmail', 'jan@example.test', ?, NOW() - INTERVAL 25 HOUR)", [$bin('203.0.113.3')]);
}
$db->exec("INSERT INTO throttle_events (kind, email, ip, created_at) VALUES ('probe', '', ?, NOW() - INTERVAL 25 HOUR), ('captcha', '', ?, NOW() - INTERVAL 25 HOUR)", [$bin('203.0.113.3'), $bin('203.0.113.3')]);
$limiter->prune();
$t = $limiter->loginBlocked('jan@example.test', $bin('203.0.113.3'));
ok($t !== null && preg_match('/(\d+) min\./', $t, $m) === 1 && abs((int) $m[1] - (10080 - 1500)) <= 2, "po sprzataniu dalej zablokowany: $t");
eq($db->count("SELECT COUNT(*) FROM throttle_events WHERE kind IN ('probe','captcha') AND created_at < NOW() - INTERVAL 1 DAY"), 0, 'probe i captcha po dobie znikaja');
$db->set(['admin_lock_minutes' => '15']);
$limiter->prune();
eq($db->count('SELECT COUNT(*) FROM throttle_events WHERE created_at < NOW() - INTERVAL 1 DAY'), 0, 'przy 15 minutach stare wiersze znikaja po dobie');

group('krok adresu: najwyżej 30 pytań do dostawcy CAPTCHA na minutę');
$db->set(['captcha_provider' => 'recaptcha_v3', 'recaptcha_v3_site_key' => 'S', 'recaptcha_v3_secret' => 'T', 'recaptcha_enabled' => '1']);
$sys->state('captcha_answer', ['success' => true, 'score' => 0.1, 'action' => 'login']);
$sys->calls('captcha');
$last = [];
for ($i = 0; $i < 40; $i++) {
    $last[] = portal('check_identity', ['email' => 'jan@example.test', 'captcha_token' => "t$i"], '203.0.113.4')['msg'] ?? '';
}
eq(count($sys->calls('captcha')), 30, 'pytan do dostawcy');
ok(says($last[0], 'portal.err.captcha_v3') && says($last[39], 'portal.reg.too_fast'), 'the text of v3, then the limit: ' . $last[0] . ' | ' . $last[39]);
$db->set(['recaptcha_enabled' => '0']);

group('cztery miejsca na logowanie naraz');
$hold = [];
foreach (range(1, 4) as $i) {
    $p = $db->connect('mailpanel');
    $s = $p->query("SELECT GET_LOCK(CONCAT('mp_', LEFT(MD5(DATABASE()), 8), '_', 'login_$i'), 0)");
    $hold[] = [$p, (int) $s->fetchColumn()];
}
eq(array_column($hold, 1), [1, 1, 1, 1], 'cztery miejsca zajete');
portal('check_identity', ['email' => 'jan@example.test'], '203.0.113.5');
$r = portal('perform_login', ['password' => 'DevTest123!'], '203.0.113.5');
ok(empty($r['ok']) && says($r['msg'], 'portal.err.busy') && empty($r['reset']), 'piaty: ' . ($r['msg'] ?? ''));
eq($db->count("SELECT COUNT(*) FROM throttle_events WHERE kind = 'webmail'"), 0, 'bez zapisu proby');
portal('check_identity', ['email' => 'jan@example.test'], TRUSTED);
$r = portal('perform_login', ['password' => 'DevTest123!'], TRUSTED);
ok(!empty($r['ok']), 'zaufany adres wchodzi mimo zajetych miejsc');
$_SESSION = ['csrf' => 'TESTTOKEN'];
$hold = [];

group('rejestracja: drugi zapis się nie udaje, konta nie ma');
$acc = $db->user('mailpanel');
$db->admin->exec("REVOKE INSERT ON `$db->name`.registration_events FROM '$acc'@'$db->host'");
$log = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
$r = portal('register', ['local' => 'nowy', 'domain' => 'example.test', 'password' => 'Silne-Haslo-99!', 'password2' => 'Silne-Haslo-99!'], '203.0.113.6');
ini_set('error_log', (string) $log);
ok(empty($r['ok']) && $db->count("SELECT COUNT(*) FROM virtual_users WHERE email = 'nowy@example.test'") === 0, 'blad i brak konta: ' . ($r['msg'] ?? ''));
$db->admin->exec("GRANT INSERT ON `$db->name`.registration_events TO '$acc'@'$db->host'");
$r = portal('register', ['local' => 'nowy', 'domain' => 'example.test', 'password' => 'Silne-Haslo-99!', 'password2' => 'Silne-Haslo-99!'], '203.0.113.6');
ok(!empty($r['ok']), 'zaraz potem zwykla rejestracja dziala');

group('pomyłki w rejestracji nie pytają dostawcy CAPTCHA');
$db->set(['captcha_provider' => 'turnstile', 'turnstile_site_key' => 'S', 'turnstile_secret' => 'T', 'recaptcha_enabled' => '1']);
$sys->state('captcha_answer', ['success' => true]);
$sys->calls('captcha');
$reg = static fn(array $more): array => portal('register', $more + ['local' => 'wzor', 'domain' => 'example.test', 'password' => 'Silne-Haslo-99!', 'password2' => 'Silne-Haslo-99!', 'cf-turnstile-response' => 'tok'], '203.0.113.7');
foreach (['rozne hasla' => ['password2' => 'x'], 'zla nazwa' => ['local' => 'a b'], 'slabe haslo' => ['password' => 'abc', 'password2' => 'abc'], 'zastrzezona' => ['local' => 'kontakt'], 'zla domena' => ['domain' => 'inna.test']] as $what => $more) {
    $r = $reg($more);
    ok(empty($r['ok']) && $sys->calls('captcha') === [], "$what: " . ($r['msg'] ?? ''));
}
$db->set(['recaptcha_enabled' => '0']);

group('polska wielka litera w haśle');
$db->set(['pwd_min_length' => '10', 'pwd_require_upper' => '1', 'pwd_require_digit' => '1', 'pwd_require_special' => '1']);
eq([Password::meetsPolicy('Łódka-2026-morze'), Password::meetsPolicy('łódka-2026-morze')], [true, false], 'Łódka tak, łódka nie');

group('dziennik zmian nie działa: czynność się udaje, brak wpisu widać w dzienniku PHP');
asAdmin($db, 'boss@example.test');
$db->admin->exec("REVOKE INSERT ON `$db->name`.admin_audit_logs FROM '$acc'@'$db->host'");
$file = tmpDir() . '/php.log';
$log  = ini_set('error_log', $file);
$o = panel(['update_security' => '1', 'admin_lock_threshold' => '4', 'admin_lock_minutes' => '15']);
ini_set('error_log', (string) $log);
$text = (string) @file_get_contents($file);
ok($o->error === '' && $db->setting('admin_lock_threshold') === '4' && str_contains($text, 'the audit entry SECURITY_UPDATE was not written'), 'zapis dziala, wpis: ' . trim(substr($text, 0, 200)));
$db->admin->exec("GRANT INSERT ON `$db->name`.admin_audit_logs TO '$acc'@'$db->host'");

group('tekst po blokadzie adresu IPv6');
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
$o = panel(['ban_user_ip' => '1', 'ban_ip' => '2001:db8:1:2::5', 'ban_duration' => '60', 'ban_reason' => 'Spam']);
ok(says($o->success, 'msg.bans.v6_note'), $o->success);
$o = panel(['ban_user_ip' => '1', 'ban_ip' => '203.0.113.200', 'ban_duration' => '60', 'ban_reason' => 'Spam']);
ok(!says($o->success, 'msg.bans.v6_note'), $o->success);

finish();
