<?php
declare(strict_types=1);

namespace App\Security;

use App\Settings\Settings;
use App\Users\Accounts;

use function App\I18n\t;

final class Password
{
    public const ADMIN_MIN_LENGTH = 12;
    public const MAX_LENGTH = 256;
    public const COMMON_LIST = PROJECT_ROOT . '/assets/common-passwords.txt';

    /** @var array<string,true>|null */
    private static ?array $common = null;

    public static function problem(string $password, string $email = '', bool $admin = false): ?string
    {
        if (mb_strlen($password) > self::MAX_LENGTH) {
            return 'long';
        }
        if (!self::meetsPolicy($password, $admin ? self::ADMIN_MIN_LENGTH : null)) {
            return 'policy';
        }
        if (!Settings::bool('pwd_block_common')) {
            return null;
        }
        if ($email !== '' && self::containsName($password, $email)) {
            return 'name';
        }
        return self::isCommon($password) ? 'common' : null;
    }

    public static function problemText(string $problem, bool $admin = false): string
    {
        return match ($problem) {
            'long'   => t('pwd.too_long', ['max' => self::MAX_LENGTH]),
            'name'   => t('pwd.contains_name'),
            'common' => t('pwd.too_common'),
            default  => t($admin ? 'pwd.admin_policy' : 'pwd.policy', self::policyParams($admin)),
        };
    }

    /** @return array<string,int> */
    private static function policyParams(bool $admin): array
    {
        return ['min' => max($admin ? self::ADMIN_MIN_LENGTH : 1, Settings::int('pwd_min_length'))];
    }

    public static function meetsPolicy(string $password, ?int $minLength = null): bool
    {
        $len = mb_strlen($password);
        if ($len < max($minLength ?? 0, Settings::int('pwd_min_length')) || $len > self::MAX_LENGTH) {
            return false;
        }
        if (Settings::bool('pwd_require_upper') && preg_match('/\p{Lu}/u', $password) !== 1) {
            return false;
        }
        if (Settings::bool('pwd_require_digit') && preg_match('/\d/', $password) !== 1) {
            return false;
        }
        return !Settings::bool('pwd_require_special') || preg_match('/[^a-zA-Z0-9]/', $password) === 1;
    }

    private static function containsName(string $password, string $email): bool
    {
        [$local, $domain] = array_pad(explode('@', Accounts::normalize($email), 2), 2, '');
        $labels = explode('.', $domain);
        $main   = count($labels) > 1 ? $labels[count($labels) - 2] : $labels[0];
        $plain  = mb_strtolower($password);
        $core   = self::core($password);
        foreach ([$local, $main] as $name) {
            $letters = self::core($name);
            if (strlen($name) >= 4 && (str_contains($plain, $name) || strlen($letters) >= 4 && str_contains($core, $letters))) {
                return true;
            }
            if ($letters !== '' && $core === $letters) {
                return true;
            }
        }
        return false;
    }

    private static function isCommon(string $password): bool
    {
        self::$common ??= array_fill_keys(file(self::COMMON_LIST, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], true);
        $plain = mb_strtolower($password);
        foreach ([$plain, rtrim($plain, "0123456789!@#$%^&*()_-+=.,;:?/"), self::core($password)] as $form) {
            if ($form !== '' && isset(self::$common[$form])) {
                return true;
            }
        }
        return false;
    }

    private static function core(string $text): string
    {
        $text = preg_replace('/^[^\p{L}@$]+|[^\p{L}]+$/u', '', mb_strtolower($text)) ?? '';
        $text = strtr($text, ['@' => 'a', '4' => 'a', '3' => 'e', '1' => 'i', '!' => 'i', '0' => 'o', '5' => 's', '$' => 's', '7' => 't']);
        return preg_replace('/[^\p{L}]+/u', '', $text) ?? '';
    }

    public static function dovecotHash(string $password): string
    {
        $salt = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '._'), '=');
        return crypt($password, '$6$' . $salt . '$');
    }

    public static function verifyDovecot(string $password, string $hash): bool
    {
        return $hash !== '' && hash_equals($hash, crypt($password, $hash));
    }

    public static function adminHash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public static function verifyAdmin(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }
}
