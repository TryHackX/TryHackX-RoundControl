<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Panel\ActionResult;
use App\Panel\Fail2banActions;
use App\System\JailConfig;

const HELPER = '/usr/local/sbin/mailpanel-f2b-apply';

$db = ScratchDb::create();
$db->grants();
$db->administrator('boss@example.test', 'Admin-Pass-12345!');
$db->set(['default_language' => 'pl']);
$sys  = new FakeSystem(tmpDir('system'));
$file = $sys->jailFile();
$text = repoFile('system/fail2ban/jail.local.example');
putFile($file, $text);
bootApp($db->env(['APP_ENV' => 'prod', 'F2B_JAIL_LOCAL' => $file]));
$sys->install();
asAdmin($db, 'boss@example.test');

$form  = Fail2banActions::formValues();
$now   = static fn(): string => (string) file_get_contents($file);
$audit = static fn(): array => $db->column("SELECT details FROM admin_audit_logs WHERE action_type = 'FAIL2BAN_UPDATE' ORDER BY id");
/** The form as the browser sends it, with these fields changed; null = the field is not sent. */
$save  = static function (array $change = [], bool $password = true) use ($form): ActionResult {
    $post = ['save_fail2ban' => '1'] + ($password ? ['admin_confirm_password' => 'Admin-Pass-12345!'] : []);
    foreach (array_merge($form, $change) as $k => $v) {
        if ($v !== false && $v !== null) {
            $post[$k] = $v === true ? '1' : (string) $v;
        }
    }
    return panel($post);
};
/** Lines that differ from $before: "old → new". */
$diff = static function (string $before) use ($now): array {
    [$a, $b] = [explode("\n", $before), explode("\n", $now())];
    return count($a) !== count($b) ? ['another number of lines'] : array_values(array_map(static fn(int $i): string => "$a[$i] → $b[$i]", array_keys(array_diff_assoc($b, $a))));
};

group('formularz: wartości z pliku, zapis zmienia tylko swoje linie');
eq([$form['f2b_default_bantime'], $form['f2b_default_bantime_unit'], $form['f2b_recidive_bantime'], $form['f2b_recidive_bantime_unit'], $form['f2b_dovecot_enabled'], $form['f2b_default_ignoreip']],
    ['1', 'h', '1', 'w', true, '127.0.0.1/8 ::1'], 'times split into a number and a unit, switches, addresses');
$sys->calls();
$o = $save();
ok(says($o->success, 'msg.f2b.unchanged') && $sys->calls() === [] && $now() === $text, 'the form sent back unchanged: nothing to save, the helper is not called');
$o = $save(['f2b_dovecot_maxretry' => '3'], false);
ok($o->reauth && $now() === $text, 'a change asks for the administrator\'s password first');
$o = $save(['f2b_dovecot_maxretry' => '3', 'f2b_recidive_bantime' => '2', 'f2b_postfix_enabled' => null, 'f2b_default_ignoreip' => '127.0.0.1/8 ::1 203.0.113.0/24']);
ok(says($o->success, 'msg.f2b.saved') && $o->error === '', 'saved');
eq($diff($text), ['ignoreip = 127.0.0.1/8 ::1 → ignoreip = 127.0.0.1/8 ::1 203.0.113.0/24', 'maxretry = 5 → maxretry = 3', 'enabled = true → enabled = false', 'bantime = 1w → bantime = 2w'],
    '... only these four lines differ, comments and jails the panel does not know stay');
$c = JailConfig::parse($now());
eq([$c['dovecot']['maxretry'], $c['postfix-sasl']['maxretry'], $c['postfix-sasl']['enabled'], $c['dovecot']['enabled']], ['3', '5', 'false', 'true'], '... each in its own jail');
ok(count($audit()) === 1 && str_contains($audit()[0], '[dovecot] maxretry: 5 → 3') && str_contains($audit()[0], '[recidive] bantime: 1w → 2w'), '... the audit log lists old and new values');
eq($o->values['f2b_recidive_bantime'] . $o->values['f2b_recidive_bantime_unit'], '2w', '... the form gets the saved values back');
$o = $save(['f2b_recidive_bantime_unit' => 'forever', 'f2b_recidive_bantime' => '']);
ok(JailConfig::banSeconds('recidive') === -1 && ($o->values['f2b_recidive_bantime_unit'] ?? '') === 'forever', 'a ban for good is written as -1 and read back');

group('złe i skrajne wartości');
putFile($file, $text);
$n = count($audit());
foreach (['f2b_dovecot_maxretry' => ['x', '-1', '1.5'], 'f2b_dovecot_bantime' => ['0', '10m; reboot', 'abc'], 'f2b_default_bantime_factor' => ['x'],
          'f2b_default_ignoreip' => ['127.0.0.1/8 0.0.0.0/0', '10.0.0.0/7', "203.0.113.5]\n[sshd", '$(id)', '::/0']] as $field => $values) {
    foreach ($values as $v) {
        $o = $save([$field => $v]);
        ok(says($o->error, 'msg.f2b.bad_value') && says($o->error, 'msg.f2b.nothing_saved') && $o->success === '' && $now() === $text, "$field = [" . addcslashes($v, "\n") . ']: refused, nothing saved');
    }
}
$o = $save(['f2b_dovecot_maxretry' => '999', 'f2b_dovecot_findtime' => '1', 'f2b_dovecot_findtime_unit' => 'm', 'f2b_default_bantime_factor' => '50']);
ok(says($o->success, 'msg.f2b.clamped') && $o->keep, 'values past the limits are cut, and the panel says so');
$c = JailConfig::parse($now());
eq([$c['dovecot']['maxretry'], $c['dovecot']['findtime'], $c['DEFAULT']['bantime.factor']], ['100', '1m', '10'], '... to the limit');
eq(count($audit()), $n + 1, 'one entry for all of it');

group('gdy pomocnik odmawia');
$before = $now();
foreach ([1 => 'cmd.f2b_refused', 2 => 'cmd.f2b_reload_failed', 3 => 'cmd.f2b_write_failed', 4 => 'cmd.f2b_read_only', 5 => 'cmd.f2b_replaced', 9 => 'cmd.f2b_failed'] as $code => $message) {
    $sys->fail(HELPER, $code, 'ERROR Failed during configuration');
    $o = $save(['f2b_dovecot_maxretry' => '7']);
    ok(says($o->error, $message) && $o->success === '' && count($audit()) === $n + 1, "exit code $code: its own explanation, no entry in the audit log");
}
$sys->fail(HELPER, null);
eq($now(), $before, '... the file is the old one');
unlink($file);
$o = $save(['f2b_dovecot_maxretry' => '7']);
ok(says($o->error, 'panel.f2b.unavailable'), 'the file cannot be read: said so');

finish();
