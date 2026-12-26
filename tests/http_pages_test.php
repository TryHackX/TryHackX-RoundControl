<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Panel\Quota;

$site = Demo::serve();
$db   = $site->db;
bootApp($db->env());
$p    = $site->admin();

group('stopka — numer wersji tylko w panelu, nigdy na stronie publicznej');
$pub = $site->client()->page('/portal.php');
ok(str_contains($pub['body'], 'TryHackX RoundControl') && str_contains($pub['body'], 'https://github.com/TryHackX/TryHackX-RoundControl'), 'portal: stopka z nazwą i repozytorium');
$verRe = '/(?<![\d.])\d+\.\d+\.\d+(?!\.?\d)/';
preg_match("/define\('APP_VERSION', '([0-9.]+)'\)/", repoFile('app/bootstrap.php'), $vm);
$appVer = $vm[1] ?? 'x.y.z';
ok(!str_contains($pub['body'], $appVer) && !preg_match('/\bv(?:ersion|ersja)?\s*\d+\.\d/i', $pub['body'], $vb) && !preg_match($verRe, $pub['headers'], $vh), 'portal: żadnego numeru wersji w HTML ani nagłówkach'
    . (($vb[0] ?? $vh[0] ?? '') !== '' ? ' — found: ' . ($vb[0] ?? $vh[0]) : ''));
ok(!preg_match('/\?v=\d+\.\d+/', $pub['body']), 'adresy assetów bez numeru wersji (skrót pliku)');
foreach ([['assets/portal.js'], ['assets/portal.css'], panelScripts(), ['assets/panel.css'], ['assets/design-system.css']] as $files) {
    ok(!preg_match($verRe, implode("\n", array_map('repoFile', $files))), "$files[0] (publiczny): bez numerów wydań w komentarzach");
}
ok(preg_match('/app-footer-version[^>]*>[^<]*' . preg_quote($appVer, '/') . '/', $p->page('/panel/index.php')['body']) === 1, 'panel administratora: wersja w stopce (' . $appVer . ')');

group('rejestracja: lista popularnych haseł dla przeglądarki');
preg_match('/data-pwd-list="([^"]*)"/', $pub['body'], $list);
$url = html_entity_decode($list[1] ?? '');
ok(preg_match('~^assets/common-passwords\.txt\?v=[0-9a-f]{8}$~', $url) === 1 && str_contains($pub['body'], '<li id="reqCommon">') && str_contains($pub['body'], 'assets/password-check.js?v='),
    'the page names the list, the rule and the script');
eq($site->client()->page('/' . $url)['body'], repoFile('assets/common-passwords.txt'), 'the list is a plain file: no PHP and no database behind it');
foreach (['pwd_block_common' => '0', 'registration_mode' => 'closed'] as $key => $value) {
    $was = $db->setting($key);
    $db->set([$key => $value]);
    $page = $site->client()->page('/portal.php')['body'];
    ok(str_contains($page, 'data-pwd-list=""') && !str_contains($page, 'password-check.js'), "$key = $value: nothing to load");
    $db->set([$key => $was]);
}

group('panel: okno nowego konta z jednostką domyślnego limitu');
$nuQuota = static function (string $html): array {
    preg_match('~<select name="nu_quota_unit"[^>]*>(.*?)</select>~s', $html, $sel);
    preg_match_all('~<option value="([^"]*)"\s*(selected)?~', $sel[1] ?? '', $opt, PREG_SET_ORDER);
    preg_match('~<input[^>]*id="nu_quota_value"[^>]*value="([^"]*)"~', $html, $val);
    return [
        array_map(static fn(array $o): string => $o[1], $opt),
        array_values(array_map(static fn(array $o): string => $o[1], array_filter($opt, static fn(array $o): bool => ($o[2] ?? '') !== ''))),
        $val[1] ?? null,
    ];
};
foreach ([2048, 1536] as $defMb) {
    $db->set(['mailbox_default_quota_mb' => $defMb]);
    [$bestValue, $bestUnit] = Quota::toBest($defMb);
    [$units, $selected, $value] = $nuQuota($p->page('/panel/index.php?tab=users')['body']);
    eq($units, ['KiB', 'MiB', 'GiB'], "domyślny limit $defMb MiB: okno nowego konta ma te same jednostki co Ustawienia");
    eq($selected, [$bestUnit], "... wybrana jednostka = Quota::toBest($defMb)[1]");
    eq($value, (string) $bestValue, '... liczba = Quota::toBest()[0]');
    $local = 'nowe.konto.' . $defMb;
    $r = $p->panel(['create_user' => '1', 'nu_local' => $local, 'nu_domain' => 'example.test', 'nu_password' => 'Silne-Haslo-99!',
        'nu_password2' => 'Silne-Haslo-99!', 'nu_quota_value' => (string) $value, 'nu_quota_unit' => $selected[0] ?? ''])['json'] ?? [];
    eq([$r['ok'] ?? null, $db->count('SELECT quota_mb FROM virtual_users WHERE email = ?', [$local . '@example.test'])], [true, $defMb],
        '... konto założone z wartościami okna dostaje dokładnie domyślny limit');
}

group('panel: okna i listy');
$pg = $p->page('/panel/index.php?tab=users')['body'];
ok(str_contains($pg, '<b data-bind="deleted_name_hold_days">' . (int) $db->setting('deleted_name_hold_days') . '</b>'),
    'okno usuwania: dni blokady nazwy z data-bind (zapis Ustawień zmienia tekst bez przeładowania)');
preg_match('~<div id="resetPassModal".*?</form>~s', $pg, $rp);
ok(preg_match('~<input type="password" id="rp_admin_pass" name="admin_confirm_password" required[^>]*autocomplete="current-password"~', $rp[0] ?? '') === 1,
    'reset hasła skrzynki: wymagane pole hasła administratora (current-password) w formularzu resetu');
preg_match('~<div id="addUserModal".*?</form>~s', $pg, $au);
ok(preg_match('~id="nu_admin_wrap" hidden>.*?<input type="password" id="nu_admin_pass" name="admin_confirm_password" disabled~s', $au[0] ?? '') === 1,
    'nowe konto: pole hasła administratora ukryte i wyłączone (wysyłane tylko przy zgodzie na nazwę zarezerwowaną)');
ok(!str_contains($pg, 'fontawesome') && !is_dir(ROOT . '/assets/vendor/fontawesome') && !str_contains($pg, 'data-modal-form') && !str_contains($pg, 'data-reauth-limit'),
    'bez nieużywanego Font Awesome (plik i <link>) i bez martwych atrybutów');
$sortTh = preg_match_all('~<th class="sortable"[^>]*>~', $pg, $thm);
ok($sortTh > 0 && !str_contains(implode('', $thm[0]), 'tabindex') && substr_count($pg, '<button type="button" class="th-sort"') === $sortTh
    && !preg_match('~<button type="button" class="th-sort"(?:(?!</button>).)*<button~s', $pg),
    'nagłówki sortowania: przycisk w komórce (komórka bez fokusu, przycisk wiadomości obok, nie w środku)');
ok(!preg_match('~id="(?:total-results|reg-total|admin-total|audit-total)-text"[^>]*aria-live~', $pg) && str_contains($pg, '<div id="list-status" class="sr-only" role="status"></div>'),
    'sumy list bez aria-live (odświeżenie w tle po zapisie nie jest odczytywane), osobny region statusu');
foreach (['203.0.113.50' => 90, '203.0.113.51' => 5] as $ip => $min) {
    $p->panel(['ban_user_ip' => '1', 'ban_ip' => $ip, 'ban_reason' => '', 'ban_note' => '', 'ban_duration' => (string) $min]);
}
$bans = (string) ($p->get('/panel/index.php?ajax_fetch_bans=1')['json']['html'] ?? '');
[$h, $min] = [preg_quote(say('rows.unit_h')), preg_quote(say('rows.unit_min'))];
ok(preg_match("~\D1 $h (?:29|30) $min~u", $bans) === 1 && preg_match("~[^\d ][ (]*[45] $min~u", $bans) === 1 && !preg_match("~\d(?:$h|$min)~u", $bans),
    'lista blokad: czas do końca w jednym formacie (1 godz. 30 min, 5 min — zawsze ze spacją)');

group('teksty panelu i portalu dla JavaScriptu');
$en = $p->page('/panel/index.php?lang=en')['body'];
ok(str_contains($en, '>' . say('panel.header.logout', 'en') . '</button>') && preg_match('~<a href="\.\./portal\.php" target="_blank" rel="noopener"[^>]*>' . preg_quote(say('panel.session.relogin', 'en')) . '</a>~', $en) === 1,
    'panel po angielsku: wylogowanie w nagłówku, w pasku wygasłej sesji link do logowania w nowej karcie (wpisany tekst zostaje)');
$bridge = static function (string $html): array {
    preg_match('~<script type="application/json" id="i18n-data">(.*?)</script>~s', $html, $m);
    return (array) (json_decode($m[1] ?? '', true)['strings'] ?? []);
};
$js = $bridge($pg);
ok(isset($js['scan.count'], $js['users.page_filter'], $js['users.page_filter_none'], $js['bans.filter_none']) && !isset($js['login.email_required']), 'teksty panelu dla JS: skaner, notki filtrów; bez tekstów portalu');
$js = $bridge($site->client()->page('/portal.php')['body']);
ok(str_contains((string) ($js['net.bad_response'] ?? ''), ':status') && !isset($js['pwd.hide']) && !isset($js['scan.count']),
    'teksty portalu dla JS: błąd odpowiedzi serwera z kodem HTTP; przycisk hasła ma stałą nazwę (bez "Ukryj hasło"); bez tekstów panelu');

group('what the page sends, the panel knows');
$known = static fn(string $list): array => array_keys((new ReflectionClassConstant(App\Panel\PanelController::class, $list))->getValue());
[$acts, $reads] = [array_merge($known('ACTIONS'), ['log_export']), array_merge($known('READS'), ['ajax_csrf'])];
$src = implode("\n", array_map('repoFile', panelScripts()));
preg_match_all('/\bajax_[a-z0-9_]+/', $src, $asked);
preg_match_all('/postFields\(\{\s*([a-z0-9_]+):/', $src, $sent);
eq([array_values(array_diff(array_unique($asked[0]), $reads)), array_values(array_diff(array_unique($sent[1]), $acts))], [[], []], 'every list and every action named in the scripts (' . count($asked[0]) . ' and ' . count($sent[1]) . ')');
preg_match_all('~<form\b[^>]*method="post"[^>]*>(.*?)</form>~is', $pg, $forms);
$lost = [];
foreach ($forms[1] as $f) {
    preg_match_all('/name="([a-z0-9_]+)"/', $f, $names);
    $action = array_values(array_intersect($names[1], $acts));
    if (!str_contains($f, 'name="_csrf"') || (count($action) !== 1 && !str_contains($f, 'class="logout-link"'))) {
        $lost[] = implode(' ', $names[1]);
    }
}
ok(count($forms[1]) > 12, 'forms of the panel found: ' . count($forms[1]));
eq($lost, [], '... each has the token and exactly one action');

group('panel script: modules under one address that changes with their content');
preg_match('~<script type="module" src="\.\./(assets/panel/v-[0-9a-f]{8}/)main\.js"></script>~', $pg, $m);
ok(isset($m[1]), 'the page loads main.js as a module from a versioned folder');
$base = '/' . ($m[1] ?? 'assets/panel/v-00000000/');
$todo = ['main.js'];
$done = $wrong = [];
while ($todo !== []) {
    $file = array_shift($todo);
    $r    = $site->client()->req('GET', $base . $file);
    $done[] = $file;
    if ($r['code'] !== 200 || !str_starts_with((string) Client::header($r, 'Content-Type'), 'text/javascript')) {
        $wrong[] = "$file: $r[code]";
        continue;
    }
    preg_match_all('~^\s*(?:import|export)\b[^;\'"]*[\'"]\./([a-z-]+\.js)[\'"]~m', $r['body'], $i);
    $todo = array_merge($todo, array_diff(array_unique($i[1]), $done, $todo));
}
eq($wrong, [], 'every module of the import chain answers 200 as text/javascript (' . count($done) . ' files)');
sort($done);
eq($done, array_map('basename', panelScripts()), 'and no file in assets/panel/ is left out of the chain');
ok(preg_match('~^RewriteRule \^v-\[0-9a-f\]\{8\}/\(\[a-z-\]\+\\\.js\)\$ \$1 \[L\]$~m', repoFile('assets/panel/.htaccess')) === 1, 'assets/panel/.htaccess maps the versioned folder to the real one');
phpLogErrors();
ok(Suite::$seenErrors === [], 'serwer: brak ostrzeżeń PHP w tej grupie');

finish();
