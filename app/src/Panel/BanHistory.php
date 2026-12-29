<?php
declare(strict_types=1);

namespace App\Panel;

use App\Support\Ip;
use PDO;

final class BanHistory
{
    public const PORTAL = 'portal';

    public function __construct(private PDO $pdo) {}

    public function start(string $ip, string $jail, ?string $reason, string $source, ?int $seconds): void
    {
        $bin = (string) Ip::toBin($ip);
        $this->end($ip, $jail, $source === 'fail2ban' ? 'fail2ban' : 'panel');
        $this->pdo->prepare(
            'INSERT INTO ban_history (ip, jail, reason, source, banned_at, until_ts)
             VALUES (?, ?, ?, ?, NOW(), IF(? IS NULL, NULL, NOW() + INTERVAL ? SECOND))'
        )->execute([$bin, $jail, $reason, $source, $seconds, $seconds ?? 0]);
    }

    public function end(string $ip, ?string $jail, string $by): void
    {
        $sql    = 'UPDATE ban_history SET ended_at = NOW(), ended_by = ? WHERE ip = ? AND ended_at IS NULL';
        $params = [$by, (string) Ip::toBin($ip)];
        if ($jail !== null) {
            $sql .= ' AND jail = ?';
            $params[] = $jail;
        }
        $this->pdo->prepare($sql)->execute($params);
    }

    /** @param array<string,string[]> $banned */
    public function sync(array $banned): void
    {
        $open = [];
        foreach ($this->pdo->query("SELECT id, ip, jail, until_ts IS NOT NULL AND until_ts <= NOW() + INTERVAL 2 MINUTE AS due FROM ban_history WHERE ended_at IS NULL AND jail <> 'portal'") as $row) {
            $open[$row['jail']][(string) Ip::toStr($row['ip'])][] = $row;
        }
        foreach ($banned as $jail => $ips) {
            foreach ($ips as $ip) {
                $text = Ip::toStr((string) Ip::toBin($ip));
                if ($text === null) {
                    continue;
                }
                if (isset($open[$jail][$text])) {
                    unset($open[$jail][$text]);
                } else {
                    $this->start($text, (string) $jail, null, 'fail2ban', null);
                }
            }
        }
        $close = $this->pdo->prepare('UPDATE ban_history SET ended_at = NOW(), ended_by = ? WHERE id = ?');
        foreach ($open as $jail => $rows) {
            foreach (array_merge(...array_values($rows)) as $row) {
                $close->execute([$row['due'] ? 'time' : 'fail2ban', $row['id']]);
            }
        }
        $this->pdo->exec("UPDATE ban_history SET ended_at = until_ts, ended_by = 'time' WHERE ended_at IS NULL AND jail = 'portal' AND until_ts <= NOW()");
    }
}
