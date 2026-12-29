<?php
declare(strict_types=1);

namespace App\Admin;

use App\Panel\BanHistory;
use App\Panel\TempBans;
use App\Settings\Settings;
use App\System\Fail2ban;
use PDO;

final class Maintenance
{
    private const DIGEST = 'new_accounts_last_digest';

    public function __construct(private PDO $pdo) {}

    /** @return string[] */
    public function everyMinute(int $now): array
    {
        $ended  = (new TempBans($this->pdo))->expire();
        $banned = Fail2ban::banned();
        if ($banned !== null) {
            (new BanHistory($this->pdo))->sync($banned);
        }
        if (LogRetention::due($now) && LogRetention::claim($this->pdo, $now)) {
            LogRetention::run($this->pdo, false, $now);
        }
        $this->digest($now);
        return $ended;
    }

    private function digest(int $now): void
    {
        $last = (int) Settings::get(self::DIGEST);
        if ($last !== 0 && $now - $last < 86400) {
            return;
        }
        Settings::set(self::DIGEST, (string) $now);
        if ($last === 0) {
            return;
        }
        $s = $this->pdo->prepare(
            "SELECT CONCAT(email, '  ', INET6_NTOA(ip), '  ', created_at) FROM registration_events
             WHERE status = 'success' AND COALESCE(reason, '') <> 'approved' AND created_at > FROM_UNIXTIME(?) ORDER BY created_at LIMIT 200"
        );
        $s->execute([$last]);
        Notifications::newAccounts($s->fetchAll(PDO::FETCH_COLUMN));
    }
}
