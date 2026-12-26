<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Security\RateLimiter;
use App\Support\Database;

const ADMIN   = 'boss@example.test';
const TRUSTED = '198.51.100.99';

$db = ScratchDb::create();
$db->grants();
$db->mailbox('jan@example.test', 'DevTest123!');
$db->administrator(ADMIN, 'Admin-Pass-12345!');
$db->set(['default_language' => 'pl', 'admin_lock_threshold' => '5', 'admin_lock_minutes' => '15']);
bootApp($db->env(['SCAN_TRUSTED_IPS' => TRUSTED]));
$sys = new FakeSystem(tmpDir('system'));
$sys->install();
$count    = $db->count(...);
$panelPdo = $db->connect('mailpanel');

/** Address and password on the portal, from one client. */
function signIn(string $email, string $password, string $ip): array
{
    portal('check_identity', ['email' => $email], $ip);
    return portal('perform_login', ['password' => $password], $ip);
}
/** The throttle events of failed sign-ins of one address. */
$fails = static fn(string $email): int => $db->count("SELECT COUNT(*) FROM throttle_events WHERE kind IN ('admin', 'webmail') AND email = ?", [$email]);

group('portal: ten sam wynik dla admina, użytkownika i nieistniejącego adresu');
$r1 = portal('check_identity', ['email' => ADMIN]);
$r2 = portal('check_identity', ['email' => 'jan@example.test']);
$r3 = portal('check_identity', ['email' => 'nikt-takiego@example.test']);
ok(!empty($r1['ok']) && !empty($r2['ok']) && !empty($r3['ok']), 'check_identity ok dla admina / użytkownika / nieznanego');
$norm = static fn(array $r, string $e): string => (string) preg_replace('~(<div class="avatar"[^>]*>)[^<]*~', '$1A', str_replace($e, 'X', (string) $r['html']));
eq($norm($r1, ADMIN), $norm($r3, 'nikt-takiego@example.test'), 'admin i nieznany: identyczny HTML');
eq($norm($r2, 'jan@example.test'), $norm($r3, 'nikt-takiego@example.test'), 'użytkownik i nieznany: identyczny HTML');
eq([$r1['focus_id'], $r2['focus_id'], $r3['focus_id']], ['inpPassword', 'inpPassword', 'inpPassword'], 'focus_id takie samo');
$r = portal('check_identity', ['email' => 'Boss@Example.TEST']);
ok(!empty($r['ok']) && str_contains($r['html'], ADMIN), 'adres normalizowany do małych liter');
ok(empty(portal('check_identity', ['email' => 'to nie jest adres'])['ok']), 'zły format odrzucony');
ok(empty(portal('check_identity', ['email' => 'x@y'])['ok']), 'adres bez TLD odrzucony');
$r = portal('check_identity', ['email' => 'jan']);
ok(!empty($r['ok']) && ($r['email'] ?? '') === 'jan@example.test', 'one mail domain on the server: the name alone is enough');

group('logowanie: limity (para konto+klient, klient), brak sleep');
$t0 = microtime(true);
for ($i = 1; $i <= 5; $i++) {
    $r = signIn(ADMIN, 'zle-haslo-' . $i, '203.0.113.60');
    ok(empty($r['ok']) && !empty($r['reset']) && says($r['msg'], 'portal.err.bad_credentials'), "zła próba admina #$i: komunikat ogólny + reset");
}
ok(microtime(true) - $t0 < 15, 'pięć złych prób bez sleep() (czas ' . round(microtime(true) - $t0, 2) . ' s)');
eq($count('SELECT COUNT(*) FROM admin_login_attempts WHERE username = ? AND success = 0', [ADMIN]), 5, 'nieudane próby admina zapisane w admin_login_attempts');
eq($count("SELECT COUNT(*) FROM throttle_events WHERE kind = 'admin' AND email = ?", [ADMIN]), 5, 'nieudane próby w throttle_events');
$r = portal('check_identity', ['email' => ADMIN], '203.0.113.60');
ok(empty($r['ok']) && says($r['msg'], 'rate.too_many_logins'), 'szósta próba z tego samego IP: szybka odmowa już w kroku identyfikacji');
$r = portal('check_identity', ['email' => ADMIN], '203.0.113.61');
ok(!empty($r['ok']), 'inny adres IP NIE jest blokowany dla tego samego konta (admin nie do zablokowania z zewnątrz)');
$r = signIn(ADMIN, 'Admin-Pass-12345!', '203.0.113.61');
ok(!empty($r['ok']) && $r['redirect'] === 'panel/index.php', 'poprawne hasło admina z innego IP: wejście');
ok(!empty($_SESSION['admin_id']) && !empty($_SESSION['admin_login_at']) && !empty($_SESSION['admin_fp']), 'sesja admina: id, czas logowania, odcisk hasła');
ok(!isset($_SESSION['csrf']), 'token CSRF sprzed logowania unieważniony (panel wyda nowy)');
eq([$count('SELECT COUNT(*) FROM admin_login_attempts WHERE username = ? AND success = 0', [ADMIN]), $fails(ADMIN)], [5, 5], 'udane logowanie nie skasowało wierszy porażek i samo się do nich nie liczy');
$_SESSION = ['csrf' => 'TESTTOKEN'];

for ($i = 0; $i < 3; $i++) {
    signIn('jan@example.test', 'zle', '203.0.113.70');
}
eq($fails('jan@example.test'), 3, 'webmail: porażki zapisane w throttle_events');
for ($i = 0; $i < 4; $i++) {
    $panelPdo->prepare('CALL sp_register_login(?, ?)')->execute(['jan@example.test', '198.18.0.' . (10 + $i)]);
}
eq($fails('jan@example.test'), 3, 'udane logowania (sp_register_login) nie ruszają licznika porażek');
eq(signIn('jan@example.test', 'DevTest123!', '203.0.113.70')['redirect'] ?? '', './?_task=mail', 'poprawne hasło webmail');
eq($fails('jan@example.test'), 3, '... a successful sign-in does not count as a failure');

$limiter = new RateLimiter(Database::pdo());
$fail    = static function (string $kind, string $email, string $ip, int $times = 1) use ($limiter): void {
    for ($i = 0; $i < $times; $i++) {
        $limiter->begin($kind, str_replace('#', (string) $i, $email), (string) inet_pton($ip));
    }
};
$blocked = static fn(string $email, string $ip): bool => $limiter->loginBlocked($email, (string) inet_pton($ip)) !== null;
$fail('webmail', 'victim#@example.test', '203.0.113.80', 20);
ok($blocked('another@example.test', '203.0.113.80'), 'klient po 20 porażkach na różne konta: zablokowany dla wszystkich kont');
ok(!$blocked('another@example.test', '203.0.113.81'), 'sąsiedni adres IPv4 nie jest dotknięty');
for ($i = 0; $i < 5; $i++) {
    $fail('admin', ADMIN, '2001:db8:aaaa:1::' . dechex(0x10 + $i));
}
ok($blocked(ADMIN, '2001:db8:aaaa:1:ffff::9'), 'IPv6: porażki z jednego /64 liczą się razem');
ok(!$blocked(ADMIN, '2001:db8:aaaa:2::9'), 'IPv6: inny /64 nie jest dotknięty');
for ($i = 0; $i < 100; $i++) {
    $fail('webmail', "siec$i@example.test", '2001:db8:dddd:' . dechex($i) . '::1');
}
ok($blocked('another@example.test', '2001:db8:dddd:ffff::1') && !$blocked('another@example.test', '2001:db8:ddde:ffff::1'), 'IPv6: 100 failures from one /48, each from another /64: the whole /48 waits, another one does not');
$fail('admin', ADMIN, TRUSTED, 30);
ok(!$blocked(ADMIN, TRUSTED), 'adres z SCAN_TRUSTED_IPS nie podlega limitom');
$db->set(['trusted_ips' => '203.0.113.60']);
ok(!$blocked(ADMIN, '203.0.113.60'), '... an address trusted in the panel neither');
$db->set(['trusted_ips' => '']);
$answers = [];
for ($i = 0; $i < 7; $i++) {
    portal('check_identity', ['email' => 'limits@example.test'], '203.0.113.62');
    $answers[] = portal('perform_login', ['password' => 'zle'], '203.0.113.62')['msg'] ?? '';
}
eq([count(array_filter($answers, static fn(string $m): bool => says($m, 'portal.err.bad_credentials'))), $fails('limits@example.test')], [5, 5], 'exactly five passwords are checked, refused attempts do not extend the ban');
$ready = $answers = [];
for ($i = 0; $i < 8; $i++) {
    $_SESSION = ['csrf' => 'TESTTOKEN'];
    portal('check_identity', ['email' => 'jan@example.test'], '203.0.113.67');
    $ready[] = $_SESSION;
}
foreach ($ready as $i => $_SESSION) {
    $answers[] = portal('perform_login', ['password' => $i < 7 ? 'zle' : 'DevTest123!'], '203.0.113.67')['msg'] ?? '';
}
eq(array_map(static fn(string $m): string => says($m, 'portal.err.bad_credentials') ? 'checked' : (says($m, 'rate.too_many_logins') ? 'refused' : "? $m"), $answers),
    array_merge(array_fill(0, 5, 'checked'), array_fill(0, 3, 'refused')), 'eight windows prepared before the first password: five are checked, the right one in the eighth is refused too');
$_SESSION = ['csrf' => 'TESTTOKEN'];

group('logowanie: czego strona nie zdradza, a serwer zapisuje');
$n     = 0;
$timed = static function (string $password) use (&$n): float {
    $t = microtime(true);
    $r = signIn('jan@example.test', $password, '198.51.100.' . ++$n);
    return empty($r['ok']) && says($r['msg'], 'portal.err.bad_credentials') ? microtime(true) - $t : INF;
};
$timed('zle');
[$short, $huge] = [$timed('zle'), $timed(str_repeat('x', 30000))];
ok($huge < 5 * $short + 0.05, sprintf('a password of 30 KB: the ordinary refusal, without hashing it (%.0f ms, a short one %.0f ms)', 1000 * $huge, 1000 * $short));
$took = static function (callable $f): float {
    $best = INF;
    for ($i = 0; $i < 3; $i++) {
        $t = microtime(true);
        $f();
        $best = min($best, microtime(true) - $t);
    }
    return $best;
};
$auth  = new App\Auth\AdminAuthenticator(new App\Admin\AdminRepository(Database::pdo()));
$known = App\Security\Password::adminHash('x');
$ratio = $took(static fn() => $auth->verify('nikt-takiego@example.test', 'x')) / $took(static fn() => App\Security\Password::verifyAdmin('x', $known));
ok($ratio > 0.5 && $ratio < 2, sprintf('an unknown name takes as long as an administrator, so the time says nothing (ratio %.2f)', $ratio));
portal('check_identity', ['email' => 'jan@example.test'], '203.0.113.65');
$r = portal('perform_login', ['password' => 'DevTest123!', 'username' => 'anna@example.test'], '203.0.113.65');
ok(empty($r['ok']) && !empty($r['reset']), 'the page showed another address than the server remembers: start again');

group('logowanie: zaufany adres i CAPTCHA, ban lokalny');
$db->set(['captcha_provider' => 'recaptcha', 'recaptcha_site_key' => 'SITE-KEY', 'recaptcha_secret' => 'SECRET-KEY', 'recaptcha_enabled' => '1']);
$r = portal('check_identity', ['email' => ADMIN], TRUSTED);
ok(!empty($r['ok']) && ($r['focus_id'] ?? '') === 'inpPassword', 'CAPTCHA włączona: zaufany adres przechodzi do hasła bez tokenu');
$r = portal('check_identity', ['email' => ADMIN], '203.0.113.61');
ok(empty($r['ok']) && says($r['msg'] ?? '', 'portal.err.captcha'), 'CAPTCHA włączona: inny adres bez tokenu odrzucony (fail-closed)');
$db->set(['recaptcha_enabled' => '0']);
$bans = new App\Panel\BanRepository(Database::pdo());
$bans->ban((string) inet_pton('203.0.113.90'), 30, 'test');
$r = portal('check_identity', ['email' => 'jan@example.test'], '203.0.113.90');
ok(empty($r['ok']) && says($r['msg'], 'rate.ip_blocked'), 'ban lokalny blokuje portal (identyfikacja)');
$r = portal('check_availability', ['local' => 'cokolwiek', 'domain' => 'example.test'], '203.0.113.90');
ok(empty($r['ok']) && says($r['msg'], 'rate.ip_blocked'), 'ban lokalny blokuje też sprawdzanie dostępności');
$bans->ban((string) inet_pton('2001:db8:cccc:1::5'), 30, 'test');
$r = portal('check_identity', ['email' => 'jan@example.test'], '2001:db8:cccc:1:9::1');
ok(empty($r['ok']) && says($r['msg'], 'rate.ip_blocked'), 'an IPv6 ban covers the whole /64 of that client');
ok($bans->remove((string) inet_pton('203.0.113.90')) && !empty(portal('check_identity', ['email' => 'jan@example.test'], '203.0.113.90')['ok']), 'zdjęcie bana lokalnego: portal znowu działa');

group('mail o wejściu do panelu z nowego miejsca');
$db->exec('DELETE FROM throttle_events');
$db->exec('DELETE FROM admin_login_attempts');
$db->set(['notify_panel_login' => '1', 'notify_email' => '']);
$enter = static function (string $ip) use ($sys): array {
    $_SESSION = ['csrf' => 'TESTTOKEN'];
    $r = signIn(ADMIN, 'Admin-Pass-12345!', $ip);
    App\Support\Mailer::flush();
    return [!empty($r['ok']), $sys->calls('mail')];
};
App\Support\Mailer::flush();
$sys->calls('mail');
[$in, $mail] = $enter('203.0.113.130');
ok($in && count($mail) === 1 && $mail[0][0] === ADMIN && says($mail[0][1], 'mail.panel_login.subject') && str_contains($mail[0][2], '203.0.113.130'), 'the first sign-in from a network: one mail with the address');
eq([$enter('203.0.113.130'), $enter('203.0.113.131')], [[true, []], [true, []]], 'again from there, and from a neighbour in the same network: silence');
eq(count($enter('198.51.100.7')[1]), 1, 'another network: a mail again');
$db->set(['notify_panel_login' => '0']);
eq($enter('192.0.2.77'), [true, []], 'switched off in the panel: silence');

finish();
