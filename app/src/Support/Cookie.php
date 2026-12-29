<?php
declare(strict_types=1);

namespace App\Support;

final class Cookie
{
    public static function set(string $name, string $value, int $ttlSeconds): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie($name, $value, [
            'expires'  => time() + $ttlSeconds,
            'path'     => '/',
            'secure'   => !Env::isDev(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[$name] = $value;
    }
}
