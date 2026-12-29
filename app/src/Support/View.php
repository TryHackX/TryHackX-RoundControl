<?php
declare(strict_types=1);

namespace App\Support;

final class View
{
    public static function render(string $file, array $vars = []): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        include $file;
        return (string) ob_get_clean();
    }

    public static function assetTag(string $path): string
    {
        $m = @filemtime($path);
        $s = @filesize($path);
        return $m === false ? '1' : substr(hash('sha256', $m . ':' . (int) $s), 0, 8);
    }

    public static function dirTag(string $dir): string
    {
        $list = '';
        foreach (glob($dir . '/*.js') ?: [] as $file) {
            $list .= basename($file) . ':' . (int) @filemtime($file) . ':' . (int) @filesize($file) . "\n";
        }
        return substr(hash('sha256', $list), 0, 8);
    }
}
