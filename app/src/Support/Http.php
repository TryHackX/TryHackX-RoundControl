<?php
declare(strict_types=1);

namespace App\Support;

final class Http
{
    public static function method(): string
    {
        return $_SERVER['REQUEST_METHOD'] ?? 'GET';
    }

    public static function isPost(): bool
    {
        return self::method() === 'POST';
    }

    public static function post(string $key, ?string $default = null): ?string
    {
        $value = $_POST[$key] ?? null;
        return is_string($value) ? $value : $default;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = $_GET[$key] ?? null;
        return is_string($value) ? $value : $default;
    }

    public static function isAjax(): bool
    {
        return isset($_POST['_ajax']) || (string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== '';
    }

    public static function wantsJson(): bool
    {
        if (self::isAjax()) {
            return true;
        }
        foreach (array_keys($_GET) as $k) {
            if (str_starts_with((string) $k, 'ajax_')) {
                return true;
            }
        }
        return false;
    }

    public static function json(array $data): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
