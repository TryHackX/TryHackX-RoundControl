<?php
declare(strict_types=1);

namespace App\Admin;

use App\Security\Crypt;
use App\Security\Totp;
use App\Support\Ip;
use PDO;

final class AdminRepository
{
    private const ENTRY_SECONDS = 60;

    public function __construct(private PDO $pdo) {}

    /** @return array{id:int,pwd_hash:string}|null */
    public function findByEmail(string $email): ?array
    {
        $s = $this->pdo->prepare('SELECT id, pwd_hash FROM panel_admins WHERE email = ?');
        $s->execute([$email]);
        return $s->fetch() ?: null;
    }

    /** @return array{id:int,pwd_hash:string}|null */
    public function findById(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT id, pwd_hash FROM panel_admins WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** @return string[] */
    public function emails(): array
    {
        return $this->pdo->query('SELECT email FROM panel_admins ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }

    public function updatePassword(int $id, string $hash): void
    {
        $this->pdo->prepare('UPDATE panel_admins SET pwd_hash = ?, entry_hash = NULL WHERE id = ?')->execute([$hash, $id]);
    }

    public function issueEntry(int $id): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('UPDATE panel_admins SET entry_hash = ?, entry_until = NOW() + INTERVAL ' . self::ENTRY_SECONDS . ' SECOND WHERE id = ?')
            ->execute([hash('sha256', $token, true), $id]);
        return $token;
    }

    /** @return array{id:int,email:string,pwd_hash:string}|null */
    public function takeEntry(string $token): ?array
    {
        $hash = hash('sha256', $token, true);
        $s = $this->pdo->prepare('SELECT id, email, pwd_hash FROM panel_admins WHERE entry_hash = ? AND entry_until > NOW()');
        $s->execute([$hash]);
        $row = $s->fetch();
        if ($row === false) {
            return null;
        }
        $used = $this->pdo->prepare('UPDATE panel_admins SET entry_hash = NULL, entry_until = NULL WHERE id = ? AND entry_hash = ?');
        $used->execute([$row['id'], $hash]);
        return $used->rowCount() === 1 ? ['id' => (int) $row['id'], 'email' => (string) $row['email'], 'pwd_hash' => (string) $row['pwd_hash']] : null;
    }

    public function markLogin(int $id): void
    {
        $this->pdo->prepare('UPDATE panel_admins SET last_login = NOW() WHERE id = ?')->execute([$id]);
    }

    public function logAttempt(string $email, bool $success, ?string $details, string $ipBin): void
    {
        $this->pdo->prepare(
            'INSERT INTO admin_login_attempts (ip, username, success, details, created_at) VALUES (?, ?, ?, ?, NOW())'
        )->execute([$ipBin, $email, $success ? 1 : 0, $details]);
    }

    public function knownNetwork(string $email, string $ipBin, int $days): bool
    {
        [$lo, $hi] = strlen($ipBin) === 4 ? [substr($ipBin, 0, 3) . "\0", substr($ipBin, 0, 3) . "\xff"] : Ip::keyRange($ipBin);
        $s = $this->pdo->prepare(
            'SELECT 1 FROM admin_login_attempts
             WHERE username = ? AND success = 1 AND ip BETWEEN ? AND ? AND LENGTH(ip) = ? AND created_at > NOW() - INTERVAL ? DAY LIMIT 1'
        );
        $s->execute([$email, $lo, $hi, strlen($ipBin), $days]);
        return (bool) $s->fetchColumn();
    }

    public function hasCode(int $id): bool
    {
        $s = $this->pdo->prepare('SELECT totp_secret IS NOT NULL FROM panel_admins WHERE id = ?');
        $s->execute([$id]);
        return (bool) $s->fetchColumn();
    }

    public function backupCodesLeft(int $id): int
    {
        $s = $this->pdo->prepare('SELECT totp_backup FROM panel_admins WHERE id = ?');
        $s->execute([$id]);
        return count(json_decode((string) $s->fetchColumn(), true) ?: []);
    }

    /** @param string[] $backup */
    public function enableCode(int $id, string $secret, int $step, array $backup): bool
    {
        $sealed = Crypt::seal($secret, 'totp|' . $id);
        if ($sealed === null) {
            return false;
        }
        $this->pdo->prepare('UPDATE panel_admins SET totp_secret = ?, totp_last_step = ?, totp_backup = ? WHERE id = ?')
            ->execute([$sealed, $step, $this->backupHashes($id, $backup), $id]);
        return true;
    }

    /** @param string[] $backup */
    public function replaceBackupCodes(int $id, array $backup): void
    {
        $this->pdo->prepare('UPDATE panel_admins SET totp_backup = ? WHERE id = ?')->execute([$this->backupHashes($id, $backup), $id]);
    }

    public function disableCode(int $id): void
    {
        $this->pdo->prepare('UPDATE panel_admins SET totp_secret = NULL, totp_last_step = NULL, totp_backup = NULL WHERE id = ?')->execute([$id]);
    }

    /** @param string[] $backup */
    private function backupHashes(int $id, array $backup): string
    {
        return (string) json_encode(array_map(static fn(string $c): string => (string) Crypt::mac($id . '|' . Totp::normalizeBackup($c)), $backup));
    }

    public function useCode(int $id, string $code): ?string
    {
        $this->pdo->beginTransaction();
        try {
            $s = $this->pdo->prepare('SELECT totp_secret, totp_last_step, totp_backup FROM panel_admins WHERE id = ? FOR UPDATE');
            $s->execute([$id]);
            $row  = $s->fetch() ?: [];
            $kind = null;
            $code = trim($code);
            $secret = Crypt::open((string) ($row['totp_secret'] ?? ''), 'totp|' . $id);
            $step   = $secret === null ? null : Totp::verify($secret, preg_replace('/\s+/', '', $code) ?? '', (int) ($row['totp_last_step'] ?? 0));
            if ($step !== null) {
                $this->pdo->prepare('UPDATE panel_admins SET totp_last_step = ? WHERE id = ?')->execute([$step, $id]);
                $kind = 'app';
            } elseif (strlen(Totp::normalizeBackup($code)) === 10) {
                $mac  = Crypt::mac($id . '|' . Totp::normalizeBackup($code));
                $left = json_decode((string) ($row['totp_backup'] ?? ''), true) ?: [];
                $rest = array_values(array_filter($left, static fn($h): bool => $mac === null || !hash_equals((string) $h, $mac)));
                if ($mac !== null && count($rest) < count($left)) {
                    $this->pdo->prepare('UPDATE panel_admins SET totp_backup = ? WHERE id = ?')->execute([json_encode($rest), $id]);
                    $kind = 'backup';
                }
            }
            $this->pdo->commit();
            return $kind;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
