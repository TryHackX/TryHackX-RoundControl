<?php
declare(strict_types=1);

namespace App\Security;

use App\Support\Env;

final class Crypt
{
    private const CIPHER = 'aes-256-gcm';

    public static function ready(): bool
    {
        return self::key() !== null;
    }

    private static function key(): ?string
    {
        $raw = (string) Env::get('PANEL_SECRET_KEY', '');
        return strlen($raw) >= 32 ? hash_hkdf('sha256', $raw, 32, 'roundcontrol-panel') : null;
    }

    public static function seal(string $plain, string $context): ?string
    {
        $key = self::key();
        if ($key === null) {
            return null;
        }
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $context);
        return is_string($ct) ? base64_encode($iv . $tag . $ct) : null;
    }

    public static function open(string $sealed, string $context): ?string
    {
        $key  = self::key();
        $blob = base64_decode($sealed, true);
        if ($key === null || $blob === false || strlen($blob) < 28) {
            return null;
        }
        $plain = openssl_decrypt(substr($blob, 28), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16), $context);
        return is_string($plain) ? $plain : null;
    }

    public static function mac(string $text): ?string
    {
        $key = self::key();
        return $key === null ? null : hash_hmac('sha256', $text, $key);
    }
}
