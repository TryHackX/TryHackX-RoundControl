<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$site  = Demo::serve();
$db    = $site->db;
$count = $db->count(...);

group('przechowywanie logów — ustawienie, "Wyczyść teraz" (sesja + CSRF), notki pod tabelami, przebieg raz na dobę');
$p = $site->admin();
ok((int) $db->setting('log_retention_last_run') > time() - 3600, 'automatyczny przebieg po pierwszych żądaniach (znacznik ostatniego sprzątania ustawiony)');
eq($count("SELECT COUNT(*) FROM app_settings WHERE k = 'log_retention_last_result'"), 1, '... i wynik zapisany (bez crona, przy okazji żądania)');
$r = $site->client()->panel(['log_cleanup_now' => '1'], false);
ok($r['code'] === 403 && ($r['json']['auth'] ?? false) === true, '"Wyczyść teraz" bez sesji: 403 {auth}');
$r = $p->panel(['log_cleanup_now' => '1'], false);
ok($r['code'] === 403 && ($r['json']['csrf'] ?? false) === true, '"Wyczyść teraz" bez tokenu CSRF: 403 {csrf}');
$old   = static fn(string $what, int $days) => $db->exec("INSERT INTO admin_audit_logs (admin_email, ip, action_type, details, created_at) VALUES ('x@example.test', ?, ?, '', NOW() - INTERVAL ? DAY)", [inet_pton('203.0.113.1'), $what, $days]);
$left  = static fn(string $what): int => $db->count('SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = ?', [$what]);
$clean = static fn(array $more = []): array => $p->panel(['log_cleanup_now' => '1'] + $more)['json'] ?? [];
$old('ANCIENT', 500);
$r = $clean();
ok(($r['ok'] ?? true) === false && ($r['confirm'] ?? false) === true && says($r['data']['confirm_text'] ?? '', 'msg.retention.clean_text') && $left('ANCIENT') === 1,
    'there is something to delete: asks first, with the number, and deletes nothing yet');
$r = $clean(['confirmed' => '1']);
ok(($r['ok'] ?? false) === true && says($r['msg'] ?? '', 'msg.retention.cleaned') && in_array('audit', $r['refresh'] ?? [], true)
    && says($r['data']['retention_last'] ?? '', 'panel.retention.last'), '"Wyczyść teraz": usuwa stary wpis, podaje liczby, odświeża dziennik (' . ($r['msg'] ?? '') . ')');
eq($left('ANCIENT'), 0, '... wpis sprzed 500 dni usunięty');
eq($count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'LOG_RETENTION' AND admin_email = 'solo@example.test'"), 1, '... jeden wpis audytu z liczbami');
$save = static fn(string $days, array $more = []): array => $p->panel(['log_retention_save' => '1', 'log_retention_days' => $days] + $more)['json'] ?? [];
$r = $save('12');
ok(($r['ok'] ?? true) === false && $db->setting('log_retention_days') !== '12', 'okres spoza listy (12 dni): odmowa');
$old('D200', 200);
$r = $save('180');
ok(($r['ok'] ?? true) === false && ($r['confirm'] ?? false) === true && $db->setting('log_retention_days') === '365', 'a shorter period that would delete entries: asks first');
$r = $save('180', ['confirmed' => '1']);
ok(($r['ok'] ?? false) === true && ($r['values']['log_retention_days'] ?? '') === '180' && str_contains((string) ($r['data']['retention_note'] ?? ''), '180'),
    'zapis 180 dni: wartość i nowa notka pod tabelami w odpowiedzi');
$pg = $p->page('/panel/index.php?tab=logs')['body'];
ok(str_contains($pg, 'log-retention-note') && str_contains($pg, strtr(say('panel.retention.note'), [':days' => '180'])) && str_contains($pg, '<option value="180" selected'),
    'zakładka Logi: notka o okresie nad tabelami; Ustawienia: wybrane 180');
$r = $save('0');
ok(($r['ok'] ?? false) === true && says($r['data']['retention_note'] ?? '', 'panel.retention.note_never'), '"bez limitu": notka mówi o braku limitu');
$old('ANCIENT', 500);
$r = $clean(['confirmed' => '1']);
ok(($r['ok'] ?? false) === true && $left('ANCIENT') === 1, '"bez limitu": "Wyczyść teraz" niczego nie usuwa');

finish();
