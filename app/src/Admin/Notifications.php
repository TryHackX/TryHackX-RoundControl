<?php
declare(strict_types=1);

namespace App\Admin;

use App\I18n\Lang;
use App\Settings\Settings;
use App\Support\Database;
use App\Support\Mailer;
use App\Support\Urls;
use Throwable;

final class Notifications
{
    /** @return string[] */
    private static function recipients(): array
    {
        $to = (new AdminRepository(Database::pdo()))->emails();
        $to[] = trim(Settings::text('notify_email'));
        return array_values(array_unique(array_filter(array_map('strtolower', $to), static fn(string $a): bool => filter_var($a, FILTER_VALIDATE_EMAIL) !== false)));
    }

    /** @param array<string,int|string> $params */
    private static function send(string $key, array $params): void
    {
        try {
            foreach (self::recipients() as $to) {
                Mailer::later($to, Lang::site('mail.' . $key . '.subject', $params), Lang::site('mail.' . $key . '.body', $params));
            }
        } catch (Throwable $e) {
            error_log('mailpanel: the notice "' . $key . '" was not prepared: ' . $e->getMessage());
        }
    }

    public static function panelLogin(string $admin, string $ip): void
    {
        if (Settings::bool('notify_panel_login')) {
            self::send('panel_login', ['admin' => $admin, 'ip' => $ip, 'when' => date('Y-m-d H:i')]);
        }
    }

    public static function lockout(string $admin, string $ip): void
    {
        if (Settings::bool('notify_panel_login')) {
            self::send('lockout', ['admin' => $admin, 'ip' => $ip, 'when' => date('Y-m-d H:i')]);
        }
    }

    public static function accountWaiting(string $email, string $ip): void
    {
        self::send('waiting', ['email' => $email, 'ip' => $ip, 'url' => Urls::panel()]);
    }

    /** @param string[] $accounts */
    public static function newAccounts(array $accounts): void
    {
        if ($accounts !== [] && Settings::bool('notify_new_accounts')) {
            self::send('new_accounts', ['n' => count($accounts), 'list' => implode("\n", $accounts)]);
        }
    }
}
