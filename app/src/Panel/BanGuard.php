<?php
declare(strict_types=1);

namespace App\Panel;

use App\Support\Ip;

use function App\I18n\t;

final class BanGuard
{
    public static function refusal(string $ip): ?string
    {
        if (Ip::toBin($ip) === null) {
            return t('msg.common.bad_ip');
        }
        if (Ip::same($ip, Ip::raw())) {
            return t('msg.bans.own');
        }
        if (self::isServer($ip)) {
            return t('msg.bans.server');
        }
        return Ip::isTrusted($ip) ? t('msg.bans.trusted') : null;
    }

    public static function skipped(string $ip): bool
    {
        return self::isServer($ip) || Ip::isTrusted($ip);
    }

    public static function isServer(string $ip): bool
    {
        if (Ip::inCidr($ip, '127.0.0.0/8') || Ip::inCidr($ip, '::1')) {
            return true;
        }
        $own = [(string) ($_SERVER['SERVER_ADDR'] ?? '')];
        foreach (function_exists('net_get_interfaces') ? (@net_get_interfaces() ?: []) : [] as $if) {
            foreach ($if['unicast'] ?? [] as $u) {
                $own[] = (string) ($u['address'] ?? '');
            }
        }
        $bin = Ip::toBin($ip);
        foreach ($own as $addr) {
            if ($addr !== '' && Ip::toBin(explode('%', $addr)[0]) === $bin) {
                return true;
            }
        }
        return false;
    }
}
