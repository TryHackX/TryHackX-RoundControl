<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Panel\PanelController;

const EVIL = '<b>x</b>"\'';
const SAFE = '&lt;b&gt;x&lt;/b&gt;&quot;&#039;';

$sys = new FakeSystem(tmpDir('system'));
$health = putFile(tmpDir('health') . '/check.json', '{}');
$site   = Demo::serve(['SCAN_TRUSTED_IPS' => '198.51.100.99'], ROOT, $sys->prepend()
    . 'spl_autoload_register(static function (string $c): void { if ($c === "App\\\\System\\\\Health") { require $_SERVER["DOCUMENT_ROOT"] . "/app/src/System/Health.php"; App\System\Health::$file = ' . var_export($health, true) . '; } }, true, true);');
$db = $site->db;
bootApp($db->env());
$p    = $site->admin();
$read = static fn(string $query): array => $p->get('/panel/index.php?' . $query);
$ip   = static fn(string $a): string => (string) inet_pton($a);

$evil = $db->mailbox('zly' . EVIL . '@example.test');
$jan  = (int) $db->value("SELECT id FROM virtual_users WHERE email = 'jan@example.test'");
$db->exec("INSERT INTO admin_audit_logs (admin_email, ip, action_type, details, created_at) VALUES (?, ?, ?, ?, NOW())", ['admin' . EVIL, $ip('203.0.113.71'), 'TYP' . EVIL, 'opis ' . EVIL]);
$db->exec("INSERT INTO admin_login_attempts (ip, username, success, details, created_at) VALUES (?, ?, 0, ?, NOW())", [$ip('203.0.113.72'), 'login' . EVIL, 'powod ' . EVIL]);
$db->exec("INSERT INTO registration_events (ip, email, status, reason, created_at) VALUES (?, ?, 'blocked', ?, NOW()), (?, 'jan@example.test', 'success', '', NOW() - INTERVAL 9 DAY)",
    [$ip('203.0.113.73'), 'rej' . EVIL, 'powod ' . EVIL, $ip('203.0.113.74')]);
$db->exec("INSERT INTO ban_history (ip, jail, reason, source, banned_at) VALUES (?, ?, ?, 'panel', NOW())", [$ip('203.0.113.75'), 'jail' . EVIL, 'powod ' . EVIL]);
$db->exec("INSERT INTO ip_blocks (ip, until_ts, reason) VALUES (?, NOW() + INTERVAL 1 HOUR, ?)", [$ip('203.0.113.76'), 'blok ' . EVIL]);
$db->exec("INSERT INTO pending_accounts (email, password, ip, lang, created_at) VALUES (?, 'SKROT-HASLA', ?, 'pl', NOW())", ['czeka' . EVIL . '@example.test', $ip('203.0.113.77')]);
$sys->state('quarantine', [['usun' . EVIL . '@example.test', '20261201120000', '2048', '1798000000']]);
$sys->state('who', ["jan@example.test\t2\timap" . EVIL . "\t(1 2)\t(203.0.113.78)"]);
putFile($health, (string) json_encode(['at' => time(), 'items' => [['id' => 'x', 'state' => 'warn', 'text' => ['pl' => 'stan ' . EVIL, 'en' => 'x'], 'fix' => 'napraw ' . EVIL]]]));

group('każda lista panelu: tylko dla zalogowanych, dane z bazy i z systemu bez surowego HTML');
$reads = array_keys((new ReflectionClassConstant(PanelController::class, 'READS'))->getValue());
$anon  = $site->client();
$bad   = [];
$asked = array_merge($reads, ['ajax_csrf', 'lang_export']);
foreach ($asked as $name) {
    $r = $anon->get("/panel/index.php?$name=1");
    if ($r['code'] !== 403 || array_keys($r['json'] ?? []) !== ['ok', 'auth', 'error']) {
        $bad[] = "$name: $r[code] $r[body]";
    }
}
eq($bad, [], 'without a session: ' . count($asked) . ' questions answered with 403 and no data');
$bad = [];
foreach ($reads as $name) {
    foreach (['GET' => $read("$name=1"), 'POST' => $p->panel([$name => '1'])] as $method => $r) {
        if ($r['code'] !== 200 || ($r['json'] ?? null) === null || str_contains($r['body'], '<b>x')) {
            $bad[] = "$method $name: $r[code] " . substr($r['body'], 0, 200);
        }
    }
}
eq($bad, [], 'signed in, by GET and POST: valid JSON, no raw <b> from the data');
$shown = [
    'ajax_fetch_users=1&search=zly'            => ['zly' . SAFE . '@example.test'],
    'ajax_fetch_audit_logs=1&search=opis'      => ['admin' . SAFE, 'TYP' . SAFE, 'opis ' . SAFE, '203.0.113.71'],
    'ajax_fetch_admin_logs=1&search=powod'     => ['login' . SAFE, 'powod ' . SAFE, '203.0.113.72'],
    'ajax_fetch_reg_logs=1&search=powod'       => ['rej' . SAFE, 'powod ' . SAFE, '203.0.113.73'],
    'ajax_fetch_history_logs=1&search=powod'   => ['jail' . SAFE, 'powod ' . SAFE, '203.0.113.75'],
    'ajax_fetch_bans=1'                        => ['blok ' . SAFE, '203.0.113.76'],
    'ajax_fetch_pending=1'                     => ['czeka' . SAFE . '@example.test', '203.0.113.77'],
    'ajax_fetch_deleted=1'                     => ['usun' . SAFE . '@example.test', 'data-stamp="20261201120000"'],
    "ajax_connections=1&id=$jan"               => ['IMAP&lt;B&gt;X&lt;/B&gt;&quot;&#039;', '203.0.113.78'],
    'ajax_health=1'                            => ['stan ' . SAFE, 'napraw ' . SAFE],
];
foreach ($shown as $query => $parts) {
    $html = (string) ($read($query)['json']['html'] ?? '');
    $gone = array_values(array_filter($parts, static fn(string $s): bool => !str_contains($html, $s)));
    ok($gone === [] && !preg_match('/<b>x|<B>X/', $html), strtok($query, '=&') . ': shown as text' . ($gone === [] ? '' : ' — missing: ' . implode(', ', $gone) . " in $html"));
}
$page = $p->page('/panel/index.php?tab=logs')['body'];
ok(str_contains($page, 'opis ' . SAFE) && str_contains($page, 'zly' . SAFE . '@example.test') && !str_contains($page, '<b>x') && !str_contains($page, 'SKROT-HASLA'), 'the page itself: the first rows of every list as text, no password hash');

group('dane jednego konta');
$db->exec('INSERT INTO user_login_events (email, ip, created_at) VALUES (?, ?, NOW() - INTERVAL 3 DAY), (?, ?, NOW() - INTERVAL 2 DAY), (?, ?, NOW())',
    ['jan@example.test', $ip('203.0.113.81'), 'jan@example.test', $ip('203.0.113.82'), 'jan@example.test', $ip('203.0.113.83')]);
eq($read("ajax_user_ips=1&id=$jan")['json']['flags'] ?? null, ['reg_ip' => '203.0.113.74', 'first_login_ip' => '203.0.113.81', 'last_login_ip' => '203.0.113.83', 'prev_login_ip' => '203.0.113.82'],
    'ajax_user_ips: registration, first, last and previous sign-in');
eq($read('ajax_user_ips=1&id=999999')['json']['flags'] ?? null, [], '... of an account that does not exist: nothing');
$db->exec("INSERT INTO send_counters (email, day, cnt) VALUES ('jan@example.test', CURDATE(), 7), ('jan@example.test', CURDATE() - INTERVAL 1 DAY, 40)");
$sent = static fn(): array => $read("ajax_sent_today=1&id=$jan")['json'] ?? [];
eq($sent(), ['ok' => true, 'sent' => 7, 'limit' => 50, 'global' => 50, 'individual' => false], 'ajax_sent_today: only today, the common limit');
$db->exec("UPDATE virtual_users SET daily_send_limit = 9 WHERE id = $jan");
eq([$sent()['limit'] ?? null, $sent()['individual'] ?? null], [9, true], '... and the limit of this account');
eq($read('ajax_sent_today=1&id=999999')['json'] ?? null, ['ok' => false], '... of an account that does not exist');
$sys->state('quota', ['jan@example.test' => [512, 1024, 3], 'user01@example.test' => [10, 0, 1]]);
$sys->calls();
$one = (int) $db->value("SELECT id FROM virtual_users WHERE email = 'user01@example.test'");
eq($read("ajax_quota_usage=1&ids=$jan,$one,$jan,999999,x")['json']['usage'] ?? null, [$jan => ['used_kb' => 512, 'limit_kb' => 1024, 'pct' => 50, 'msgs' => 3], $one => ['used_kb' => 10, 'limit_kb' => 0, 'pct' => 0, 'msgs' => 1]],
    'ajax_quota_usage: by account number, once each');
eq(count($sys->calls()), 2, '... Dovecot is asked only about accounts that exist');
$read('ajax_quota_usage=1&ids=' . rawurlencode('jan@example.test; id'));
eq($sys->calls(), [], '... an address or a command in place of the number asks nobody');
eq($read("ajax_delete_info=1&id=$jan")['json'] ?? null, ['ok' => true, 'forwards' => []], 'ajax_delete_info: nothing is forwarded');
$db->alias('jan@example.test', 'dalej@elsewhere.example');
eq($read("ajax_delete_info=1&id=$jan")['json']['forwards'] ?? null, ['jan@example.test → dalej@elsewhere.example'], '... and where mail for the account goes');

group('szukanie w dziennikach');
$search = static fn(string $list, string $q): int => (int) ($read("ajax_fetch_{$list}_logs=1&search=" . rawurlencode($q))['json']['total'] ?? -1);
eq([$search('reg', '203.0.113.73'), $search('reg', 'rej; zablokowane'), $search('reg', 'rej; udane'), $search('admin', 'login; 203.0.113.72'), $search('audit', '%')],
    [1, 1, 0, 1, 0], 'by address, by the words shown in the table, several conditions at once, "%" is a plain character');
$r = $read('ajax_fetch_reg_logs=1&per=10&page=99')['json'] ?? [];
ok(($r['page'] ?? 0) === 1 && ($r['total'] ?? 0) === 2, 'a page past the end is the last one');

group('eksport dziennika do pliku');
$db->exec("INSERT INTO admin_audit_logs (admin_email, ip, action_type, details, created_at) VALUES ('boss@example.test', ?, 'FORMULA', ?, NOW()), ('boss@example.test', ?, 'WIERSZE', ?, NOW())",
    [$ip('203.0.113.84'), '=cmd|/c calc', $ip('2001:db8::84'), "jeden\r\ndwa; \"trzy\""]);
$r = $p->panel(['log_export' => 'audit', 'search' => 'boss']);
ok(str_starts_with((string) Client::header($r, 'Content-Type'), 'text/csv') && preg_match('/^attachment; filename="roundcontrol-audit-\d{8}-\d{6}\.csv"$/', (string) Client::header($r, 'Content-Disposition')) === 1 && Client::header($r, 'Cache-Control') === 'no-store',
    'a CSV file to download, never cached');
$rows = array_map(static fn(string $l): array => str_getcsv($l, ';', '"', ''), array_filter(explode("\n", substr($r['body'], 3))));
eq([substr($r['body'], 0, 3), $rows[0] ?? []], ["\xEF\xBB\xBF", ['created_at', 'admin_email', 'ip', 'action_type', 'details']], 'UTF-8 with a mark for spreadsheets, a line of column names');
$cells = array_column(array_slice($rows, 1), 4, 3);
eq([$cells['FORMULA'] ?? null, $cells['WIERSZE'] ?? null], ["'=cmd|/c calc", 'jeden  dwa; "trzy"'], 'a cell never runs as a formula, a line break stays inside its row');
eq(array_values(array_unique(array_column(array_slice($rows, 1), 1))), ['boss@example.test'], 'only what the search shows');
eq($db->count("SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = 'LOG_EXPORT'"), 1, '... and the export itself is in the audit log');
eq($p->panel(['log_export' => 'virtual_users'])['code'], 404, 'anything but the four lists: 404');

group('skaner dzienników');
$scan = static fn(string $q): array => $p->get('/panel/index.php?ajax_scan=1&' . $q)['json'] ?? [];
$sys->state('scan', ['ssh' => "   3 sshd 203.0.113.91\n  12 sshd 203.0.113.92\n   9 sshd 198.51.100.99\n   5 sshd 127.0.0.1\n 100 <b>x</b> 203.0.113.93\nLOG_FROM 2026-12-18"]);
$sys->calls();
$r = $scan('source=ssh&from=2026-12-01&to=2026-12-20');
eq(array_column($r['pairs'] ?? [], 'c', 'ip'), ['203.0.113.93' => 100, '203.0.113.92' => 12, '203.0.113.91' => 3], 'most attempts first, without trusted addresses and the server itself');
eq($r['log_from'] ?? null, '2026-12-18', '... with the day the journal begins');
eq($sys->calls(), ['/usr/local/bin/mailpanel-scan.sh 2026-12-01 2026-12-20 ssh'], 'the script gets the dates and the source');
$scan('source=ssh&from=' . rawurlencode('2026-12-01; id') . '&to=2026-02-31');
eq($sys->calls(), ['/usr/local/bin/mailpanel-scan.sh ' . date('Y-m-d', strtotime('-60 days')) . ' ' . date('Y-m-d') . ' ssh'], 'a date that is not one: the last sixty days');
$r = $scan('source=' . rawurlencode('ssh; id'));
ok(says($r['error'] ?? '', 'msg.scan.bad_source') && $sys->calls() === [], 'an unknown source: refused, no command');
$sys->fail('/usr/local/bin/mailpanel-scan.sh', 124);
ok(says($scan('source=ssh')['error'] ?? '', 'msg.scan.timeout'), 'a log too large to read in time: said so');
$sys->fail('/usr/local/bin/mailpanel-scan.sh', 1, 'sudo: a password is required');
ok(says($scan('source=ssh')['error'] ?? '', 'msg.scan.not_run'), 'no right to the script: an error, not "nothing found"');
$db->exec("UPDATE registration_events SET created_at = created_at - INTERVAL 1 DAY WHERE ip = ?", [$ip('203.0.113.73')]);
$db->exec("INSERT INTO registration_events (ip, email, status, reason, created_at) VALUES (?, 'a@example.test', 'failed', 'rate', NOW() - INTERVAL 1 DAY), (?, 'b@example.test', 'failed', 'rate', NOW() - INTERVAL 1 DAY), (?, 'c@example.test', 'failed', 'rate', NOW() - INTERVAL 61 DAY), (?, 'd@example.test', 'success', '', NOW())",
    [$ip('203.0.113.94'), $ip('203.0.113.94'), $ip('203.0.113.95'), $ip('203.0.113.96')]);
eq(array_column($scan('source=db')['pairs'] ?? [], 'c', 'ip'), ['203.0.113.94' => 2, '203.0.113.73' => 1], 'source "db": refused sign-ups of the last sixty days, counted per address');
$sys->fail('/usr/local/bin/mailpanel-scan.sh', null);

finish();
