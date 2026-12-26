<?php
declare(strict_types=1);

namespace App\Users;

use App\Settings\Settings;
use PDO;

final class UserRepository
{
    public function __construct(private PDO $pdo) {}

    public function exists(string $email): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM virtual_users WHERE email = ?');
        $s->execute([Accounts::normalize($email)]);
        return (bool) $s->fetchColumn();
    }

    public function passwordHash(string $email): ?string
    {
        $s = $this->pdo->prepare('SELECT password FROM virtual_users WHERE email = ?');
        $s->execute([Accounts::normalize($email)]);
        $value = $s->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    /** @return ?bool */
    public function passwordMatches(string $email, string $password): ?bool
    {
        $hash = $this->passwordHash($email);
        if ($hash === null || $hash === '') {
            return false;
        }
        if (preg_match('/^\{([A-Z0-9.-]+)\}(.*)$/s', $hash, $m) === 1) {
            if (!in_array($m[1], ['SHA512-CRYPT', 'SHA256-CRYPT', 'BLF-CRYPT', 'MD5-CRYPT', 'CRYPT'], true)) {
                return null;
            }
            $hash = $m[2];
        }
        if (preg_match('/^\$(?:1|2[abxy]|5|6)\$/', $hash) !== 1) {
            return null;
        }
        return hash_equals($hash, crypt($password, $hash));
    }

    /** @return array<int,array{id:int,source:string,destination:string}> */
    public function aliasesFrom(string $email): array
    {
        $s = $this->pdo->prepare('SELECT id, source, destination FROM virtual_aliases WHERE source = ? ORDER BY id');
        $s->execute([Accounts::normalize($email)]);
        return array_map(static fn(array $r): array => [
            'id' => (int) $r['id'], 'source' => (string) $r['source'], 'destination' => (string) $r['destination'],
        ], $s->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{id:int,source:string,destination:string}|null */
    public function aliasById(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT id, source, destination FROM virtual_aliases WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => (int) $r['id'], 'source' => (string) $r['source'], 'destination' => (string) $r['destination']] : null;
    }

    public function deleteAlias(int $id): void
    {
        $this->pdo->prepare('DELETE FROM virtual_aliases WHERE id = ?')->execute([$id]);
    }

    public function deletedAt(string $email, int $days): ?string
    {
        if ($days <= 0) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT deleted_at FROM deleted_accounts WHERE email = ? AND deleted_at > NOW() - INTERVAL ? DAY');
        $s->execute([Accounts::normalize($email), $days]);
        $v = $s->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    public function filesLeft(string $email): bool
    {
        $s = $this->pdo->prepare('SELECT files_left FROM deleted_accounts WHERE email = ?');
        $s->execute([Accounts::normalize($email)]);
        return (int) $s->fetchColumn() === 1;
    }

    /** @return string[] */
    public function domains(): array
    {
        return array_map('strtolower', $this->pdo->query('SELECT name FROM virtual_domains ORDER BY name')->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /** @return string[] */
    public function registrationDomains(): array
    {
        $open = array_filter(array_map('trim', explode(',', strtolower(Settings::text('registration_domains')))));
        return array_values(array_intersect($this->domains(), $open));
    }

    public function webmailLeft(string $email): bool
    {
        $s = $this->pdo->prepare('SELECT webmail_left FROM deleted_accounts WHERE email = ?');
        $s->execute([Accounts::normalize($email)]);
        return (int) $s->fetchColumn() === 1;
    }

    public function markWebmailLeft(string $email, bool $left): void
    {
        $this->pdo->prepare('UPDATE deleted_accounts SET webmail_left = ? WHERE email = ?')->execute([$left ? 1 : 0, Accounts::normalize($email)]);
    }

    public function forgetDeleted(string $email): void
    {
        $this->pdo->prepare("UPDATE deleted_accounts SET files_left = 0, webmail_left = 0, deleted_at = '1000-01-01 00:00:00' WHERE email = ?")
            ->execute([Accounts::normalize($email)]);
    }

    public function pending(string $email): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM pending_accounts WHERE email = ?');
        $s->execute([Accounts::normalize($email)]);
        return (bool) $s->fetchColumn();
    }

    public function domainIdForEmail(string $email): ?int
    {
        $parts = explode('@', Accounts::normalize($email), 2);
        if (count($parts) !== 2) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT id FROM virtual_domains WHERE name = ?');
        $s->execute([$parts[1]]);
        $id = $s->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** @return array<int,array{id:int,source:string,destination:string,exact:bool}> */
    public function aliasesPointingTo(string $email): array
    {
        $email = Accounts::normalize($email);
        $like  = '%' . addcslashes($email, '\\%_') . '%';
        $s = $this->pdo->prepare('SELECT id, source, destination FROM virtual_aliases WHERE destination LIKE ?');
        $s->execute([$like]);

        $rows = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!Accounts::listContains((string) $r['destination'], $email)) {
                continue;
            }
            $rows[] = [
                'id'          => (int) $r['id'],
                'source'      => (string) $r['source'],
                'destination' => (string) $r['destination'],
                'exact'       => Accounts::normalize((string) $r['destination']) === $email,
            ];
        }
        return $rows;
    }

    public function create(int $domainId, string $passwordHash, string $email, int $quotaMb, ?int $sendLimit = null): int
    {
        $this->pdo->prepare(
            'INSERT INTO virtual_users (domain_id, password, email, quota_mb, daily_send_limit, created_at) VALUES (?, ?, ?, ?, ?, NOW())'
        )->execute([$domainId, $passwordHash, Accounts::normalize($email), $quotaMb, $sendLimit]);
        return (int) $this->pdo->lastInsertId();
    }
}
