<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$db = ScratchDb::create();
$db->grants();
$db->domain('second.test');
$db->mailbox('jan@example.test', 'DevTest123!');
$db->administrator('boss@example.test', 'Admin-Pass-12345!');
$db->alias('sales2@example.test', 'jan@example.test');
$db->alias('forward@example.test', 'ghost@example.test');
$db->alias('list@example.test', 'jan@example.test, bob@elsewhere.example');
$db->set(['default_language' => 'pl', 'registration_mode' => 'open', 'registration_domains' => 'example.test', 'register_min_interval_seconds' => '0',
          'registration_max_per_day' => '0', 'ip_max_accounts' => '100', 'ip_total_limit' => '1000',
          'pwd_min_length' => '10', 'pwd_require_upper' => '1', 'pwd_require_digit' => '1', 'pwd_require_special' => '1']);
bootApp($db->env(['SCAN_TRUSTED_IPS' => '198.51.100.99']));
$sys = new FakeSystem(tmpDir('system'));
$sys->install();
$count = $db->count(...);

function register(string $local, string $ip = '203.0.113.100', string $pass = 'Silne-Haslo-99!', array $more = []): array
{
    return portal('register', $more + ['local' => $local, 'domain' => 'example.test', 'password' => $pass, 'password2' => $pass], $ip);
}
$exists = static fn(string $email): bool => $db->count('SELECT COUNT(*) FROM virtual_users WHERE BINARY email = ?', [$email]) === 1;
$events = static fn(string $where): int => $db->count("SELECT COUNT(*) FROM registration_events WHERE $where");

group('rejestracja: nazwy zarezerwowane, aliasy, wielkość liter');
foreach (['admin', 'administrator', 'hostmaster', 'postmaster', 'webmaster', 'abuse', 'security', 'root', 'noreply', 'no-reply', 'mailer-daemon', 'info', 'support', 'Admin', 'POSTMASTER', 'owner-list', 'x-request'] as $name) {
    $r = register($name, '203.0.113.101');
    ok(empty($r['ok']) && says($r['msg'], 'portal.reg.reserved_name'), "zarezerwowane [$name]: " . ($r['msg'] ?? ''));
}
foreach (['-rf', '--help', '-', '.x', 'x.', 'a..b', 'a b', 'a/b', '', str_repeat('a', 65), 'a@b'] as $name) {
    $r = register($name, '203.0.113.102');
    ok(empty($r['ok']), 'zły kształt [' . $name . '] odrzucony: ' . ($r['msg'] ?? ''));
}
eq($count('SELECT COUNT(*) FROM virtual_users WHERE email IN (?, ?, ?)', ['admin@example.test', '-rf@example.test', 'info@example.test']), 0, 'żadne z odrzuconych kont nie powstało');
foreach (['sales2' => 'nazwa będąca ŹRÓDŁEM aliasu odrzucona', 'ghost' => 'nazwa będąca CELEM wiszącego aliasu odrzucona', 'boss' => 'the sign-in name of an administrator is refused'] as $name => $what) {
    $r = register($name, '203.0.113.103');
    ok(empty($r['ok']) && says($r['msg'], 'portal.reg.name_unavailable'), $what);
}
$r = register('bob', '203.0.113.103');
ok(!empty($r['ok']), 'nazwa, która tylko wygląda podobnie do celu z listy (bob@elsewhere.example), jest wolna');
$r = register('Test.User', '203.0.113.104');
ok(!empty($r['ok']) && ($r['waiting'] ?? null) === false && says($r['msg'], 'portal.reg.created'), 'rejestracja Test.User przyjęta');
ok($exists('test.user@example.test'), 'adres zapisany MAŁYMI literami');
eq($events("BINARY email = 'test.user@example.test' AND status = 'success'"), 1, 'zdarzenie rejestracji też małymi literami');
ok(preg_match('/^\$6\$/', (string) $db->value("SELECT password FROM virtual_users WHERE email = 'test.user@example.test'")) === 1, 'the password is stored as a hash that Dovecot reads');
$r = register('TEST.user', '203.0.113.105');
ok(empty($r['ok']) && says($r['msg'], 'portal.reg.exists'), 'ta sama nazwa wielkimi literami: "już istnieje"');

group('rejestracja: hasło, domena, zasady');
foreach (['slabe' => 'za słabe hasło odrzucone', 'Slabeusz-2026!' => 'a password with the account name in it', 'Password123!' => 'a password from the list of common ones'] as $pass => $what) {
    ok(empty(register('slabeusz', '203.0.113.106', $pass)['ok']) && !$exists('slabeusz@example.test'), $what);
}
$r = register('rozne', '203.0.113.106', 'Silne-Haslo-99!', ['password2' => 'Silne-Haslo-98!']);
ok(empty($r['ok']) && says($r['msg'], 'portal.reg.pass_mismatch'), 'two different passwords');
foreach (['second.test' => 'a domain of this server that is not open for sign-up', 'elsewhere.example' => 'a domain that is not on this server'] as $domain => $what) {
    $r = register('ktos', '203.0.113.106', 'Silne-Haslo-99!', ['domain' => $domain]);
    ok(empty($r['ok']) && says($r['msg'], 'portal.reg.bad_domain'), $what);
}
$db->set(['rules_text.pl' => 'Logi trzymamy {logs_days} dni.', 'rules_version' => '2026-12-24']);
$r = register('zasady', '203.0.113.106');
ok(empty($r['ok']) && says($r['msg'], 'portal.reg.rules_required') && !$exists('zasady@example.test'), 'rules are set: no account without accepting them');
$r = register('zasady', '203.0.113.106', 'Silne-Haslo-99!', ['rules' => '1']);
ok(!empty($r['ok']) && $events("email = 'zasady@example.test' AND rules_version = '2026-12-24'") === 1, '... accepted: the account and the date of the rules it accepted');
$db->set(['rules_text.pl' => '', 'rules_version' => '']);

group('rejestracja: wyłączona, na zgłoszenie');
foreach (['mode closed' => ['registration_mode' => 'closed'], 'no domain is open' => ['registration_domains' => ''], 'a mode that does not exist' => ['registration_mode' => 'cokolwiek']] as $what => $set) {
    $db->set($set);
    [$a, $b] = [register('zamkniete', '203.0.113.109'), portal('check_availability', ['local' => 'zamkniete', 'domain' => 'example.test'], '203.0.113.109')];
    ok(empty($a['ok']) && says($a['msg'], 'portal.reg.disabled') && empty($b['ok']) && says($b['msg'], 'portal.reg.disabled') && !$exists('zamkniete@example.test'),
        "$what: a request sent straight to the server creates nothing and answers nothing about names");
    $db->set(['registration_mode' => 'open', 'registration_domains' => 'example.test']);
}
$db->exec("DELETE FROM app_settings WHERE k = 'registration_mode'");
App\Settings\Settings::flush();
ok(empty(register('zamkniete', '203.0.113.109')['ok']), 'the setting is missing: closed');
$db->set(['registration_mode' => 'approval', 'notify_email' => 'owner@elsewhere.example']);
$sys->calls('mail');
$r = register('czeka', '203.0.113.110');
App\Support\Mailer::flush();
ok(!empty($r['ok']) && ($r['waiting'] ?? false) === true && says($r['msg'], 'portal.reg.waiting') && !$exists('czeka@example.test'), 'approval: the request is accepted, there is no account yet');
$p = $db->row("SELECT email, INET6_NTOA(ip) AS ip, password, lang FROM pending_accounts WHERE email = 'czeka@example.test'");
ok(($p['ip'] ?? '') === '203.0.113.110' && ($p['lang'] ?? '') === 'pl' && App\Security\Password::verifyDovecot('Silne-Haslo-99!', (string) ($p['password'] ?? '')), '... it waits with the address and the hash of the password');
$mail = $sys->calls('mail');
eq(array_column($mail, 0), ['boss@example.test', 'owner@elsewhere.example'], '... administrators get a mail');
ok(str_contains($mail[0][2] ?? '', 'czeka@example.test') && !str_contains(json_encode($mail), 'Silne-Haslo'), '... with the name, without the password');
foreach (['czeka', 'CZEKA'] as $name) {
    $r = register($name, '203.0.113.111');
    ok(empty($r['ok']) && says($r['msg'], 'portal.reg.name_unavailable'), "a name that waits is taken for others ($name)");
}
$db->set(['registration_mode' => 'open', 'notify_email' => '']);

group('rejestracja: sprawdzanie dostępności nazwy');
$check = static fn(string $local, string $domain = 'example.test', string $ip = '203.0.113.107'): array => portal('check_availability', ['local' => $local, 'domain' => $domain], $ip);
$r = $check('admin');
eq([$r['status'] ?? '', $r['msg'] ?? ''], ['taken', say('portal.reg.reserved')], 'dostępność: zarezerwowane');
$r = $check('JAN', 'EXAMPLE.test');
eq([$r['status'] ?? '', $r['msg'] ?? ''], ['taken', say('portal.reg.taken')], 'dostępność: zajęte (wielkość liter bez znaczenia)');
eq($check('wolna.nazwa')['status'] ?? '', 'free', 'dostępność: wolne');
for ($i = 0; $i < 40; $i++) {
    $r = $check('probe' . $i, 'example.test', '203.0.113.108');
}
ok(empty($r['ok']) && says($r['msg'], 'portal.reg.too_fast'), 'sprawdzanie dostępności: limit na klienta (nie na sesję)');
$_SESSION = ['csrf' => 'TESTTOKEN'];
ok(empty($check('probe-x', 'example.test', '203.0.113.108')['ok']), 'nowa sesja nie resetuje limitu zapytań o nazwę');

group('rejestracja: CAPTCHA');
$db->set(['captcha_provider' => 'turnstile', 'turnstile_site_key' => 'SITE-KEY', 'turnstile_secret' => 'SECRET-KEY', 'recaptcha_enabled' => '1']);
$sys->calls('captcha');
$try = static fn(string $token): array => register('zagadka', '203.0.113.115', 'Silne-Haslo-99!', $token === '' ? [] : ['cf-turnstile-response' => $token]);
$r = $try('');
ok(empty($r['ok']) && says($r['msg'], 'portal.err.captcha') && $sys->calls('captcha') === [], 'without a token: refused, the provider is not even asked');
$r = $try('token-1');
ok(empty($r['ok']) && count($sys->calls('captcha')) === 1, 'the provider does not answer: refused');
$sys->state('captcha_answer', ['success' => false, 'error-codes' => ['timeout-or-duplicate']]);
ok(empty($try('token-2')['ok']) && !$exists('zagadka@example.test'), 'the provider says no: refused, no account');
$sys->state('captcha_answer', ['success' => true]);
ok(!empty($try('token-3')['ok']) && $exists('zagadka@example.test'), 'the provider says yes: the account is created');
$db->set(['captcha_provider' => 'recaptcha_v3', 'recaptcha_v3_site_key' => 'SITE-KEY', 'recaptcha_v3_secret' => 'SECRET-KEY', 'recaptcha_v3_min_score' => '0.5']);
$v3 = static function (array $answer) use ($sys): bool {
    static $n = 0;
    $sys->state('captcha_answer', $answer + ['success' => true, 'score' => 0.9, 'action' => 'register']);
    return !empty(register('v3-' . ++$n, '203.0.113.116', 'Silne-Haslo-99!', ['g-recaptcha-response' => 'token'])['ok']);
};
eq([$v3(['score' => 0.4]), $v3(['action' => 'login']), $v3([])], [false, false, true], 'reCAPTCHA v3: a low score, a token made for signing in, a good one');
$db->set(['recaptcha_enabled' => '0']);

group('rejestracja: limit kont na klienta (IPv6: /64)');
$db->set(['ip_max_accounts' => '3']);
$made = 0;
foreach (['u1', 'u2', 'u3', 'u4'] as $i => $n) {
    $made += (int) !empty(register($n, '2001:db8:bbbb:7::' . dechex($i + 1))['ok']);
}
eq($made, 3, 'IPv6: trzy konta z jednego /64, czwarte (inny adres w tym samym /64) odrzucone');
$r = register('u5', '2001:db8:bbbb:8::1');
ok(!empty($r['ok']), 'IPv6: inny /64 ma własny limit');
$made = 0;
foreach (['m1', 'm2', 'm3', 'm4'] as $n) {
    $made += (int) !empty(register($n, '::ffff:198.51.100.77')['ok']);
}
eq($made, 3, 'IPv4 jako ::ffff:…: trzy konta, czwarte odrzucone (jak zwykły IPv4)');
$r = register('m5', '198.51.100.77');
ok(empty($r['ok']) && says($r['msg'], 'rate.reg_window'), 'ten sam klient bez prefiksu ::ffff: — ten sam limit');
ok($count('SELECT COUNT(*) FROM registration_events WHERE ip = ?', [inet_pton('198.51.100.77')]) >= 3
    && $count('SELECT COUNT(*) FROM registration_events WHERE ip = ?', [inet_pton('::ffff:198.51.100.77')]) === 0, 'zdarzenia zapisane jako adres IPv4 (4 bajty), nie ::ffff:…');
eq($events("email = 'm5@example.test' AND status = 'failed' AND reason = 'rate'"), 1, 'a refusal is logged with its reason');

group('rejestracja: pozostałe limity');
$past = static fn(string $ip, int $n, int $hours, string $status = 'success') => $db->exec('INSERT INTO registration_events (ip, email, status, created_at) VALUES '
    . implode(', ', array_fill(0, $n, "(INET6_ATON('$ip'), 'x@example.test', '$status', NOW() - INTERVAL $hours HOUR)")));
$reason = static fn(string $local): ?string => $db->value('SELECT reason FROM registration_events WHERE email = ? ORDER BY id DESC LIMIT 1', ["$local@example.test"]);
$db->set(['ip_max_accounts' => '100', 'ip_total_limit' => '5']);
$past('192.0.2.20', 5, 24 * 300);
$r = register('total1', '192.0.2.20');
ok(empty($r['ok']) && says($r['msg'], 'rate.reg_total') && $reason('total1') === 'total', 'the limit for all time counts accounts from 300 days ago');
$past('192.0.2.21', 5, 24, 'failed');
ok(!empty(register('total2', '192.0.2.21')['ok']), '... refused attempts do not count');
$db->set(['ip_total_limit' => '1000', 'register_min_interval_seconds' => '60']);
ok(!empty(register('gap1', '192.0.2.22')['ok']), 'the first account from an address');
$r = register('gap2', '192.0.2.22');
ok(empty($r['ok']) && says($r['msg'], 'rate.reg_interval') && $reason('gap2') === 'interval', '... a second one within the minimum interval waits');
$db->set(['register_min_interval_seconds' => '0', 'ip_max_accounts' => '3']);
foreach (range(1, 10) as $i) {
    $past("2001:db8:cccc:$i::1", 1, 2);
}
$r = register('net1', '2001:db8:cccc:99::1');
ok(empty($r['ok']) && $reason('net1') === 'network', 'IPv6: ten accounts a day from one /48, each from another /64');
ok(!empty(register('net2', '2001:db8:cccd:99::1')['ok']), '... another /48 is not touched');
$db->set(['ip_max_accounts' => '100']);
$db->set(['registration_max_per_day' => (string) $events("status IN ('success', 'pending') AND created_at > NOW() - INTERVAL 1 DAY")]);
$r = register('day1', '192.0.2.23');
ok(empty($r['ok']) && says($r['msg'], 'rate.reg_day') && $reason('day1') === 'day', 'the limit of the whole server for a day');
ok(!empty(register('day2', '198.51.100.99')['ok']), '... does not stop a trusted address');
$db->set(['registration_max_per_day' => '0']);

group('rejestracja: nazwa po usuniętym koncie');
$grave = static fn(string $local, int $days, int $files, int $webmail) => $db->exec(
    "INSERT INTO deleted_accounts (email, deleted_at, files_left, webmail_left) VALUES (?, NOW() - INTERVAL ? DAY, ?, ?)", ["$local@example.test", $days, $files, $webmail]);
$grave('grob', 10, 0, 0);
$db->set(['deleted_name_hold_days' => '365']);
$r = register('grob', '203.0.113.120');
ok(empty($r['ok']) && says($r['msg'], 'portal.reg.name_unavailable'), 'deleted 10 days ago, no alias, no files: held for a year');
$db->set(['deleted_name_hold_days' => '9']);
ok(!empty(register('grob', '203.0.113.120')['ok']), '... held for 9 days: free again');
$grave('pliki', 500, 1, 0);
$grave('ksiazka', 500, 0, 1);
foreach (['pliki' => 'old messages still on the disk', 'ksiazka' => 'settings and contacts still in Roundcube'] as $name => $what) {
    $r = register($name, '203.0.113.121');
    ok(empty($r['ok']) && says($r['msg'], 'portal.reg.name_unavailable') && !$exists("$name@example.test"), "$what: the name stays blocked, however old");
}

group('rejestracja: dwie naraz');
$db->set(['deleted_name_hold_days' => '365']);
$job = putFile(tmpDir() . '/register.php', '<?php require ' . var_export(ROOT . '/app/bootstrap.php', true) . '; $_SESSION = ["csrf" => "T"]; $_SERVER["REMOTE_ADDR"] = $argv[1];'
    . '$_POST = ["_csrf" => "T", "local" => $argv[3], "domain" => "example.test", "password" => $argv[2], "password2" => $argv[2]]; App\I18n\Lang::init(); App\Support\Database::pdo(); App\Security\Password::problem($argv[2]); usleep((int) max(0, ((float) $argv[4] - microtime(true)) * 1e6));'
    . 'echo json_encode((new App\Portal\PortalController())->handle("register"));');
$naraz = static function (array $people) use ($job): array {
    $procs = [];
    $start = microtime(true) + 1.5;
    foreach ($people as $i => $args) {
        $procs[] = proc_open(phpCmd($job, ...[...$args, (string) $start]), [1 => ['file', tmpDir() . "/naraz.$i", 'w'], 2 => ['file', tmpDir() . "/naraz.$i.err", 'w']], $pipes);
    }
    array_map('proc_close', $procs);
    return array_map(static fn(int $i): array => json_decode((string) file_get_contents(tmpDir() . "/naraz.$i"), true) ?: [], array_keys($people));
};
$answers = $naraz(array_map(static fn(int $i): array => ['203.0.113.' . (130 + $i), "Silne-Haslo-9$i!", 'naraz'], range(0, 3)));
eq([count(array_filter($answers, static fn(array $a): bool => !empty($a['ok']))), $count("SELECT COUNT(*) FROM virtual_users WHERE email = 'naraz@example.test'")], [1, 1],
    'four people ask for one name at the same moment: one gets it (' . implode(' | ', array_column($answers, 'msg')) . ')');
$db->set(['ip_max_accounts' => '1']);
for ($n = 0, $made = []; $n < 3; $n++) {
    $naraz(array_map(static fn(int $i): array => ["203.0.113.14$n", "Silne-Haslo-9$i!", "osoba$n$i"], range(0, 5)));
    $made[] = $count('SELECT COUNT(*) FROM virtual_users WHERE email LIKE ?', ["osoba$n%"]);
}
eq($made, [1, 1, 1], 'six accounts from one address at the same moment, where one is allowed: one is created');

finish();
