<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Panel\ActionResult;
use App\Panel\TempBans;
use App\Support\Ip;

const ADMIN_PASSWORD = 'Admin-Pass-12345!';
const OWN            = '203.0.113.50';

$db  = ScratchDb::create();
$db->grants();
$db->administrator('boss@example.test', ADMIN_PASSWORD);
$db->set(['default_language' => 'pl', 'trusted_ips' => '198.51.100.7,192.0.2.0/24']);
$sys = new FakeSystem(tmpDir('system'));
putFile($sys->jailFile(), repoFile('system/fail2ban/jail.local.example') . "\n" . repoFile('system/fail2ban/jail.d/mailpanel.local'));
bootApp($db->env(['APP_ENV' => 'prod', 'SCAN_TRUSTED_IPS' => '198.51.100.99', 'F2B_JAIL_LOCAL' => $sys->jailFile()]));
$sys->install();
asAdmin($db, 'boss@example.test');
$_SERVER['REMOTE_ADDR'] = OWN;
$_SERVER['SERVER_ADDR'] = '203.0.113.250';
$pdo   = App\Support\Database::pdo();
$local = static fn(string $ip): ?string => $db->value('SELECT reason FROM ip_blocks WHERE ip = ? AND until_ts > NOW()', [Ip::toBin($ip)]);
$audit = static fn(string $action, string $like = ''): int => $db->count('SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = ? AND details LIKE ?', [$action, "%$like%"]);
/** The ban history of an address: "list/source/ended by" per entry, "-" = still open. */
$history = static fn(string $ip): array => $db->column("SELECT CONCAT_WS('/', jail, source, COALESCE(ended_by, '-')) FROM ban_history WHERE ip = ? ORDER BY id", [Ip::toBin($ip)]);
$changes = static fn(): array => array_values(preg_grep('/ (banip|unbanip) |client unban /', $sys->calls()));

$ops = [
    'ban_user_ip' => static fn(string $ip, array $more = []): ActionResult => panel($more + ['ban_user_ip' => '1', 'ban_ip' => $ip, 'ban_duration' => '60', 'ban_reason' => 'Spam']),
    'f2b_ban'     => static fn(string $ip, array $more = []): ActionResult => panel($more + ['f2b_ban' => '1', 'f2b_ip' => $ip, 'f2b_jail' => 'dovecot']),
    'move_ban'    => static fn(string $ip, array $more = []): ActionResult => panel($more + ['move_ban' => '1', 'ip' => $ip, 'from_jail' => '', 'to_jail' => 'dovecot']),
    'scan_ban'    => static fn(string $ip, array $more = []): ActionResult => panel($more + ['scan_ban' => '1', 'ip' => $ip, 'mode' => '3600']),
];

group('adresy, których panel nie zablokuje: każda z czterech operacji');
$refused = [
    'nie-ip' => 'msg.common.bad_ip', '' => 'msg.common.bad_ip', '203.0.113.0/24' => 'msg.common.bad_ip',
    OWN => 'msg.bans.own', '::ffff:' . OWN => 'msg.bans.own',
    '127.0.0.1' => 'msg.bans.server', '127.1.2.3' => 'msg.bans.server', '::1' => 'msg.bans.server', '203.0.113.250' => 'msg.bans.server',
    '198.51.100.99' => 'msg.bans.trusted', '::ffff:198.51.100.99' => 'msg.bans.trusted', '198.51.100.7' => 'msg.bans.trusted', '192.0.2.200' => 'msg.bans.trusted',
];
$now = $db->fingerprint();
$sys->calls();
foreach ($ops as $name => $op) {
    $wrong = [];
    foreach ($refused as $ip => $why) {
        $o = $op((string) $ip, ['admin_confirm_password' => ADMIN_PASSWORD]);
        if (!says($o->error, $why) || $o->success !== '') {
            $wrong[] = "$ip: $o->error$o->success";
        }
    }
    eq($wrong, [], "$name: zły adres, własny, serwera, zaufany (.env i panel, pojedynczy i sieć, także jako ::ffff:): odmowa z powodem");
}
eq([$db->fingerprint(), $changes()], [$now, []], '... nothing written, Fail2Ban not asked to change anything');
$_SERVER['REMOTE_ADDR'] = '2001:db8:5::7';
ok(says($ops['scan_ban']('2001:db8:5::99')->error, 'msg.bans.own'), 'IPv6: the whole /64 of the administrator is their own address');
$_SERVER['REMOTE_ADDR'] = OWN;

group('panel: ręczny ban i zdjęcie bana');
$o = $ops['ban_user_ip']('203.0.113.200');
ok($o->error === '' && says($o->success, 'msg.bans.banned_f2b'), 'ban IP: portal i zapora');
eq([$local('203.0.113.200'), $sys->bans('panel-tempban')], ['Spam', ['203.0.113.200']], '... wpis w ip_blocks z powodem, adres w panel-tempban');
eq([$history('203.0.113.200'), $audit('BAN_IP', '203.0.113.200')], [['portal/panel/-', 'panel-tempban/panel/-'], 1], '... both places in the ban history, one entry in the audit log');
$sys->ban('dovecot', '203.0.113.200');
$o = panel(['unban_ip' => '1', 'ip' => '203.0.113.200']);
ok($o->error === '' && says($o->success, 'msg.bans.unbanned') && $local('203.0.113.200') === null, 'unban zdejmuje blokadę portalu');
eq([$sys->bans('panel-tempban'), $sys->bans('dovecot')], [[], []], '... and takes the address out of every list of Fail2Ban');
eq([$history('203.0.113.200'), $db->count('SELECT COUNT(*) FROM f2b_tempbans')], [['portal/panel/panel', 'panel-tempban/panel/panel'], 0], '... the history says who ended it, the timer forgets it');
ok(says(panel(['unban_ip' => '1', 'ip' => '203.0.113.200'])->success, 'msg.bans.not_banned'), 'an address that is banned nowhere');
ok(panel(['unban_ip' => '1'])->error !== '', 'unban bez adresu: błąd');
$sys->fail('fail2ban-client');
$o = $ops['ban_user_ip']('203.0.113.202');
ok(says($o->success, 'msg.bans.banned_local') && $o->keep && $local('203.0.113.202') === 'Spam' && $history('203.0.113.202') === ['portal/panel/-'], 'ban IP: bez Fail2Ban komunikat mówi wprost, że to tylko portal/panel');
eq($db->count('SELECT COUNT(*) FROM f2b_tempbans'), 0, '... nothing for the timer to take off');
$o = panel(['unban_ip' => '1', 'ip' => '203.0.113.202']);
ok(says($o->error, 'msg.bans.unban_partial') && $o->success === '' && $local('203.0.113.202') === null, 'unban without Fail2Ban: the portal lets in, an error says that the firewall may not');
$sys->fail('fail2ban-client', null);
foreach (['0', '-5', '999999', '', 'x'] as $min) {
    $o = panel(['ban_user_ip' => '1', 'ban_ip' => '203.0.113.201', 'ban_duration' => $min, 'admin_confirm_password' => ADMIN_PASSWORD]);
    ok(says($o->error, 'msg.bans.duration_range') && $local('203.0.113.201') === null, "ban na [$min] min odrzucony");
}

group('blokady dłuższe niż doba: hasło administratora');
$long = [
    'ban_user_ip na 25 h'         => static fn(array $m): ActionResult => $ops['ban_user_ip']('203.0.113.210', $m + ['ban_duration' => '1500']),
    'f2b_ban na stałe'            => static fn(array $m): ActionResult => $ops['f2b_ban']('203.0.113.210', $m + ['f2b_jail' => 'panel-permaban']),
    'f2b_ban na tydzień'          => static fn(array $m): ActionResult => $ops['f2b_ban']('203.0.113.210', $m + ['f2b_jail' => 'recidive']),
    'move_ban na stałe'           => static fn(array $m): ActionResult => $ops['move_ban']('203.0.113.210', $m + ['to_jail' => 'panel-permaban']),
    'move_ban na 3 dni'           => static fn(array $m): ActionResult => $ops['move_ban']('203.0.113.210', $m + ['to_jail' => 'panel-tempban', 'duration' => '259200']),
    'scan_ban na stałe'           => static fn(array $m): ActionResult => $ops['scan_ban']('203.0.113.210', $m + ['mode' => 'perma']),
    'scan_ban na tydzień'         => static fn(array $m): ActionResult => $ops['scan_ban']('203.0.113.210', $m + ['mode' => '604800']),
];
foreach ($long as $what => $op) {
    $sys->calls();
    $o = $op([]);
    $asked = $o->reauth && $changes() === [] && $local('203.0.113.210') === null;
    $o = $op(['admin_confirm_password' => ADMIN_PASSWORD]);
    ok($asked && $o->error === '' && !$o->reauth && count($changes()) === 1, "$what: najpierw pyta o hasło i niczego nie robi, z hasłem działa");
    panel(['unban_ip' => '1', 'ip' => '203.0.113.210']);
}
$_SESSION['reauth_fail'] = 0;

group('zmiana rodzaju blokady');
$sys->ban('dovecot', '203.0.113.220');
$sys->calls();
$move = static fn(string $to, array $more = []): ActionResult => $ops['move_ban']('203.0.113.220', $more + ['from_jail' => 'dovecot', 'to_jail' => $to, 'admin_confirm_password' => ADMIN_PASSWORD]);
$sys->fail('fail2ban-client set panel-permaban banip');
$o = $move('panel-permaban');
ok(says($o->error, 'msg.f2b.move_failed') && $o->success === '' && $sys->bans('dovecot') === ['203.0.113.220'], 'Fail2Ban refuses the new ban: the old one stays');
eq([$changes(), $audit('MOVE_BAN', '203.0.113.220')], [['fail2ban-client set panel-permaban banip 203.0.113.220'], 0], '... it was not even touched, the audit log has no entry');
$sys->fail('fail2ban-client set panel-tempban banip');
ok(says($move('panel-tempban', ['duration' => '3600'])->error, 'msg.f2b.move_failed') && $sys->bans('dovecot') === ['203.0.113.220'] && $db->count('SELECT COUNT(*) FROM f2b_tempbans') === 0,
    '... the same for a timed ban, and the timer does not remember it');
$sys->fail('fail2ban-client set panel-permaban banip', null);
$sys->fail('fail2ban-client set panel-tempban banip', null);
$sys->calls();
$o = $move('panel-permaban');
ok($o->error === '' && $sys->bans('panel-permaban') === ['203.0.113.220'] && $sys->bans('dovecot') === [], 'moved: on the new list only');
eq($changes(), ['fail2ban-client set panel-permaban banip 203.0.113.220', 'fail2ban-client set dovecot unbanip 203.0.113.220'], '... banned there first, taken off here afterwards');
$o = $ops['move_ban']('203.0.113.220', ['from_jail' => 'panel-permaban', 'to_jail' => 'panel-tempban', 'duration' => '3600']);
ok(says($o->success, 'msg.bans.moved_for') && $history('203.0.113.220') === ['panel-permaban/panel/panel', 'panel-tempban/panel/-'], 'from "for good" to an hour: the history has both');
$sys->fail('fail2ban-client set panel-tempban unbanip');
$o = $ops['move_ban']('203.0.113.220', ['from_jail' => 'panel-tempban', 'to_jail' => 'dovecot']);
ok(says($o->error, 'msg.bans.moved_unban_failed') && in_array('203.0.113.220', $sys->bans('dovecot'), true), 'the old ban cannot be taken off: the panel says that the address is on both lists');
$sys->fail('fail2ban-client set panel-tempban unbanip', null);
foreach (['59' => 'a minute', '3599' => 'less than an hour', '7776001' => 'more than 90 days', '' => 'no time'] as $sec => $what) {
    ok(says($move('panel-tempban', ['duration' => (string) $sec])->error, 'msg.scan.bad_duration'), "a timed ban for $what: refused");
}
foreach ([['f2b_ban', ['f2b_jail' => 'no-such-jail']], ['f2b_ban', ['f2b_jail' => 'panel-tempban']], ['move_ban', ['to_jail' => 'no-such-jail']], ['move_ban', ['from_jail' => "dovecot'", 'to_jail' => 'recidive']]] as [$op, $form]) {
    $sys->calls();
    ok(says($ops[$op]('203.0.113.221', $form + ['admin_confirm_password' => ADMIN_PASSWORD])->error, 'msg.f2b.bad_jail') && $changes() === [], "$op: " . json_encode($form) . ' refused');
}
panel(['unban_ip' => '1', 'ip' => '203.0.113.220']);

group('skaner: blokada znalezionego adresu');
$o = $ops['scan_ban']('203.0.113.230');
ok($o->error === '' && says($o->success, 'msg.scan.banned') && $sys->bans('panel-tempban') === ['203.0.113.230'] && $history('203.0.113.230') === ['panel-tempban/scanner/-'], 'for an hour: in panel-tempban, the history knows it came from the scanner');
$o = $ops['scan_ban']('203.0.113.231', ['mode' => 'perma', 'admin_confirm_password' => ADMIN_PASSWORD]);
ok($o->error === '' && $sys->bans('panel-permaban') === ['203.0.113.231'], 'for good: in panel-permaban');
$sys->fail('fail2ban-client set');
$o = $ops['scan_ban']('203.0.113.232');
ok(says($o->error, 'msg.scan.ban_failed') && $o->success === '' && $history('203.0.113.232') === [] && $audit('F2B_BAN', '203.0.113.232') === 0, 'Fail2Ban refuses: an error, nothing in the history or the audit log');
$sys->fail('fail2ban-client set', null);
foreach (['60', '8000000', 'zawsze', ''] as $mode) {
    ok(says($ops['scan_ban']('203.0.113.233', ['mode' => $mode])->error, 'msg.scan.bad_duration'), "the time [$mode] is not on the list");
}

group('lista blokad');
$sys->ban('dovecot', '203.0.113.240', 3600);
$ops['ban_user_ip']('203.0.113.241', ['ban_duration' => '30']);
$bans = (new ReflectionProperty(App\Panel\PageData::class, 'bans'))->getValue((new App\Panel\PanelController())->page());
$rows = [];
foreach ($bans->rows(App\System\Fail2ban::banned() ?? []) as $r) {
    $rows[$r['type'] . ' ' . $r['jail'] . ' ' . $r['ip_address']] = $r['perm'] ? 'na stałe' : (int) round(((int) $r['until_epoch'] - time()) / 60);
}
ksort($rows);
eq($rows, ['fail2ban dovecot 203.0.113.240' => 60, 'fail2ban panel-permaban 203.0.113.231' => 'na stałe', 'fail2ban panel-tempban 203.0.113.230' => 60,
           'fail2ban panel-tempban 203.0.113.241' => 30, 'local  203.0.113.241' => 30], 'every place with its end in minutes: jails from Fail2Ban, timed bans from the panel, the portal');
panel(['unban_ip' => '1', 'ip' => '203.0.113.230']);
panel(['unban_ip' => '1', 'ip' => '203.0.113.241']);

group('bany czasowe (panel-tempban): zapis końca, zdejmowanie po czasie, awarie Fail2Ban');
$f2b  = ['banned' => [], 'calls' => [], 'failBan' => false, 'failUnban' => [], 'listNull' => false];
$tb   = new TempBans(
    $pdo,
    static function (string $jail, string $ip) use (&$f2b): bool {
        $f2b['calls'][] = "ban $jail $ip";
        if ($f2b['failBan']) {
            return false;
        }
        $f2b['banned'][$ip] = true;
        return true;
    },
    static function (string $jail, string $ip) use (&$f2b): bool {
        $f2b['calls'][] = "unban $jail $ip";
        if (in_array($ip, $f2b['failUnban'], true) || !isset($f2b['banned'][$ip])) {
            return false;
        }
        unset($f2b['banned'][$ip]);
        return true;
    },
    static function (string $jail) use (&$f2b): ?array {
        $f2b['calls'][] = "list $jail";
        return $f2b['listNull'] ? null : array_map('strval', array_keys($f2b['banned']));
    }
);
$left = static function (string $ip) use ($db): ?int {
    $v = $db->value('SELECT TIMESTAMPDIFF(SECOND, NOW(), until_ts) FROM f2b_tempbans WHERE ip = ?', [Ip::toBin($ip)]);
    return $v === null ? null : (int) $v;
};
$due = static fn(string $ip) => $db->exec('UPDATE f2b_tempbans SET until_ts = NOW() - INTERVAL 1 SECOND WHERE ip = ?', [Ip::toBin($ip)]);

ok($tb->ban('203.0.113.5', 3600) && isset($f2b['banned']['203.0.113.5']), 'ban na godzinę: adres w jailu');
ok(abs((int) $left('203.0.113.5') - 3600) <= 5, 'koniec bana zapisany: za ~3600 s (' . var_export($left('203.0.113.5'), true) . ')');
ok($tb->ban('2001:DB8::5', 86400) && in_array('ban panel-tempban 2001:db8::5', $f2b['calls'], true), 'IPv6 trafia do Fail2Ban w postaci kanonicznej (2001:db8::5)');
ok($tb->ban('::ffff:203.0.113.9', 600) && in_array('ban panel-tempban 203.0.113.9', $f2b['calls'], true), '::ffff:a.b.c.d = ten sam klient IPv4');
ok($tb->ban('203.0.113.5', 7200) && abs((int) $left('203.0.113.5') - 7200) <= 5, 'ponowny ban tego samego adresu: nowy koniec');
eq($db->count('SELECT COUNT(*) FROM f2b_tempbans WHERE ip = ?', [Ip::toBin('203.0.113.5')]), 1, 'jeden wiersz na adres');
$f2b['failBan'] = true;
ok(!$tb->ban('203.0.113.6', 600) && $left('203.0.113.6') === null, 'ban nieudany: wiersz cofnięty');
ok(!$tb->ban('203.0.113.5', 60) && abs((int) $left('203.0.113.5') - 7200) <= 5, 'ban nieudany przy istniejącym wierszu: poprzedni koniec zostaje');
$f2b['failBan'] = false;
$before = count($f2b['calls']);
ok(!$tb->ban('203.0.113.7', 59) && !$tb->ban('203.0.113.7', 7776001) && !$tb->ban('nie-adres', 600), 'czas spoza 60 s .. 90 dni albo zły adres: odmowa');
eq(count($f2b['calls']), $before, '...bez wołania Fail2Ban');
$ends = $tb->ends();
ok(isset($ends['203.0.113.5'], $ends['2001:db8::5']) && abs($ends['2001:db8::5'] - time() - 86400) <= 5, 'ends(): adres => koniec (epoch) dla listy banów');

$due('203.0.113.5');
$f2b['calls'] = [];
eq($tb->expire(), ['203.0.113.5'], 'expire(): zdejmuje tylko bany po czasie');
ok(!isset($f2b['banned']['203.0.113.5']) && $left('203.0.113.5') === null && $left('2001:db8::5') !== null, '...ban zdjęty w Fail2Ban, wiersz usunięty, reszta nietknięta');
eq($tb->expire(), [], 'expire() drugi raz: nic do zrobienia');
$tb->ban('203.0.113.7', 600);
$due('203.0.113.7');
$f2b['failUnban'] = ['203.0.113.7'];
eq($tb->expire(), [], 'unban się nie udał, adres nadal zbanowany: wiersz zostaje (następny przebieg spróbuje znowu)');
ok($left('203.0.113.7') !== null, '...wiersz jest');
$tb->ban('203.0.113.8', 600);
$due('203.0.113.8');
unset($f2b['banned']['203.0.113.8']);
eq($tb->expire(), ['203.0.113.8'], 'adresu już nie ma w jailu: wiersz usunięty bez ponawiania');
$f2b['listNull'] = true;
$f2b['calls'] = [];
eq($tb->expire(), [], 'Fail2Ban nie odpowiada: nic nie usunięte');
ok($left('203.0.113.7') !== null && $f2b['calls'] === ['unban panel-tempban 203.0.113.7', 'list panel-tempban'], '...i przebieg przerwany po pierwszym adresie: ' . implode(' | ', $f2b['calls']));
$f2b['listNull'] = false;
$f2b['failUnban'] = [];
eq($tb->expire(), ['203.0.113.7'], 'Fail2Ban znowu działa: zaległy ban zdjęty');

group('bany czasowe: przebieg timera w trakcie nowego bana');
$tb->ban('203.0.113.11', 600);
$due('203.0.113.11');
$pdoB = $db->connect('mailpanel');
$pdoB->exec('SET SESSION innodb_lock_wait_timeout = 1');
$tbB = new TempBans($pdoB, static fn() => true, static function (string $j, string $ip) use (&$f2b): bool {
    $f2b['calls'][] = "B-unban $ip";
    unset($f2b['banned'][$ip]);
    return true;
}, static fn() => []);
$blocked = null;
$tbLock = new TempBans($pdo, static function (string $j, string $ip) use (&$f2b, $tbB, &$blocked): bool {
    try {
        $tbB->expire();
        $blocked = false;
    } catch (PDOException) {
        $blocked = true;
    }
    $f2b['banned'][$ip] = true;
    return true;
});
ok($tbLock->ban('203.0.113.11', 3600) && $blocked === true, 'przebieg timera czeka, gdy ban właśnie zapisuje wiersz (blokada wiersza)');
eq($tbB->expire(), [], '...a po zapisie bana wiersz nie jest już przeterminowany: nic do zdjęcia');
ok(isset($f2b['banned']['203.0.113.11']) && abs((int) $left('203.0.113.11') - 3600) <= 5, '...nowy ban trwa, koniec za ~3600 s');
$tb->forget('203.0.113.11');
$tb->forget('2001:DB8::5');
ok($left('2001:db8::5') === null, 'forget(): ban zdjęty ręcznie albo przeniesiony — koniec zapomniany');
$db->exec('DELETE FROM f2b_tempbans');

group('zadanie co minutę: koniec blokad, dziennik blokad, mail o nowych kontach');
$db->exec('DELETE FROM ban_history');
$db->set(['log_retention_last_run' => (string) time()]);
$job = static fn(): array => runPhp(['-d', 'auto_prepend_file=' . $sys->prependFile(), ROOT . '/app/cli/minute.php']);
$ops['scan_ban']('203.0.113.21');
$ops['scan_ban']('203.0.113.22');
$due('203.0.113.21');
$db->exec("UPDATE ban_history SET until_ts = NOW() - INTERVAL 1 SECOND WHERE ip = ?", [Ip::toBin('203.0.113.21')]);
$sys->ban('postfix-sasl', '203.0.113.23', 600);
[$rc, , $out, $err] = $job();
ok($rc === 0 && $err === '' && substr_count($out, "\n") <= 1 && str_contains($out, '203.0.113.21') && !str_contains($out, '203.0.113.22'), "the ban whose time is up ends, one line for the journal ($rc $out $err)");
eq([$sys->bans('panel-tempban'), $left('203.0.113.21')], [['203.0.113.22'], null], '... the other one lasts');
eq([$history('203.0.113.21'), $history('203.0.113.22'), $history('203.0.113.23')], [['panel-tempban/scanner/time'], ['panel-tempban/scanner/-'], ['postfix-sasl/fail2ban/-']],
    'history: ended by time, still open, a ban that Fail2Ban made itself');
App\System\Fail2ban::unban('postfix-sasl', '203.0.113.23');
App\System\Fail2ban::unban('panel-tempban', '203.0.113.22');
$job();
eq([$history('203.0.113.22'), $history('203.0.113.23')], [['panel-tempban/scanner/fail2ban'], ['postfix-sasl/fail2ban/fail2ban']], '... a ban taken off outside the panel ends as "fail2ban"');
$ops['scan_ban']('203.0.113.24');
$due('203.0.113.24');
$sys->fail('fail2ban-client');
[$rc, , $out] = $job();
ok($rc === 0 && $out === '' && $left('203.0.113.24') !== null && $history('203.0.113.24') === ['panel-tempban/scanner/-'], 'Fail2Ban is down: exit code 0, silence, the ban and its history wait for the next minute');
$sys->fail('fail2ban-client', null);
$db->mailbox('nowa@example.test');
$db->exec("INSERT INTO registration_events (ip, email, status, created_at) VALUES (?, 'nowa@example.test', 'success', NOW() - INTERVAL 1 HOUR)", [Ip::toBin('203.0.113.25')]);
$db->set(['new_accounts_last_digest' => (string) (time() - 90000)]);
$sys->calls('mail');
$job();
$job();
$mail = $sys->calls('mail');
ok(count($mail) === 1 && $mail[0][0] === 'boss@example.test' && str_contains($mail[0][2], 'nowa@example.test'), 'once a day: one mail with the accounts created since the last one');

finish();
