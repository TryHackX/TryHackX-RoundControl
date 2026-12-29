<?php
declare(strict_types=1);

namespace App\Users;

use App\Settings\Settings;
use App\Support\Ip;
use PDO;
use PDOException;
use Throwable;

final class Registration
{
    public const MODES = ['open', 'approval', 'closed'];
    public const PENDING_DAYS = 30;

    public function __construct(private PDO $pdo, private UserRepository $users) {}

    public static function mode(): string
    {
        $mode = Settings::text('registration_mode');
        return in_array($mode, self::MODES, true) ? $mode : 'closed';
    }

    public function open(): bool
    {
        return self::mode() !== 'closed' && $this->users->registrationDomains() !== [];
    }

    public function log(string $email, string $status, string $reason, ?string $ipBin = null): void
    {
        $rules = in_array($status, ['success', 'pending'], true) ? Settings::text('rules_version') : '';
        $this->pdo->prepare(
            'INSERT INTO registration_events (ip, email, status, reason, rules_version, created_at) VALUES (?, ?, ?, ?, ?, NOW())'
        )->execute([$ipBin ?? Ip::bin(), $email, $status, $reason, $rules === '' ? null : $rules]);
    }

    public function accept(string $email, string $hash, bool $waiting, string $lang): bool
    {
        $this->pdo->beginTransaction();
        try {
            if ($waiting) {
                $rules = Settings::text('rules_version');
                $this->pdo->prepare(
                    'INSERT INTO pending_accounts (email, password, ip, lang, rules_version, created_at) VALUES (?, ?, ?, ?, ?, NOW())'
                )->execute([$email, $hash, Ip::bin(), $lang, $rules === '' ? null : $rules]);
            } else {
                $this->users->create((int) $this->users->domainIdForEmail($email), $hash, $email, Settings::int('mailbox_default_quota_mb'));
            }
            $this->log($email, $waiting ? 'pending' : 'success', '');
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            if ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062) {
                return false;
            }
            throw $e;
        }
    }

    /** @return array<int,array{id:int,email:string,ip:string,created_at:string,lang:string}> */
    public function pending(): array
    {
        return $this->pdo->query(
            'SELECT id, email, INET6_NTOA(ip) AS ip, lang, created_at FROM pending_accounts ORDER BY created_at, id LIMIT 500'
        )->fetchAll();
    }

    /** @return array{id:int,email:string,password:string,ip:string,lang:string}|null */
    public function find(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT id, email, password, ip, lang FROM pending_accounts WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** @param array{id:int,email:string,password:string,ip:string} $row */
    public function approve(array $row): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->users->create((int) $this->users->domainIdForEmail($row['email']), $row['password'], $row['email'], Settings::int('mailbox_default_quota_mb'));
            $this->log($row['email'], 'success', 'approved', $row['ip']);
            $this->remove((int) $row['id']);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function remove(int $id): void
    {
        $this->pdo->prepare('DELETE FROM pending_accounts WHERE id = ?')->execute([$id]);
    }

    public function prune(): int
    {
        return (int) $this->pdo->exec('DELETE FROM pending_accounts WHERE created_at < NOW() - INTERVAL ' . self::PENDING_DAYS . ' DAY LIMIT 1000');
    }
}
