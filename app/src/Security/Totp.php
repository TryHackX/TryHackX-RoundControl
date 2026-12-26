<?php
declare(strict_types=1);

namespace App\Security;

final class Totp
{
    public const STEP   = 30;
    public const DIGITS = 6;
    public const BACKUP_CODES = 8;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const BACKUP_ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function newSecret(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(20)) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $five) {
            $out .= self::ALPHABET[bindec($five)];
        }
        return $out;
    }

    private static function decode(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $c) {
            $n = strpos(self::ALPHABET, $c);
            if ($n !== false) {
                $bits .= str_pad(decbin($n), 5, '0', STR_PAD_LEFT);
            }
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    public static function code(string $secret, int $step): string
    {
        $mac = hash_hmac('sha1', pack('J', $step), self::decode($secret), true);
        $off = ord($mac[19]) & 0x0F;
        $num = unpack('N', substr($mac, $off, 4))[1] & 0x7FFFFFFF;
        return str_pad((string) ($num % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function verify(string $secret, string $code, int $lastStep, ?int $now = null): ?int
    {
        if (preg_match('/^\d{6}$/D', $code) !== 1) {
            return null;
        }
        $current = intdiv($now ?? time(), self::STEP);
        $found   = null;
        foreach ([$current - 1, $current, $current + 1] as $step) {
            if (hash_equals(self::code($secret, $step), $code) && $step > $lastStep) {
                $found = $step;
            }
        }
        return $found;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
    }

    /** @return string[] */
    public static function newBackupCodes(): array
    {
        $out = [];
        for ($i = 0; $i < self::BACKUP_CODES; $i++) {
            $c = '';
            for ($j = 0; $j < 10; $j++) {
                $c .= self::BACKUP_ALPHABET[random_int(0, strlen(self::BACKUP_ALPHABET) - 1)];
            }
            $out[] = substr($c, 0, 5) . '-' . substr($c, 5);
        }
        return $out;
    }

    public static function normalizeBackup(string $code): string
    {
        return preg_replace('/[^0-9A-Z]/', '', strtoupper($code)) ?? '';
    }
}
