<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AdminGuard;
use App\Admin\AdminRepository;
use App\Admin\LogRetention;
use App\I18n\Lang;
use App\Security\Captcha;
use App\Security\Crypt;
use App\Security\Csrf;
use App\Security\Password;
use App\Settings\Settings;
use App\Support\Ip;
use App\Support\Urls;
use App\Support\View;
use App\System\Fail2ban;
use App\System\Health;
use App\System\JailConfig;
use App\System\Mailboxes;
use App\System\Postfix;
use App\Users\Accounts;
use App\Users\Registration;
use App\Users\UserRepository;
use PDO;

use function App\I18n\t;

final class PageData
{
    public function __construct(
        private PDO $pdo,
        private UserAdminRepository $users,
        private LogRepository $logs,
        private AdminRepository $admins,
        private BanActions $bans,
    ) {}

    public function html(): string
    {
        $tab = (string) ($_GET['tab'] ?? 'settings');
        $tab = in_array($tab, PanelController::TABS, true) ? $tab : 'settings';

        $flash = [];
        foreach (['success', 'error'] as $kind) {
            $flash[$kind] = (string) ($_SESSION['flash_' . $kind] ?? '');
            unset($_SESSION['flash_' . $kind]);
        }

        $lists = ['users' => $this->firstPage('users', $this->users->count(''), 'users', $this->users->rows('', [], 20, 0))];
        foreach (['reg', 'admin', 'audit', 'history'] as $list) {
            $lists[$list] = $this->firstPage($list, $this->logs->count($list), 'rows', $this->logs->rows($list, '', [], 20));
        }

        $banned = $tab === 'bans' ? Fail2ban::banned() : null;
        $names  = new UserRepository($this->pdo);

        return View::render(Ui::TPL . '/page.php', [
            'tab'           => $tab,
            'success'       => $flash['success'],
            'error'         => $flash['error'],
            'csrf'          => Csrf::token(),
            'admin'         => AdminGuard::username(),
            'theme'         => ($_COOKIE['mp_theme'] ?? '') === 'light' ? 'light' : 'dark',
            'stats'         => Stats::collect($this->pdo),
            'lists'         => $lists,
            'bansLoaded'    => $tab === 'bans',
            'bansRowsHtml'  => $tab === 'bans' ? View::render(Ui::TPL . '/partials/ban_rows.php', ['bans' => $this->bans->rows($banned ?? [])]) : '',
            'jails'         => array_keys($banned ?? []),
            'f2bAvail'      => $tab !== 'bans' || $banned !== null,
            'f2bConfig'     => JailConfig::load(),
            'pfAvail'       => Postfix::available(),
            'postfix'       => ['all' => Postfix::limits(), 'users' => Postfix::submissionLimits()],
            'delAvail'      => Mailboxes::canDelete(),
            'health'        => Health::report(),
            'pending'       => (new Registration($this->pdo, $names))->pending(),
            'domains'       => $names->domains(),
            'openDomains'   => $names->registrationDomains(),
            'reauthLimit'   => Reauth::LIMIT,
            'retentionNote' => LogRetention::note(),
            'webmailUrl'    => (Urls::onPanelHost() ? Urls::webmail() : '..') . '/portal.php?webmail=1',
            'pwd'           => [
                'min'    => Settings::int('pwd_min_length'),
                'max'    => Password::MAX_LENGTH,
                'admin'  => max(Password::ADMIN_MIN_LENGTH, Settings::int('pwd_min_length')),
                'upper'  => Settings::bool('pwd_require_upper'),
                'digit'  => Settings::bool('pwd_require_digit'),
                'spec'   => Settings::bool('pwd_require_special'),
                'common' => Settings::bool('pwd_block_common'),
            ],
            'totp'          => ['on' => $this->admins->hasCode(AdminGuard::id()), 'left' => $this->admins->backupCodesLeft(AdminGuard::id()), 'ready' => Crypt::ready()],
            'captchaError'  => Captcha::active() ? Captcha::secretError() : null,
            'settings'      => $this->settings(),
        ]);
    }

    /**
     * @param iterable<array<string,mixed>> $rows
     * @return array{rows:string,pages:string,total:int}
     */
    private function firstPage(string $list, int $total, string $var, iterable $rows): array
    {
        return [
            'rows'  => View::render(Ui::TPL . '/partials/' . ($list === 'users' ? 'user' : $list) . '_rows.php', [$var => $rows]),
            'pages' => Pagination::render(1, 20, $total, $list, t('pager.showing')),
            'total' => $total,
        ];
    }

    private static function ignoredByFail2ban(string $ip): bool
    {
        $list = JailConfig::state(JailConfig::load())['f2b_default_ignoreip'];
        if ($list['source'] !== 'file') {
            return true;
        }
        foreach (preg_split('/[\s,]+/', $list['value'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            if (Ip::inCidr($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,mixed> */
    private function settings(): array
    {
        $out = SettingsActions::values();
        foreach (['admin_lock_threshold', 'admin_lock_minutes', 'rc_max_recipients', 'rc_sendmail_delay', 'rc_login_rate_limit',
                  'pf_message_rate_limit', 'pf_connection_rate_limit', 'pf_connection_count_limit', 'notify_email'] as $key) {
            $out[$key] = Settings::text($key);
        }
        foreach (['notify_panel_login', 'notify_new_accounts', 'panel_login_hidden'] as $key) {
            $out[$key] = Settings::bool($key);
        }
        $texts = [];
        foreach (Lang::enabled() as $lang) {
            $texts[$lang] = [
                'forgot' => Settings::text('forgot_text.' . $lang),
                'rules'  => Settings::text('rules_text.' . $lang),
                'sample' => Lang::t('panel.texts.rules_sample', ['logs' => LogRetention::days() > 0 ? Lang::t('panel.texts.rules_sample_logs', [], $lang) : ''], $lang),
            ];
        }
        return $out + [
            'captcha'       => Captcha::panelState(),
            'two_addresses' => Urls::twoAddresses(),
            'languages'     => LanguageAdmin::listing(),
            'retention'     => ['days' => LogRetention::days(), 'last' => LogRetention::lastText()],
            'reserved_base' => Accounts::BASE_RESERVED,
            'trusted_ips'   => str_replace(',', "\n", Settings::text('trusted_ips')),
            'trusted_env'   => Ip::trustedFromEnv(),
            'own_ip'        => Ip::raw(),
            'own_ignored'   => self::ignoredByFail2ban(Ip::raw()),
            'texts'         => $texts,
        ];
    }
}
