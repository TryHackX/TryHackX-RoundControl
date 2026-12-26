<?php
declare(strict_types=1);

namespace App\Panel;

use App\Users\Accounts;
use App\Users\UserRepository;
use PDO;
use Throwable;

final class UserAdminRepository
{
    private const SORTS = [
        'id'         => 'v.id',
        'email'      => 'v.email',
        'created'    => 'v.created_at',
        'last_login' => 'last_login',
        'quota'      => 'v.quota_mb',
        'reg_ip'     => 'reg_ip',
    ];

    private const REG_IP = "(SELECT INET6_NTOA(re.ip) FROM registration_events re
                  WHERE re.email = v.email AND re.status = 'success'
                    AND re.created_at > COALESCE((SELECT d.deleted_at FROM deleted_accounts d WHERE d.email = re.email), '1000-01-01')
                  ORDER BY re.created_at ASC LIMIT 1)";

    private const LOGINS = "LEFT JOIN (
                SELECT email, MAX(created_at) AS last_login, GROUP_CONCAT(DISTINCT INET6_NTOA(ip) SEPARATOR ',') AS ips
                FROM user_login_events GROUP BY email
            ) ul ON ul.email = v.email";

    private const HAY = "CONCAT_WS(' ', v.email, COALESCE(ul.ips, ''), COALESCE(" . self::REG_IP . ", ''),
        COALESCE(v.created_at, ''), COALESCE(ul.last_login, ''), CAST(v.quota_mb AS CHAR))";

    public function __construct(private PDO $pdo) {}

    /** @return array<string,string> */
    public static function sort(string $raw): array
    {
        return ListQuery::sort($raw, self::SORTS);
    }

    private static function loginIp(string $order, int $skip = 0): string
    {
        return "(SELECT INET6_NTOA(e.ip) FROM user_login_events e WHERE e.email = v.email ORDER BY e.created_at $order, e.id $order LIMIT 1 OFFSET $skip)";
    }

    private static function ipColumns(): string
    {
        return self::REG_IP . ' AS reg_ip, ' . self::loginIp('ASC') . ' AS first_login_ip, '
            . self::loginIp('DESC') . ' AS last_login_ip, ' . self::loginIp('DESC', 1) . ' AS prev_login_ip';
    }

    public function count(string $search): int
    {
        [$where, $params] = $this->where($search);
        if ($where === '') {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM virtual_users')->fetchColumn();
        }
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM virtual_users v ' . self::LOGINS . $where);
        $s->execute($params);
        return (int) $s->fetchColumn();
    }

    /**
     * @param array<string,string> $sort
     * @return array<int,array<string,mixed>>
     */
    public function rows(string $search, array $sort, int $per, int $off): array
    {
        [$where, $params] = $this->where($search);
        $order = [];
        foreach ($sort ?: ['id' => 'DESC'] as $field => $dir) {
            $order[] = self::SORTS[$field] . ' ' . $dir;
        }
        $s = $this->pdo->prepare(
            'SELECT v.id, v.email, v.quota_mb, v.daily_send_limit, v.created_at, ul.last_login, ul.ips AS last_ips, ' . self::ipColumns()
            . ' FROM virtual_users v ' . self::LOGINS . $where . ' ORDER BY ' . implode(', ', $order) . ", v.id DESC LIMIT $per OFFSET $off"
        );
        $s->execute($params);
        return $s->fetchAll();
    }

    // Groups separated by ";" must all match; inside a group any word (space or comma) is enough.
    /** @return array{0:string,1:array<int,string>} */
    private function where(string $search): array
    {
        $conds  = [];
        $params = [];
        foreach (explode(';', $search) as $group) {
            $terms = preg_split('/[\s,]+/', $group, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($terms as $term) {
                $params[] = '%' . addcslashes($term, '\\%_') . '%';
            }
            if ($terms !== []) {
                $conds[] = '(' . implode(' OR ', array_fill(0, count($terms), self::HAY . ' LIKE ?')) . ')';
            }
        }
        return $conds === [] ? ['', []] : [' WHERE ' . implode(' AND ', $conds), $params];
    }

    /** @return array{email:string,quota:int,limit:?int}|null */
    public function limits(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT email, quota_mb, daily_send_limit FROM virtual_users WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        return $r ? ['email' => (string) $r['email'], 'quota' => (int) $r['quota_mb'], 'limit' => $r['daily_send_limit'] === null ? null : (int) $r['daily_send_limit']] : null;
    }

    public function updateLimits(int $id, int $quotaMb, ?int $sendLimit): void
    {
        $this->pdo->prepare('UPDATE virtual_users SET quota_mb = ?, daily_send_limit = ? WHERE id = ?')->execute([$quotaMb, $sendLimit, $id]);
    }

    public function sentToday(string $email): int
    {
        $s = $this->pdo->prepare('SELECT cnt FROM send_counters WHERE email = ? AND day = CURDATE()');
        $s->execute([$email]);
        return (int) $s->fetchColumn();
    }

    public function updatePassword(int $id, string $hash): void
    {
        $this->pdo->prepare('UPDATE virtual_users SET password = ? WHERE id = ?')->execute([$hash, $id]);
    }

    public function applyQuotaToAll(int $mb): int
    {
        $s = $this->pdo->prepare("UPDATE virtual_users SET quota_mb = ? WHERE email NOT LIKE 'admin@%'");
        $s->execute([$mb]);
        return $s->rowCount();
    }

    public function emailById(int $id): ?string
    {
        return $this->emailsByIds([$id])[$id] ?? null;
    }

    /**
     * @param int[] $ids
     * @return array<int,string>
     */
    public function emailsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $s = $this->pdo->prepare('SELECT id, email FROM virtual_users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $s->execute(array_values($ids));
        return $s->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return array{removed:array<int,array<string,mixed>>,lists:array<int,array<string,mixed>>,kept:array<int,array<string,mixed>>} */
    public function deleteAccount(int $id, string $email, bool $withForwards): array
    {
        $names = new UserRepository($this->pdo);
        $email = Accounts::normalize($email);
        $out   = ['removed' => [], 'lists' => [], 'kept' => []];

        $this->pdo->beginTransaction();
        try {
            foreach ($names->aliasesPointingTo($email) as $alias) {
                $out[$alias['exact'] ? 'removed' : 'lists'][] = $alias;
            }
            foreach ($names->aliasesFrom($email) as $alias) {
                $out[$withForwards ? 'removed' : 'kept'][] = $alias;
            }
            foreach (array_unique(array_column($out['removed'], 'id')) as $alias) {
                $names->deleteAlias((int) $alias);
            }
            foreach (['user_login_events', 'send_counters'] as $table) {
                $this->pdo->prepare("DELETE FROM $table WHERE email = ?")->execute([$email]);
            }
            $this->pdo->prepare('DELETE FROM virtual_users WHERE id = ?')->execute([$id]);
            $this->pdo->prepare(
                'INSERT INTO deleted_accounts (email, deleted_at, files_left, webmail_left) VALUES (?, NOW(), 1, 1)
                 ON DUPLICATE KEY UPDATE deleted_at = NOW(), files_left = 1, webmail_left = 1'
            )->execute([$email]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $out;
    }

    public function markFilesLeft(string $email, bool $left): void
    {
        $this->pdo->prepare('UPDATE deleted_accounts SET files_left = ? WHERE email = ?')->execute([$left ? 1 : 0, Accounts::normalize($email)]);
    }

    /** @return array<string,?string> */
    public function ipFlags(int $id): array
    {
        $s = $this->pdo->prepare('SELECT ' . self::ipColumns() . ' FROM virtual_users v WHERE v.id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: [];
    }
}
