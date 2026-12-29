<?php
declare(strict_types=1);

namespace App\Support;

final class Html
{
    public static function e(?string $value): string
    {
        return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function ip(?string $value): string
    {
        return strlen((string) $value) > 15 ? str_replace(':', ':<wbr>', self::e($value)) : self::e($value);
    }
}
