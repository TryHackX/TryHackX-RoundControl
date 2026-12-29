<?php
declare(strict_types=1);

namespace App\Panel;

use App\I18n\Lang;
use App\Settings\Settings;

final class Changes
{
    private const SECRET = '/_secret$/';
    private const YES_NO = '/^(?:pwd_(?:require|block)_|notify_(?:panel_login|new_accounts)$|recaptcha_enabled$)/';
    private const NAMED  = ['registration_mode' => 'panel.settings.reg.mode_', 'captcha_provider' => 'captcha.provider.'];

    /** @var array<string,string> */
    private array $before = [];

    /** @param string[] $keys */
    public function __construct(private array $keys)
    {
        foreach ($keys as $key) {
            $this->before[$key] = Settings::text($key);
        }
    }

    /** @return array<string,array{0:string,1:string}> */
    public function list(): array
    {
        $out = [];
        foreach ($this->keys as $key) {
            $now = Settings::text($key);
            if ($now !== $this->before[$key]) {
                $out[$key] = [$this->before[$key], $now];
            }
        }
        return $out;
    }

    public function text(): string
    {
        $parts = [];
        foreach ($this->list() as $key => [$old, $new]) {
            $parts[] = self::label($key) . ': ' . (preg_match(self::SECRET, $key) === 1
                ? Lang::site('audit.secret_changed')
                : self::value($key, $old) . ' → ' . self::value($key, $new));
        }
        return implode('; ', $parts);
    }

    private static function label(string $key): string
    {
        $base = preg_replace('/\.[a-z0-9-]+$/', '', $key) ?? $key;
        $text = Lang::site('field.' . $base);
        return ($text === 'field.' . $base ? $base : $text) . ($base === $key ? '' : ' (' . substr($key, strlen($base) + 1) . ')');
    }

    private static function value(string $key, string $value): string
    {
        if (preg_match(self::YES_NO, $key) === 1 && in_array($value, ['0', '1'], true)) {
            return Lang::site($value === '1' ? 'audit.yes' : 'audit.no');
        }
        $name = (self::NAMED[$key] ?? '') . $value;
        $text = isset(self::NAMED[$key]) && $value !== '' ? Lang::site($name) : $name;
        return self::short($text === $name ? $value : $text);
    }

    private static function short(string $value): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        return $value === '' ? '-' : (mb_strlen($value) > 80 ? mb_substr($value, 0, 77) . '...' : $value);
    }
}
