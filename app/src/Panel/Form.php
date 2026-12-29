<?php
declare(strict_types=1);

namespace App\Panel;

use App\Settings\Settings;

final class Form
{
    public static function int(string $name, int $min, int $max): int
    {
        $raw  = trim((string) ($_POST[$name] ?? ''));
        $keep = max($min, min($max, Settings::int($name)));
        if ($raw === '' || !is_numeric($raw)) {
            return $keep;
        }
        if ((float) $raw < $min) {
            return $min > 0 ? $min : $keep;
        }
        return (float) $raw > $max ? $max : (int) round((float) $raw);
    }
}
