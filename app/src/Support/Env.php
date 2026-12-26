<?php
declare(strict_types=1);

namespace App\Support;

final class Env
{
    /** @var array<string,string> */
    private static array $vars = [];
    private static bool $loaded = false;

    public static function defaultPath(string $projectRoot): string
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server') {
            $override = getenv('MAILPANEL_ENV_FILE');
            if (is_string($override) && $override !== '' && is_file($override)) {
                return $override;
            }
        }
        $outside = '/etc/mailpanel/panel.env';
        if (@is_file($outside) && @is_readable($outside)) {
            return $outside;
        }
        return $projectRoot . '/.env';
    }

    public static function load(string $path): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        if (!is_readable($path)) {
            return;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key   = trim($key);
            $value = trim($value);

            $len = strlen($value);
            if ($len >= 2
                && ($value[0] === '"' || $value[0] === "'")
                && $value[$len - 1] === $value[0]) {
                $value = substr($value, 1, -1);
            }

            self::$vars[$key] = $value;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::$vars[$key] ?? $default;
    }

    public static function isDev(): bool
    {
        return strtolower(self::$vars['APP_ENV'] ?? 'prod') === 'dev';
    }
}
