<?php
declare(strict_types=1);

namespace App\Support;

use App\Settings\Settings;
use Throwable;

final class Ip
{
    public static function raw(): string
    {
        $ip  = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16 && substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
            return (string) inet_ntop(substr($bin, 12));
        }
        return $ip;
    }

    public static function bin(): string
    {
        $bin = @inet_pton(self::raw());
        return $bin !== false ? $bin : inet_pton('::');
    }

    public static function toBin(string $ip): ?string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        return strlen($bin) === 16 && substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff" ? substr($bin, 12) : $bin;
    }

    public static function toStr(string $bin): ?string
    {
        $str = @inet_ntop($bin);
        return $str === false ? null : $str;
    }

    public static function key(string $bin, int $bits = 64): string
    {
        if (strlen($bin) !== 16) {
            return $bin;
        }
        if (substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
            return substr($bin, 12);
        }
        $n = intdiv($bits, 8);
        return substr($bin, 0, $n) . str_repeat("\0", 16 - $n);
    }

    /** @return array{0:string,1:string} */
    public static function keyRange(string $bin, int $bits = 64): array
    {
        $k = self::key($bin, $bits);
        if (strlen($k) !== 16) {
            return [$k, $k];
        }
        $n = intdiv($bits, 8);
        return [$k, substr($k, 0, $n) . str_repeat("\xff", 16 - $n)];
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        $addr = self::toBin($ip);
        if ($addr === null) {
            return false;
        }
        $parts = explode('/', $cidr, 2);
        $net   = self::toBin(trim($parts[0]));
        if ($net === null || strlen($net) !== strlen($addr)) {
            return false;
        }
        $bits = strlen($net) * 8;
        if (isset($parts[1])) {
            if (!ctype_digit($parts[1])) {
                return false;
            }
            $bits = min((int) $parts[1], $bits);
        }
        $full = intdiv($bits, 8);
        if ($full > 0 && substr($addr, 0, $full) !== substr($net, 0, $full)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return ((ord($addr[$full]) ^ ord($net[$full])) & $mask) === 0;
    }

    /** @return string[] */
    public static function trustedFromEnv(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) Env::get('SCAN_TRUSTED_IPS', '')))));
    }

    /** @return string[] */
    public static function trusted(): array
    {
        try {
            $panel = Settings::text('trusted_ips');
        } catch (Throwable) {
            $panel = '';
        }
        return array_values(array_unique(array_merge(self::trustedFromEnv(), array_filter(array_map('trim', explode(',', $panel))))));
    }

    public static function isTrusted(string $ip): bool
    {
        foreach (self::trusted() as $entry) {
            if (self::inCidr($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    public static function same(string $a, string $b): bool
    {
        $x = self::toBin($a);
        $y = self::toBin($b);
        return $x !== null && $y !== null && self::key($x) === self::key($y);
    }
}
