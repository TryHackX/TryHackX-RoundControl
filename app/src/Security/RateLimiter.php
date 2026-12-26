<?php
declare(strict_types=1);

namespace App\Security;

use App\Settings\Settings;
use App\Support\Ip;
use PDO;
use Throwable;

use function App\I18n\t;

final class RateLimiter
{
    private const SLOTS            = 4;
    private const PER_MINUTE       = 30;
    private const NETWORK_BITS     = 48;
    private const NETWORK_LOGINS   = 100;
    private const NETWORK_ACCOUNTS = 10;
    private const CODES_PER_ADMIN  = 10;

    private const NEW_ACCOUNT = "(status = 'pending' OR (status = 'success' AND COALESCE(reason, '') <> 'approved'))";

    private ?string $slot = null;

    public function __construct(private PDO $pdo) {}

    private function windowMinutes(): int
    {
        return max(1, Settings::int('admin_lock_minutes'));
    }

    private function pairLimit(): int
    {
        return max(1, Settings::int('admin_lock_threshold'));
    }

    private function clientLimit(): int
    {
        return max(20, $this->pairLimit() * 4);
    }

    public function takeSlot(string $ipBin): bool
    {
        if (Ip::isTrusted(Ip::toStr($ipBin) ?? '')) {
            return true;
        }
        try {
            for ($i = 1; $i <= self::SLOTS; $i++) {
                if ($this->lock('login_' . $i, 0)) {
                    $this->slot = 'login_' . $i;
                    return true;
                }
            }
            return false;
        } catch (Throwable $e) {
            error_log('mailpanel: sign-in slots unavailable (fail-open): ' . $e->getMessage());
            return true;
        }
    }

    public function freeSlot(): void
    {
        if ($this->slot !== null) {
            $this->unlock($this->slot);
            $this->slot = null;
        }
    }

    public function loginBlocked(string $email, string $ipBin): ?string
    {
        return $this->blocked(['admin', 'webmail'], $email, $ipBin, null);
    }

    /** @return array{id:int,blocked:?string} */
    public function begin(string $kind, string $email, string $ipBin): array
    {
        if (Ip::isTrusted(Ip::toStr($ipBin) ?? '')) {
            return ['id' => 0, 'blocked' => null];
        }
        $id = $this->event($kind, $email, $ipBin);
        if ($id === 0) {
            return ['id' => 0, 'blocked' => null];
        }
        $blocked = $this->blocked($kind === 'totp' ? ['totp'] : ['admin', 'webmail'], $email, $ipBin, $id);
        if ($blocked !== null) {
            $this->forget($id);
            $id = 0;
        }
        return ['id' => $id, 'blocked' => $blocked];
    }

    public function forget(int $id): void
    {
        if ($id < 1) {
            return;
        }
        try {
            $this->pdo->prepare('DELETE FROM throttle_events WHERE id = ?')->execute([$id]);
        } catch (Throwable $e) {
            error_log('mailpanel: throttle_events: ' . $e->getMessage());
        }
    }

    /** @param string[] $kinds */
    private function blocked(array $kinds, string $email, string $ipBin, ?int $own): ?string
    {
        if (Ip::isTrusted(Ip::toStr($ipBin) ?? '')) {
            return null;
        }
        $email = mb_substr($email, 0, 190);
        $key   = Ip::key($ipBin);
        $rules = [['email = ? AND ip = ?', [$email, $key], $this->pairLimit()]];
        if ($kinds === ['totp']) {
            $rules[] = ['email = ?', [$email], self::CODES_PER_ADMIN];
        } else {
            $rules[] = ['ip = ?', [$key], $this->clientLimit()];
            if (strlen($key) === 16) {
                $rules[] = ['ip BETWEEN ? AND ? AND LENGTH(ip) = 16', Ip::keyRange($ipBin, self::NETWORK_BITS), max(self::NETWORK_LOGINS, $this->clientLimit())];
            }
        }
        $in   = "'" . implode("','", $kinds) . "'";
        $win  = $this->windowMinutes();
        $wait = null;
        try {
            foreach ($rules as [$where, $params, $limit]) {
                $s = $this->pdo->prepare(
                    "SELECT TIMESTAMPDIFF(SECOND, NOW(), created_at + INTERVAL $win MINUTE) FROM throttle_events
                     WHERE kind IN ($in) AND $where AND created_at > NOW() - INTERVAL $win MINUTE" . ($own !== null ? ' AND id <= ' . $own : '') . '
                     ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET ' . ($limit - ($own !== null ? 0 : 1))
                );
                $s->execute($params);
                $left = $s->fetchColumn();
                if ($left !== false) {
                    $wait = max((int) $wait, (int) $left, 1);
                }
            }
        } catch (Throwable $e) {
            error_log('mailpanel: sign-in limiter unavailable (fail-open): ' . $e->getMessage());
            return null;
        }
        return $wait === null ? null : t('rate.too_many_logins', ['min' => (int) ceil($wait / 60)]);
    }

    public function allow(string $kind, string $ipBin): bool
    {
        if (Ip::isTrusted(Ip::toStr($ipBin) ?? '')) {
            return true;
        }
        try {
            $rules = [[Ip::keyRange($ipBin), self::PER_MINUTE]];
            if (strlen($rules[0][0][0]) === 16) {
                $rules[] = [Ip::keyRange($ipBin, self::NETWORK_BITS), self::PER_MINUTE * 10];
            }
            foreach ($rules as [$range, $limit]) {
                $s = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM throttle_events
                     WHERE kind = ? AND ip BETWEEN ? AND ? AND LENGTH(ip) = ? AND created_at > NOW() - INTERVAL 1 MINUTE'
                );
                $s->execute([$kind, $range[0], $range[1], strlen($range[0])]);
                if ((int) $s->fetchColumn() >= $limit) {
                    return false;
                }
            }
        } catch (Throwable $e) {
            error_log('mailpanel: request limiter unavailable (fail-open): ' . $e->getMessage());
            return true;
        }
        $this->event($kind, '', $ipBin);
        return true;
    }

    private function event(string $kind, string $email, string $ipBin): int
    {
        try {
            $this->pdo->prepare('INSERT INTO throttle_events (kind, email, ip, created_at) VALUES (?, ?, ?, NOW())')
                      ->execute([$kind, mb_substr($email, 0, 190), Ip::key($ipBin)]);
            $id = (int) $this->pdo->lastInsertId();
            if (random_int(1, 50) === 1) {
                $this->prune();
            }
            return $id;
        } catch (Throwable $e) {
            error_log('mailpanel: throttle_events: ' . $e->getMessage());
            return 0;
        }
    }

    public function prune(): void
    {
        $keep = max(1440, $this->windowMinutes());
        $this->pdo->exec("DELETE FROM throttle_events WHERE kind IN ('probe','captcha') AND created_at < NOW() - INTERVAL 1 DAY LIMIT 2000");
        $this->pdo->exec("DELETE FROM throttle_events WHERE created_at < NOW() - INTERVAL $keep MINUTE LIMIT 2000");
    }

    public function ipBlockedUntil(string $ipBin): ?string
    {
        [$lo, $hi] = Ip::keyRange($ipBin);
        $s = $this->pdo->prepare(
            'SELECT until_ts FROM ip_blocks WHERE ip BETWEEN ? AND ? AND LENGTH(ip) = ? AND until_ts > NOW() ORDER BY until_ts DESC LIMIT 1'
        );
        $s->execute([$lo, $hi, strlen($lo)]);
        $value = $s->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    /** @return array{ok:bool,msg:string,code:string} */
    public function registrationThrottle(string $ipBin): array
    {
        $ok = ['ok' => true, 'msg' => '', 'code' => 'ok'];
        if (Ip::isTrusted(Ip::toStr($ipBin) ?? '')) {
            return $ok;
        }
        $hours = max(1, Settings::int('ip_window_hours'));
        $max   = Settings::int('ip_max_accounts');
        $gap   = Settings::int('register_min_interval_seconds');
        $total = Settings::int('ip_total_limit');
        $day   = Settings::int('registration_max_per_day');

        [$count, $age] = $this->newAccounts(Ip::keyRange($ipBin), $hours);
        if ($max > 0 && $count >= $max) {
            return ['ok' => false, 'msg' => t('rate.reg_window', ['max' => $max, 'hours' => $hours]), 'code' => 'rate'];
        }
        if ($gap > 0 && $age !== null && $age < $gap) {
            return ['ok' => false, 'msg' => t('rate.reg_interval', ['sec' => $gap - $age]), 'code' => 'interval'];
        }
        if ($total > 0 && $this->newAccounts(Ip::keyRange($ipBin), 0)[0] >= $total) {
            return ['ok' => false, 'msg' => t('rate.reg_total'), 'code' => 'total'];
        }
        if (strlen($ipBin) === 16 && $this->newAccounts(Ip::keyRange($ipBin, self::NETWORK_BITS), 24)[0] >= max(self::NETWORK_ACCOUNTS, $max)) {
            return ['ok' => false, 'msg' => t('rate.reg_window', ['max' => max(self::NETWORK_ACCOUNTS, $max), 'hours' => 24]), 'code' => 'network'];
        }
        if ($day > 0 && $this->newAccounts(null, 24)[0] >= $day) {
            return ['ok' => false, 'msg' => t('rate.reg_day'), 'code' => 'day'];
        }
        return $ok;
    }

    /**
     * @param array{0:string,1:string}|null $range
     * @return array{0:int,1:?int}
     */
    private function newAccounts(?array $range, int $hours): array
    {
        $where  = self::NEW_ACCOUNT;
        $params = [];
        if ($range !== null) {
            $where .= ' AND ip BETWEEN ? AND ? AND LENGTH(ip) = ?';
            $params = [$range[0], $range[1], strlen($range[0])];
        }
        if ($hours > 0) {
            $where .= " AND created_at > NOW() - INTERVAL $hours HOUR";
        }
        $s = $this->pdo->prepare("SELECT COUNT(*), TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) FROM registration_events WHERE $where");
        $s->execute($params);
        $row = $s->fetch(PDO::FETCH_NUM) ?: [0, null];
        return [(int) $row[0], $row[1] === null ? null : (int) $row[1]];
    }

    public function lockRegistration(): bool
    {
        try {
            return $this->lock('reg_all', 5);
        } catch (Throwable $e) {
            error_log('mailpanel: the sign-up lock failed: ' . $e->getMessage());
            return false;
        }
    }

    public function unlockRegistration(): void
    {
        $this->unlock('reg_all');
    }

    private function lock(string $name, int $wait): bool
    {
        $s = $this->pdo->prepare("SELECT GET_LOCK(CONCAT('mp_', LEFT(MD5(DATABASE()), 8), '_', ?), ?)");
        $s->execute([$name, $wait]);
        return (int) $s->fetchColumn() === 1;
    }

    private function unlock(string $name): void
    {
        try {
            $s = $this->pdo->prepare("SELECT RELEASE_LOCK(CONCAT('mp_', LEFT(MD5(DATABASE()), 8), '_', ?))");
            $s->execute([$name]);
            $s->fetchColumn();
        } catch (Throwable $e) {
            error_log('mailpanel: releasing a lock failed: ' . $e->getMessage());
        }
    }
}
