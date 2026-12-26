<?php
declare(strict_types=1);

namespace App\Panel;

final class Quota
{
    public const MAX_MB = 1073741824;

    private const UNITS = ['KiB', 'MiB', 'GiB'];

    public static function normalizeUnit(?string $unit): string
    {
        return in_array($unit, self::UNITS, true) ? $unit : 'MiB';
    }

    public static function toMb(float $value, string $unit): int
    {
        $mb = match (self::normalizeUnit($unit)) {
            'KiB' => $value / 1024,
            'GiB' => $value * 1024,
            default => $value,
        };
        if (is_nan($mb) || $mb < 0) {
            return 0;
        }
        return (int) min(round($mb), (float) self::MAX_MB);
    }

    public static function parse(string $raw, string $unit): int|false|null
    {
        $raw = trim(str_replace(',', '.', $raw));
        if ($raw === '') {
            return null;
        }
        if (!is_numeric($raw) || (float) $raw < 0) {
            return false;
        }
        return (float) $raw === 0.0 ? 0 : max(1, self::toMb((float) $raw, $unit));
    }

    public static function toBest(int $mb): array
    {
        if ($mb >= 1024 && $mb % 1024 === 0) {
            return [(int) ($mb / 1024), 'GiB'];
        }
        return [$mb, 'MiB'];
    }

    public static function display(int $mb): string
    {
        if ($mb <= 0) {
            return '∞';
        }
        return $mb >= 1024 ? round($mb / 1024, 2) . ' GiB' : $mb . ' MiB';
    }
}
