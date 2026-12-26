<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Admin\AdminRepository;
use App\Security\Totp;
use App\Support\Database;

const PANEL   = 'panel.example.test';
const WEBMAIL = 'webmail.example.test';
const SIGN_IN = 'https://' . WEBMAIL . '/portal.php';
const DOOR    = '~^https://panel\.example\.test/portal\.php(\?enter=[0-9a-f]{64})$~';

$sys  = new FakeSystem(tmpDir('system'));
$key  = str_repeat('k', 40);
$env  = ['PANEL_URL' => 'https://' . PANEL . '/', 'WEBMAIL_URL' => 'https://' . WEBMAIL, 'MAIL_HOST' => 'mail.example.test', 'PANEL_SECRET_KEY' => $key];
$site = Demo::serve($env, ROOT, $sys->prepend());
$prod = TestServer::start($site->db, $env + ['APP_ENV' => 'prod', 'LANG_DATA_DIR' => tmpDir('lang')], ROOT, $sys->prepend());
$db   = $site->db;
bootApp($db->env($env));
$admins = new AdminRepository(Database::pdo());
$at   = static function (TestServer $server, string $host, string $ip = ''): Client {
    $c = $server->client($ip);
    $c->host = $host;
    return $c;
};
$to   = static fn(array $r): string => (string) Client::header($r, 'Location');

group('panel pod własnym adresem: obcy nie widzi, że tu jest');
$entries = static fn(): int => $db->count('SELECT COUNT(*) FROM admin_login_attempts WHERE success = 1');
$p = $at($site, PANEL);
$seen = [];
foreach (['/portal.php', '/portal.php?page=settings', '/portal.php?page=rules', '/portal.php?webmail=1', '/portal.php?expired=1', '/portal.php?enter[]=1'] as $path) {
    $r = $p->req('GET', $path);
    $seen[$path] = [$r['code'], $to($r), $r['body']];
}
eq(array_values(array_unique($seen, SORT_REGULAR)), [[302, SIGN_IN, '']], 'every page here sends to the ordinary sign-in page');
eq($to($p->req('GET', '/panel/index.php')), '../portal.php', '... and so does the panel');
$r = $p->signIn(Demo::ADMIN, Demo::ADMIN_PASSWORD);
eq([$r['redirect'] ?? '', $p->session()['admin_id'] ?? null, $entries()], [SIGN_IN . '?expired=1', null, 0], 'the right password sent here on purpose opens nothing');
eq([$to($p->req('POST', '/portal.php', ['ajax_action' => 'check_identity', 'email' => Demo::ADMIN]))], [SIGN_IN . '?expired=1'], 'a form sent without a script: the same page');
$w   = $at($site, WEBMAIL);
$all = '';
foreach (['/portal.php', '/portal.php?page=settings', '/panel/index.php', '/portal.php?expired=1'] as $path) {
    $r = $w->req('GET', $path);
    $all .= $r['headers'] . $r['body'];
}
ok(!str_contains($all, PANEL) && !str_contains($all, say('portal.panel.title')), 'the webmail address does not betray the other one');
eq($to($w->req('GET', '/panel/index.php')), '../portal.php', '... /panel/ there is the sign-in page too');
$page = $w->page('/portal.php?expired=1')['body'];
ok(str_contains($page, 'msg-err is-open') && str_contains($page, say('portal.err.choice_expired')), '... which says when somebody was away for too long');
ok(str_contains($page, 'id="card-register"') && str_contains($page, 'href="portal.php?page=settings"'), 'sign-up and mail settings are here');

group('wejście do panelu po dobrym haśle');
$pass = static function (string $email = Demo::ADMIN) use ($at, $site): string {
    $w = $at($site, WEBMAIL);
    $r = $w->signIn($email, Demo::ADMIN_PASSWORD);
    if (($r['step'] ?? '') === 'choose') {
        $r = $w->portal('choose_target', ['target' => 'admin']);
    }
    ok(!isset($w->session()['admin_id']), "$email: no panel session at the webmail address");
    return preg_match(DOOR, (string) ($r['redirect'] ?? ''), $m) === 1 ? '/portal.php' . $m[1] : 'none: ' . json_encode($r);
};
$link = $pass();
eq($entries(), 0, 'the entry in the log comes with entering the panel');
$p = $at($site, PANEL);
$r = $p->req('GET', $link);
eq([$r['code'], $to($r), $p->req('GET', '/panel/index.php')['code'], $entries()], [302, 'panel/index.php', 200, 1], 'the link opens the panel');
eq([$to($at($site, PANEL)->req('GET', $link)), $db->row('SELECT entry_hash, entry_until FROM panel_admins WHERE email = ?', [Demo::ADMIN])], [SIGN_IN . '?expired=1', ['entry_hash' => null, 'entry_until' => null]], '... once');
$link = $pass('boss@example.test');
ok(!str_contains(json_encode($db->row('SELECT email, HEX(entry_hash) h FROM panel_admins WHERE email = ?', ['boss@example.test'])), strtoupper(substr($link, -64))), 'an administrator with a mailbox, through the tile; the database holds only a fingerprint of the link');
$db->exec("UPDATE panel_admins SET entry_until = NOW() - INTERVAL 1 SECOND WHERE email = 'boss@example.test'");
eq($to($at($site, PANEL)->req('GET', $link)), SIGN_IN . '?expired=1', 'after a minute it no longer works');
ok($db->count("SELECT COUNT(*) FROM panel_admins WHERE entry_until > NOW() + INTERVAL 61 SECOND") === 0, '... and none is valid for longer');
$link = $pass();
$admins->updatePassword((int) $db->value('SELECT id FROM panel_admins WHERE email = ?', [Demo::ADMIN]), password_hash(Demo::ADMIN_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
eq($to($at($site, PANEL)->req('GET', $link)), SIGN_IN . '?expired=1', 'a new password cancels it');
$link = $pass();
$db->exec("INSERT INTO ip_blocks (ip, until_ts, reason) VALUES (?, NOW() + INTERVAL 1 HOUR, 'x')", [inet_pton('203.0.113.44')]);
eq($to($at($site, PANEL, '203.0.113.44')->req('GET', $link)), SIGN_IN . '?expired=1', 'a banned address does not get in with it');
$db->exec('DELETE FROM ip_blocks');
foreach (['', 'x', str_repeat('0', 64), "' OR 1=1 -- "] as $bad) {
    eq($to($at($site, PANEL)->req('GET', '/portal.php?enter=' . rawurlencode($bad))), SIGN_IN . '?expired=1', 'made up: ' . json_encode($bad));
}

group('kod z telefonu: dopiero pod adresem panelu');
$secret = Totp::newSecret();
$step   = intdiv(time(), 30);
$boss   = (int) $db->value("SELECT id FROM panel_admins WHERE email = 'boss@example.test'");
$admins->enableCode($boss, $secret, 0, []);
$p = $at($site, PANEL);
$r = $p->req('GET', $pass('boss@example.test'));
$page = $p->page('/portal.php')['body'];
eq([$to($r), $p->session()['admin_id'] ?? null], ['portal.php', null], 'the link leads to the question about the code');
ok(str_contains($page, 'id="inpCode"') && preg_match('/id="step-identity" hidden/', $page) === 1 && str_contains($page, 'data-sign-in="' . SIGN_IN . '"') && str_contains($page, 'boss@example.test'), '... shown at once');
$r = $p->portal('perform_login', ['password' => Demo::ADMIN_PASSWORD]);
ok(empty($r['ok']) && ($p->session()['admin_id'] ?? null) === null, '... which no other step gets around');
ok(says($p->portal('verify_code', ['code' => '000000'])['msg'] ?? '', 'portal.err.bad_code'), 'a wrong code');
eq([$p->portal('verify_code', ['code' => Totp::code($secret, $step)])['redirect'] ?? '', $p->req('GET', '/panel/index.php')['code']], ['panel/index.php', 200], 'the right one opens the panel');
$p = $at($site, PANEL);
$p->req('GET', $pass('boss@example.test'));
$p->page('/portal.php');
$p->portal('cancel_login');
eq($to($p->req('GET', '/portal.php')), SIGN_IN, 'going back: the ordinary sign-in page');
eq($p->portal('verify_code', ['code' => Totp::code($secret, $step + 1)])['redirect'] ?? '', SIGN_IN . '?expired=1', '... and the code alone opens nothing');
$db->exec('UPDATE panel_admins SET totp_secret = NULL, totp_last_step = NULL, totp_backup = NULL');

group('przełącznik w panelu');
$p = $at($site, PANEL);
$p->req('GET', $pass());
$p->page('/panel/index.php?tab=security');
ok(str_contains($p->page('/panel/index.php?tab=security')['body'], 'name="panel_login_hidden"'), 'two addresses: the switch is there');
ok(!empty($p->panel(['update_panel_entry' => '1'])['json']['ok']) && $db->setting('panel_login_hidden') === '0', 'switched off');
eq($db->value('SELECT action_type FROM admin_audit_logs ORDER BY id DESC LIMIT 1'), 'PANEL_ENTRY', '... with an entry in the change log');
$w = $at($site, WEBMAIL);
eq($to($w->req('GET', '/panel/index.php')), 'https://' . PANEL . '/portal.php', '/panel/ of the webmail leads to the panel\'s own address again');
ok(preg_match(DOOR, (string) ($w->signIn(Demo::ADMIN, Demo::ADMIN_PASSWORD)['redirect'] ?? '')) === 1, '... and the password given there still opens the panel');
eq($to($at($site, PANEL)->req('GET', '/portal.php?enter=x')), 'portal.php?expired=1', 'an old link: the panel\'s own sign-in page');

group('widoczna strona logowania panelu: tylko administratorzy');
$p    = $at($site, PANEL);
$page = $p->page('/portal.php')['body'];
ok(!str_contains($page, 'id="card-register"') && !str_contains($page, 'page=settings') && str_contains($page, say('portal.panel.title')), 'the page has neither sign-up nor mail settings');
$bad = [];
foreach (['jan@example.test' => Demo::MAILBOX_PASSWORD, 'nikt-taki@example.test' => 'cokolwiek', Demo::ADMIN => 'zle-haslo', 'chef@example.test' => Demo::MAILBOX_PASSWORD] as $email => $pass) {
    $bad[$email] = $at($site, PANEL)->signIn($email, $pass);
}
ok(says($bad['jan@example.test']['msg'] ?? '', 'portal.err.bad_credentials') && count(array_unique(array_map('serialize', $bad))) === 1,
    'the right password of a mailbox, an unknown address, a wrong password: one and the same answer');
$r = $p->signIn('boss@example.test', Demo::ADMIN_PASSWORD);
eq([$r['redirect'] ?? '', $p->req('GET', '/panel/index.php')['code']], ['panel/index.php', 200], 'an administrator with a mailbox: straight in, no tiles');
eq($p->page('/panel/index.php')['code'] === 200 ? substr_count($p->page('/panel/index.php')['body'], 'https://' . WEBMAIL) > 0 : false, true, 'the panel links to the webmail at its address');
ok(!str_contains($p->req('POST', '/portal.php?page=profile', ['email' => 'jan@example.test', '_csrf' => $p->csrf])['headers'], 'aspen-config'), 'no mail profile from here');

group('wpisy dla Fail2Ban: jeden na każde złe hasło');
$sys->calls('syslog');
$c = $at($prod, PANEL, '203.0.113.31');
$c->signIn(Demo::ADMIN, 'zle-haslo');
$c = $at($prod, PANEL, '2001:db8::31');
$c->signIn('Nikt@Example.test', 'zle-haslo');
eq($sys->calls('syslog'), ['auth-failure ip=203.0.113.31 kind=admin user=solo%40example.test', 'auth-failure ip=2001:db8::31 kind=webmail user=nikt%40example.test'],
    'address, kind and account in one line each');
$c = $at($prod, PANEL, '203.0.113.32');
$c->signIn(Demo::ADMIN, Demo::ADMIN_PASSWORD);
$c->page('/panel/index.php');
eq($sys->calls('syslog'), [], 'the right password writes nothing');
$c->panel(['delete_user_confirm' => '1', 'delete_user_id' => (string) $db->value("SELECT id FROM virtual_users WHERE email = 'user05@example.test'"), 'delete_user_email' => 'user05@example.test', 'admin_confirm_password' => 'zle']);
eq($sys->calls('syslog'), ['reauth-failure ip=203.0.113.32 kind=admin user=solo%40example.test'], 'a wrong password in the panel is another kind of line, which Fail2Ban does not count');
$db->exec("INSERT INTO ip_blocks (ip, until_ts, reason) VALUES (?, NOW() + INTERVAL 1 HOUR, 'x')", [inet_pton('203.0.113.33')]);
$c = $at($prod, PANEL, '203.0.113.33');
$c->signIn(Demo::ADMIN, 'zle-haslo');
eq($sys->calls('syslog'), [], 'an address the portal has banned: refused before the password');

group('ustawienia programu pocztowego');
$w    = $at($site, WEBMAIL);
$page = $w->page('/portal.php?page=settings');
ok($page['code'] === 200 && substr_count($page['body'], 'mail.example.test') >= 2 && str_contains($page['body'], '993') && str_contains($page['body'], '465'), 'server name and ports');
$w->csrf = preg_match('/name="_csrf" value="([^"]+)"/', $page['body'], $m) === 1 ? $m[1] : '';
$profile = static fn(array $post): array => $w->req('POST', '/portal.php?page=profile', $post);
$r   = $profile(['email' => 'Jan@Example.test', '_csrf' => $w->csrf]);
$xml = @simplexml_load_string($r['body']);
ok(str_starts_with((string) Client::header($r, 'Content-Type'), 'application/x-apple-aspen-config') && $xml !== false, 'the profile for an iPhone is well-formed XML');
ok(str_contains($r['body'], '<string>jan@example.test</string>') && str_contains($r['body'], '<integer>993</integer>') && str_contains($r['body'], '<string>mail.example.test</string>') && !str_contains($r['body'], 'Password</key>' . "\n\t\t\t<string>"),
    '... with the address, server and port, without a password');
eq($profile(['email' => 'jan@example.test', '_csrf' => $w->csrf])['body'], $r['body'], '... always the same for one address: installing it again replaces it');
foreach (['no token' => ['email' => 'jan@example.test'], 'not an address' => ['email' => 'x</string>', '_csrf' => $w->csrf], 'too long' => ['email' => str_repeat('a', 100) . '@example.test', '_csrf' => $w->csrf]] as $what => $post) {
    ok($to($profile($post)) === 'portal.php?page=settings', "$what: back to the page");
}
eq($to($w->req('GET', '/portal.php?page=profile')), 'portal.php?page=settings', 'opened as a link: back to the page');

group('zasady i pomoc wpisane przez administratora');
eq(preg_match('/id="textTitle"/', $w->page('/portal.php?page=rules')['body']), 0, 'no rules: the ordinary page');
$db->set(['rules_text.pl' => "Logi {logs_days} dni.\n<script>alert(1)</script>", 'rules_text.en' => '', 'log_retention_days' => '180']);
$page = $w->page('/portal.php?page=rules')['body'];
ok(str_contains($page, 'Logi 180 dni.<br />') && str_contains($page, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'rules: numbers filled in, text only');
ok(str_contains($w->page('/portal.php?page=rules&lang=en')['body'], 'Logi 180 dni.'), 'no English text: the one in the language of the site');

finish();
