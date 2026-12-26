<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Security\Totp;
use App\Support\Qr;

$key  = str_repeat('k', 40);
$sys  = new FakeSystem(tmpDir('system'));
$site = Demo::serve(['PANEL_SECRET_KEY' => $key], ROOT, $sys->prepend());
$db   = $site->db;
bootApp($db->env(['PANEL_SECRET_KEY' => $key]));

group('the code itself: RFC 6238 and the picture');
$rfc = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
$got = [];
foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
    $got[$code] = Totp::code($rfc, intdiv($time, 30));
}
eq(array_values($got), array_map('strval', array_keys($got)), 'the six test values of the standard');
$at = 1111111111;
$n  = intdiv($at, 30);
eq(array_map(static fn(int $d): ?int => Totp::verify($rfc, Totp::code($rfc, $n + $d), 0, $at), [-2, -1, 0, 1, 2]), [null, $n - 1, $n, $n + 1, null], 'half a minute early or late is accepted, a minute is not');
eq([Totp::verify($rfc, '050471', $n, $at), Totp::verify($rfc, '050471', $n - 1, $at)], [null, $n], 'a code that has been used does not work again');
eq(array_map(static fn(string $c): ?int => Totp::verify($rfc, $c, 0, $at), ['50471', '0504710', '05047a', '', "050471\n"]), [null, null, null, null, null], 'six digits, nothing else');
$secrets = array_map(static fn(): string => Totp::newSecret(), range(1, 50));
ok(count(array_unique($secrets)) === 50 && preg_grep('/^[A-Z2-7]{32}$/D', $secrets) === $secrets, 'a new secret: 160 random bits in Base32');
// Fingerprints of pictures that a separate decoder has read back, one for every size.
$seen = [];
foreach ([1, 20, 30, 50, 70, 90, 110, 130, 160, 200] as $len) {
    $seen[$len] = substr(md5(implode('', array_map('implode', Qr::matrix(substr(str_repeat('abcDEF012-:/?&=%', 20), 0, $len))))), 0, 8);
}
eq($seen, [1 => '4403c9f2', 20 => '6ec34828', 30 => 'c4f96278', 50 => '37fa035d', 70 => '1a340d11', 90 => '5fb6ec9e', 110 => 'd1f4e469', 130 => '18204210', 160 => 'b90c3882', 200 => '0c1509ed'],
    'QR code: every size the panel may need');

group('włączanie kodu w panelu');
$user  = 'boss@example.test';
$row   = static fn(): array => $db->row('SELECT totp_secret, totp_last_step, totp_backup FROM panel_admins WHERE email = ?', [$user]);
$panel = static function (Client $c) use ($user): Client {
    $c->page('/portal.php');
    $c->portal('check_identity', ['email' => $user]);
    $c->portal('perform_login', ['password' => Demo::ADMIN_PASSWORD]);
    $c->portal('choose_target', ['target' => 'admin']);
    $c->page('/panel/index.php');
    return $c;
};
$p   = $panel($site->client());
$do  = static fn(array $post): array => $p->panel($post)['json'] ?? [];
$pw  = ['admin_confirm_password' => Demo::ADMIN_PASSWORD];
$r   = $do(['totp_enable' => '1', 'code' => '123456'] + $pw);
ok(empty($r['ok']) && says($r['error'] ?? '', 'msg.totp.start_again'), 'a code without a picture before it');
$r      = $do(['totp_start' => '1']);
$secret = str_replace(' ', '', (string) ($r['data']['secret'] ?? ''));
ok(!empty($r['ok']) && preg_match('/^[A-Z2-7]{32}$/', $secret) === 1 && str_starts_with((string) ($r['data']['qr'] ?? ''), '<svg '), 'the picture and the same secret to type by hand');
ok($row()['totp_secret'] === null, '... nothing is on yet');
$step = intdiv(time(), 30);
$code = static fn(int $shift): string => Totp::code($secret, $step + $shift);
$r = $do(['totp_enable' => '1', 'code' => Totp::code($secret, $step - 9)] + $pw);
ok(empty($r['ok']) && says($r['error'] ?? '', 'msg.totp.wrong') && $row()['totp_secret'] === null, 'a wrong code: still off');
$r = $do(['totp_enable' => '1', 'code' => $code(-1)]);
ok(empty($r['ok']) && !empty($r['reauth']) && $row()['totp_secret'] === null, 'the right code without the administrator\'s password: still off');
$r = $do(['totp_enable' => '1', 'code' => substr($code(-1), 0, 3) . ' ' . substr($code(-1), 3)] + $pw);
$backup = $r['data']['backup'] ?? [];
ok(!empty($r['ok']) && count($backup) === Totp::BACKUP_CODES && count(array_unique($backup)) === Totp::BACKUP_CODES, 'code (also with a space) and password: on, with ' . Totp::BACKUP_CODES . ' backup codes');
$dump = json_encode($db->row('SELECT * FROM panel_admins WHERE email = ?', [$user])) . json_encode($db->admin->query('SELECT * FROM admin_audit_logs')->fetchAll(PDO::FETCH_ASSOC));
ok(!str_contains($dump, $secret) && !str_contains($dump, base64_encode($secret)) && array_filter($backup, static fn(string $b): bool => str_contains($dump, $b) || str_contains($dump, str_replace('-', '', $b))) === [],
    '... neither the secret nor the codes can be read in the database');
ok(!str_contains($p->page('/panel/index.php?tab=security')['body'], $secret), '... nor on the page afterwards');

group('logowanie z kodem');
/** The password step; the answer to it, or to the tile. */
$first = static function (Client $c) use ($user): array {
    $c->page('/portal.php');
    $c->portal('check_identity', ['email' => $user]);
    $r = $c->portal('perform_login', ['password' => Demo::ADMIN_PASSWORD]);
    return ($r['step'] ?? '') === 'choose' ? $c->portal('choose_target', ['target' => 'admin']) : $r;
};
$c = $site->client('203.0.113.10');
$r = $first($c);
ok(!empty($r['ok']) && ($r['step'] ?? '') === 'code' && ($r['redirect'] ?? '') === '' && ($r['focus_id'] ?? '') === 'inpCode', 'the right password and the tile: asks for the code');
eq($c->req('GET', '/panel/index.php')['code'], 302, '... there is no panel session yet');
eq($db->count("SELECT COUNT(*) FROM admin_login_attempts WHERE username = ? AND success = 1 AND ip = ?", [$user, inet_pton('203.0.113.10')]), 0, '... and the log has no successful sign-in');
$r = $c->portal('verify_code', ['code' => Totp::code($secret, $step - 9)]);
ok(empty($r['ok']) && says($r['msg'] ?? '', 'portal.err.bad_code') && $c->req('GET', '/panel/index.php')['code'] === 302, 'a wrong code: no entry');
eq($db->value('SELECT details FROM admin_login_attempts WHERE username = ? ORDER BY id DESC LIMIT 1', [$user]), 'bad_code', '... logged with its reason');
$r = $c->portal('verify_code', ['code' => $code(-1)]);
ok(empty($r['ok']), 'the code used to switch it on does not open the door');
$r = $c->portal('verify_code', ['code' => $code(0)]);
eq([$r['redirect'] ?? '', $c->req('GET', '/panel/index.php')['code']], ['panel/index.php', 200], 'the next code: in the panel');
$thief = $site->client('203.0.113.11');
$first($thief);
$r = $thief->portal('verify_code', ['code' => $code(0)]);
ok(empty($r['ok']) && $thief->req('GET', '/panel/index.php')['code'] === 302, 'the same code from somebody who saw it: refused');
$c = $site->client('203.0.113.12');
$c->page('/portal.php');
$r = $c->portal('verify_code', ['code' => $code(1)]);
ok(empty($r['ok']) && !empty($r['reset']), 'a code without the password before it: start again');
$c->portal('check_identity', ['email' => $user]);
$r = $c->portal('verify_code', ['code' => $code(1)]);
ok(empty($r['ok']) && !empty($r['reset']), '... after the address alone as well');
$c = $site->client('203.0.113.13');
$first($c);
$c->ip = '203.0.113.14';
$r = $c->portal('verify_code', ['code' => $code(1)]);
ok(empty($r['ok']) && !empty($r['reset']), 'the code from another address than the password: start again');

group('kody zapasowe');
$c = $site->client('203.0.113.15');
$first($c);
$r = $c->portal('verify_code', ['code' => strtolower($backup[0])]);
eq($r['redirect'] ?? '', 'panel/index.php', 'a backup code in small letters: in the panel');
ok(says($c->page('/panel/index.php')['body'], 'msg.totp.backup_used') && count(json_decode((string) $row()['totp_backup'], true)) === Totp::BACKUP_CODES - 1, '... the panel says how many are left');
$c = $site->client('203.0.113.16');
$first($c);
ok(empty($c->portal('verify_code', ['code' => $backup[0]])['ok']), '... each works once');
$p->page('/panel/index.php');
$r   = $do(['totp_backup' => '1'] + $pw);
$new = $r['data']['backup'] ?? [];
ok(!empty($r['ok']) && count($new) === Totp::BACKUP_CODES && array_intersect($new, $backup) === [], 'new backup codes');
ok(empty($c->portal('verify_code', ['code' => $backup[1]])['ok']) && !empty($c->portal('verify_code', ['code' => $new[1]])['ok']), '... replace the old ones');

group('zgadywanie, zmiana hasła, inny klucz, wyłączenie');
$db->set(['admin_lock_threshold' => '5']);
$c = $site->client('203.0.113.17');
$first($c);
$answers = [];
for ($i = 0; $i < 7; $i++) {
    $answers[] = $c->portal('verify_code', ['code' => sprintf('%06d', 111111 * ($i + 1))]);
}
ok(says($answers[4]['msg'] ?? '', 'portal.err.bad_code') && says($answers[5]['msg'] ?? '', 'rate.too_many_logins') && !empty($answers[5]['reset']), 'five wrong codes, then back to the start');
$first($c);
$r = $c->portal('verify_code', ['code' => $code(1)]);
ok(empty($r['ok']) && says($r['msg'] ?? '', 'rate.too_many_logins'), '... for this client even the right one has to wait');
foreach (range(18, 23) as $i) {
    $db->exec("INSERT INTO throttle_events (kind, email, ip, created_at) VALUES ('totp', ?, ?, NOW())", [$user, inet_pton("198.51.100.$i")]);
}
$c = $site->client('203.0.113.24');
$first($c);
ok(says($c->portal('verify_code', ['code' => '000000'])['msg'] ?? '', 'rate.too_many_logins'), 'ten wrong codes for one administrator from many addresses: all of them wait');
$db->exec("DELETE FROM throttle_events WHERE kind = 'totp'");
$c = $site->client('203.0.113.25');
$first($c);
$db->exec('UPDATE panel_admins SET pwd_hash = ? WHERE email = ?', [adminHash('Zielona-Chmura-77!'), $user]);
$r = $c->portal('verify_code', ['code' => $code(1)]);
ok(empty($r['ok']) && !empty($r['reset']), 'the password changed between the two steps: the right code is refused');
$db->exec('UPDATE panel_admins SET pwd_hash = ? WHERE email = ?', [adminHash(Demo::ADMIN_PASSWORD), $user]);
$other = TestServer::start($db, ['PANEL_SECRET_KEY' => str_repeat('z', 40), 'LANG_DATA_DIR' => tmpDir('lang')], ROOT, $sys->prepend());
$c     = $other->client('203.0.113.26');
$r     = $first($c);
ok(($r['step'] ?? '') === 'code' && empty($c->portal('verify_code', ['code' => $code(1)])['ok']) && empty($c->portal('verify_code', ['code' => $new[2]])['ok']) && $c->req('GET', '/panel/index.php')['code'] === 302,
    'the key in .env was replaced: the door stays shut, it does not open without the code');
$none = TestServer::start($db, ['LANG_DATA_DIR' => tmpDir('lang')], ROOT, $sys->prepend());
$q    = $none->admin();
$r    = $q->panel(['totp_start' => '1'])['json'] ?? [];
ok(empty($r['ok']) && says($r['error'] ?? '', 'msg.totp.no_key'), 'no key in .env: the panel says what is missing');
$r = $do(['totp_disable' => '1']);
ok(!empty($r['reauth']) && $row()['totp_secret'] !== null, 'switching it off asks for the password');
$r = $do(['totp_disable' => '1'] + $pw);
ok(!empty($r['ok']) && $row() === ['totp_secret' => null, 'totp_last_step' => null, 'totp_backup' => null], '... with it: off, secret and backup codes erased');
$c = $site->client('203.0.113.28');
eq($first($c)['redirect'] ?? '', 'panel/index.php', '... and the password alone is enough again');
eq([$db->count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type IN ('TOTP_ON', 'TOTP_OFF', 'TOTP_BACKUP')")], [3], 'on, new codes and off are in the audit log');

finish();
