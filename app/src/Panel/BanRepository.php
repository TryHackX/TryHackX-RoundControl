<?php
declare(strict_types=1);

namespace App\Panel;

use App\Support\Ip;
use PDO;

use function App\I18n\t;

final class BanRepository
{
    private const KEEP_DAYS = 30;

    public function __construct(private PDO $pdo) {}

    /** @return array<int,array<string,mixed>> */
    public function activeLocal(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT ip, reason, UNIX_TIMESTAMP(until_ts) AS until_epoch FROM ip_blocks WHERE until_ts > NOW() ORDER BY until_ts DESC') as $row) {
            $out[] = [
                'type'        => 'local',
                'ip_address'  => (string) Ip::toStr($row['ip']),
                'jail'        => '',
                'reason'      => $row['reason'] ? str_replace(' [F2B]', '', (string) $row['reason']) : t('rows.no_reason'),
                'perm'        => false,
                'until_epoch' => (int) $row['until_epoch'],
            ];
        }
        return $out;
    }

    public function ban(string $ipBin, int $minutes, string $reason): void
    {
        $this->pdo->prepare(
            'INSERT INTO ip_blocks (ip, until_ts, reason)
             VALUES (?, NOW() + INTERVAL ? MINUTE, ?)
             ON DUPLICATE KEY UPDATE until_ts = VALUES(until_ts), reason = VALUES(reason)'
        )->execute([$ipBin, $minutes, $reason]);
    }

    public function remove(string $ipBin): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM ip_blocks WHERE ip = ? AND until_ts > NOW()');
        $s->execute([$ipBin]);
        $active = (bool) $s->fetchColumn();
        $this->pdo->prepare('DELETE FROM ip_blocks WHERE ip = ?')->execute([$ipBin]);
        return $active;
    }

    public function prune(): int
    {
        return (int) $this->pdo->exec('DELETE FROM ip_blocks WHERE until_ts < NOW() - INTERVAL ' . self::KEEP_DAYS . ' DAY LIMIT 1000');
    }
}
