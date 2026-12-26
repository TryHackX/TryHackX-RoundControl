<?php
declare(strict_types=1);

namespace App\Support;

final class AuthLog
{
    public static function failure(string $kind, string $email): void
    {
        self::write(self::line('auth-failure', $kind, $email, Ip::raw()));
    }

    public static function reauthFailure(string $email): void
    {
        self::write(self::line('reauth-failure', 'admin', $email, Ip::raw()));
    }

    public static function line(string $event, string $kind, string $email, string $ip): string
    {
        return sprintf(
            '%s ip=%s kind=%s user=%s',
            $event === 'reauth-failure' ? 'reauth-failure' : 'auth-failure',
            $ip,
            $kind === 'admin' ? 'admin' : 'webmail',
            rawurlencode(mb_substr($email, 0, 80))
        );
    }

    private static function write(string $line): void
    {
        if (Env::isDev() || !function_exists('openlog') || !defined('LOG_AUTH')) {
            return;
        }
        @openlog('mailpanel', LOG_PID, LOG_AUTH);
        @syslog(LOG_WARNING, $line);
        @closelog();
    }
}
