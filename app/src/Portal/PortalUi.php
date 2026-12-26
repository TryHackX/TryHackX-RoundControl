<?php
declare(strict_types=1);

namespace App\Portal;

use App\I18n\Lang;
use App\Support\Html;
use App\Support\View;

use function App\I18n\h;

final class PortalUi
{
    private const EYE = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';

    public static function asset(string $file): string
    {
        return 'assets/' . $file . '?v=' . View::assetTag(PROJECT_ROOT . '/assets/' . $file);
    }

    public static function head(string $titleHtml): void
    {
        echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="dark">'
            . '<title>' . $titleHtml . '</title>'
            . '<link rel="stylesheet" href="' . self::asset('design-system.css') . '"><link rel="stylesheet" href="' . self::asset('portal.css') . '">';
    }

    public static function eye(string $for): string
    {
        return '<button type="button" class="pwd-toggle" data-action="toggle-pwd" data-for="' . $for . '" aria-label="' . h('portal.show_password')
            . '" aria-pressed="false">' . self::EYE . '</button>';
    }

    /** @param ?array<string,mixed> $captcha */
    public static function captcha(?array $captcha): string
    {
        if (!$captcha || $captcha['class'] === '' || !$captcha['size']) {
            return $captcha ? '<div class="captcha-blocked" hidden></div>' : '';
        }
        [$w, $h] = $captcha['size'];
        return '<div class="captcha-container"><div class="captcha-box captcha-box--' . Html::e($captcha['provider'])
            . '" style="--rc-w:' . (int) $w . 'px;--rc-h:' . (int) $h . 'px" data-w="' . (int) $w . '"><div class="' . Html::e($captcha['class'])
            . '" data-sitekey="' . Html::e($captcha['siteKey']) . '" data-theme="dark" data-language="' . Html::e(Lang::current()) . '"></div></div></div>'
            . '<div class="captcha-blocked" hidden></div>';
    }
}
