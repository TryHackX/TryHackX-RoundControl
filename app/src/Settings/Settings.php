<?php
declare(strict_types=1);

namespace App\Settings;

use App\Support\Database;
use App\Users\Accounts;
use PDO;

final class Settings
{
    public const DEFAULTS = [
        'registration_mode'             => 'closed',
        'registration_domains'          => '',
        'registration_max_per_day'      => '20',
        'ip_max_accounts'               => '3',
        'ip_window_hours'               => '24',
        'ip_total_limit'                => '15',
        'register_min_interval_seconds' => '20',
        'mailbox_default_quota_mb'      => '1024',
        'daily_send_limit'              => '50',
        'admin_lock_threshold'          => '5',
        'admin_lock_minutes'            => '15',
        'pwd_min_length'                => '10',
        'pwd_require_upper'             => '1',
        'pwd_require_digit'             => '1',
        'pwd_require_special'           => '1',
        'pwd_block_common'              => '1',
        'recaptcha_enabled'             => '0',
        'captcha_provider'              => 'recaptcha',
        'recaptcha_v3_min_score'        => '0.5',
        'captcha_secret_error'          => '',
        'rc_max_recipients'             => '10',
        'rc_sendmail_delay'             => '15',
        'rc_login_rate_limit'           => '0',
        'pf_message_rate_limit'         => '15',
        'pf_connection_rate_limit'      => '10',
        'pf_connection_count_limit'     => '10',
        'reserved_local_parts'          => Accounts::DEFAULT_EXTRA,
        'deleted_name_hold_days'        => '365',
        'log_retention_days'            => '365',
        'log_retention_last_run'        => '0',
        'log_retention_last_result'     => '',
        'trusted_ips'                   => '',
        'notify_email'                  => '',
        'notify_panel_login'            => '1',
        'notify_new_accounts'           => '1',
        'panel_login_hidden'            => '1',
        'rules_version'                 => '',
        'default_language'              => '',
        'enabled_languages'             => '',
    ];

    /** @var array<string,string>|null */
    private static ?array $cache = null;

    public static function get(string $key): ?string
    {
        self::$cache ??= Database::pdo()->query('SELECT k, v FROM app_settings')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        return self::$cache[$key] ?? self::DEFAULTS[$key] ?? null;
    }

    public static function text(string $key): string
    {
        return (string) self::get($key);
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    public static function bool(string $key): bool
    {
        return in_array(strtolower(self::text($key)), ['1', 'true'], true);
    }

    public static function set(string $key, string $value): void
    {
        Database::pdo()
            ->prepare('INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute([$key, $value]);
        if (self::$cache !== null) {
            self::$cache[$key] = $value;
        }
    }

    public static function flush(): void
    {
        self::$cache = null;
    }
}
