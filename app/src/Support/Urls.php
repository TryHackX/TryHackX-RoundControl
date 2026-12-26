<?php
declare(strict_types=1);

namespace App\Support;

use App\Settings\Settings;
use Throwable;

final class Urls
{
    public static function panel(): string
    {
        return self::base('PANEL_URL');
    }

    public static function webmail(): string
    {
        return self::base('WEBMAIL_URL');
    }

    private static function base(string $key): string
    {
        $url = rtrim(trim((string) Env::get($key, '')), '/');
        return preg_match('~^https?://[a-z0-9.-]+(:\d+)?$~i', $url) === 1 ? strtolower($url) : '';
    }

    public static function host(string $url): string
    {
        $port = parse_url($url, PHP_URL_PORT);
        return strtolower((string) parse_url($url, PHP_URL_HOST)) . ($port ? ':' . $port : '');
    }

    public static function onPanelHost(): bool
    {
        return self::panel() !== '' && self::host(self::panel()) === strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    }

    public static function panelElsewhere(): bool
    {
        return self::panel() !== '' && !self::onPanelHost();
    }

    public static function twoAddresses(): bool
    {
        return self::panel() !== '' && self::webmail() !== '' && self::host(self::panel()) !== self::host(self::webmail());
    }

    public static function panelHidden(): bool
    {
        if (!self::twoAddresses()) {
            return false;
        }
        try {
            return Settings::bool('panel_login_hidden');
        } catch (Throwable) {
            return true;
        }
    }

    public static function signIn(bool $expired = false): string
    {
        return (self::panelHidden() ? self::webmail() . '/' : '') . 'portal.php' . ($expired ? '?expired=1' : '');
    }

    public static function mailHost(): string
    {
        $host = trim((string) Env::get('MAIL_HOST', ''));
        return $host !== '' ? $host : preg_replace('/:\d+$/', '', self::host(self::webmail()) ?: (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '';
    }
}
