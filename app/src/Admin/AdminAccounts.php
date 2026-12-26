<?php
declare(strict_types=1);

namespace App\Admin;

use App\I18n\Lang;
use App\Security\Password;
use App\Settings\Settings;
use PDO;

final class AdminAccounts
{
    private const CHARACTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    public function __construct(private PDO $pdo) {}

    public static function randomPassword(string $email): string
    {
        $groups = intdiv(max(20, Settings::int('pwd_min_length')) + 4, 5);
        do {
            $parts = [];
            for ($i = 0; $i < $groups; $i++) {
                $part = '';
                for ($j = 0; $j < 5; $j++) {
                    $part .= self::CHARACTERS[random_int(0, strlen(self::CHARACTERS) - 1)];
                }
                $parts[] = $part;
            }
            $password = implode('-', $parts);
        } while (Password::problem($password, $email, true) !== null);
        return $password;
    }

    /** @return array<int,array{email:string,last_login:?string,code:bool}> */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT email, last_login, totp_secret IS NOT NULL AS code FROM panel_admins ORDER BY id')->fetchAll();
        return array_map(static fn(array $r): array => ['email' => (string) $r['email'], 'last_login' => $r['last_login'], 'code' => (bool) $r['code']], $rows);
    }

    public function save(string $email, string $password): bool
    {
        $known = (new AdminRepository($this->pdo))->findByEmail($email) !== null;
        $this->pdo->prepare(
            'INSERT INTO panel_admins (email, pwd_hash, created_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE pwd_hash = VALUES(pwd_hash), entry_hash = NULL'
        )->execute([$email, Password::adminHash($password)]);
        $this->forgetFailures($email);
        $this->note($known ? 'ADMIN_PASS_CHANGE' : 'ADMIN_ADD', $known ? 'audit.cli_password' : 'audit.cli_admin_added', $email);
        return !$known;
    }

    public function codeOff(string $email): ?bool
    {
        $admins = new AdminRepository($this->pdo);
        $admin  = $admins->findByEmail($email);
        if ($admin === null) {
            return null;
        }
        $this->forgetFailures($email);
        if (!$admins->hasCode($admin['id'])) {
            return false;
        }
        $admins->disableCode($admin['id']);
        $this->note('TOTP_OFF', 'audit.cli_code_off', $email);
        return true;
    }

    private function forgetFailures(string $email): void
    {
        $this->pdo->prepare('DELETE FROM throttle_events WHERE email = ?')->execute([$email]);
    }

    private function note(string $action, string $key, string $email): void
    {
        $this->pdo->prepare('INSERT INTO admin_audit_logs (admin_email, ip, action_type, details, created_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute(['root', inet_pton('127.0.0.1'), $action, Lang::site($key, ['email' => $email])]);
    }
}
