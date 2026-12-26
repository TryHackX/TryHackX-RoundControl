<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Panel\ActionResult;
use App\System\Mailboxes;

const ADMIN_PASSWORD = 'Admin-Pass-12345!';
const DELETE_HELPER  = '/usr/local/bin/mailpanel-delete-user.sh';

$db = ScratchDb::create();
$db->grants();
$db->administrator('boss@example.test', ADMIN_PASSWORD);
$janId = $db->mailbox('jan@example.test', 'DevTest123!');
$oldId = $db->mailbox('old.user@example.test', 'DevTest123!');
$db->alias('sales2@example.test', 'jan@example.test');
$db->alias('forward@example.test', 'ghost@example.test');
$db->alias('list@example.test', 'jan@example.test, bob@elsewhere.example');
$db->alias('postmaster@example.test', 'jan@example.test');
$db->alias('jan@example.test', 'copy@elsewhere.example');
$db->set(['default_language' => 'pl', 'registration_mode' => 'open', 'registration_domains' => 'example.test', 'register_min_interval_seconds' => '0',
          'ip_max_accounts' => '100', 'ip_total_limit' => '1000', 'daily_send_limit' => '50']);
bootApp($db->env(['APP_ENV' => 'prod', 'SCAN_TRUSTED_IPS' => '198.51.100.99']));
$sys = new FakeSystem(tmpDir('system'));
$sys->install();
$count  = $db->count(...);
$repo   = new App\Panel\UserAdminRepository(App\Support\Database::pdo());
$exists = static fn(string $local): bool => $db->count('SELECT COUNT(*) FROM virtual_users WHERE BINARY email = ?', ["$local@example.test"]) === 1;
$grave  = static fn(string $local): array => $db->row('SELECT files_left, webmail_left FROM deleted_accounts WHERE email = ?', ["$local@example.test"]);
$audit  = static fn(string $action, string $like): int => $db->count('SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = ? AND details LIKE ?', [$action, "%$like%"]);

function register(string $local, string $ip): array
{
    return portal('register', ['local' => $local, 'domain' => 'example.test', 'password' => 'Silne-Haslo-99!', 'password2' => 'Silne-Haslo-99!'], $ip);
}
function unavailable(array $r): bool
{
    return empty($r['ok']) && says($r['msg'], 'portal.reg.name_unavailable');
}
/** The "add user" form. */
function create(string $local, array $more = []): ActionResult
{
    return panel($more + ['create_user' => '1', 'nu_local' => $local, 'nu_domain' => 'example.test', 'nu_password' => 'Silne-Haslo-99!', 'nu_password2' => 'Silne-Haslo-99!']);
}
function delete(int $id, string $email, string $pass = ADMIN_PASSWORD, array $more = []): ActionResult
{
    return panel($more + ['delete_user_confirm' => '1', 'delete_user_id' => (string) $id, 'delete_user_email' => $email, 'admin_confirm_password' => $pass]);
}

group('usuwanie konta: aliasy, historia, licznik, nagrobek');
$db->set(['deleted_name_hold_days' => '365']);
$db->exec("INSERT INTO send_counters (email, day, cnt) VALUES ('Jan@Example.test', CURDATE(), 7)");
$db->exec("INSERT INTO user_login_events (email, ip, created_at) VALUES ('jan@example.test', 0x01020304, NOW())");
$res = $repo->deleteAccount($janId, 'Jan@Example.test', false);
$from = array_column($res['removed'], 'source');
sort($from);
eq($from, ['postmaster@example.test', 'sales2@example.test'], 'usunięto aliasy kierujące dokładnie na konto (sales2, postmaster)');
eq(array_column($res['lists'], 'source'), ['list@example.test'], 'alias z LISTĄ celów zwrócony do ręcznej poprawy, nie ruszony');
eq([array_column($res['kept'], 'destination'), $count("SELECT COUNT(*) FROM virtual_aliases WHERE source = 'jan@example.test'")], [['copy@elsewhere.example'], 1], 'forwarding from the address stays and is reported');
eq($count("SELECT COUNT(*) FROM virtual_aliases WHERE destination = 'jan@example.test'"), 0, 'brak aliasów z celem jan@');
eq($count("SELECT COUNT(*) FROM virtual_aliases WHERE source = 'list@example.test'"), 1, 'alias z listą nadal istnieje');
eq($count("SELECT COUNT(*) FROM user_login_events WHERE email = 'jan@example.test'"), 0, 'historia logowań usunięta');
eq($count("SELECT COUNT(*) FROM send_counters WHERE email = 'jan@example.test'"), 0, 'dzisiejszy licznik wysyłki usunięty (mimo innej wielkości liter)');
ok(!$exists('jan'), 'konto usunięte');
eq(array_map('intval', $grave('jan')), ['files_left' => 1, 'webmail_left' => 1], 'nagrobek zapisany: pliki i dane webmaila do potwierdzenia');
$db->exec("DELETE FROM virtual_aliases WHERE source = 'jan@example.test'");
ok(unavailable(register('jan', '203.0.113.110')), 'ponowna rejestracja usuniętej nazwy odrzucona (nagrobek)');
$db->exec("UPDATE deleted_accounts SET files_left = 0, webmail_left = 0 WHERE email = 'jan@example.test'");
$db->set(['deleted_name_hold_days' => '0']);
ok(unavailable(register('jan', '203.0.113.110')), 'blokada 0 dni, ale alias z LISTĄ celów nadal wymienia jan@: nazwa wciąż niedostępna');
$db->exec("DELETE FROM virtual_aliases WHERE source = 'list@example.test'");
$db->exec("UPDATE deleted_accounts SET files_left = 1 WHERE email = 'jan@example.test'");
ok(unavailable(register('jan', '203.0.113.110')), 'blokada 0 dni, ale stare pliki skrzynki na dysku: nazwa niedostępna');
$db->exec("UPDATE deleted_accounts SET files_left = 0 WHERE email = 'jan@example.test'");
$r = register('jan', '203.0.113.110');
ok(!empty($r['ok']), 'z blokadą wyłączoną (0 dni) i bez aliasów nazwa wraca do puli');
$db->set(['deleted_name_hold_days' => '365']);

group('panel: nowe konto');
asAdmin($db, 'boss@example.test');
$quota = ['nu_quota_value' => '10', 'nu_quota_unit' => 'MB'];
$o = create('Admin', $quota);
ok($o->error !== '' && $o->success === '', 'admin: zarezerwowana nazwa bez zgody odrzucona (' . $o->error . ')');
$o = create('Admin', $quota + ['nu_allow_reserved' => '1']);
ok($o->error !== '' && !$exists('admin'), 'zgoda bez hasła administratora odrzucona (' . $o->error . ')');
$o = create('Admin', $quota + ['nu_allow_reserved' => '1', 'admin_confirm_password' => ADMIN_PASSWORD]);
ok($o->error === '' && $exists('admin'), 'admin: ze zgodą konto admin@ powstaje (małymi literami)');
$db->alias('sales2@example.test', 'someone@elsewhere.example');
$o = create('sales2', ['nu_allow_reserved' => '1', 'admin_confirm_password' => ADMIN_PASSWORD]);
ok(says($o->error, 'msg.name.alias') && !$exists('sales2'), 'admin: nazwa będąca źródłem aliasu odrzucona nawet ze zgodą');
foreach (['slabe' => 'a short one', 'Nowekonto-2026!' => 'one with the account name', 'Password123!' => 'one from the list of common ones'] as $pass => $what) {
    $o = create('nowekonto', ['nu_password' => $pass, 'nu_password2' => $pass]);
    ok($o->error !== '' && !$exists('nowekonto'), "a weak password for a new account is refused: $what");
}
$o = create('nowekonto', ['nu_password2' => 'Silne-Haslo-98!']);
ok(says($o->error, 'msg.common.pass_mismatch') && !$exists('nowekonto'), 'two different passwords');
$o = create('nowekonto', ['nu_domain' => 'elsewhere.example']);
ok(says($o->error, 'portal.reg.bad_domain') && $count("SELECT COUNT(*) FROM virtual_users WHERE email LIKE 'nowekonto@%'") === 0, 'a domain that is not on this server');
$o = create('nowekonto');
ok($o->error === '' && $exists('nowekonto') && App\Security\Password::verifyDovecot('Silne-Haslo-99!', (string) $db->value("SELECT password FROM virtual_users WHERE email = 'nowekonto@example.test'")), 'a good one: the account exists and its password works');
ok(!str_contains((string) json_encode($o->json()), 'Silne-Haslo') && $audit('CREATE_USER', 'Silne-Haslo') === 0 && $audit('CREATE_USER', 'nowekonto@example.test') === 1, '... the password is neither in the answer nor in the audit log');

group('panel: usuwanie konta i skrzynki');
$db->alias('fwd@example.test', 'old.user@example.test');
$db->alias('old.user@example.test', 'dalej@elsewhere.example');
$sys->state('mailboxes', ['old.user@example.test', 'anna@example.test']);
$sys->calls();
$o = delete($oldId, 'Old.User@Example.test', 'zle');
ok($o->error !== '' && $exists('old.user'), 'usuwanie ze złym hasłem admina: nic się nie dzieje');
$o = delete($oldId, 'jan@example.test');
ok(says($o->error, 'msg.users.gone_mismatch') && $exists('old.user') && $exists('jan'), 'the number of one account with the address of another: nothing is deleted');
eq(preg_grep('/mailpanel-delete|doveadm/', $sys->calls()), [], '... and no command ran');
$o = delete($oldId, 'Old.User@Example.test');
ok($o->done && !$exists('old.user'), 'usuwanie z poprawnym hasłem: konto usunięte');
ok(says($o->success, 'msg.users.deleted') && str_contains($o->success, 'old.user@example.test') && str_contains($o->success, 'fwd@example.test → old.user@example.test'),
    'komunikat używa adresu małymi literami i wymienia usunięte aliasy');
ok(says($o->success, 'cmd.mailbox_moved') && $o->error === '' && $sys->state('mailboxes') === ['anna@example.test'], 'the mailbox is in the quarantine');
ok(says($o->success, 'msg.users.kept_forwards') && $o->keep, 'forwarding from the address stayed: said so, the message stays on the screen');
eq((int) $grave('old.user')['files_left'], 0, '... the tombstone knows that the files are gone');
$calls = $sys->calls();
$kick  = array_search('/usr/bin/doveadm kick old.user@example.test', $calls, true);
$move  = array_search(DELETE_HELPER . ' old.user@example.test', $calls, true);
ok($kick !== false && $move !== false && $kick < $move, 'open connections end before the files move');
eq($count("SELECT COUNT(*) FROM virtual_aliases WHERE destination = 'old.user@example.test'"), 0, 'alias kierujący na usunięte konto zniknął');
$db->alias('nowekonto@example.test', 'dalej@elsewhere.example');
$o = delete((int) $db->value("SELECT id FROM virtual_users WHERE email = 'nowekonto@example.test'"), 'nowekonto@example.test', ADMIN_PASSWORD, ['delete_forwards' => '1']);
eq($count("SELECT COUNT(*) FROM virtual_aliases WHERE source = 'nowekonto@example.test'"), 0, 'forwarding from the address goes too when the administrator ticks it');
ok(says($o->success, 'cmd.mailbox_no_dir') && $o->error === '', 'an account that never had a mailbox on the disk');

group('panel: przywracanie skrzynki');
$q = Mailboxes::quarantine()[0] ?? [];
$restore = static fn(array $more = []): ActionResult => panel($more + ['restore_user' => '1', 'restore_email' => 'old.user@example.test', 'restore_stamp' => $q['stamp'] ?? '',
    'restore_password' => 'Inne-Haslo-77!', 'restore_password2' => 'Inne-Haslo-77!', 'admin_confirm_password' => ADMIN_PASSWORD]);
$o = $restore(['restore_stamp' => '20200101000000']);
ok(says($o->error, 'cmd.restore_2') && !$exists('old.user'), 'a mailbox that is not in the quarantine');
ok(says($restore()->error, 'msg.restore.name_taken') && !$exists('old.user'), 'the address forwards somewhere: refused');
$db->exec("DELETE FROM virtual_aliases WHERE source = 'old.user@example.test'");
$o = $restore(['admin_confirm_password' => 'zle']);
ok($o->error !== '' && !$exists('old.user') && $sys->state('mailboxes') === ['anna@example.test'], 'without the administrator\'s password nothing moves');
$sys->fail('/usr/local/bin/mailpanel-restore-user.sh old.user@example.test', 4);
ok(says($restore()->error, 'cmd.restore_4') && !$exists('old.user'), 'the helper refuses: no account without its messages');
$sys->fail('/usr/local/bin/mailpanel-restore-user.sh old.user@example.test', null);
$o = $restore();
ok(says($o->success, 'msg.restore.done') && $exists('old.user') && in_array('old.user@example.test', $sys->state('mailboxes'), true), 'account and messages are back');
ok(App\Security\Password::verifyDovecot('Inne-Haslo-77!', (string) $db->value("SELECT password FROM virtual_users WHERE email = 'old.user@example.test'")), '... with the new password');
eq([array_map('intval', $grave('old.user')), $audit('RESTORE_USER', 'old.user@example.test')], [['files_left' => 0, 'webmail_left' => 0], 1], '... nothing waits to be cleaned under this name any more');

group('pliki skrzynki na dysku i rejestracja nowego właściciela');
$db->set(['deleted_name_hold_days' => '0']);
$annaId = $db->mailbox('anna@example.test', null, 10);
$db->exec('INSERT INTO registration_events (ip, email, status, created_at) VALUES (?, ?, ?, NOW() - INTERVAL 20 DAY)', [inet_pton('192.0.2.10'), 'anna@example.test', 'success']);
$db->alias('role@example.test', 'anna@example.test');
$sys->fail(DELETE_HELPER, 1, 'sudo: a password is required');
$o = delete($annaId, 'anna@example.test');
ok(!$exists('anna') && says($o->error, 'cmd.mailbox_not_moved_no_sudo'), 'usunięcie bez helpera: konto znika, błąd o plikach widoczny');
eq((int) $grave('anna')['files_left'], 1, 'nagrobek: files_left = 1 (pliki na dysku)');
ok(says($o->error, 'msg.users.files_left_held') && str_contains($o->error, 'anna@example.test'), 'komunikat: nazwa zablokowana do przeniesienia plików');
eq($audit('DELETE_USER', 'role@example.test → anna@example.test'), 1, 'dziennik: usunięty alias wymieniony (źródło → cel), nie tylko liczba');
ok(unavailable(register('anna', '203.0.113.120')), 'portal: nazwa z plikami na dysku niedostępna (mimo blokady 0 dni)');
$a = create('anna')->data['name'] ?? [];
ok(($a['status'] ?? '') === 'held' && ($a['override'] ?? false) === true && says($a['detail'] ?? '', 'msg.name.why_files_left'), 'panel: ocena nazwy "stara skrzynka na dysku", zgoda możliwa');
$consent = ['nu_allow_reserved' => '1', 'admin_confirm_password' => ADMIN_PASSWORD];
$o = create('anna', $consent);
ok(says($o->error, 'msg.users.files_left_move_failed') && !$exists('anna'), 'panel ze zgodą: plików nie da się przenieść -> konto NIE powstaje');
eq((int) $grave('anna')['files_left'], 1, '... a nagrobek nadal pamięta pliki');
$db->exec("UPDATE deleted_accounts SET deleted_at = NOW() - INTERVAL 5000 DAY WHERE email = 'anna@example.test'");
$db->run('CALL sp_prune_logs(90, 5)');
eq($count("SELECT COUNT(*) FROM deleted_accounts WHERE email = 'anna@example.test'"), 1, 'sp_prune_logs nie usuwa nagrobka z files_left = 1 (nawet bardzo starego)');
$db->exec("UPDATE deleted_accounts SET deleted_at = NOW() - INTERVAL 1 DAY WHERE email = 'anna@example.test'");
$sys->fail(DELETE_HELPER, null);
$sys->fail(PHP_OS_FAMILY === 'Windows' ? 'php' : '/usr/bin/php', 1, 'DB error');
$sys->fail('php', 1, 'DB error');
$o = create('anna', $consent);
ok(says($o->error, 'msg.users.webmail_left_failed') && !$exists('anna'), 'the files moved, contacts of the previous owner did not: still no account');
$sys->fail('/usr/bin/php', null);
$sys->fail('php', null);
$sys->calls();
$o = create('anna', $consent);
ok($o->error === '' && $exists('anna'), 'po przeniesieniu plików: konto utworzone ponownie');
ok(preg_grep('~bin/deluser\.sh anna@example\.test$~', $sys->calls()) !== [] && array_map('intval', $grave('anna')) === ['files_left' => 0, 'webmail_left' => 0],
    '... contacts and settings of the previous owner are removed from Roundcube first');
$rows = $repo->rows('anna@example.test', [], 20, 0);
ok(isset($rows[0]) && $rows[0]['reg_ip'] === null && abs($count('SELECT TIMESTAMPDIFF(SECOND, ?, NOW())', [$rows[0]['created_at']])) < 120, 'lista kont: bez IP rejestracji poprzedniej właścicielki, data założenia nowa');
$flags = $repo->ipFlags((int) $rows[0]['id']);
ok(array_key_exists('reg_ip', $flags) && $flags['reg_ip'] === null, 'okno banowania: bez IP rejestracji poprzedniej właścicielki');
eq($repo->count('192.0.2.10'), 0, 'wyszukiwanie po IP rejestracji poprzedniej właścicielki nie wiąże nowego konta');
$db->set(['deleted_name_hold_days' => '365']);

group('hasło skrzynki, quota i limit wysyłki');
$mbx   = $db->mailbox('test.user@example.test', 'DevTest123!');
$hash  = static fn(): string => (string) $db->value("SELECT password FROM virtual_users WHERE id = $mbx");
$reset = ['reset_user_password' => '1', 'user_id' => (string) $mbx, 'new_password' => 'Silne-Haslo-99!', 'new_password2' => 'Silne-Haslo-99!'];
$first = $hash();
$o = panel($reset + ['user_email' => 'inny@example.test', 'admin_confirm_password' => ADMIN_PASSWORD]);
ok(says($o->error, 'msg.users.gone_mismatch') && $hash() === $first, 'reset hasła skrzynki: niezgodny adres odrzucony');
$o = panel($reset + ['user_email' => 'TEST.user@example.test']);
ok($o->error !== '' && $hash() === $first, 'reset hasła skrzynki bez hasła administratora odrzucony');
$o = panel(['new_password' => 'slabe', 'new_password2' => 'slabe', 'user_email' => 'test.user@example.test', 'admin_confirm_password' => ADMIN_PASSWORD] + $reset);
ok($o->error !== '' && $hash() === $first, 'a weak new password is refused');
$sys->calls();
$o = panel($reset + ['user_email' => 'TEST.user@example.test', 'admin_confirm_password' => ADMIN_PASSWORD]);
ok($o->error === '' && says($o->success, 'msg.users.pass_reset') && str_contains($o->success, 'test.user@example.test'), 'reset hasła skrzynki: adres wielkimi literami przyjęty, komunikat małymi');
eq($sys->calls(), ['/usr/bin/doveadm auth cache flush test.user@example.test', '/usr/bin/doveadm kick test.user@example.test'], '... programs signed in with the old password are disconnected');
$sys->fail('/usr/bin/doveadm', 1, 'sudo: a password is required');
$o = panel($reset + ['user_email' => 'test.user@example.test', 'admin_confirm_password' => ADMIN_PASSWORD]);
ok(says($o->success, 'msg.users.not_disconnected') && $o->keep, '... and when that fails, the panel says so');
$o = panel(['disconnect_user' => '1', 'user_id' => (string) $mbx, 'user_email' => 'test.user@example.test']);
ok(says($o->error, 'msg.users.not_disconnected') && $o->success === '' && $audit('USER_DISCONNECT', '') === 0, 'the button "disconnect": a failure is an error, nothing in the log');
$sys->fail('/usr/bin/doveadm', null);
$o = panel(['disconnect_user' => '1', 'user_id' => (string) $mbx, 'user_email' => 'jan@example.test']);
ok(says($o->error, 'msg.users.gone_mismatch'), '... of another account than the number: refused');
$o = panel(['disconnect_user' => '1', 'user_id' => (string) $mbx, 'user_email' => 'test.user@example.test']);
ok(says($o->success, 'msg.users.disconnected_all') && $audit('USER_DISCONNECT', 'test.user@example.test') === 1, '... and a success is logged');
panel(['update_user_quota' => '1', 'user_id' => (string) $mbx, 'user_quota_value' => '1e30', 'user_quota_unit' => 'GB', 'user_send_limit' => '']);
eq($count('SELECT quota_mb FROM virtual_users WHERE id = ?', [$mbx]), App\Panel\Quota::MAX_MB, 'quota: ogromna wartość przycięta do MAX_MB (nie 0 = bez limitu)');

$o = create('limit.test', ['nu_send_limit' => '3000000000']);
ok($o->error !== '' && !$exists('limit.test'), 'zbyt duży limit wysyłki: odmowa, konto NIE powstaje');
create('limit.test', ['nu_send_limit' => '25']);
eq([$count("SELECT daily_send_limit FROM virtual_users WHERE email = 'limit.test@example.test'"), $count("SELECT quota_mb FROM virtual_users WHERE email = 'limit.test@example.test'")],
   [25, (int) $db->setting('mailbox_default_quota_mb')], 'limit w tym samym INSERT; puste pole quoty = domyślna');
foreach (['500' => 'higher than the common limit', '0' => 'no limit at all'] as $limit => $what) {
    $o = create('limit.dwa', ['nu_send_limit' => (string) $limit]);
    ok($o->reauth && !$exists('limit.dwa'), "a new account with a send limit $what asks for the administrator's password");
}
$lt     = $count("SELECT id FROM virtual_users WHERE email = 'limit.test@example.test'");
$quota  = static fn(string $value, string $unit, string $limit = '', array $more = []): ActionResult
    => panel($more + ['update_user_quota' => '1', 'user_id' => (string) $lt, 'user_quota_value' => $value, 'user_quota_unit' => $unit, 'user_send_limit' => $limit]);
$stored = static fn(): int => $db->count("SELECT quota_mb FROM virtual_users WHERE id = $lt");
$limit  = static fn(): mixed => $db->value("SELECT daily_send_limit FROM virtual_users WHERE id = $lt");
$before = $stored();
$o = $quota('-5', 'MiB', '25');
ok($o->error !== '' && $stored() === $before, 'quota -5: odmowa, nic nie zmienione');
$quota('500', 'KiB', '25');
eq($stored(), 1, '500 KiB -> 1 MiB (nie 0 = bez limitu)');
$o = $quota('0', 'KiB', '25');
ok($stored() === 0 && str_contains($o->success, '∞'), 'quota 0 = świadomie bez limitu, pokazane jako ∞');
$o = $quota('10', 'MiB', '3000000000');
ok($o->error !== '' && $stored() === 0, 'okno quoty: zbyt duży limit -> odmowa, quota też NIE zmieniona');
$o = $quota('10', 'MiB', '0');
ok($o->reauth && $stored() === 0 && (int) $limit() === 25, 'taking the send limit off asks for the password, nothing is saved before');
$o = $quota('10', 'MiB', '0', ['admin_confirm_password' => ADMIN_PASSWORD]);
ok($o->error === '' && $stored() === 10 && (int) $limit() === 0 && $audit('USER_QUOTA', say('msg.users.limit_none')) === 1, '... with the password both values are saved and logged');

group('zgłoszenia czekające na zgodę');
$db->set(['registration_mode' => 'approval']);
foreach (['zgoda', 'odmowa', 'zajeta'] as $i => $name) {
    register($name, '203.0.113.' . (140 + $i));
}
$id     = static fn(string $local): string => (string) $db->value('SELECT id FROM pending_accounts WHERE email = ?', ["$local@example.test"]);
$decide = static fn(string $local, string $what): ActionResult => panel(['decide_pending' => $what, 'pending_id' => $id($local)]);
$hash   = $db->value("SELECT password FROM pending_accounts WHERE email = 'zgoda@example.test'");
$o = $decide('zgoda', 'accept');
ok(says($o->success, 'msg.pending.accepted') && $exists('zgoda') && $id('zgoda') === '', 'accepted: the account exists, the request is gone');
eq([$db->value("SELECT password FROM virtual_users WHERE email = 'zgoda@example.test'"), $db->value("SELECT INET6_NTOA(ip) FROM registration_events WHERE email = 'zgoda@example.test' AND reason = 'approved'")],
    [$hash, '203.0.113.140'], '... with the password its owner chose, the log keeps their address, not the administrator\'s');
$o = $decide('odmowa', 'reject');
ok(says($o->success, 'msg.pending.rejected') && !$exists('odmowa') && $id('odmowa') === '', 'rejected: no account, the request is gone');
$db->alias('zajeta@example.test', 'ktos@elsewhere.example');
$o = $decide('zajeta', 'accept');
ok(says($o->error, 'msg.pending.name_taken') && !$exists('zajeta') && $id('zajeta') !== '', 'the name became an alias meanwhile: refused, the request still waits');
$o = panel(['decide_pending' => 'accept', 'pending_id' => '999999']);
ok(says($o->error, 'msg.pending.gone'), 'a request that somebody else has already decided');
eq([$audit('PENDING_ACCEPT', 'zgoda@example.test'), $audit('PENDING_REJECT', 'odmowa@example.test')], [1, 1], 'both decisions are in the audit log');

finish();
