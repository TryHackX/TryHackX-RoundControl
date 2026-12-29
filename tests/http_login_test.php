<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$site    = Demo::serve();
$db      = $site->db;
$count   = $db->count(...);
$adminPw = Demo::ADMIN_PASSWORD;
$mailPw  = Demo::MAILBOX_PASSWORD;

group('portal: do poprawnego hasła odpowiedź nie zależy od konta');
$norm = static function (array $r, string $email): string {
    $s = str_replace([$email, json_encode($email)], 'X', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    return (string) preg_replace('~(class=\\\\"avatar\\\\"[^>]*>)[^<]*~', '$1A', $s);
};
$id = $bad = $codes = [];
foreach (['nikt-taki@example.test', 'jan@example.test', 'boss@example.test', 'solo@example.test', 'chef@example.test'] as $email) {
    $c = $site->client();
    $codes[] = $c->page('/portal.php')['code'];
    $r1 = $c->req('POST', '/portal.php', ['ajax_action' => 'check_identity', 'email' => $email, '_csrf' => $c->csrf], ['X-Requested-With: fetch']);
    $id[]  = [$r1['code'], $norm($r1['json'] ?? [], $email), preg_match_all('/^Set-Cookie:/mi', $r1['headers'])];
    $r2 = $c->req('POST', '/portal.php', ['ajax_action' => 'perform_login', 'password' => 'zle-haslo-xyz', '_csrf' => $c->csrf], ['X-Requested-With: fetch']);
    $bad[] = [$r2['code'], json_encode($r2['json'], JSON_UNESCAPED_UNICODE), preg_match_all('/^Set-Cookie:/mi', $r2['headers'])];
}
eq(array_unique($codes), [200], 'portal.php: 200 dla każdego');
ok(count(array_unique(array_map('serialize', $id))) === 1, 'krok "adres": identyczny kod, JSON (po podmianie adresu) i ciasteczka dla nieistniejącego / zwykłego / admina / admina bez skrzynki');
ok(str_contains($id[0][1], 'inpPassword') && !str_contains($id[0][1], 'name=\"target\"') && !str_contains($id[0][1], 'tileAdmin'),
    'ekran hasła: tylko hasło, bez wyboru usługi');
ok(count(array_unique(array_map('serialize', $bad))) === 1, 'złe hasło: identyczna odpowiedź dla wszystkich (' . $bad[0][1] . ')');
ok(says($bad[0][1], 'portal.err.bad_credentials') && str_contains($bad[0][1], '"reset":true'), 'złe hasło: komunikat ogólny + powrót do adresu');
eq($count("SELECT COUNT(*) FROM throttle_events WHERE kind IN ('admin','webmail') AND ip = ?", [inet_pton('127.0.0.1')]), 5, 'każda zła próba zapisana w limiterze (5 kont = 5 zdarzeń)');
eq($count('SELECT COUNT(*) FROM admin_login_attempts WHERE success = 0'), 3, 'dziennik prób admina: tylko adresy administratorów (boss, solo, chef)');

group('portal: poprawne hasło — kafelki tylko dla administratora ze skrzynką');
[, $r] = $site->login('jan@example.test', $mailPw);
eq($r['redirect'] ?? '', './?_task=mail', 'zwykłe konto: prosto do webmaila');
[$cs, $r] = $site->login('solo@example.test', $adminPw);
eq($r['redirect'] ?? '', 'panel/index.php', 'administrator bez skrzynki: prosto do panelu');
eq($cs->req('GET', '/panel/index.php')['code'], 200, '... i sesja panelu działa');
[$cb, $r] = $site->login('boss@example.test', $adminPw);
ok(($r['step'] ?? '') === 'choose' && str_contains($r['html'] ?? '', 'tileWebmail') && str_contains($r['html'] ?? '', 'tileAdmin')
    && !preg_match('/id="tileWebmail"[^>]*disabled/', $r['html'] ?? ''), 'admin ze skrzynką (to samo hasło): dwa aktywne kafelki');
ok(strlen($r['choice_key'] ?? '') >= 40 && ($r['redirect'] ?? '') === '', '... klucz dla kafelka Webmail dostaje tylko przeglądarka; bez przekierowania');
$r = $cb->portal('choose_target', ['target' => 'webmail', 'key' => 'zly-klucz']);
ok(empty($r['ok']) && !empty($r['reset']), 'kafelek Webmail ze złym kluczem: odmowa i powrót do adresu');
$r = $cb->portal('choose_target', ['target' => 'admin']);
ok(empty($r['ok']) && !empty($r['reset']), '... a wybór po nieudanym jest już nieważny (jednorazowy)');
eq($cb->req('GET', '/panel/index.php')['code'], 302, '... po haśle administratora, bez wyboru kafelka, sesji panelu nie ma');
[$cb, ] = $site->login('boss@example.test', $adminPw);
eq($cb->portal('choose_target', ['target' => 'admin'])['redirect'] ?? '', 'panel/index.php', 'kafelek Panel Admina: wejście do panelu');
eq($cb->req('GET', '/panel/index.php')['code'], 200, '... sesja panelu działa');
[$cb, $r] = $site->login('boss@example.test', $adminPw);
$tile = ['target' => 'webmail', 'key' => (string) $r['choice_key']];
eq($cb->portal('choose_target', $tile)['redirect'] ?? '', './?_task=mail', 'kafelek Webmail z kluczem: wejście do webmaila');
$r = $cb->portal('choose_target', $tile);
ok(empty($r['ok']) && !empty($r['reset']), '... ponowne użycie tego samego wyboru: odmowa');
eq($cb->req('GET', '/panel/index.php')['code'], 302, '... bez sesji panelu (wybrano webmail)');
[, $r] = $site->login('chef@example.test', $adminPw);
ok(($r['step'] ?? '') === 'choose' && preg_match('/id="tileWebmail"[^>]*disabled/', $r['html'] ?? '') === 1
    && ($r['choice_key'] ?? 'x') === '' && str_contains($r['html'] ?? '', 'choiceNote'), 'admin z INNYM hasłem skrzynki: kafelek Webmail wyłączony z wyjaśnieniem, bez klucza');
[, $r] = $site->login('chef@example.test', $mailPw);
eq($r['redirect'] ?? '', './?_task=mail', 'ten sam admin hasłem SKRZYNKI: prosto do webmaila (bez kafelków)');
[, $r] = $site->login('prefixed@example.test', $adminPw);
ok(($r['step'] ?? '') === 'choose' && strlen($r['choice_key'] ?? '') >= 40, 'hash skrzynki z prefiksem {SHA512-CRYPT}: rozpoznany, kafelek Webmail aktywny');
$c = $site->client();
$c->page('/portal.php');
$c->portal('check_identity', ['email' => 'jan@example.test']);
$c->portal('cancel_login');
$r = $c->portal('perform_login', ['password' => $mailPw]);
ok(empty($r['ok']) && !empty($r['reset']), '"Wróć" zapomina rozpoczęte logowanie (hasło po nim: od nowa)');
$r = $c->req('POST', '/portal.php', ['ajax_action' => 'check_identity', 'email' => 'jan@example.test'], ['X-Requested-With: fetch'])['json'] ?? [];
ok(empty($r['ok']) && empty($r['html']) && says($r['msg'] ?? '', 'portal.err.csrf'), 'portal bez tokenu CSRF: odmowa');
eq($r['csrf'] ?? '', $c->csrf, '... odpowiedź niesie aktualny token tej sesji, strona wysyła formularz jeszcze raz');
eq($count('SELECT COUNT(*) FROM admin_login_attempts WHERE success = 1'), 2, 'udane wejścia do PANELU zapisane (solo, boss); webmail z kafelka i hasło skrzynki — nie');

group('panel: bez sesji — przekierowanie albo JSON 403 (nigdy strona portalu w odpowiedzi fetch)');
$anon = $site->client();
$r = $anon->req('GET', '/panel/index.php');
ok($r['code'] === 302 && str_contains($r['headers'], 'portal.php'), 'GET panelu: 302 do portalu');
foreach (['/panel/index.php?ajax_stats=1', '/panel/index.php?ajax_fetch_users=1', '/panel/index.php?ajax_user_ips=1&id=1'] as $u) {
    $r = $anon->req('GET', $u);
    ok($r['code'] === 403 && ($r['json']['auth'] ?? false) === true, "GET $u: 403 JSON {auth:true}");
}
$r = $anon->panel(['update_security' => '1', 'admin_lock_threshold' => '9'], false);
ok($r['code'] === 403 && ($r['json']['auth'] ?? false) === true && ($r['json']['ok'] ?? true) === false, 'POST zapisu bez sesji: 403 JSON {auth:true}');

finish();
