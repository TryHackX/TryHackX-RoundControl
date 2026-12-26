<?php
declare(strict_types=1);

namespace App\Auth;

use App\Support\Ip;

final class AuthFlow
{
    private const KEY    = 'portal_auth_flow';
    private const TTL    = ['password' => 600, 'choose' => 120, 'code' => 300];
    private const CIPHER = 'aes-256-gcm';

    public function start(string $email): void
    {
        $_SESSION[self::KEY] = ['stage' => 'password', 'email' => $email, 'ip' => Ip::raw(), 'expires' => time() + self::TTL['password']];
    }

    public function valid(string $stage): bool
    {
        $flow = $_SESSION[self::KEY] ?? null;
        if (!is_array($flow) || ($flow['stage'] ?? '') !== $stage) {
            return false;
        }
        if (time() > (int) ($flow['expires'] ?? 0) || ($stage !== 'password' && ($flow['ip'] ?? '') !== Ip::raw())) {
            $this->clear();
            return false;
        }
        $_SESSION[self::KEY]['expires'] = time() + self::TTL[$stage];
        return true;
    }

    public function email(): string
    {
        return (string) ($_SESSION[self::KEY]['email'] ?? '');
    }

    public function offerChoice(int $adminId, string $pwdHash, ?string $password): string
    {
        $flow = $this->adminStage('choose', $adminId, $pwdHash);
        $key  = '';
        if ($password !== null && function_exists('openssl_encrypt')) {
            $raw = random_bytes(32);
            $iv  = random_bytes(12);
            $tag = '';
            $ct  = openssl_encrypt($password, self::CIPHER, $raw, OPENSSL_RAW_DATA, $iv, $tag, $this->aad($flow));
            if (is_string($ct) && strlen($tag) === 16) {
                $flow['pw'] = base64_encode($iv . $tag . $ct);
                $key = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
            }
        }
        $_SESSION[self::KEY] = $flow;
        return $key;
    }

    public function askCode(int $adminId, string $pwdHash): void
    {
        $_SESSION[self::KEY] = $this->adminStage('code', $adminId, $pwdHash);
    }

    /** @return array<string,mixed> */
    private function adminStage(string $stage, int $adminId, string $pwdHash): array
    {
        return [
            'stage'    => $stage,
            'email'    => $this->email(),
            'ip'       => Ip::raw(),
            'admin_id' => $adminId,
            'admin_fp' => hash('sha256', $pwdHash),
            'expires'  => time() + self::TTL[$stage],
        ];
    }

    public function adminId(): int
    {
        return (int) ($_SESSION[self::KEY]['admin_id'] ?? 0);
    }

    public function adminFp(): string
    {
        return (string) ($_SESSION[self::KEY]['admin_fp'] ?? '');
    }

    public function takePassword(string $key): ?string
    {
        $flow = is_array($_SESSION[self::KEY] ?? null) ? $_SESSION[self::KEY] : [];
        unset($_SESSION[self::KEY]['pw']);
        $blob = base64_decode((string) ($flow['pw'] ?? ''), true);
        $raw  = base64_decode(strtr($key, '-_', '+/'), true);
        if ($blob === false || strlen($blob) < 28 || $raw === false || strlen($raw) !== 32 || !function_exists('openssl_decrypt')) {
            return null;
        }
        $plain = openssl_decrypt(substr($blob, 28), self::CIPHER, $raw, OPENSSL_RAW_DATA,
            substr($blob, 0, 12), substr($blob, 12, 16), $this->aad($flow));
        return is_string($plain) ? $plain : null;
    }

    public function clear(): void
    {
        unset($_SESSION[self::KEY]);
    }

    /** @param array<string,mixed> $flow */
    private function aad(array $flow): string
    {
        return 'rc-choice|' . ($flow['email'] ?? '') . '|' . ($flow['admin_id'] ?? 0) . '|' . ($flow['ip'] ?? '');
    }
}
