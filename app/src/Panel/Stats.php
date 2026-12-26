<?php
declare(strict_types=1);

namespace App\Panel;

use PDO;

final class Stats
{
    /** @return array<string,int> */
    public static function collect(PDO $pdo): array
    {
        $n = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
        return [
            'users'          => $n('SELECT COUNT(*) FROM virtual_users'),
            'today'          => $n('SELECT COUNT(*) FROM virtual_users WHERE created_at >= CURDATE()'),
            'pending'        => $n('SELECT COUNT(*) FROM pending_accounts'),
            'failed_panel'   => $n('SELECT COUNT(*) FROM admin_login_attempts WHERE success = 0 AND created_at > NOW() - INTERVAL 1 DAY'),
            'failed_mailbox' => $n("SELECT COUNT(*) FROM throttle_events WHERE kind = 'webmail' AND created_at > NOW() - INTERVAL 1 DAY"),
        ];
    }
}
