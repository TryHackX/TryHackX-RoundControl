<?php
declare(strict_types=1);

namespace App\Panel;

use App\I18n\Lang;

final class SendLimit
{
    public const MAX = 1000000;

    public static function parse(string $raw): int|false|null
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        return ctype_digit($raw) && strlen($raw) <= 7 && (int) $raw <= self::MAX ? (int) $raw : false;
    }

    // Zero means "no limit".
    public static function looser(int $new, int $old): bool
    {
        return $old !== 0 && ($new === 0 || $new > $old);
    }

    public static function text(?int $limit, bool $audit = false): string
    {
        $code = $audit ? Lang::defaultLanguage() : null;
        return match (true) {
            $limit === null => Lang::t('msg.users.limit_global', [], $code),
            $limit === 0    => Lang::t('msg.users.limit_none', [], $code),
            default         => Lang::t('msg.users.limit_per_day', ['n' => $limit], $code),
        };
    }
}
