<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Panel\LogRepository;
use App\Panel\Pagination;
use App\Panel\Quota;
use App\Panel\UserAdminRepository;
use App\Security\Password;
use App\Settings\Settings;

$db = ScratchDb::create();
$db->grants();
foreach (['zofia' => 50, 'adam' => 200, 'under_score' => 50, 'underscore' => 10, 'barbara' => 200, 'mixed.case' => 0] as $name => $quota) {
    $db->mailbox("$name@example.test", null, $quota);
}
foreach (['LOGIN', 'CREATE_USER', 'BAN_IP', 'SETTINGS_UPDATE', 'BAN_IP'] as $i => $action) {
    $db->exec("INSERT INTO admin_audit_logs (admin_email, ip, action_type, details, created_at) VALUES ('boss@example.test', ?, ?, ?, NOW())",
        [inet_pton('203.0.113.1'), $action, $i === 2 ? '100% pewny' : 'zwykły wpis']);
}
bootApp($db->env());
$users = new UserAdminRepository(App\Support\Database::pdo());
$logs  = new LogRepository(App\Support\Database::pdo());

group('wyszukiwanie: "_" i "%" to zwykłe znaki');
eq($users->count('_'), $db->count("SELECT COUNT(*) FROM virtual_users WHERE LOCATE('_', email) > 0"), 'konta: "_" znajduje tylko adresy z podkreśleniem');
eq($logs->count('audit', '%'), $db->count("SELECT COUNT(*) FROM admin_audit_logs WHERE LOCATE('%', CONCAT_WS(' ', admin_email, action_type, details)) > 0"),
    'dziennik: "%" znajduje tylko wpisy z procentem');

group('dziennik zmian: nazwy zamiast kodów');
$used = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/app/src', FilesystemIterator::SKIP_DOTS)) as $file) {
    preg_match_all("/(?:audit->log\\(|->store\\([^;]*?|->note\\([^;]*?|\\? |: |\\\$ip, )'([A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+|LANGUAGE)'/", (string) file_get_contents((string) $file), $m);
    $used = array_merge($used, $m[1]);
}
$used = array_values(array_unique($used));
ok(count($used) >= 30 && array_diff($used, LogRepository::ACTIONS) === [], 'every kind of entry the code writes has a name: ' . implode(', ', array_diff($used, LogRepository::ACTIONS)));
eq([LogRepository::actionName('BAN_IP'), LogRepository::actionName('OLD_KIND')], [App\I18n\t('rows.action.ban_ip'), 'OLD_KIND'], 'a kind without a name (from an older version) shows its code');
$found = static fn(string $q): array => array_column($logs->rows('audit', $q, [], 50), 'action_type');
$name  = static fn(string $kind): string => mb_strtolower(App\I18n\t('rows.action.' . $kind));
eq([$found($name('create_user')), $found('BAN_IP'), $found($name('settings_update') . '; zwykły'), $found($name('create_user') . '; pewny')], [['CREATE_USER'], ['BAN_IP', 'BAN_IP'], ['SETTINGS_UPDATE'], []],
    'the search finds an entry by the name on the screen and by its code, also together with other words');
$db->exec("INSERT INTO registration_events (ip, email, status, reason, created_at) VALUES (?, 'a@example.test', 'failed', 'network', NOW()), (?, 'b@example.test', 'blocked', 'blocked', NOW()), (?, 'c@example.test', 'success', '', NOW())",
    array_fill(0, 3, inet_pton('203.0.113.9')));
$db->exec("INSERT INTO admin_login_attempts (ip, username, success, details, created_at) VALUES (?, 'x@example.test', 0, 'bad_code', NOW()), (?, 'y@example.test', 1, 'signed_in', NOW())", array_fill(0, 2, inet_pton('203.0.113.9')));
$db->exec("INSERT INTO ban_history (ip, jail, reason, source, banned_at, ended_at, ended_by) VALUES (?, 'dovecot', NULL, 'fail2ban', NOW(), NOW(), 'time'), (?, 'portal', 'spam', 'panel', NOW(), NULL, NULL)", array_fill(0, 2, inet_pton('203.0.113.9')));
$see = static function (string $list, string $column, string $key, string $more = '') use ($logs): array {
    $got = array_column($logs->rows($list, App\I18n\t($key) . $more, [], 50), $column);
    sort($got);
    return $got;
};
eq([$see('reg', 'email', 'rows.error'), $see('reg', 'email', 'rows.reason.network'), $see('admin', 'username', 'rows.detail.bad_code'), $see('history', 'jail', 'rows.source.fail2ban'), $see('history', 'jail', 'rows.ended_by.time')],
    [['a@example.test', 'b@example.test'], ['a@example.test'], ['x@example.test'], ['dovecot'], ['dovecot']], 'the other lists too: what the screen says can be searched for');

group('Sort whitelists: user input reaches ORDER BY only as a listed column and ASC/DESC');
$userCols = array_keys((new ReflectionClassConstant(UserAdminRepository::class, 'SORTS'))->getValue());
$logCols  = array_map(static fn(array $l): array => $l['sorts'], (new ReflectionClassConstant(LogRepository::class, 'LISTS'))->getValue());
eq($users->sort('email:desc,quota:asc,evil:desc'), ['email' => 'DESC', 'quota' => 'ASC'], 'users: listed columns kept in order, an unknown one dropped');
eq($users->sort('id:DESC,id:sideways'), ['id' => 'ASC'], 'users: the last direction wins, anything but desc is ASC');
$hostile = ['(SELECT SLEEP(3)):desc', 'email`,(SELECT 1):asc', 'email;DROP TABLE virtual_users:asc', 'email desc LIMIT 1:asc',
            "email':desc", 'v.password:asc', 'email:desc;DELETE FROM x', 'quota:asc) UNION SELECT 1', "id\x00:desc", ' email : desc '];
foreach ($hostile as $raw) {
    $s = $users->sort($raw);
    ok(array_diff(array_keys($s), $userCols) === [] && array_diff($s, ['ASC', 'DESC']) === [], 'users: hostile sort [' . addcslashes($raw, "\0") . '] -> ' . json_encode($s));
}
$t0 = microtime(true);
$rows = $users->rows('', $users->sort('(SELECT SLEEP(3)):asc,email:desc'), 100, 0);
ok(microtime(true) - $t0 < 2.5, 'users: SLEEP() in sort= never runs');
eq(array_column($rows, 'email'), $db->column('SELECT email FROM virtual_users ORDER BY email DESC LIMIT 100'), 'users: email:desc through the restricted account = ORDER BY email DESC');
$rows = $users->rows('', $users->sort('quota:asc,email:asc'), 100, 0);
eq(array_column($rows, 'email'), $db->column('SELECT email FROM virtual_users ORDER BY quota_mb ASC, email ASC LIMIT 100'), 'users: two columns (quota, email) in the given order');
eq($logs->sort('audit', 'created:asc,admin:desc,evil:desc,action:ASC'), ['created' => 'ASC', 'admin' => 'DESC', 'action' => 'ASC'], 'logs: audit columns kept, an unknown one dropped');
eq($logs->sort('reg', 'admin:desc,action:asc'), [], 'logs: a column of another log is not accepted');
ok(!LogRepository::known('nosuch') && !LogRepository::known('registration_events') && LogRepository::known('history'), 'logs: only the four lists are known by name');
foreach (array_keys($logCols) as $table) {
    foreach ($hostile as $raw) {
        $s = $logs->sort($table, $raw);
        ok(array_diff(array_keys($s), array_keys($logCols[$table])) === [] && array_diff($s, ['ASC', 'DESC']) === [], "logs ($table): hostile sort [" . addcslashes($raw, "\0") . ']');
    }
}
$page = $logs->rows('audit', '', $logs->sort('audit', 'action:asc'), 50, 0);
ok($page !== [] && array_column($page, 'action_type') === $db->column('SELECT action_type FROM admin_audit_logs ORDER BY action_type ASC, id DESC LIMIT 50'),
    'logs: audit sorted by action through the restricted account (id DESC breaks ties)');

group('Paging, display units, password hashes, settings');
eq([Pagination::perOrDefault(50), Pagination::perOrDefault(7), Pagination::perOrDefault('abc'), Pagination::perOrDefault(-100)],
    [50, 20, 20, 20], 'per page: only 10/20/50/100, anything else -> 20');
eq([Pagination::clamp(99, 100, 20), Pagination::clamp(-3, 100, 20), Pagination::clamp(2, 0, 20)], [5, 1, 1], 'page clamped to 1..last');
$pg = Pagination::render(2, 20, 100, 'users');
ok(str_contains($pg, 'data-nav="users" data-page="3"') && preg_match('/data-page="2" aria-current="page"/', $pg) === 1, 'pager: data attributes, current page marked');
eq([Quota::toBest(2048), Quota::toBest(50), Quota::toBest(1536)], [[2, 'GiB'], [50, 'MiB'], [1536, 'MiB']], 'quota form value: GiB only when divisible');
eq([Quota::display(1536), Quota::display(512)], ['1.5 GiB', '512 MiB'], 'quota display: binary units');
eq([Password::problem('Aa1!' . str_repeat('x', 253)), Password::problem('Aa1!' . str_repeat('x', 252))], ['long', null], 'password: at most 256 characters');
eq(array_map(static fn(string $p): ?string => Password::problem($p, 'jan.kowalski@poczta.example'), ['Aa1!aaaaa', 'aaaaaaaaa1!', 'Aaaaaaaaaa!', 'Aaaaaaaaaa1', 'Jan.Kowalski-77', 'J4n.K0w4lski!!', 'Password-2026!', 'P@ssw0rd123!', 'Zielona-Chmura-77!']),
    ['policy', 'policy', 'policy', 'policy', 'name', 'name', 'common', 'common', null], 'password: rules, the name of the account, the list of common ones, also in disguise');
eq(array_map(static fn(array $c): ?string => Password::problem($c[1], $c[0] . '@poczta.example'), [['k2024', 'Zielony-Krokodyl-77!'], ['a1234', 'Zielona-Papuga-77!'], ['e2e77', 'Zielone-Drzewa-77!'], ['k2024', 'Moje-K2024-haslo!'],
    ['jan', 'Jan-20261234!'], ['jan', 'Jan-ma-psa-77!'], ['j.kowalski', 'J.K0walski-2026!']]), [null, null, null, 'name', 'name', null, 'name'],
    'a name of digits and one letter forbids no good password; a short name only when the password is nothing else');
$samples = json_decode(repoFile('tests/probki/passwords.json'), true);
eq(array_map(static fn(array $s): ?string => Password::problem($s['password'], $s['local'] . '@' . $s['domain']), $samples), array_column($samples, 'problem'),
    count($samples) . ' passwords judged as tests/js/password.test.mjs expects from the browser');
$h = Password::dovecotHash('DevTest123!');
ok(str_starts_with($h, '$6$') && Password::verifyDovecot('DevTest123!', $h) && !Password::verifyDovecot('DevTest123?', $h), 'mailbox hash: SHA-512 crypt ($6$), verifies only the right password');
$a = Password::adminHash('Zaq12wsx!');
ok(str_starts_with($a, '$argon2id$') && Password::verifyAdmin('Zaq12wsx!', $a) && !Password::verifyAdmin('x', $a), 'admin hash: Argon2id');
Settings::set('__test_key', 'abc');
ok(Settings::get('__test_key') === 'abc' && Settings::int('__test_key') === 0, 'settings: get after set; int() of text -> 0');
eq([Settings::get('__no_such_key'), Settings::text('__no_such_key'), Settings::int('daily_send_limit')], [null, '', 50], 'settings: a key that is not in the table: its default, or nothing');

finish();
