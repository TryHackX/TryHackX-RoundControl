<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AdminGuard;
use App\Admin\AdminRepository;
use App\Admin\AuditLog;
use App\I18n\Lang;
use App\Security\Crypt;
use App\Security\Password;
use App\Security\Totp;
use App\Settings\Settings;
use App\Support\Ip;
use App\Support\Qr;
use App\Support\Session;
use App\System\Postfix;

use function App\I18n\t;

final class SecurityActions
{
    private const ROUNDCUBE = ['rc_max_recipients' => 100000, 'rc_sendmail_delay' => 86400, 'rc_login_rate_limit' => 1000];
    private const LIMIT_MAX = 999999;

    public function __construct(
        private AdminRepository $admins,
        private AuditLog $audit,
        private Reauth $reauth,
        private ActionResult $r,
    ) {}

    /** @param array<string,string> $new */
    private function store(array $new, string $action, string $saved): bool
    {
        $changes = new Changes(array_keys($new));
        foreach ($new as $key => $value) {
            Settings::set($key, $value);
        }
        $text = $changes->text();
        if ($text !== '') {
            $this->audit->log($action, $text);
            $this->r->refresh('audit');
        }
        $this->r->success = $text === '' ? t('msg.common.unchanged') : t($saved);
        return $text !== '';
    }

    public function saveSecurity(): void
    {
        $new = [
            'admin_lock_threshold' => (string) Form::int('admin_lock_threshold', 1, 100),
            'admin_lock_minutes'   => (string) Form::int('admin_lock_minutes', 1, 43200),
        ];
        $looser = (int) $new['admin_lock_threshold'] > Settings::int('admin_lock_threshold') || (int) $new['admin_lock_minutes'] < Settings::int('admin_lock_minutes');
        if ($looser && !$this->reauth->required('lock_rules', Lang::site('audit.reauth_what_security'))) {
            return;
        }
        $this->store($new, 'SECURITY_UPDATE', 'msg.security.saved');
        $this->r->values = $new;
    }

    public function savePasswordRules(): void
    {
        $new = ['pwd_min_length' => (string) Form::int('pwd_min_length', 8, 64)];
        $looser = (int) $new['pwd_min_length'] < Settings::int('pwd_min_length');
        foreach (['pwd_require_upper', 'pwd_require_digit', 'pwd_require_special', 'pwd_block_common'] as $key) {
            $new[$key] = isset($_POST[$key]) ? '1' : '0';
            $looser    = $looser || ($new[$key] === '0' && Settings::bool($key));
        }
        if ($looser && !$this->reauth->required('password_rules', Lang::site('audit.reauth_what_security'))) {
            return;
        }
        $this->store($new, 'PASSWORD_RULES', 'msg.password_rules.saved');
        $this->r->values = ['pwd_min_length' => $new['pwd_min_length']];
    }

    public function saveNotifications(): void
    {
        $email = trim((string) ($_POST['notify_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->r->error = t('msg.notify.bad_email');
            return;
        }
        $new = [
            'notify_email'        => strtolower($email),
            'notify_panel_login'  => isset($_POST['notify_panel_login']) ? '1' : '0',
            'notify_new_accounts' => isset($_POST['notify_new_accounts']) ? '1' : '0',
        ];
        $weaker = ($new['notify_panel_login'] === '0' && Settings::bool('notify_panel_login'))
            || (Settings::text('notify_email') !== '' && $new['notify_email'] !== Settings::text('notify_email'));
        if ($weaker && !$this->reauth->required('notify', Lang::site('audit.reauth_what_notify'))) {
            return;
        }
        $this->store($new, 'NOTIFY_UPDATE', 'msg.notify.saved');
        $this->r->values = ['notify_email' => $new['notify_email']];
    }

    public function savePanelEntry(): void
    {
        $this->store(['panel_login_hidden' => isset($_POST['panel_login_hidden']) ? '1' : '0'], 'PANEL_ENTRY', 'msg.panel_entry.saved');
    }

    public function saveTrusted(): void
    {
        $list = preg_split('/[\s,;]+/', (string) ($_POST['trusted_ips'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($list as $entry) {
            [$addr, $mask] = array_pad(explode('/', $entry, 2), 2, null);
            $bits = strlen((string) Ip::toBin($addr)) * 8;
            if ($bits === 0 || ($mask !== null && (!ctype_digit($mask) || (int) $mask > $bits || (int) $mask < ($bits === 32 ? 16 : 48)))) {
                $this->r->error = t('msg.trusted.bad', ['value' => mb_substr($entry, 0, 60)]);
                return;
            }
        }
        $new = implode(',', array_values(array_unique($list)));
        if ($new !== Settings::text('trusted_ips') && !$this->reauth->required('trusted', Lang::site('audit.reauth_what_trusted'))) {
            return;
        }
        $this->store(['trusted_ips' => $new], 'TRUSTED_UPDATE', 'msg.trusted.saved');
        $this->r->values = ['trusted_ips' => str_replace(',', "\n", $new)];
    }

    public function changePassword(): void
    {
        $new = (string) ($_POST['new_password'] ?? '');
        if ($new !== (string) ($_POST['confirm_password'] ?? '')) {
            $this->r->error = t('msg.password.mismatch');
            return;
        }
        $problem = Password::problem($new, AdminGuard::username(), true);
        if ($problem !== null) {
            $this->r->error = Password::problemText($problem, true);
            return;
        }
        $admin = $this->reauth->confirm((string) ($_POST['current_password'] ?? ''), Lang::site('audit.reauth_what_password'));
        if ($admin === null) {
            $this->r->values = ['current_password' => ''];
            return;
        }
        $hash = Password::adminHash($new);
        $this->admins->updatePassword($admin['id'], $hash);
        $_SESSION['admin_fp'] = hash('sha256', $hash);
        Session::regenerate();
        $this->audit->log('ADMIN_PASS_CHANGE', Lang::site('audit.admin_pass_change'));
        $this->r->success = t('msg.password.changed');
        $this->r->values  = ['current_password' => '', 'new_password' => '', 'confirm_password' => ''];
        $this->r->refresh('audit');
    }

    public function startCode(): void
    {
        if (!Crypt::ready()) {
            $this->r->error = t('msg.totp.no_key');
            return;
        }
        $secret = Totp::newSecret();
        $_SESSION['totp_new'] = ['secret' => $secret, 'at' => time()];
        $this->r->success = '';
        $uri = Totp::uri($secret, AdminGuard::username(), 'RoundControl');
        $this->r->data = ['qr' => Qr::svg($uri), 'uri' => $uri, 'secret' => trim(chunk_split($secret, 4, ' '))];
    }

    public function enableCode(): void
    {
        $new = $_SESSION['totp_new'] ?? null;
        if (!is_array($new) || time() - (int) $new['at'] > 1800) {
            $this->r->error = t('msg.totp.start_again');
            return;
        }
        $step = Totp::verify((string) $new['secret'], preg_replace('/\s+/', '', (string) ($_POST['code'] ?? '')) ?? '', 0);
        if ($step === null) {
            $this->r->error = t('msg.totp.wrong');
            return;
        }
        $admin = $this->passwordFor('totp', 'audit.reauth_what_totp');
        if ($admin === null) {
            return;
        }
        $backup = Totp::newBackupCodes();
        if (!$this->admins->enableCode($admin['id'], (string) $new['secret'], $step, $backup)) {
            $this->r->error = t('msg.totp.no_key');
            return;
        }
        unset($_SESSION['totp_new']);
        $this->audit->log('TOTP_ON', Lang::site('audit.totp_on'));
        $this->r->success = t('msg.totp.enabled');
        $this->r->data    = ['backup' => $backup, 'totp' => true];
        $this->r->refresh('audit');
    }

    public function disableCode(): void
    {
        $admin = $this->passwordFor('totp', 'audit.reauth_what_totp');
        if ($admin === null) {
            return;
        }
        $this->admins->disableCode($admin['id']);
        $this->audit->log('TOTP_OFF', Lang::site('audit.totp_off'));
        $this->r->success = t('msg.totp.disabled');
        $this->r->data    = ['totp' => false];
        $this->r->refresh('audit');
    }

    public function newBackupCodes(): void
    {
        $admin = $this->passwordFor('totp', 'audit.reauth_what_totp');
        if ($admin === null) {
            return;
        }
        $backup = Totp::newBackupCodes();
        $this->admins->replaceBackupCodes($admin['id'], $backup);
        $this->audit->log('TOTP_BACKUP', Lang::site('audit.totp_backup'));
        $this->r->success = t('msg.totp.new_backup');
        $this->r->data    = ['backup' => $backup];
        $this->r->refresh('audit');
    }

    /** @return array{id:int,pwd_hash:string}|null */
    private function passwordFor(string $reason, string $what): ?array
    {
        return $this->reauth->required($reason, Lang::site($what)) ? $this->reauth->confirm('', '') : null;
    }

    public function saveAntispam(): void
    {
        $new = [];
        foreach (self::ROUNDCUBE as $key => $max) {
            $new[$key] = (string) Form::int($key, 0, $max);
        }
        $changed = $this->store($new, 'ANTISPAM_UPDATE', 'msg.antispam.saved');
        $this->r->values = $new;
        foreach (['' => 'pf_', 'submission' => 'pf_sub_'] as $scope => $prefix) {
            if (!$this->savePostfix($prefix, $scope === 'submission', $changed)) {
                return;
            }
        }
    }

    private function savePostfix(string $prefix, bool $submission, bool &$changed): bool
    {
        $posted = [];
        foreach (array_keys(Postfix::OPTIONS) as $key) {
            $raw = trim((string) ($_POST[$prefix . $key] ?? ''));
            if (!ctype_digit($raw) || strlen($raw) > 6) {
                return true;
            }
            $posted[$key] = min(self::LIMIT_MAX, (int) $raw);
        }
        $common  = Postfix::limits();
        $running = $submission ? (Postfix::submissionLimits() ?? []) + ($common ?? []) : $common;
        if ($running !== null && array_intersect_key($running, $posted) == $posted) {
            return true;
        }
        $place = t($submission ? 'msg.antispam.place_users' : 'msg.antispam.place_all');
        if (!Postfix::available()) {
            $this->r->error = t('msg.antispam.no_sudo');
            return false;
        }
        $res   = Postfix::apply($posted, $submission);
        $saved = $res['ok'] || $res['code'] === Postfix::SAVED_NOT_RELOADED;
        if ($saved) {
            $keys = [];
            foreach ($posted as $key => $n) {
                $keys[$prefix . $key] = (string) $n;
            }
            $changed = $this->store($keys, 'ANTISPAM_UPDATE', 'msg.antispam.saved') || $changed;
            $this->r->values += $keys;
        }
        if ($res['ok']) {
            $this->r->success = t('msg.antispam.saved');
            return true;
        }
        $this->r->error = $saved
            ? t('msg.antispam.not_reloaded')
            : t('msg.antispam.postfix_failed', ['place' => $place, 'detail' => $res['output'] !== '' ? $res['output'] : t('msg.antispam.script_error')]);
        return false;
    }
}
