<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AuditLog;
use App\Admin\LogRetention;
use App\I18n\Lang;
use App\Portal\Texts;
use App\Security\Captcha;
use App\Security\Csrf;
use App\Settings\Settings;
use App\Support\Env;
use App\Support\View;
use App\Users\Accounts;
use App\Users\Registration;
use App\Users\UserRepository;
use PDO;

use function App\I18n\t;

final class SettingsActions
{
    private const GENERAL = [
        'mailbox_default_quota_mb', 'daily_send_limit', 'registration_mode', 'registration_domains', 'registration_max_per_day',
        'ip_max_accounts', 'ip_window_hours', 'ip_total_limit', 'register_min_interval_seconds', 'reserved_local_parts',
        'deleted_name_hold_days',
    ];
    private const OPENNESS = ['closed' => 0, 'approval' => 1, 'open' => 2];

    public function __construct(
        private PDO $pdo,
        private UserAdminRepository $users,
        private AuditLog $audit,
        private Reauth $reauth,
        private ActionResult $r,
    ) {}

    public function saveSettings(): void
    {
        $all     = isset($_POST['apply_quota_to_all']);
        $quotaMb = Quota::parse((string) ($_POST['mailbox_quota_value'] ?? ''), Quota::normalizeUnit($_POST['mailbox_quota_unit'] ?? 'MiB'));
        if ($quotaMb === false || ($all && $quotaMb === null)) {
            $this->r->error = t($quotaMb === false ? 'msg.common.bad_quota' : 'msg.settings.quota_needed');
            return;
        }
        $mode = (string) ($_POST['registration_mode'] ?? Registration::mode());
        $mode = in_array($mode, Registration::MODES, true) ? $mode : Registration::mode();
        $new  = [
            'mailbox_default_quota_mb' => (string) ($quotaMb ?? Settings::int('mailbox_default_quota_mb')),
            'daily_send_limit'         => (string) Form::int('daily_send_limit', 0, SendLimit::MAX),
            'registration_mode'        => $mode,
            'registration_domains'     => $this->postedDomains(),
            'registration_max_per_day' => (string) Form::int('registration_max_per_day', 0, 100000),
            'ip_max_accounts'          => (string) Form::int('ip_max_accounts', 1, 1000),
            'ip_window_hours'          => (string) Form::int('ip_window_hours', 1, 8760),
            'ip_total_limit'           => (string) Form::int('ip_total_limit', 1, 100000),
            'register_min_interval_seconds' => (string) Form::int('register_min_interval_seconds', 0, 86400),
            'reserved_local_parts'     => isset($_POST['reserved_local_parts'])
                ? implode(',', Accounts::parseList((string) $_POST['reserved_local_parts'])) : Settings::text('reserved_local_parts'),
            'deleted_name_hold_days'   => (string) Form::int('deleted_name_hold_days', 0, 3650),
        ];
        $captcha = $this->captchaPlan();
        foreach ($this->sensitive($new, $captcha['set']) as $reason => $what) {
            if (!$this->reauth->required($reason, Lang::site('audit.reauth_what_' . $what))) {
                return;
            }
        }

        $changes = new Changes(array_merge(self::GENERAL, Captcha::SETTING_KEYS));
        foreach ($new + $captcha['set'] as $key => $value) {
            Settings::set($key, $value);
        }
        $extra = '';
        if ($all) {
            $count = $this->users->applyQuotaToAll((int) $new['mailbox_default_quota_mb']);
            $extra = ' ' . t('msg.settings.quota_applied', ['count' => $count]);
            $this->r->refresh('users');
            $this->audit->log('QUOTA_ALL', Lang::site('audit.quota_all', ['quota' => Quota::display((int) $new['mailbox_default_quota_mb']), 'count' => $count]));
        }
        $changed = $changes->text();
        if ($changed !== '') {
            $this->audit->log('SETTINGS_UPDATE', $changed);
        }
        $this->r->refresh('audit');
        $this->r->success = ($changed === '' && $extra === '' ? t('msg.common.unchanged') : t('msg.settings.saved')) . $extra;
        if ($mode !== 'closed' && $new['registration_domains'] === '') {
            $this->r->success .= ' ' . t('msg.settings.no_open_domain');
            $this->r->keep = true;
        }
        if ($captcha['note'] !== '') {
            $this->r->success .= ' ' . $captcha['note'];
            $this->r->keep = true;
        }
        $this->r->error = $captcha['error'];
        $this->r->values = self::values();
        $this->r->data['captcha_secret_set'] = array_map(static fn(array $k): bool => $k['secret_set'], Captcha::panelState()['keys']);
    }

    private function postedDomains(): string
    {
        if (!isset($_POST['registration_domains_shown'])) {
            return Settings::text('registration_domains');
        }
        $known = (new UserRepository($this->pdo))->domains();
        return implode(',', array_values(array_intersect($known, array_map('strtolower', array_map('strval', (array) ($_POST['registration_domains'] ?? []))))));
    }

    /**
     * @param array<string,string> $new
     * @param array<string,string> $captcha
     * @return array<string,string>
     */
    private function sensitive(array $new, array $captcha): array
    {
        $why   = [];
        $split = static fn(string $s): array => array_filter(explode(',', $s));
        $added = array_diff($split($new['registration_domains']), $split(Settings::text('registration_domains')));
        if (self::OPENNESS[$new['registration_mode']] > self::OPENNESS[Registration::mode()] || ($added !== [] && $new['registration_mode'] !== 'closed')) {
            $why['registration'] = 'registration';
        }
        if (SendLimit::looser((int) $new['daily_send_limit'], Settings::int('daily_send_limit'))) {
            $why['send_limit'] = 'send_limit';
        }
        if (Captcha::active() && ($captcha['recaptcha_enabled'] ?? '1') === '0') {
            $why['captcha_off'] = 'captcha';
        }
        return $why;
    }

    /** @return array{set:array<string,string>,error:string,note:string} */
    private function captchaPlan(): array
    {
        $now    = Captcha::config();
        $set    = [];
        $errors = [];
        foreach (Captcha::PROVIDERS as $pid => $label) {
            if (isset($_POST[$pid . '_site_key'])) {
                $site = trim((string) $_POST[$pid . '_site_key']);
                if ($site === '' || Captcha::validKey($site)) {
                    $set[$pid . '_site_key'] = $site;
                } else {
                    $errors[] = t('msg.captcha.bad_site_key', ['provider' => t($label)]);
                }
            }
            $secret = trim((string) ($_POST[$pid . '_secret_key'] ?? ''));
            if ($secret !== '') {
                if (Captcha::validKey($secret)) {
                    $set[$pid . '_secret'] = $secret;
                } else {
                    $errors[] = t('msg.captcha.bad_secret', ['provider' => t($label)]);
                }
            }
        }
        if (isset($_POST['recaptcha_v3_min_score'])) {
            $raw = str_replace(',', '.', trim((string) $_POST['recaptcha_v3_min_score']));
            if (is_numeric($raw)) {
                $set['recaptcha_v3_min_score'] = (string) max(0.0, min(1.0, round((float) $raw, 2)));
            }
        }
        $old    = Captcha::providerOf($now);
        $wanted = (string) ($_POST['captcha_provider'] ?? $old);
        if (!isset(Captcha::PROVIDERS[$wanted])) {
            $errors[] = t('msg.captcha.bad_provider');
            $wanted = $old;
        }
        if (!isset($_POST['recaptcha_enabled'])) {
            $set += ['captcha_provider' => $wanted];
            $set['recaptcha_enabled'] = '0';
            return ['set' => $set, 'error' => implode(' ', $errors), 'note' => ''];
        }

        $next = ['recaptcha_enabled' => '1', 'captcha_provider' => $wanted] + $set + $now;
        $bad  = null;
        if (!Captcha::activeIn($next)) {
            $bad = 'msg.captcha.no_keys';
        } elseif (!Env::isDev() && Captcha::secretRejectedIn($next) === true) {
            $bad = 'msg.captcha.secret_rejected';
        }
        if ($bad === null) {
            $changed = !Captcha::activeIn($now) || $wanted !== $old || isset($set[$wanted . '_secret']);
            $set['captcha_provider']  = $wanted;
            $set['recaptcha_enabled'] = '1';
            if ($changed) {
                $set['captcha_secret_error'] = '';
            }
            return ['set' => $set, 'error' => implode(' ', $errors), 'note' => $changed && $wanted !== 'turnstile' ? t('msg.captcha.try_it') : ''];
        }
        $errors[] = t($bad, ['provider' => t(Captcha::PROVIDERS[$wanted])]);
        if (Captcha::activeIn($now)) {
            unset($set[$old . '_site_key'], $set[$old . '_secret']);
            $errors[] = t('msg.captcha.kept_old', ['provider' => t(Captcha::PROVIDERS[$old])]);
        } else {
            $set['captcha_provider']  = $wanted;
            $set['recaptcha_enabled'] = '0';
        }
        return ['set' => $set, 'error' => implode(' ', $errors), 'note' => ''];
    }

    /** @return array<string,string|bool> */
    public static function values(): array
    {
        [$value, $unit] = Quota::toBest(Settings::int('mailbox_default_quota_mb'));
        $captcha = Captcha::panelState();
        $out = [
            'mailbox_quota_value'      => (string) $value,
            'mailbox_quota_unit'       => $unit,
            'apply_quota_to_all'       => false,
            'daily_send_limit'         => Settings::text('daily_send_limit'),
            'registration_mode'        => Registration::mode(),
            'registration_max_per_day' => Settings::text('registration_max_per_day'),
            'ip_max_accounts'          => Settings::text('ip_max_accounts'),
            'ip_window_hours'          => Settings::text('ip_window_hours'),
            'ip_total_limit'           => Settings::text('ip_total_limit'),
            'register_min_interval_seconds' => Settings::text('register_min_interval_seconds'),
            'reserved_local_parts'     => Settings::text('reserved_local_parts'),
            'deleted_name_hold_days'   => Settings::text('deleted_name_hold_days'),
            'recaptcha_enabled'        => $captcha['enabled'],
            'captcha_provider'         => $captcha['provider'],
            'recaptcha_v3_min_score'   => $captcha['min_score'],
        ];
        foreach ($captcha['keys'] as $pid => $k) {
            $out[$pid . '_site_key']   = $k['site'];
            $out[$pid . '_secret_key'] = '';
        }
        return $out;
    }

    public function saveTexts(): void
    {
        $keys = [];
        foreach (Lang::enabled() as $lang) {
            foreach (['forgot_text', 'rules_text'] as $name) {
                $keys[] = $name . '.' . $lang;
            }
        }
        $changes = new Changes($keys);
        $posted  = (array) ($_POST['texts'] ?? []);
        foreach ($keys as $key) {
            if (isset($posted[$key]) && is_string($posted[$key])) {
                Settings::set($key, mb_substr(trim(str_replace("\r\n", "\n", $posted[$key])), 0, Texts::MAX));
            }
        }
        $list = $changes->list();
        if (array_filter(array_keys($list), static fn(string $k): bool => str_starts_with($k, 'rules_text')) !== []) {
            Settings::set('rules_version', date('Y-m-d'));
        }
        if ($list === []) {
            $this->r->success = t('msg.common.unchanged');
            return;
        }
        $this->audit->log('TEXTS_UPDATE', $changes->text());
        $this->r->success = t('msg.texts.saved');
        $this->r->refresh('audit');
    }

    public function languageOp(): void
    {
        $r = (new LanguageAdmin($this->audit))->handle($_POST, $_FILES);
        if (isset($r['confirm']) && !$this->r->confirmed(t('msg.lang.replace_title'), $r['msg'], t('msg.lang.replace_ok'))) {
            return;
        }
        $this->r->success = $r['ok'] ? $r['msg'] : '';
        $this->r->error   = $r['ok'] ? '' : $r['msg'];
        $this->r->keep    = !empty($r['keep']);
        $listing = LanguageAdmin::listing();
        $this->r->data['languages_html']   = View::render(Ui::TPL . '/partials/lang_rows.php', ['lang' => $listing, 'csrf' => Csrf::token()]);
        $this->r->data['lang_switch_html'] = View::render(APP_ROOT . '/templates/partials/lang_switch.php', ['langSwitchTab' => 'settings']);
        $this->r->data['lang_sources']     = array_map(static fn(array $l): array => [$l['code'], strtoupper($l['code']) . ' — ' . $l['name']], $listing['rows']);
        $this->r->data += array_intersect_key($r, ['dropped' => 1, 'warnings' => 1]);
        $this->r->refresh('audit');
    }

    public function saveRetention(): void
    {
        $raw  = (string) ($_POST['log_retention_days'] ?? '');
        $days = ctype_digit($raw) ? (int) $raw : -1;
        if (!in_array($days, LogRetention::OPTIONS, true)) {
            $this->r->error = t('msg.retention.bad_value');
            return;
        }
        $old = LogRetention::days();
        if ($days > 0 && ($old === 0 || $days < $old)) {
            $n = LogRetention::affected($this->pdo, $days);
            if ($n > 0 && !$this->r->confirmed(t('msg.retention.shorter_title'), t('msg.retention.shorter_text', ['n' => $n, 'days' => $days]), t('panel.common.save'))) {
                return;
            }
        }
        $changes = new Changes(['log_retention_days']);
        Settings::set('log_retention_days', (string) $days);
        if ($changes->list() !== []) {
            $this->audit->log('LOG_RETENTION_SET', Lang::site('audit.retention_set', ['what' => Lang::site('panel.retention.opt_' . $days)]));
        }
        $this->r->success = t('msg.retention.saved', ['what' => t('panel.retention.opt_' . $days)]);
        $this->r->values  = ['log_retention_days' => (string) $days];
        $this->r->data['retention_note'] = LogRetention::note();
        $this->r->refresh('audit');
    }

    public function cleanupLogsNow(): void
    {
        $days = LogRetention::days();
        $n    = LogRetention::affected($this->pdo, $days);
        if ($n > 0 && !$this->r->confirmed(t('msg.retention.clean_title'), t('msg.retention.clean_text', ['n' => $n, 'days' => $days]), t('panel.retention.clean_now'))) {
            return;
        }
        $n = LogRetention::run($this->pdo, true);
        $this->r->success = t('msg.retention.cleaned', LogRetention::counts($n));
        $this->r->refresh('audit', 'reg', 'admin', 'history');
        $this->r->data['retention_last'] = LogRetention::lastText();
    }
}
