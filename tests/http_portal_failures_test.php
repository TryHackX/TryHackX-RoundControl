<?php
declare(strict_types=1);

/** The pages when something does not work: no database, a rejected CAPTCHA secret; an administrator who also reads mail. */

require __DIR__ . '/lib.php';

$sys  = new FakeSystem(tmpDir('system'));
$site = Demo::serve([], ROOT, $sys->prepend());
$db   = $site->db;
bootApp($db->env());

group('administrator zalogowany do panelu wchodzi do poczty');
$p = $site->admin();
$r = $p->req('GET', '/portal.php');
ok($r['code'] === 302 && str_contains((string) Client::header($r, 'Location'), 'panel/index.php'), 'GET /portal.php: do panelu');
$r = $p->page('/portal.php?webmail=1');
ok($r['code'] === 200 && str_contains($r['body'], 'inpEmail'), 'GET /portal.php?webmail=1: strona logowania');
ok(preg_match_all('~<a href="\?([^"]*)" lang=~', $r['body'], $m) >= 2 && count(array_filter($m[1], static fn(string $q): bool => str_contains($q, 'webmail=1'))) === count($m[1]), 'zmiana jezyka zachowuje webmail=1: ' . implode(' ', $m[1]));
$j = $p->req('POST', '/portal.php', ['ajax_action' => 'check_identity', 'email' => 'jan@example.test', '_csrf' => $p->csrf], ['X-Requested-With: fetch']);
ok($j['code'] === 200 && !empty($j['json']['ok']), 'POST nigdy nie dostaje przekierowania');
$j = $p->portal('perform_login', ['password' => Demo::MAILBOX_PASSWORD]);
eq($j['redirect'] ?? '', './?_task=mail', 'wejscie do poczty haslem skrzynki');
eq($p->req('GET', '/panel/index.php')['code'], 200, '... a sesja panelu dalej dziala');
ok(str_contains($p->page('/panel/index.php')['body'], '../portal.php?webmail=1'), 'odnosnik Poczta w naglowku panelu');

group('baza nie odpowiada: strona z komunikatem i kod 503');
$down = TestServer::start($db, ['APP_ENV' => 'prod', 'PANEL_DB_DSN' => 'mysql:host=127.0.0.1;port=1;dbname=x'], ROOT, $sys->prepend());
$r = $down->client()->req('GET', '/portal.php');
ok($r['code'] === 503 && Client::header($r, 'Retry-After') === '30' && !str_contains($r['body'], '127.0.0.1') && says(strip_tags($r['body']), 'portal.err.try_later', 'en') || says(strip_tags($r['body']), 'portal.err.try_later'), "GET: $r[code], " . trim(preg_replace('/\s+/', ' ', strip_tags($r['body']))));
$r = $down->client()->req('POST', '/portal.php', ['ajax_action' => 'check_identity', 'email' => 'x@example.test'], ['X-Requested-With: fetch']);
ok($r['code'] === 503 && ($r['json']['ok'] ?? null) === false && ($r['json']['msg'] ?? '') !== '', "POST: $r[code], " . ($r['json']['msg'] ?? ''));

group('pasek o odrzuconym sekrecie CAPTCHA');
$db->set(['recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha', 'recaptcha_site_key' => 'S', 'recaptcha_secret' => 'T']);
$c = $site->client('203.0.113.9');
$c->page('/portal.php');
$sys->state('captcha_answer', ['success' => false, 'error-codes' => ['invalid-input-secret']]);
$c->portal('check_identity', ['email' => 'jan@example.test', 'g-recaptcha-response' => 't']);
$q = $p->page('/panel/index.php')['body'];
$bar = strip_tags(say('panel.captcha.error'));
$has = static fn(string $html): bool => str_contains(html_entity_decode(strip_tags($html)), 'Dostawca CAPTCHA odrzucił zapisany sekret');
ok($has($q), 'pasek jest po jednej probie');
$sys->state('captcha_answer', ['success' => true]);
$r = $c->portal('check_identity', ['email' => 'jan@example.test', 'g-recaptcha-response' => 't']);
ok(!empty($r['ok']) && !$has($p->page('/panel/index.php')['body']), 'po pierwszym sukcesie znika');
$j = $p->panel(['update_settings' => '1', 'mailbox_quota_value' => '1', 'mailbox_quota_unit' => 'GiB', 'daily_send_limit' => '50', 'registration_mode' => 'open', 'recaptcha_enabled' => '1',
    'captcha_provider' => 'recaptcha', 'recaptcha_site_key' => 'S', 'recaptcha_secret_key' => 'NOWY'])['json'] ?? [];
ok(says($j['msg'] ?? '', 'msg.captcha.try_it') && !empty($j['keep']), 'po zmianie sekretu rada z telefonem: ' . ($j['msg'] ?? ''));
$db->set(['recaptcha_enabled' => '0']);

group('pierwsze połączenie z bazą się nie udaje, następne tak: ustawienia z bazy, nie domyślne');
$job = putFile(tmpDir() . '/r01_04.php', '<?php require ' . var_export(ROOT . '/app/bootstrap.php', true) . ';'
    . '$v = new ReflectionProperty(App\Support\Env::class, "vars"); $env = $v->getValue(); $good = $env["PANEL_DB_DSN"]; $env["PANEL_DB_DSN"] = "mysql:host=127.0.0.1;port=1;dbname=x"; $v->setValue(null, $env);'
    . '$_SESSION = ["csrf" => "T"]; $_SERVER["REMOTE_ADDR"] = "203.0.113.77"; App\I18n\Lang::init(); $env["PANEL_DB_DSN"] = $good; $v->setValue(null, $env);'
    . '$d = new ReflectionProperty(App\Support\Database::class, "down"); $late = $d->getValue() !== null; $d->setValue(null, null);'
    . '$_POST = ["_csrf" => "T", "local" => "forum", "domain" => "example.test", "password" => "Silne-Haslo-99!", "password2" => "Silne-Haslo-99!"];'
    . 'echo json_encode([$late, App\Settings\Settings::get("registration_mode"), (new App\Portal\PortalController())->handle("register")["msg"] ?? ""]);');
$db->set(['registration_mode' => 'closed']);
[$rc, $all, $out] = runPhp([$job], '', ['MAILPANEL_ENV_FILE' => appEnv($db->env(), 'r0104.env')]);
$a = json_decode($out, true) ?: [];
ok(($a[1] ?? '') === 'closed' && says($a[2] ?? '', 'portal.reg.disabled', 'en'), "ustawienia z bazy, rejestracja dalej zamknieta ($out $all)");

group('dane do okna blokady');
$id = (int) $db->value("SELECT id FROM virtual_users WHERE email = 'jan@example.test'");
eq(array_keys($p->panel(['ajax_user_ips' => '1', 'id' => (string) $id])['json'] ?? []), ['flags'], 'adresy konta przez POST');

finish();
