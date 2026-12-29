<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$site  = Demo::serve();
$db    = $site->db;
$count = $db->count(...);

group('panel: CSRF, zapisy przez fetch, wartości po normalizacji');
$p    = $site->admin();
$page = $p->page('/panel/index.php?tab=users');
ok($page['code'] === 200 && strlen($p->csrf) === 64, 'strona panelu + token CSRF');
ok(preg_match('/<section id="users" class="tab-content active"/', $page['body']) === 1
    && preg_match('/id="tab-users"[^>]*aria-selected="true"/', $page['body']) === 1, '?tab=users: serwer od razu renderuje właściwą zakładkę');
ok(str_contains($page['body'], 'data-id="') && str_contains($page['body'], strtr(say('panel.users.total'), [':n' => '29'])), 'pierwsza strona kont jest w HTML (bez pustej tabeli i doładowania)');
$nine   = static fn(): int => $db->count("SELECT COUNT(*) FROM app_settings WHERE k = 'admin_lock_threshold' AND v = '9'");
$before = $nine();
$form   = ['update_security' => '1', 'admin_lock_threshold' => '9', 'admin_lock_minutes' => '50'];
$r = $p->panel($form, false);
ok($r['code'] === 403 && ($r['json']['csrf'] ?? false) === true && ($r['json']['ok'] ?? true) === false, 'brak tokenu: 403 JSON {csrf:true}');
$r = $p->panel($form + ['_csrf' => str_repeat('0', 64)], false);
ok($r['code'] === 403 && ($r['json']['csrf'] ?? false) === true, 'zły token: 403 JSON {csrf:true}');
eq($nine(), $before, '... nic nie zapisano');
$r = $p->panel(['admin_lock_threshold' => '0', 'admin_lock_minutes' => '99999999'] + $form);
$j = $r['json'] ?? [];
ok($r['code'] === 200 && ($j['ok'] ?? false) === true && ($j['msg'] ?? '') !== '' && ($j['error'] ?? 'x') === '', 'zapis: 200 JSON ok + komunikat z serwera');
eq($j['values'] ?? null, ['admin_lock_threshold' => '1', 'admin_lock_minutes' => '43200'], 'values = to, co naprawdę zapisano (przycięte do granic)');
$j = $p->panel(['admin_lock_threshold' => '50', 'admin_lock_minutes' => '15'] + $form)['json'] ?? [];
ok(($j['ok'] ?? true) === false && ($j['reauth'] ?? false) === true && $db->setting('admin_lock_threshold') === '1', 'looser limits ask for the administrator\'s password first and save nothing');
$j = $p->panel(['admin_lock_threshold' => '50', 'admin_lock_minutes' => '15', 'admin_confirm_password' => Demo::ADMIN_PASSWORD] + $form)['json'] ?? [];
ok(($j['ok'] ?? false) === true && $db->setting('admin_lock_threshold') === '50', '... the same form with the password is saved');
$j = $p->panel(['update_settings' => '1', 'deleted_name_hold_days' => '99999', 'reserved_local_parts' => "Foo, BAR\nzły", 'mailbox_quota_value' => '2048',
                'mailbox_quota_unit' => 'MiB', 'ip_max_accounts' => '0', 'ip_window_hours' => '24', 'ip_total_limit' => '5', 'daily_send_limit' => '33'])['json'] ?? [];
$v = $j['values'] ?? [];
ok(($v['deleted_name_hold_days'] ?? '') === '3650' && ($v['reserved_local_parts'] ?? '') === 'foo,bar' && ($v['ip_max_accounts'] ?? '') === '1'
    && ($v['mailbox_quota_value'] ?? '') === '2' && ($v['mailbox_quota_unit'] ?? '') === 'GiB' && ($v['apply_quota_to_all'] ?? null) === false
    && ($v['recaptcha_secret_key'] ?? null) === '', 'ustawienia: wartości po normalizacji wracają do formularza (' . json_encode($j) . ')');
$r = $p->panel(['cos_nieznanego' => '1']);
ok(($r['json']['ok'] ?? true) === false && says($r['json']['error'] ?? '', 'msg.common.unknown_op'), 'nieznana operacja: błąd, nie cichy sukces');
$r = $p->req('POST', '/panel/index.php', ['update_security' => '1', 'admin_lock_threshold' => '49', 'admin_lock_minutes' => '16', '_csrf' => $p->csrf, '_tab' => 'security']);
ok($r['code'] === 302 && str_contains($r['headers'], 'index.php?tab=security'), 'bez JavaScriptu (bez _ajax): POST + przekierowanie na ?tab=');
$r = $p->req('POST', '/panel/index.php', ['cos_nieznanego' => '1', '_csrf' => $p->csrf, '_tab' => '//evil.example/']);
ok(preg_match('~^Location: index\.php\?tab=settings\s*$~mi', $r['headers']) === 1, '... an unknown tab goes to the first one, never into the address');
$s = $p->get('/panel/index.php?ajax_stats=1')['json'] ?? [];
ok(($s['ok'] ?? false) === true && ($s['users'] ?? 0) === 29 && isset($s['today'], $s['pending']) && !isset($s['banned_ips']), 'ajax_stats: liczniki (bez fail2ban)');
$u = $p->get('/panel/index.php?ajax_fetch_users=1&page=2&per=10')['json'] ?? [];
ok(($u['page'] ?? 0) === 2 && substr_count((string) ($u['html'] ?? ''), '<tr data-id=') === 10 && str_contains((string) ($u['pagination'] ?? ''), 'aria-current="page"'),
    'lista kont: strona 2 po 10, paginacja z aria-current');

group('panel: nazwy zarezerwowane, alias i wyjście z niego');
$chk = static fn(string $local): array => $p->get('/panel/index.php?ajax_check_user=1&domain=example.test&local=' . rawurlencode($local))['json'] ?? [];
$a = $chk('postmaster');
ok(($a['status'] ?? '') === 'alias' && ($a['override'] ?? true) === false && ($a['aliases'][0]['destination'] ?? '') === 'jan@example.test'
    && says($a['detail'] ?? '', 'msg.name.alias_detail'), 'postmaster@ (alias): niedostępne, zgoda nie pomaga, podany cel aliasu i wyjaśnienie');
$b = $chk('admin');
ok(($b['status'] ?? '') === 'reserved' && ($b['override'] ?? false) === true && says($b['detail'] ?? '', 'msg.name.why_ca'), 'admin@: zarezerwowane, zgoda możliwa, wyjaśnienie (urzędy certyfikacji)');
$b = $chk('foo');
ok(($b['status'] ?? '') === 'reserved' && says($b['detail'] ?? '', 'msg.name.why_list'), 'foo@ z listy w Ustawieniach: powód wskazuje listę');
eq($chk('jan')['status'] ?? '', 'taken', 'jan@: istniejące konto');
eq($chk('nowy.ktos')['status'] ?? '', 'free', 'wolna nazwa');
ok(($chk('-zla')['ok'] ?? true) === false, 'zły kształt nazwy: ok=false');
$new = static fn(string $local, bool $consent): array => $p->panel(['create_user' => '1', 'nu_local' => $local, 'nu_domain' => 'example.test',
    'nu_password' => 'Zielona-Chmura-77!', 'nu_password2' => 'Zielona-Chmura-77!', 'nu_quota_value' => '10', 'nu_quota_unit' => 'MiB']
    + ($consent ? ['nu_allow_reserved' => '1', 'admin_confirm_password' => Demo::ADMIN_PASSWORD] : []))['json'] ?? [];
$r = $new('postmaster', true);
ok(($r['ok'] ?? true) === false && says($r['error'] ?? '', 'msg.name.alias') && ($r['data']['name']['status'] ?? '') === 'alias',
    'załóż postmaster@ ZE zgodą: odmowa (alias), odpowiedź niesie ocenę nazwy dla okna');
$aliasId = (int) ($a['aliases'][0]['id'] ?? 0);
$r = $p->panel(['delete_alias' => '1', 'alias_id' => (string) $aliasId, 'alias_source' => 'inny@example.test'])['json'] ?? [];
ok(($r['ok'] ?? true) === false && $count('SELECT COUNT(*) FROM virtual_aliases WHERE id = ?', [$aliasId]) === 1, 'usuń alias z niezgodnym adresem: odmowa, alias zostaje');
$r = $p->panel(['delete_alias' => '1', 'alias_id' => (string) $aliasId, 'alias_source' => 'Postmaster@Example.test'])['json'] ?? [];
ok(($r['ok'] ?? false) === true && $count('SELECT COUNT(*) FROM virtual_aliases WHERE id = ?', [$aliasId]) === 0, 'usuń alias: ok, wiersz usunięty');
eq($count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'DELETE_ALIAS' AND details LIKE '%postmaster@example.test%jan@example.test%'"), 1, '... pełny wiersz aliasu w dzienniku audytowym');
$a = $chk('postmaster');
ok(($a['status'] ?? '') === 'reserved' && ($a['override'] ?? false) === true, 'po usunięciu aliasu postmaster@ jest "tylko" zarezerwowane (zgoda możliwa)');
$r = $new('postmaster', false);
ok(($r['ok'] ?? true) === false && says($r['error'] ?? '', 'msg.users.need_consent'), 'bez zgody: odmowa z prośbą o zgodę');
$r = $new('postmaster', true);
ok(($r['ok'] ?? false) === true && in_array('users', $r['refresh'] ?? [], true) && in_array('stats', $r['refresh'] ?? [], true) && ($r['data']['id'] ?? 0) > 0,
    'ze zgodą: konto utworzone; refresh users + stats; id nowego wiersza');
$entry = (string) $db->value("SELECT details FROM admin_audit_logs WHERE action_type = 'CREATE_USER' AND details LIKE '%postmaster@example.test%'");
ok(says($entry, 'audit.create_user_override'), '... zgoda zapisana w dzienniku');

group('panel: błędne hasło przy potwierdzaniu — dziennik audytowy i koniec sesji po limicie');
$victim = $count("SELECT id FROM virtual_users WHERE email = 'user01@example.test'");
$del = static fn(Client $c, string $pass): array => $c->panel(['delete_user_confirm' => '1', 'delete_user_id' => (string) $victim,
    'delete_user_email' => 'user01@example.test', 'admin_confirm_password' => $pass]);
$r = $del($p, 'zle-haslo');
ok(($r['json']['ok'] ?? true) === false && says($r['json']['error'] ?? '', 'msg.reauth.bad_pass_left') && ($r['json']['values']['admin_confirm_password'] ?? null) === '',
    'złe hasło: odmowa, ile prób zostało, pole hasła czyszczone');
eq($count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'REAUTH_FAILED' AND admin_email = 'solo@example.test' AND details LIKE '%user01@example.test%'"), 1,
    'REAUTH_FAILED w dzienniku audytowym (z kontem, którego dotyczyło)');
eq($count('SELECT COUNT(*) FROM virtual_users WHERE id = ?', [$victim]), 1, '... konto NIE usunięte');
$r = $p->panel(['change_password' => '1', 'current_password' => 'tez-zle', 'new_password' => 'Zielona-Chmura-77!', 'confirm_password' => 'Zielona-Chmura-77!'])['json'] ?? [];
ok(($r['ok'] ?? true) === false && $count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'REAUTH_FAILED' AND details LIKE ?", ['%' . say('audit.reauth_what_password') . '%']) === 1,
    'złe obecne hasło przy zmianie hasła: też REAUTH_FAILED');
$del($p, 'zle-3');
$del($p, 'zle-4');
$r = $del($p, 'zle-5');
ok($r['code'] === 403 && ($r['json']['auth'] ?? false) === true, 'piąty błąd w tej sesji: sesja zakończona (403 {auth:true})');
eq($count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'REAUTH_LOCKOUT'"), 1, 'REAUTH_LOCKOUT w dzienniku');
eq($p->get('/panel/index.php?ajax_stats=1')['code'], 403, 'po zakończeniu sesji panel odpowiada 403');
eq($count('SELECT COUNT(*) FROM virtual_users WHERE id = ?', [$victim]), 1, 'konto nadal istnieje');
$p = $site->admin();
$j = $del($p, Demo::ADMIN_PASSWORD)['json'] ?? [];
ok(($j['done'] ?? false) === true && in_array('users', $j['refresh'] ?? [], true) && says($j['msg'] ?? '', 'msg.users.deleted')
    && $count('SELECT COUNT(*) FROM virtual_users WHERE id = ?', [$victim]) === 0, 'poprawne hasło: konto usunięte (done + refresh users)');
ok(($j['ok'] ?? true) === false && says($j['error'] ?? '', 'cmd.mailbox_not_moved_no_sudo') && says($j['error'] ?? '', 'msg.users.files_left_held'), 'tryb dev bez skryptu: widoczny błąd o plikach (nie przeniesione do kwarantanny)');
$quota = static fn(int $id, string $value): array => $p->panel(['update_user_quota' => '1', 'user_id' => (string) $id, 'user_quota_value' => $value, 'user_quota_unit' => 'GiB', 'user_send_limit' => ''])['json'] ?? [];
$r = $quota($victim, '1');
ok(($r['ok'] ?? true) === false && in_array('users', $r['refresh'] ?? [], true), 'quota usuniętego konta: błąd + odśwież listę (nie cichy sukces)');
$uid = $count("SELECT id FROM virtual_users WHERE email = 'user02@example.test'");
$r = $quota($uid, '2');
ok(($r['ok'] ?? false) === true && ($r['data']['id'] ?? 0) === $uid && $count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'USER_QUOTA'") === 1,
    'zmiana quoty: ok, id wiersza do podświetlenia, wpis USER_QUOTA w dzienniku');

finish();
