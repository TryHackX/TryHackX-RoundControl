<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$db = ScratchDb::create();
$db->grants();
$adminId = $db->administrator('boss@example.test', 'Admin-Pass-12345!');
$oldHash = (string) $db->value('SELECT pwd_hash FROM panel_admins WHERE id = ?', [$adminId]);
$db->mailbox('test.user@example.test');
$ip = inet_pton('203.0.113.60');
for ($i = 0; $i < 5; $i++) {
    $db->exec("INSERT INTO admin_login_attempts (ip, username, success, created_at) VALUES (?, 'boss@example.test', 0, NOW())", [$ip]);
}
$db->exec("INSERT INTO registration_events (ip, email, created_at) VALUES (?, 'test.user@example.test', NOW())", [$ip]);
$db->set(['default_language' => 'pl', 'recaptcha_secret' => 'SEKRET-NOWY']);
bootApp($db->env());
asAdmin($db, 'boss@example.test');
$pdo = App\Support\Database::pdo();

group('hasło administratora: polityka, odcisk w sesji');
$change = static fn(string $now, string $new): App\Panel\ActionResult
    => panel(['change_password' => '1', 'current_password' => $now, 'new_password' => $new, 'confirm_password' => $new]);
$o = $change('Admin-Pass-12345!', 'Krotkie1!');
ok(says($o->error, 'pwd.admin_policy') && str_contains($o->error, '12'), 'hasło admina: krótsze niż 12 znaków odrzucone');
$o = $change('zle', 'Nowe-Haslo-Admina-77!');
ok($o->error !== '' && $db->value('SELECT pwd_hash FROM panel_admins WHERE id = ?', [$adminId]) === $oldHash, 'hasło admina: złe obecne hasło');
$o = $change('Admin-Pass-12345!', 'Nowe-Haslo-Admina-77!');
$newHash = (string) $db->value('SELECT pwd_hash FROM panel_admins WHERE id = ?', [$adminId]);
ok($o->error === '' && App\Security\Password::verifyAdmin('Nowe-Haslo-Admina-77!', $newHash), 'hasło admina zmienione');
eq($_SESSION['admin_fp'], hash('sha256', $newHash), 'odcisk w bieżącej sesji odświeżony (inne sesje stają się nieważne)');
$db->exec('UPDATE panel_admins SET pwd_hash = ? WHERE id = ?', [$oldHash, $adminId]);
asAdmin($db, 'boss@example.test');

group('strona panelu');
$_SESSION['flash_success'] = 'Konto <b>x</b>';
$html = (new App\Panel\PanelController())->page()->html();
ok($html !== '' && str_contains($html, '<form method="post" action="logout.php"'), 'strona: wylogowanie jest formularzem POST');
ok(str_contains($html, 'name="reserved_local_parts"') && str_contains($html, 'name="deleted_name_hold_days"') && str_contains($html, 'name="nu_allow_reserved"'), 'strona: pola zarezerwowanych nazw / blokady / zgody admina');
ok(!str_contains($html, 'SEKRET-NOWY') && str_contains($html, 'type="password" name="recaptcha_secret_key" value=""'), 'strona: sekret reCAPTCHA nie jest wypisywany');
ok(str_contains($html, 'Konto &lt;b&gt;x&lt;/b&gt;') && !str_contains($html, '&amp;lt;'), 'komunikat flash escapowany dokładnie raz');

group('listy panelu na uprawnieniach konta bazy');
$logs = new App\Panel\LogRepository($pdo);
panel(['update_security' => '1', 'admin_lock_threshold' => '3', 'admin_lock_minutes' => '30']);
panel(['ban_user_ip' => '1', 'ban_ip' => '203.0.113.200', 'ban_duration' => '60', 'ban_reason' => 'Spam']);
$read = static fn(string $list): bool => $logs->count($list) > 0 && count($logs->rows($list, '', [], 5, 0)) > 0;
eq([$read('audit'), $read('reg'), $read('admin'), $read('history')], [true, true, true, true], 'dziennik audytu (wpisy z operacji powyżej), rejestracje, logowania admina i blokady: zapis i odczyt działają');
$users = new App\Panel\UserAdminRepository($pdo);
ok($users->count('') > 0 && count($users->rows('', [], 5, 0)) > 0, 'lista kont (z joinami do rejestracji / logowań) działa na grantach');
eq($users->ipFlags((int) $db->value("SELECT id FROM virtual_users WHERE email = 'test.user@example.test'"))['reg_ip'] ?? null, '203.0.113.60', 'adresy konta (okno blokady) działają na grantach');
$stats = App\Panel\Stats::collect($pdo);
eq([$stats['users'], $stats['failed_panel']], [1, 5], 'statystyki działają na grantach');

group('AdminGuard: ważność sesji');
$guard = new ReflectionMethod(App\Admin\AdminGuard::class, 'stillValid');
$sess  = ['admin_id' => $adminId, 'admin_fp' => hash('sha256', $oldHash), 'admin_login_at' => time() - 60, 'admin_last_seen' => time() - 10];
$valid = static function (array $session) use ($guard): bool {
    $_SESSION = $session;
    return $guard->invoke(null);
};
ok($valid($sess) === true, 'świeża sesja ważna');
ok($valid(array_merge($sess, ['admin_fp' => hash('sha256', 'inne-haslo')])) === false, 'zmiana hasła (inny odcisk) unieważnia sesję');
ok($valid(array_merge($sess, ['admin_id' => 999999])) === false, 'konto admina nie istnieje -> sesja nieważna');
ok($valid(array_merge($sess, ['admin_login_at' => time() - 13 * 3600])) === false, 'sesja starsza niż 12 h -> nieważna (bezwzględny limit)');
ok($valid(array_merge($sess, ['admin_last_seen' => time() - 3700])) === false, 'bezczynność > 1 h -> nieważna');
ok($valid(array_diff_key($sess, ['admin_login_at' => 1])) === false, 'sesja bez czasu logowania -> nieważna');

finish();
