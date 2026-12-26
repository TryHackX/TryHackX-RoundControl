<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

use App\Panel\ActionResult;
use App\System\Postfix;

const ADMIN_PASSWORD = 'Admin-Pass-12345!';

$db = ScratchDb::create();
$db->grants();
$db->administrator('boss@example.test', ADMIN_PASSWORD);
$db->mailbox('jan@example.test');
$db->domain('second.test');
$db->set(['default_language' => 'pl', 'recaptcha_secret' => 'SEKRET-ORYGINAL', 'registration_mode' => 'closed', 'registration_domains' => '']);
bootApp($db->env(['APP_ENV' => 'prod']));
$sys = new FakeSystem(tmpDir('system'));
$sys->install();
asAdmin($db, 'boss@example.test');
$count = $db->count(...);
$num   = static fn(string ...$keys): array => array_map(static fn(string $k): int => (int) $db->setting($k), $keys);
$audit = static fn(string $action, string $like = ''): int => $db->count('SELECT COUNT(*) FROM admin_audit_logs WHERE action_type = ? AND details LIKE ?', [$action, "%$like%"]);

group('panel: ustawienia, sekret CAPTCHA');
$post = ['update_settings' => '1', 'registration_mode' => 'closed', 'recaptcha_site_key' => 'sk', 'recaptcha_secret_key' => '', 'mailbox_quota_value' => '1',
         'mailbox_quota_unit' => 'GB', 'daily_send_limit' => '20', 'ip_max_accounts' => '3', 'ip_window_hours' => '24',
         'ip_total_limit' => '50', 'reserved_local_parts' => "Foo, BAR\nbaz*, zły, ?!", 'deleted_name_hold_days' => '30'];
$o = panel($post);
ok($o->error === '' && says($o->success, 'msg.settings.saved'), 'saveSettings: zapisane');
eq($db->setting('recaptcha_secret'), 'SEKRET-ORYGINAL', 'puste pole Secret Key zostawia zapisany sekret');
eq($db->setting('reserved_local_parts'), 'foo,bar,baz*', 'lista zarezerwowanych znormalizowana (małe litery, tylko poprawne wpisy)');
eq($db->setting('deleted_name_hold_days'), '30', 'dni blokady nazw zapisane');
eq($audit('SETTINGS_UPDATE', '50 → 20'), 1, 'the audit log says what changed: old → new');
ok(says(panel($post)->success, 'msg.common.unchanged') && $audit('SETTINGS_UPDATE') === 1, 'the same form again: nothing to save, no new entry');
panel(['recaptcha_secret_key' => 'SEKRET-NOWY', 'deleted_name_hold_days' => '99999'] + $post);
eq($db->setting('recaptcha_secret'), 'SEKRET-NOWY', 'wpisany Secret Key zastępuje zapisany');
eq([$audit('SETTINGS_UPDATE'), $audit('SETTINGS_UPDATE', 'SEKRET-')], [2, 0], '... the audit log knows that it changed, not what it is');
eq($db->setting('deleted_name_hold_days'), '3650', 'dni blokady przycięte do 3650');

group('ustawienia: puste i ujemne pola zostawiają zapisane wartości, za duże są przycinane');
$db->set(['daily_send_limit' => '50', 'mailbox_default_quota_mb' => '1024', 'ip_total_limit' => '15', 'deleted_name_hold_days' => '365']);
panel(['update_settings' => '1', 'mailbox_quota_value' => '', 'mailbox_quota_unit' => 'MiB', 'daily_send_limit' => '', 'deleted_name_hold_days' => '',
       'ip_max_accounts' => '0', 'ip_window_hours' => '99999999', 'ip_total_limit' => '-4']);
eq($num('daily_send_limit', 'deleted_name_hold_days', 'mailbox_default_quota_mb', 'ip_window_hours', 'ip_max_accounts', 'ip_total_limit'),
   [50, 365, 1024, 8760, 1, 1], 'ustawienia: puste pola bez zmian (nie 0 = bez limitu), za duże przycięte, ujemne do minimum (1)');
$noLimit = $count('SELECT COUNT(*) FROM virtual_users WHERE quota_mb = 0');
$o = panel(['update_settings' => '1', 'mailbox_quota_value' => '-3', 'mailbox_quota_unit' => 'GiB', 'apply_quota_to_all' => '1']);
ok($o->error !== '' && $num('mailbox_default_quota_mb') === [1024] && $count('SELECT COUNT(*) FROM virtual_users WHERE quota_mb = 0') === $noLimit,
    'domyślna quota ujemna: odmowa, "zastosuj do wszystkich" NIE uruchomione');
$o = panel(['update_settings' => '1', 'mailbox_quota_value' => '', 'mailbox_quota_unit' => 'GiB', 'apply_quota_to_all' => '1']);
ok(says($o->error, 'msg.settings.quota_needed'), '"zastosuj do wszystkich" bez wartości: odmowa');
$db->mailbox('admin@example.test', null, 9000);
$o = panel(['update_settings' => '1', 'mailbox_quota_value' => '2', 'mailbox_quota_unit' => 'GiB', 'apply_quota_to_all' => '1']);
ok($count("SELECT quota_mb FROM virtual_users WHERE email = 'jan@example.test'") === 2048 && $audit('QUOTA_ALL') === 1, '"zastosuj do wszystkich": konta mają nową wartość, wpis w dzienniku');
eq($count("SELECT quota_mb FROM virtual_users WHERE email = 'admin@example.test'"), 9000, '... skrzynka admin@ zachowuje swoją');

group('co osłabia ochronę, pyta o hasło; co ją wzmacnia, nie pyta');
$base  = ['update_settings' => '1', 'mailbox_quota_value' => '1', 'mailbox_quota_unit' => 'GiB'];
$rules = ['pwd_min_length' => '10', 'pwd_require_upper' => '1', 'pwd_require_digit' => '1', 'pwd_require_special' => '1', 'pwd_block_common' => '1'];
$start = ['registration_mode' => 'approval', 'registration_domains' => 'example.test', 'daily_send_limit' => '50', 'recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha',
          'recaptcha_site_key' => 'SITE', 'recaptcha_secret' => 'SECRET', 'admin_lock_threshold' => '5', 'admin_lock_minutes' => '15', 'notify_email' => 'owner@elsewhere.example',
          'notify_panel_login' => '1', 'notify_new_accounts' => '1', 'trusted_ips' => ''] + $rules;
$captcha = ['recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha'];
$forms = [
    ['open sign-up',                    true,  $base + $captcha + ['registration_mode' => 'open']],
    ['sign-up closed',                  false, $base + $captcha + ['registration_mode' => 'closed']],
    ['sign-up in one more domain',      true,  $base + $captcha + ['registration_domains_shown' => '1', 'registration_domains' => ['example.test', 'second.test']]],
    ['sign-up in no domain',            false, $base + $captcha + ['registration_domains_shown' => '1']],
    ['a higher send limit',             true,  $base + $captcha + ['daily_send_limit' => '51']],
    ['no send limit',                   true,  $base + $captcha + ['daily_send_limit' => '0']],
    ['a lower send limit',              false, $base + $captcha + ['daily_send_limit' => '49']],
    ['CAPTCHA off',                     true,  $base + ['captcha_provider' => 'recaptcha']],
    ['more wrong passwords allowed',    true,  ['update_security' => '1', 'admin_lock_threshold' => '6', 'admin_lock_minutes' => '15']],
    ['a shorter lock',                  true,  ['update_security' => '1', 'admin_lock_threshold' => '5', 'admin_lock_minutes' => '14']],
    ['a stricter lock',                 false, ['update_security' => '1', 'admin_lock_threshold' => '4', 'admin_lock_minutes' => '16']],
    ['shorter passwords',               true,  ['update_password_rules' => '1', 'pwd_min_length' => '9'] + $rules],
    ['passwords without a digit',       true,  ['update_password_rules' => '1'] + array_diff_key($rules, ['pwd_require_digit' => 1])],
    ['common passwords allowed',        true,  ['update_password_rules' => '1'] + array_diff_key($rules, ['pwd_block_common' => 1])],
    ['longer passwords',                false, ['update_password_rules' => '1', 'pwd_min_length' => '12'] + $rules],
    ['alarms to another address',       true,  ['update_notifications' => '1', 'notify_email' => 'thief@elsewhere.example', 'notify_panel_login' => '1', 'notify_new_accounts' => '1']],
    ['no mail about signing in',        true,  ['update_notifications' => '1', 'notify_email' => 'owner@elsewhere.example', 'notify_new_accounts' => '1']],
    ['no daily mail about accounts',    false, ['update_notifications' => '1', 'notify_email' => 'owner@elsewhere.example', 'notify_panel_login' => '1']],
    ['a trusted address',               true,  ['update_trusted' => '1', 'trusted_ips' => '203.0.113.5']],
];
foreach ($forms as [$what, $asks, $form]) {
    $db->set($start);
    $now = $db->column('SELECT CONCAT(k, "=", v) FROM app_settings ORDER BY k');
    $o   = panel($form);
    $unchanged = $db->column('SELECT CONCAT(k, "=", v) FROM app_settings ORDER BY k') === $now;
    if ($asks) {
        $p = panel($form + ['admin_confirm_password' => ADMIN_PASSWORD]);
        ok($o->reauth && $unchanged && !$p->reauth && $p->success !== '' && $db->column('SELECT CONCAT(k, "=", v) FROM app_settings ORDER BY k') !== $now, "$what: nothing is saved without the password, saved with it");
    } else {
        ok(!$o->reauth && !$unchanged && $o->success !== '', "$what: saved at once");
    }
}
$db->set($start + ['register_min_interval_seconds' => '20']);
ok(says(panel($base + $captcha + ['register_min_interval_seconds' => '45'])->success, 'msg.settings.saved') && $db->setting('register_min_interval_seconds') === '45'
    && $audit('SETTINGS_UPDATE', App\I18n\Lang::site('field.register_min_interval_seconds') . ': 20 → 45') === 1, 'the pause between accounts from one address can be set, and the audit log says so');
$words = static fn(string $kind, string $old, string $new): int => $audit($kind, App\I18n\Lang::site($old) . ' → ' . App\I18n\Lang::site($new));
ok($words('SETTINGS_UPDATE', 'panel.settings.reg.mode_approval', 'panel.settings.reg.mode_closed') === 1 && $words('NOTIFY_UPDATE', 'audit.yes', 'audit.no') === 2,
    'the audit log uses the words of the panel, not the codes of the database');
$db->set($start);
$o = panel(['update_trusted' => '1', 'trusted_ips' => '203.0.113.5', 'admin_confirm_password' => 'zle']);
ok($o->reauth && $db->setting('trusted_ips') === '' && $audit('REAUTH_FAILED') === 1, 'a wrong password: nothing is saved, the attempt is logged');
$_SESSION['reauth_fail'] = 0;

group('zaufane adresy, powiadomienia, teksty');
$trust = static fn(string $list): ActionResult => panel(['update_trusted' => '1', 'trusted_ips' => $list, 'admin_confirm_password' => ADMIN_PASSWORD]);
foreach (['0.0.0.0/0', '10.0.0.0/8', '203.0.113.0/33', '::/0', '2001:db8::/32', 'example.com', '203.0.113.5 cokolwiek', '203.0.113.0/x'] as $bad) {
    ok(says($trust($bad)->error, 'msg.trusted.bad') && $db->setting('trusted_ips') === '', "trusted: [$bad] refused");
}
$trust("203.0.113.5\n198.51.0.0/16, 2001:db8:1::/48 203.0.113.5");
eq($db->setting('trusted_ips'), '203.0.113.5,198.51.0.0/16,2001:db8:1::/48', 'trusted: addresses and networks, once each');
ok(App\Support\Ip::isTrusted('198.51.7.7') && App\Support\Ip::isTrusted('2001:db8:1:2::3') && !App\Support\Ip::isTrusted('198.52.0.1'), '... and they work at once');
ok(says(panel(['update_notifications' => '1', 'notify_email' => 'to nie adres', 'notify_panel_login' => '1'])->error, 'msg.notify.bad_email') && $db->setting('notify_email') === 'owner@elsewhere.example', 'alarms: a bad address is refused');
$text = ['update_texts' => '1', 'texts' => ['forgot_text.pl' => "Napisz do <b>nas</b>\r\ntutaj", 'rules_text.pl' => '', 'rc_des_key.pl' => 'x', 'default_language' => 'xx']];
$o = panel($text);
eq([$db->setting('forgot_text.pl'), $db->setting('rc_des_key.pl'), $db->setting('default_language'), (string) $db->setting('rules_version')], ["Napisz do <b>nas</b>\ntutaj", null, 'pl', ''],
    'texts: only the known keys are saved, the help text does not touch the version of the rules');
panel(['texts' => ['rules_text.pl' => 'Nowe zasady']] + $text);
eq($db->setting('rules_version'), date('Y-m-d'), 'new rules get the date of today');

group('limity wysyłania i łączenia');
$limits = static fn(array $more): ActionResult => panel($more + ['update_antispam' => '1', 'rc_max_recipients' => '10', 'rc_sendmail_delay' => '15', 'rc_login_rate_limit' => '0']);
$pf     = static fn(string $prefix, int $m, int $r, int $c): array => [$prefix . 'message_rate_limit' => (string) $m, $prefix . 'connection_rate_limit' => (string) $r, $prefix . 'connection_count_limit' => (string) $c];
$db->set(['rc_max_recipients' => '10', 'rc_sendmail_delay' => '15', 'rc_login_rate_limit' => '0']);
$sys->calls();
ok(says($limits($pf('pf_', 15, 10, 10))->success, 'msg.common.unchanged') && preg_grep('/update-postfix/', $sys->calls()) === [], 'the values that work already: Postfix is not touched');
$o = $limits($pf('pf_', 30, 20, 5) + $pf('pf_sub_', 40, 25, 8));
ok($o->error === '' && says($o->success, 'msg.antispam.saved') && Postfix::limits() === array_combine(array_keys(Postfix::OPTIONS), [30, 20, 5]) && Postfix::submissionLimits() === array_combine(array_keys(Postfix::OPTIONS), [40, 25, 8]),
    'new limits for the server and for mail programs reach Postfix, each its own');
eq([$num('pf_message_rate_limit', 'pf_sub_message_rate_limit'), $audit('ANTISPAM_UPDATE') > 0], [[30, 40], true], '... and the database, with an entry in the audit log');
$sys->fail('/usr/local/bin/update-postfix-limits.sh 1 ', 1, 'postfix check failed');
$sys->fail('/usr/local/bin/update-postfix-limits.sh 1 2 3', 1, 'postfix check failed');
$o = $limits($pf('pf_', 1, 2, 3));
ok(says($o->error, 'msg.antispam.postfix_failed') && str_contains($o->error, 'postfix check failed') && $num('pf_message_rate_limit') === [30], 'Postfix refuses: the reason is shown, the database keeps the values that work');
$sys->fail('/usr/local/bin/update-postfix-limits.sh 1 2 3', 5);
$o = $limits($pf('pf_', 1, 2, 3));
ok(says($o->error, 'msg.antispam.not_reloaded') && $num('pf_message_rate_limit') === [1], 'saved but not reloaded: both facts are told');
$sys->fail('/usr/local/bin/update-postfix-limits.sh', 1, 'sudo: a password is required');
$o = $limits(['rc_max_recipients' => '7'] + $pf('pf_', 9, 9, 9));
ok(says($o->error, 'msg.antispam.no_sudo') && $num('rc_max_recipients', 'pf_message_rate_limit') === [7, 1], 'no right to the script: webmail limits are saved, those of Postfix are not');
$sys->fail('/usr/local/bin/update-postfix-limits.sh', null);
panel(['update_antispam' => '1', 'rc_max_recipients' => '-5', 'rc_login_rate_limit' => '', 'pf_message_rate_limit' => '1e30', 'pf_connection_rate_limit' => '10', 'pf_connection_count_limit' => '10']);
eq($num('rc_max_recipients', 'pf_message_rate_limit'), [7, 1],
   'antyspam: ujemna wartość bez zmian (nie 0 = bez limitu w Roundcube), 1e30 to nie liczba');

group('config/panel_config.php: tylko dozwolone klucze rc_*');
$db->set(['rc_imap_host' => 'evil.example', 'rc_smtp_host' => 'evil.example', 'rc_max_recipients' => '12', 'rc_sendmail_delay' => 'abc',
          'rc_login_rate_limit' => '999999', 'rc_des_key' => 'x', 'rcx' => 'y', 'pwd_min_length' => '14']);
$file = putFile(tmpDir() . '/pc.php', '<?php $config = []; require ' . var_export(ROOT . '/config/panel_config.php', true) . '; echo json_encode([$config, array_keys(array_diff_key(get_defined_vars(), ["config" => 1, "argv" => 1, "argc" => 1, "_GET" => 1, "_POST" => 1, "_COOKIE" => 1, "_FILES" => 1, "_SERVER" => 1]))]);');
[$cfg, $left] = json_decode(runPhp([$file])[2], true) ?: [[], ['?']];
ok(!isset($cfg['imap_host']) && !isset($cfg['smtp_host']) && !isset($cfg['des_key']) && !isset($cfg['x']), 'obce klucze rc_* (imap_host, smtp_host, des_key) NIE trafiają do konfiguracji Roundcube');
eq($cfg['max_recipients'] ?? null, 12, 'rc_max_recipients zaimportowany');
ok(!isset($cfg['sendmail_delay']), 'wartość nienumeryczna odrzucona');
eq($cfg['login_rate_limit'] ?? null, 1000, 'wartość poza zakresem przycięta');
eq($cfg['password_minimum_length'] ?? null, 14, 'the minimum length of a password is the same in the webmail');
eq([$cfg['force_https'] ?? null, $cfg['identities_level'] ?? null], [true, 3], 'stałe ustawienia panelu zachowane');
eq($left, [], 'no variable of this file is left behind in Roundcube\'s configuration');

finish();
