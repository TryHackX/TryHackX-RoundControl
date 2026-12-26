<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const POLISH = '/[ąćęłńóśźżĄĆĘŁŃÓŚŹŻ]/u';

$site    = Demo::serve();
$db      = $site->db;
$langDir = tmpDir('lang');
$setting = static fn(string $k): string => (string) $db->setting($k);
$portal  = static fn(array $headers = [], string $query = ''): array => $site->client()->req('GET', '/portal.php' . $query, [], $headers);

group('wybór języka — ?lang, ciasteczko, Accept-Language; angielska wersja bez polskiego');
$c = $site->client();
$r = $c->page('/portal.php?lang=en');
ok(str_contains($r['body'], '<html lang="en">') && preg_match('/^Set-Cookie:\s*lang=en;[^\n]*SameSite=Lax/mi', $r['headers']) === 1
    && preg_match('/^Set-Cookie:\s*lang=en;[^\n]*HttpOnly/mi', $r['headers']) === 1, '?lang=en: strona po angielsku + ciasteczko lang (Lax, HttpOnly)');
ok(!preg_match(POLISH, $r['body']), 'portal po angielsku: ani jednego polskiego znaku (także w tekstach dla JS)');
ok(str_contains($c->page('/portal.php')['body'], '<html lang="en">'), 'ciasteczko: kolejne wejście po angielsku (już od pierwszego bajtu)');
eq($c->portal('check_identity', ['email' => ''])['msg'] ?? '', 'Enter your e-mail address', 'komunikat JSON portalu po angielsku');
ok(str_contains($portal(['Accept-Language: en-GB,en;q=0.9,pl;q=0.5'])['body'], '<html lang="en">'), 'Accept-Language en: po angielsku');
ok(str_contains($portal(['Accept-Language: de-DE,de;q=0.9'])['body'], '<html lang="pl">'), 'Accept-Language bez włączonego języka: domyślny polski');
ok(str_contains($portal(['Cookie: lang=../../etc', 'Accept-Language: en'])['body'], '<html lang="en">'), 'śmieci w ciasteczku: pominięte (dalej Accept-Language)');
ok(str_contains($portal(['Cookie: lang=pl'], '?lang=en')['body'], '<html lang="en">'), '?lang= wygrywa z ciasteczkiem');
$p  = $site->admin();
$pe = $p->page('/panel/index.php?lang=en&tab=settings');
$ui = (string) preg_replace(['~(<tbody id="(?:audit|admin|reg)-logs-tbody">).*?(</tbody>)~s', '~ value="[^"]*"~', '~ data-text="[^"]*"~', '~<!--.*?-->~s'], ['$1$2', '', '', ''], $pe['body']);   // log rows and the sample for each language are data
preg_match_all('/.{0,40}[ąćęłńóśźżĄĆĘŁŃÓŚŹŻ].{0,20}/u', $ui, $plm);
$found = array_map(static fn($s) => ' «' . trim((string) preg_replace('/\s+/', ' ', $s)) . '»', array_slice($plm[0], 0, 8));
ok(str_contains($pe['body'], '<html lang="en">') && !preg_match(POLISH, $ui), 'panel po angielsku: bez polskich znaków poza wpisami dziennika' . implode('', $found));
$words = [];
foreach (['Zapisz', 'Anuluj', 'Wyloguj', 'Ustawienia', 'Brak', 'Zamknij', 'Dodaj', 'Szukaj', 'Odblokuj', 'Zbanuj', 'Konta', 'Hasło', 'Wolne'] as $w) {
    if (preg_match('/>[^<]*\b' . $w . '\b[^<]*</u', $ui)) {
        $words[] = $w;
    }
}
eq($words, [], 'panel po angielsku: bez polskich słów w tekście (także bez ogonków)');
$r = $p->panel(['update_security' => '1', 'max_login_attempts' => '6', 'ban_duration_minutes' => '15'])['json'] ?? [];
ok(($r['ok'] ?? false) === true && ($r['msg'] ?? '') !== '' && !preg_match(POLISH, (string) $r['msg']), 'komunikat zapisu po angielsku (' . ($r['msg'] ?? '') . ')');
$p->page('/panel/index.php?lang=pl');

group('zarządzanie językami — tylko administrator z tokenem; złośliwe pakiety odrzucane');
$op   = static fn(string $op, string $code, array $more = []): array => $p->panel(['lang_op' => $op, 'code' => $code] + $more)['json'] ?? [];
$copy = ['from' => 'en'];
$r = $site->client()->panel(['lang_op' => 'duplicate', 'from' => 'en', 'code' => 'de'], false);
ok($r['code'] === 403 && ($r['json']['auth'] ?? false) === true, 'bez sesji: 403 {auth}');
$r = $p->panel(['lang_op' => 'duplicate', 'from' => 'en', 'code' => 'de'], false);
ok($r['code'] === 403 && ($r['json']['csrf'] ?? false) === true && !is_file("$langDir/de.json"), 'bez tokenu CSRF: 403 {csrf}, nic nie zapisano');
$r = $op('duplicate', '../x', $copy);
ok(($r['ok'] ?? true) === false && glob("$langDir/*") === [], 'kod z "../": odrzucony');
$r = $op('duplicate', 'de', $copy);
ok(($r['ok'] ?? false) === true && is_file("$langDir/de.json") && str_contains((string) ($r['data']['languages_html'] ?? ''), '>DE<'), 'kopia en -> de: plik JSON w katalogu danych, tabela odświeżona');
$enabled = static fn(): array => explode(',', $setting('enabled_languages'));
ok(!in_array('de', $enabled(), true), '... kopia startuje wyłączona');
$d = json_decode((string) file_get_contents("$langDir/de.json"), true);
ok(is_array($d) && ($d['portal.login.next'] ?? '') === 'Next', '... z tekstami języka źródłowego');
ok(($op('duplicate', 'de', $copy)['ok'] ?? true) === false, 'drugi raz ten sam kod: odmowa');
$r = $op('toggle', 'de');
ok(($r['ok'] ?? false) === true && str_contains($portal([], '?lang=de')['body'], '<html lang="de">'), 'włączony de: portal ?lang=de działa');
ok(str_contains((string) ($r['data']['lang_switch_html'] ?? ''), 'hreflang="de"') && str_contains((string) ($r['data']['lang_switch_html'] ?? ''), 'tab=settings')
    && in_array(['de', 'DE — Deutsch'], $r['data']['lang_sources'] ?? [], true), 'odpowiedź niesie nowy przełącznik języka (z de) i listę źródeł — bez przeładowania strony');
$hdr = $p->page('/panel/index.php')['body'];
ok(preg_match('~logout-form.*?</form>\s*(?:<\?php.*?\?>\s*)?<div class="header-tools">\s*<span id="langSwitchSlot"[^>]*>.*?</span>\s*<button[^>]*id="themeToggle"~s', $hdr) === 1, 'w nagłówku Wyloguj, potem język tuż obok przełącznika motywu');
$r = $op('default', 'de');
ok(($r['ok'] ?? false) === true && $setting('default_language') === 'de', 'de jako domyślny');
ok(($op('toggle', 'de')['ok'] ?? true) === false, 'domyślnego nie da się wyłączyć');
ok(($op('delete', 'de')['ok'] ?? true) === false && is_file("$langDir/de.json"), 'domyślnego nie da się usunąć');
$op('default', 'pl');
ok(($op('delete', 'en')['ok'] ?? true) === false, 'wbudowanego (en) nie da się usunąć');
$ex = $p->req('GET', '/panel/index.php?lang_export=de');
ok($ex['code'] === 200 && str_contains($ex['headers'], 'attachment') && (json_decode($ex['body'], true)['portal.login.next'] ?? '') === 'Next', 'pobranie pakietu: JSON jako załącznik');
$ex = $site->client()->req('GET', '/panel/index.php?lang_export=de');
ok($ex['code'] === 302 && !str_contains($ex['body'], 'portal.login.next'), '... bez sesji: nic (przekierowanie do portalu)');

$upload = static fn(string $code, string $content): array => $p->upload(['lang_op' => 'upload', 'code' => $code], 'pack', "$code.json", $content)['json'] ?? [];
$r = $upload('xx', (string) json_encode([
    'portal.title'       => '<script>alert(1)</script>',
    'portal.login.title' => '<img src=x onerror=alert(1)>',
    'portal.login.next'  => '<a href="javascript:alert(1)">x</a>',
    'portal.login.lead'  => '<?php system("id"); ?>',
    'portal.email'       => '<b onclick="x()">E-mail</b>',
    'portal.reg.title'   => 'Rejestracja OK',
    'portal.reg.lead'    => 'Link <a href="https://example.org/">ok</a>',
    'portal.password'    => 5,
    'no.such.key'        => 'x',
]));
$stored = json_decode((string) @file_get_contents("$langDir/xx.json"), true) ?: [];
ok(($r['ok'] ?? false) === true && array_keys($stored) === ['portal.reg.title', 'portal.reg.lead'], 'złośliwy pakiet: zapisane tylko 2 bezpieczne teksty (' . implode(',', array_keys($stored)) . ')');
eq(array_keys($r['data']['dropped'] ?? []), ['portal.title', 'portal.login.title', 'portal.login.next', 'portal.login.lead', 'portal.email', 'portal.password', 'no.such.key'],
    '... odrzucone klucze wymienione w odpowiedzi');
$r = $upload('zz', (string) json_encode(['portal.title' => 'Portal', 'portal.email' => '', 'panel.users.total' => 'Accounts']));
eq([$r['data']['dropped'] ?? null, $r['data']['warnings'] ?? null], [['portal.email' => 'empty'], ['panel.users.total' => 'missing_param']], 'an empty text is dropped, a text without its :n is named: both with the reason');
$r = $upload('zz', '{"portal.title":"Portal 2"}');
ok(($r['confirm'] ?? false) === true && json_decode((string) file_get_contents("$langDir/zz.json"), true)['portal.title'] === 'Portal' && !is_file("$langDir/zz.json.bak"), 'a second file for the same language: asks first, nothing changed yet');
$r = $p->upload(['lang_op' => 'upload', 'code' => 'zz', 'confirmed' => '1'], 'pack', 'zz.json', '{"portal.title":"Portal 2"}')['json'] ?? [];
ok(($r['ok'] ?? false) === true && json_decode((string) file_get_contents("$langDir/zz.json"), true) === ['portal.title' => 'Portal 2']
    && (json_decode((string) @file_get_contents("$langDir/zz.json.bak"), true)['portal.title'] ?? '') === 'Portal', '... after a yes it is replaced, the previous one stays as a copy');
$op('delete', 'zz');
$op('toggle', 'xx');
$xx = $portal([], '?lang=xx')['body'];
ok(!str_contains($xx, 'alert(1)') && !str_contains($xx, 'onerror') && !str_contains($xx, 'system(') && str_contains($xx, 'Rejestracja OK'), 'portal w języku z pakietu: żadnej z wstrzykniętych treści');
foreach ([
    'lista zamiast obiektu'  => '["a","b"]',
    'zagnieżdżony obiekt'    => '{"portal.title":{"x":"y"}}',
    'nie JSON'               => 'portal.title=x',
    'kod PHP'                => '<?php echo 1; ?>',
    'pusty obiekt'           => '{}',
    'same nieznane klucze'   => '{"a.b":"c"}',
] as $label => $body) {
    ok(($upload('yy', $body)['ok'] ?? true) === false && !is_file("$langDir/yy.json"), "pakiet: $label — odrzucony w całości");
}
$r = $upload('yy', '{"portal.title":"' . str_repeat('a', 600 * 1024) . '"}');
ok(($r['ok'] ?? true) === false && str_contains((string) ($r['error'] ?? ''), 'KB') && !is_file("$langDir/yy.json"), 'pakiet ponad limit: odrzucony');
ok(($upload('en', '{"portal.title":"x"}')['ok'] ?? true) === false, 'wgranie na język wbudowany (en): odmowa');
$r = $op('delete', 'xx');
ok(($r['ok'] ?? false) === true && !is_file("$langDir/xx.json") && !in_array('xx', $enabled(), true), 'usunięcie języka dodanego: plik i wpis znikają');
putFile("$langDir/de.json", (string) json_encode(['portal.login.title' => 'Anmelden <script>alert(2)</script>', 'portal.login.next' => '<b onmouseover=alert(2)>Weiter</b>', 'portal.email' => 'E-Mail-Adresse', 'no.such.key' => 'x']));
$de = $portal([], '?lang=de')['body'];
ok(!str_contains($de, 'alert(2)') && !str_contains($de, 'onmouseover') && str_contains($de, 'E-Mail-Adresse') && str_contains($de, say('portal.login.title')),
    'a package changed on the disk behind the panel: only its safe texts are used, the rest comes from the default language');
$op('delete', 'de');
eq($db->count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'LANGUAGE'") >= 8, true, 'operacje na językach w dzienniku audytowym');

group('bez zapisanego języka domyślnego — angielski (świeża instalacja); zapisany pl zostaje polski');
$db->exec("DELETE FROM app_settings WHERE k = 'default_language'");
$fresh = $site->client()->page('/portal.php')['body'];
ok(str_contains($fresh, '<html lang="en">') && str_contains($fresh, 'Sign in'), 'brak default_language: portal po angielsku');
ok(str_contains($portal(['Accept-Language: de-DE,de;q=0.9'])['body'], '<html lang="en">'), '... także dla przeglądarki w niewłączonym języku (de)');
$db->set(['default_language' => 'pl']);
$r = $portal(['Accept-Language: de-DE,de;q=0.9'])['body'];
ok(str_contains($r, '<html lang="pl">') && str_contains($r, 'Logowanie'), 'default_language = pl: portal po polsku');
phpLogErrors();
ok(Suite::$seenErrors === [], 'serwer: brak ostrzeżeń PHP');

finish();
