<?php
declare(strict_types=1);

namespace App\Security;

use App\Settings\Settings;
use App\Support\Ip;

final class Captcha
{
    public const PROVIDERS = [
        'recaptcha'    => 'captcha.provider.recaptcha',
        'recaptcha_v3' => 'captcha.provider.recaptcha_v3',
        'turnstile'    => 'captcha.provider.turnstile',
        'hcaptcha'     => 'captcha.provider.hcaptcha',
    ];

    public const WIDGET_SIZE = [
        'recaptcha' => [302, 76],
        'turnstile' => [300, 65],
        'hcaptcha'  => [302, 76],
    ];

    private const VERIFY = [
        'recaptcha'    => 'https://www.google.com/recaptcha/api/siteverify',
        'recaptcha_v3' => 'https://www.google.com/recaptcha/api/siteverify',
        'turnstile'    => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'hcaptcha'     => 'https://api.hcaptcha.com/siteverify',
    ];

    public const SETTING_KEYS = [
        'recaptcha_enabled', 'captcha_provider', 'recaptcha_v3_min_score',
        'recaptcha_site_key', 'recaptcha_secret', 'recaptcha_v3_site_key', 'recaptcha_v3_secret',
        'turnstile_site_key', 'turnstile_secret', 'hcaptcha_site_key', 'hcaptcha_secret',
    ];

    private const SECRET_ERRORS = ['invalid-input-secret', 'missing-input-secret', 'sitekey-secret-mismatch'];

    public static ?\Closure $transport = null;
    private static ?bool $secretRejected = null;

    public static function providerOf(array $cfg): string
    {
        $p = (string) ($cfg['captcha_provider'] ?? 'recaptcha');
        return isset(self::PROVIDERS[$p]) ? $p : 'recaptcha';
    }

    public static function siteKeyOf(array $cfg, ?string $provider = null): string
    {
        return trim((string) ($cfg[($provider ?? self::providerOf($cfg)) . '_site_key'] ?? ''));
    }

    public static function secretOf(array $cfg, ?string $provider = null): string
    {
        return trim((string) ($cfg[($provider ?? self::providerOf($cfg)) . '_secret'] ?? ''));
    }

    public static function minScoreOf(array $cfg): float
    {
        $raw = trim((string) ($cfg['recaptcha_v3_min_score'] ?? '0.5'));
        return is_numeric($raw) ? max(0.0, min(1.0, (float) $raw)) : 0.5;
    }

    public static function activeIn(array $cfg): bool
    {
        return (string) ($cfg['recaptcha_enabled'] ?? '0') === '1'
            && self::siteKeyOf($cfg) !== '' && self::secretOf($cfg) !== '';
    }

    public static function verifyIn(array $cfg, string $token, ?string $action = null, ?string $remoteIp = null): bool
    {
        $provider = self::providerOf($cfg);
        $secret   = self::secretOf($cfg);
        if ($secret === '' || $token === '' || strlen($token) > 4096) {
            return false;
        }
        $fields = ['secret' => $secret, 'response' => $token];
        if ($remoteIp !== null && $remoteIp !== '') {
            $fields['remoteip'] = $remoteIp;
        }
        if ($provider === 'hcaptcha') {
            $fields['sitekey'] = self::siteKeyOf($cfg);
        }
        $json  = self::post(self::VERIFY[$provider], $fields);
        $codes = self::errorCodes($json);
        if ($json === null || ($json['success'] ?? false) !== true) {
            if ($codes !== []) {
                error_log('[captcha] ' . $provider . ' rejected the token: ' . implode(',', $codes));
            }
            if (array_intersect($codes, self::SECRET_ERRORS) !== []) {
                self::$secretRejected = true;
            }
            return false;
        }
        self::$secretRejected = false;
        if ($provider === 'recaptcha_v3') {
            if (!isset($json['score']) || !is_numeric($json['score']) || (float) $json['score'] < self::minScoreOf($cfg)) {
                return false;
            }
            if ($action !== null && (string) ($json['action'] ?? '') !== $action) {
                return false;
            }
        }
        return true;
    }

    public static function secretRejectedIn(array $cfg): ?bool
    {
        $provider = self::providerOf($cfg);
        $fields   = ['secret' => self::secretOf($cfg), 'response' => 'roundcontrol-secret-check'];
        if ($provider === 'hcaptcha') {
            $fields['sitekey'] = self::siteKeyOf($cfg);
        }
        $json = self::post(self::VERIFY[$provider], $fields);
        if ($json === null) {
            return null;
        }
        return array_intersect(self::errorCodes($json), self::SECRET_ERRORS) !== [];
    }

    /** @return string[] */
    private static function errorCodes(?array $json): array
    {
        return is_array($json['error-codes'] ?? null) ? array_map('strval', $json['error-codes']) : [];
    }

    /** @return array{script:string[],frame:string[],connect:string[],style:string[]} */
    public static function cspHostsIn(array $cfg): array
    {
        $none = ['script' => [], 'frame' => [], 'connect' => [], 'style' => []];
        if (!self::activeIn($cfg)) {
            return $none;
        }
        return match (self::providerOf($cfg)) {
            'turnstile' => ['script' => ['https://challenges.cloudflare.com'], 'frame' => ['https://challenges.cloudflare.com'],
                            'connect' => ['https://challenges.cloudflare.com'], 'style' => []],
            'hcaptcha'  => ['script' => ['https://js.hcaptcha.com', 'https://hcaptcha.com', 'https://*.hcaptcha.com'],
                            'frame' => ['https://hcaptcha.com', 'https://*.hcaptcha.com'],
                            'connect' => ['https://hcaptcha.com', 'https://*.hcaptcha.com'],
                            'style' => ['https://hcaptcha.com', 'https://*.hcaptcha.com']],
            'recaptcha_v3' => ['script' => ['https://www.google.com', 'https://www.gstatic.com'], 'frame' => ['https://www.google.com'],
                               'connect' => ['https://www.google.com'], 'style' => []],
            default     => ['script' => ['https://www.google.com', 'https://www.gstatic.com'], 'frame' => ['https://www.google.com'],
                            'connect' => [], 'style' => []],
        };
    }

    public static function scriptUrlIn(array $cfg, string $lang = ''): string
    {
        $hl = preg_match('/^[a-z]{2,3}$/', $lang) ? $lang : '';
        return match (self::providerOf($cfg)) {
            'turnstile'    => 'https://challenges.cloudflare.com/turnstile/v0/api.js',
            'hcaptcha'     => 'https://js.hcaptcha.com/1/api.js' . ($hl !== '' ? '?hl=' . $hl : ''),
            'recaptcha_v3' => 'https://www.google.com/recaptcha/api.js?render=' . rawurlencode(self::siteKeyOf($cfg))
                              . ($hl !== '' ? '&hl=' . $hl : ''),
            default        => 'https://www.google.com/recaptcha/api.js' . ($hl !== '' ? '?hl=' . $hl : ''),
        };
    }

    public static function widgetClassIn(array $cfg): string
    {
        return match (self::providerOf($cfg)) {
            'turnstile'    => 'cf-turnstile',
            'hcaptcha'     => 'h-captcha',
            'recaptcha_v3' => '',
            default        => 'g-recaptcha',
        };
    }

    public static function tokenFrom(array $post): string
    {
        foreach (['captcha_token', 'cf-turnstile-response', 'h-captcha-response', 'g-recaptcha-response'] as $k) {
            if (isset($post[$k]) && is_string($post[$k]) && $post[$k] !== '') {
                return $post[$k];
            }
        }
        return '';
    }

    /** @return array<string,string> */
    public static function config(): array
    {
        $cfg = [];
        foreach (self::SETTING_KEYS as $k) {
            $v = Settings::get($k);
            if ($v !== null) {
                $cfg[$k] = $v;
            }
        }
        return $cfg;
    }

    /** @return array{enabled:bool,provider:string,min_score:string,keys:array<string,array{site:string,secret_set:bool}>} */
    public static function panelState(?array $cfg = null): array
    {
        $cfg ??= self::config();
        $keys = [];
        foreach (array_keys(self::PROVIDERS) as $pid) {
            $keys[$pid] = ['site' => self::siteKeyOf($cfg, $pid), 'secret_set' => self::secretOf($cfg, $pid) !== ''];
        }
        $score = rtrim(rtrim(number_format(self::minScoreOf($cfg), 2, '.', ''), '0'), '.');
        return [
            'enabled'   => (string) ($cfg['recaptcha_enabled'] ?? '0') === '1',
            'provider'  => self::providerOf($cfg),
            'min_score' => $score === '' ? '0' : $score,
            'keys'      => $keys,
        ];
    }

    public static function validKey(string $v): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_.\-]{1,300}$/', $v);
    }

    public static function active(): bool
    {
        return self::activeIn(self::config());
    }

    public static function check(?string $action = null): bool
    {
        $cfg = self::config();
        if (!self::activeIn($cfg)) {
            return true;
        }
        self::$secretRejected = null;
        $ok = self::verifyIn($cfg, self::tokenFrom($_POST), $action, Ip::raw());
        if (self::$secretRejected !== null) {
            self::rememberSecretError(self::providerOf($cfg), self::$secretRejected);
        }
        return $ok;
    }

    private static function rememberSecretError(string $provider, bool $rejected): void
    {
        $known = self::secretError();
        if ($rejected === ($known !== null && $known['provider'] === $provider)) {
            return;
        }
        Settings::set('captcha_secret_error', $rejected ? (string) json_encode(['provider' => $provider, 'at' => time()]) : '');
    }

    /** @return array{provider:string,at:int}|null */
    public static function secretError(): ?array
    {
        $e = json_decode(Settings::text('captcha_secret_error'), true);
        return is_array($e) && isset($e['provider'], $e['at']) ? ['provider' => (string) $e['provider'], 'at' => (int) $e['at']] : null;
    }

    private static function post(string $url, array $fields): ?array
    {
        if (self::$transport !== null) {
            return (self::$transport)($url, $fields);
        }
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $json = self::postOnce($url, $fields, $err);
            if ($json !== null) {
                return $json;
            }
            error_log('[captcha] verification, attempt ' . $attempt . ': ' . ($err ?: 'error') . ' (' . parse_url($url, PHP_URL_HOST) . ')');
        }
        return null;
    }

    private static function postOnce(string $url, array $fields, ?string &$err = null): ?array
    {
        $err  = null;
        $body = http_build_query($fields);
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                $err = 'curl_init';
                return null;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            ]);
            $result = curl_exec($ch);
            $code   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($result === false) {
                $err = 'cURL: ' . curl_error($ch);
                return null;
            }
            if ($code < 200 || $code >= 300) {
                $err = 'HTTP ' . $code;
                return null;
            }
        } else {
            $result = @file_get_contents($url, false, stream_context_create([
                'http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
                           'content' => $body, 'timeout' => 8],
                'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
            ]));
            if ($result === false) {
                $err = 'stream';
                return null;
            }
        }
        $json = json_decode((string) $result, true);
        if (!is_array($json)) {
            $err = 'response is not JSON';
            return null;
        }
        return $json;
    }
}
