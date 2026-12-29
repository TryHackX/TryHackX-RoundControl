<?php
declare(strict_types=1);

namespace App\Portal;

use App\I18n\Lang;
use App\Settings\Settings;

final class Texts
{
    public const MAX = 20000;

    private static function in(string $key, ?string $lang = null): string
    {
        $own = trim(Settings::text($key . '.' . ($lang ?? Lang::current())));
        return $own !== '' ? $own : trim(Settings::text($key . '.' . Lang::defaultLanguage()));
    }

    public static function forgot(): string
    {
        return self::in('forgot_text');
    }

    public static function rules(): string
    {
        return strtr(self::in('rules_text'), [
            '{logs_days}'       => (string) (Settings::int('log_retention_days') ?: '∞'),
            '{quarantine_days}' => '30',
        ]);
    }
}
