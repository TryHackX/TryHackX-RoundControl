<?php
declare(strict_types=1);

namespace App\Panel;

use App\Support\Ip;
use App\System\Fail2ban;
use PDO;
use Throwable;

final class TempBans
{
    public const JAIL        = 'panel-tempban';
    public const MIN_SECONDS = 60;
    public const MAX_SECONDS = 7776000;

    /** @var callable(string, string): bool */
    private $ban;
    /** @var callable(string, string): bool */
    private $unban;
    /** @var callable(string): ?array */
    private $banned;

    public function __construct(private PDO $pdo, ?callable $ban = null, ?callable $unban = null, ?callable $banned = null)
    {
        $this->ban    = $ban ?? [Fail2ban::class, 'ban'];
        $this->unban  = $unban ?? [Fail2ban::class, 'unban'];
        $this->banned = $banned ?? [Fail2ban::class, 'banList'];
    }

    public function ban(string $ip, int $seconds): bool
    {
        $bin = Ip::toBin($ip);
        if ($bin === null || $seconds < self::MIN_SECONDS || $seconds > self::MAX_SECONDS) {
            return false;
        }
        $text   = (string) Ip::toStr($bin);
        $banned = false;
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'INSERT INTO f2b_tempbans (ip, until_ts, created_at) VALUES (?, NOW() + INTERVAL ? SECOND, NOW())
                 ON DUPLICATE KEY UPDATE until_ts = VALUES(until_ts), created_at = VALUES(created_at)'
            )->execute([$bin, $seconds]);
            if (!($this->ban)(self::JAIL, $text)) {
                $this->pdo->rollBack();
                return false;
            }
            $banned = true;
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($banned) {
                ($this->unban)(self::JAIL, $text);
            }
            throw $e;
        }
    }

    public function forget(string $ip): void
    {
        $bin = Ip::toBin($ip);
        if ($bin !== null) {
            $this->pdo->prepare('DELETE FROM f2b_tempbans WHERE ip = ?')->execute([$bin]);
        }
    }

    /** @return array<string,int> */
    public function ends(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT ip, UNIX_TIMESTAMP(until_ts) AS e FROM f2b_tempbans') as $row) {
            $ip = Ip::toStr((string) $row['ip']);
            if ($ip !== null) {
                $out[$ip] = (int) $row['e'];
            }
        }
        return $out;
    }

    /** @return string[] */
    public function expire(int $limit = 200): array
    {
        $due = $this->pdo->query(
            'SELECT ip FROM f2b_tempbans WHERE until_ts <= NOW() ORDER BY until_ts LIMIT ' . max(1, min($limit, 1000))
        )->fetchAll(PDO::FETCH_COLUMN);

        $ended = [];
        $list  = null;
        foreach ($due as $bin) {
            $bin  = (string) $bin;
            $text = Ip::toStr($bin);
            $this->pdo->beginTransaction();
            try {
                $q = $this->pdo->prepare('SELECT 1 FROM f2b_tempbans WHERE ip = ? AND until_ts <= NOW() FOR UPDATE');
                $q->execute([$bin]);
                if ($q->fetchColumn() === false || $text === null) {
                    $this->pdo->commit();
                    continue;
                }
                $gone = (bool) ($this->unban)(self::JAIL, $text);
                if (!$gone) {
                    if ($list === null) {
                        $names = ($this->banned)(self::JAIL);
                        if ($names === null) {
                            $this->pdo->rollBack();
                            break;
                        }
                        $list = array_values(array_filter(array_map([Ip::class, 'toBin'], $names), static fn($b) => $b !== null));
                    }
                    $gone = !in_array($bin, $list, true);
                }
                if ($gone) {
                    $this->pdo->prepare('DELETE FROM f2b_tempbans WHERE ip = ?')->execute([$bin]);
                    $ended[] = $text;
                }
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }
        return $ended;
    }
}
