<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Panel\PanelController;

$sys  = new FakeSystem(tmpDir('system'));
$site = Demo::serve([], ROOT, $sys->prepend());
$db   = $site->db;
bootApp($db->env());

const PORTAL_CSP = "default-src 'self'; script-src 'self'; frame-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; "
    . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
const PANEL_CSP  = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; font-src 'self'; img-src 'self' data:; connect-src 'self'; "
    . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

/** The headers that every answer needs, as one line; '' = all there. */
function missing(array $r, ?string $csp): string
{
    $want = ['X-Frame-Options' => 'DENY', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'strict-origin-when-cross-origin', 'X-Powered-By' => null]
        + ($csp === null ? [] : ['Content-Security-Policy' => $csp]);
    $bad = [];
    foreach ($want as $name => $value) {
        $got = Client::header($r, $name);
        if ($got !== $value) {
            $bad[] = "$name: " . ($got ?? 'none');
        }
    }
    return implode('; ', $bad);
}

group('headers: the exact policy on every kind of answer');
$c = $site->client();
eq(missing($c->page('/portal.php'), PORTAL_CSP), '', 'portal page: scripts from this site only, no inline code, no frames');
eq(missing($c->req('POST', '/portal.php', ['ajax_action' => 'check_identity', 'email' => 'jan@example.test', '_csrf' => $c->csrf], ['X-Requested-With: fetch']), null), '', 'portal answer to a form');
$p = $site->admin();
foreach ([
    'panel page'                       => $p->page('/panel/index.php'),
    'list for the panel'               => $p->get('/panel/index.php?ajax_fetch_users=1'),
    'answer to a panel form'           => $p->panel(['no_such_action' => '1']),
    'form without a token (403)'       => $p->panel(['update_security' => '1'], false),
    'panel without a session (302)'    => $site->client()->req('GET', '/panel/index.php'),
    'list without a session (403)'     => $site->client()->get('/panel/index.php?ajax_stats=1'),
    'logout.php opened as a page'      => $p->req('GET', '/panel/logout.php'),
] as $what => $r) {
    eq(missing($r, PANEL_CSP), '', $what);
}

foreach (['portal' => $site->client()->page('/portal.php'), 'panel' => $p->page('/panel/index.php')] as $what => $r) {
    preg_match_all('~<script\b(?![^>]*\b(?:src=|type="application/json"))[^>]*>|<[a-z][^>]*\son[a-z]+\s*=|(?:href|action)="\s*javascript:~i', $r['body'], $m);
    eq($m[0], [], "$what: no inline script or handler that this policy would silently stop");
}

group('session: cookie flags, a new id at sign-in');
$c = $site->client();
$first = $c->page('/portal.php')['cookies']['mailpanel_sess'] ?? '';
ok(preg_match('/^Set-Cookie: mailpanel_sess=[^;]+; path=\/; HttpOnly; SameSite=Lax$/i', $first) === 1, "the session cookie: whole site, HttpOnly, SameSite=Lax, gone with the browser ($first)");
$before = $c->cookies['mailpanel_sess'];
$token  = $c->csrf;
$c->portal('check_identity', ['email' => Demo::ADMIN]);
eq($c->portal('perform_login', ['password' => Demo::ADMIN_PASSWORD])['redirect'] ?? '', 'panel/index.php', 'administrator signed in');
ok($c->cookies['mailpanel_sess'] !== $before, 'the id from before the password is replaced');
ok(!is_file(tmpDir('sessions') . '/sess_' . $before) && is_file(tmpDir('sessions') . '/sess_' . $c->cookies['mailpanel_sess']), '... and its session is gone from the server');
$old = $site->client();
$old->cookies['mailpanel_sess'] = $before;
eq($old->req('GET', '/panel/index.php')['code'], 302, '... so the old cookie opens nothing');
$c->csrf = $token;
eq($c->panel(['update_security' => '1'])['code'], 403, 'the portal\'s CSRF token does not work in the panel');
$fixed = $site->client();
$fixed->cookies['mailpanel_sess'] = str_repeat('a', 32);
$fixed->page('/portal.php');
ok(($fixed->cookies['mailpanel_sess'] ?? '') !== str_repeat('a', 32), 'an id made up by somebody else is not adopted');
$x = $site->client();
$x->page('/portal.php');
$x->portal('check_identity', ['email' => Demo::ADMIN]);
$set = $x->req('POST', '/portal.php', ['ajax_action' => 'perform_login', 'password' => Demo::ADMIN_PASSWORD, '_csrf' => $x->csrf])['cookies']
    + $site->client()->page('/portal.php?lang=en')['cookies'];
foreach (['mp_target', 'lang'] as $name) {
    $line = $set[$name] ?? '';
    ok(stripos($line, 'HttpOnly') !== false && stripos($line, 'SameSite=Lax') !== false, "the cookie $name: HttpOnly, SameSite=Lax ($line)");
}
$prod = TestServer::start($db, ['APP_ENV' => 'prod']);
$r    = $prod->client()->page('/portal.php');
ok(preg_match('/; secure; HttpOnly; SameSite=Lax$/i', $r['cookies']['mailpanel_sess'] ?? '') === 1, 'outside dev mode the session cookie is Secure');
eq(Client::header($r, 'Strict-Transport-Security'), 'max-age=31536000; includeSubDomains', '... and the browser is told to stay on HTTPS');

group('CSRF: every form of the panel');
$p       = $site->admin();
$actions = array_keys((new ReflectionClassConstant(PanelController::class, 'ACTIONS'))->getValue());
ok(count($actions) > 15 && in_array('delete_user_confirm', $actions, true), 'the list of actions read (' . count($actions) . ')');
$sys->calls();
$now  = $db->fingerprint();
$fill = ['ip' => '203.0.113.77', 'ban_ip' => '203.0.113.77', 'ban_duration' => '60', 'f2b_ip' => '203.0.113.77', 'f2b_jail' => 'dovecot', 'mode' => '3600', 'to_jail' => 'dovecot',
         'admin_lock_threshold' => '1', 'admin_lock_minutes' => '1', 'delete_user_id' => '1', 'delete_user_email' => 'jan@example.test', 'admin_confirm_password' => Demo::ADMIN_PASSWORD,
         'nu_local' => 'intruder', 'nu_domain' => 'example.test', 'nu_password' => 'Zielona-Chmura-77!', 'nu_password2' => 'Zielona-Chmura-77!', 'log_retention_days' => '90'];
$through = [];
foreach (array_merge($actions, ['log_export', 'ajax_scan_ban']) as $a) {
    foreach (['no token' => [], 'a wrong one' => ['_csrf' => str_repeat('0', 64)], 'an array' => ['_csrf' => [$p->csrf]]] as $how => $token) {
        $r = $p->panel([$a => '1'] + $token + $fill, false);
        if ($r['code'] !== 403 || ($r['json']['csrf'] ?? false) !== true || ($r['json']['ok'] ?? true) !== false) {
            $through[] = "$a ($how): " . $r['code'];
        }
    }
}
eq($through, [], 'without the token every action answers 403 {csrf:true}');
$r = $p->req('POST', '/panel/index.php', ['ban_user_ip' => '1', '_tab' => 'bans'] + $fill);
ok($r['code'] === 302 && ($p->session()['flash_error'] ?? '') !== '', 'the same without JavaScript: back to the panel with a message');
eq([$db->fingerprint(), $sys->calls()], [$now, []], '... no table changed, no command ran');
$p->page('/panel/index.php');
eq($p->panel(['update_security' => '1', 'admin_lock_threshold' => '49', 'admin_lock_minutes' => '15'])['json']['ok'] ?? null, true, 'with the token the form works');

group('signing out');
foreach (['a link' => ['GET', []], 'a form without the token' => ['POST', []], 'a form with a wrong token' => ['POST', ['_csrf' => str_repeat('0', 64)]]] as $what => [$method, $post]) {
    $p->req($method, '/panel/logout.php', $post);
    eq($p->req('GET', '/panel/index.php')['code'], 200, "$what does not end the session");
}
$id = $p->cookies['mailpanel_sess'];
$r  = $p->req('POST', '/panel/logout.php', ['_csrf' => $p->csrf]);
ok($r['code'] === 302 && str_contains((string) Client::header($r, 'Location'), 'portal.php'), 'the button (POST with the token): to the sign-in page');
ok(!isset($p->cookies['mailpanel_sess']) && !is_file(tmpDir('sessions') . "/sess_$id"), '... the cookie and the session on the server are gone');

group('the tile after the administrator\'s password has changed meanwhile');
[$c, $r] = $site->login('boss@example.test', Demo::ADMIN_PASSWORD);
eq($r['step'] ?? '', 'choose', 'password accepted, a tile to choose');
$db->exec("UPDATE panel_admins SET pwd_hash = ? WHERE email = 'boss@example.test'", [adminHash('Zielona-Chmura-77!')]);
$r = $c->portal('choose_target', ['target' => 'admin']);
ok(($r['ok'] ?? true) === false && ($r['redirect'] ?? '') === '' && !empty($r['reset']), 'the tile is refused, back to the address');
eq($c->req('GET', '/panel/index.php')['code'], 302, '... and there is no panel session');
[$c, ] = $site->login('boss@example.test', 'Zielona-Chmura-77!');
$db->exec("DELETE FROM panel_admins WHERE email = 'boss@example.test'");
$r = $c->portal('choose_target', ['target' => 'admin']);
ok(($r['ok'] ?? true) === false && !empty($r['reset']), 'the same when the administrator is gone');

group('files that are not pages');
$open = [];
$files = array_merge(glob(ROOT . '/tests/*.php') ?: [], glob(ROOT . '/scripts/*.php') ?: [], glob(ROOT . '/app/cli/*.php') ?: []);
if (PHP_VERSION_ID < 80200) {
    $files = array_filter($files, static fn(string $f): bool => !str_starts_with((string) file_get_contents($f), '#!'));
}
foreach ($files as $f) {
    $path = substr(str_replace('\\', '/', $f), strlen(ROOT));
    $r = $prod->client()->req('GET', $path);
    if ($r['code'] !== 404 || $r['body'] !== '') {
        $open[] = "$path: $r[code], " . strlen($r['body']) . ' bytes';
    }
}
eq($open, [], 'tests, root scripts and command-line jobs answer 404 and nothing else, even without .htaccess (' . count($files) . ' files)');
if (PHP_VERSION_ID < 80200) {
    skip('the test server of PHP 8.1 stops at a #! line', 1);
} else {
    $r = $prod->client()->req('GET', '/install.php');
    ok($r['code'] === 403 && strlen($r['body']) < 200, 'the installer refuses to run in a browser');
}

finish();
