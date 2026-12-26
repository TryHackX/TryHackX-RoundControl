<?php
declare(strict_types=1);

namespace App\Admin;

use App\I18n\Lang;
use App\Panel\BanRepository;
use App\Settings\Settings;
use App\Support\Database;
use App\Support\Ip;
use App\System\Mailboxes;
use App\Users\Registration;
use App\Users\UserRepository;
use PDO;
use Throwable;

final class LogRetention
{
    public const OPTIONS = [90, 180, 365, 730, 0];
    public const DEFAULT_DAYS = 365;
    public const ROUNDS = 20;
    public const INTERVAL = 86400;
    public const WEBMAIL_DAYS = 30;

    public const TABLES = ['audit', 'admin_logins', 'registrations', 'user_logins', 'send_counters', 'deleted_accounts', 'ban_history', 'pending_accounts'];

    private const LOGS = [
        'admin_audit_logs' => 'created_at', 'admin_login_attempts' => 'created_at', 'registration_events' => 'created_at',
        'user_login_events' => 'created_at', 'ban_history' => 'banned_at',
    ];

    public static function days(): int
    {
        $d = Settings::int('log_retention_days');
        return in_array($d, self::OPTIONS, true) ? $d : self::DEFAULT_DAYS;
    }

    public static function due(int $now): bool
    {
        return $now - Settings::int('log_retention_last_run') >= self::INTERVAL;
    }

    public static function claim(PDO $pdo, int $now): bool
    {
        $pdo->exec("INSERT IGNORE INTO app_settings (k, v) VALUES ('log_retention_last_run', '0')");
        $st = $pdo->prepare("UPDATE app_settings SET v = ? WHERE k = 'log_retention_last_run' AND CAST(v AS UNSIGNED) <= ?");
        $st->execute([(string) $now, $now - self::INTERVAL]);
        if ($st->rowCount() !== 1) {
            return false;
        }
        Settings::flush();
        return true;
    }

    /** @return array<string,int> */
    public static function run(PDO $pdo, bool $manual, ?int $now = null): array
    {
        $now ??= time();
        $days = self::days();
        $out  = array_fill_keys(self::TABLES, 0);
        if ($days > 0) {
            $st = $pdo->prepare('CALL sp_prune_logs(?, ?)');
            $st->execute([$days, self::ROUNDS]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            do {
            } while ($st->nextRowset());
            $st->closeCursor();
            foreach (self::TABLES as $t) {
                $out[$t] = (int) ($row[$t] ?? 0);
            }
        }
        if ($manual) {
            $pdo->exec("INSERT IGNORE INTO app_settings (k, v) VALUES ('log_retention_last_run', '0')");
            $pdo->prepare("UPDATE app_settings SET v = ? WHERE k = 'log_retention_last_run'")->execute([(string) $now]);
        }
        self::tidy($pdo);
        $pdo->prepare("INSERT INTO app_settings (k, v) VALUES ('log_retention_last_result', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
            ->execute([(string) json_encode(['at' => $now, 'days' => $days, 'manual' => $manual, 'deleted' => $out])]);
        Settings::flush();

        $total = array_sum($out);
        if ($total > 0 || $manual) {
            self::audit($pdo, $manual, $days, $out);
        }
        return $out;
    }

    public static function afterResponse(): void
    {
        try {
            $now = time();
            if (!self::due($now)) {
                return;
            }
            $pdo = Database::pdo();
            if (!self::claim($pdo, $now)) {
                return;
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            self::run($pdo, false, $now);
        } catch (Throwable $e) {
            error_log('mailpanel: log retention: the cleanup failed: ' . $e->getMessage());
        }
    }

    private static function tidy(PDO $pdo): void
    {
        try {
            (new BanRepository($pdo))->prune();
            $names = new UserRepository($pdo);
            (new Registration($pdo, $names))->prune();
            $old = $pdo->query('SELECT email FROM deleted_accounts WHERE webmail_left = 1 AND deleted_at < NOW() - INTERVAL ' . self::WEBMAIL_DAYS . ' DAY LIMIT 50');
            foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $email) {
                if ($names->exists((string) $email) || Mailboxes::forgetWebmail((string) $email)) {
                    $names->markWebmailLeft((string) $email, false);
                }
            }
        } catch (Throwable $e) {
            error_log('mailpanel: log retention: the extra cleanup failed: ' . $e->getMessage());
        }
    }

    public static function affected(PDO $pdo, int $days): int
    {
        if ($days < 1) {
            return 0;
        }
        $n = 0;
        foreach (self::LOGS as $table => $column) {
            $n += (int) $pdo->query("SELECT COUNT(*) FROM $table WHERE $column < NOW() - INTERVAL " . max(90, $days) . ' DAY')->fetchColumn();
        }
        return $n;
    }

    /**
     * @param array<string,int> $n
     * @return array<string,int>
     */
    public static function counts(array $n): array
    {
        return [
            'total' => array_sum($n), 'audit' => $n['audit'], 'admin' => $n['admin_logins'], 'reg' => $n['registrations'],
            'user' => $n['user_logins'], 'send' => $n['send_counters'], 'del' => $n['deleted_accounts'], 'bans' => $n['ban_history'],
        ];
    }

    private static function audit(PDO $pdo, bool $manual, int $days, array $out): void
    {
        $admin = $manual && !empty($_SESSION['admin_username']) ? (string) $_SESSION['admin_username'] : 'system';
        $ip    = $manual ? Ip::bin() : (string) inet_pton('127.0.0.1');
        $details = Lang::site($manual ? 'audit.retention_manual' : 'audit.retention_auto', ['days' => $days] + self::counts($out));
        try {
            $pdo->prepare('INSERT INTO admin_audit_logs (admin_email, ip, action_type, details, created_at) VALUES (?, ?, ?, ?, NOW())')
                ->execute([$admin, $ip, 'LOG_RETENTION', $details]);
        } catch (Throwable $e) {
            error_log('mailpanel: log retention: the audit entry failed: ' . $e->getMessage());
        }
    }

    public static function note(): string
    {
        $d = self::days();
        return $d > 0 ? Lang::t('panel.retention.note', ['days' => $d]) : Lang::t('panel.retention.note_never');
    }

    public static function lastText(): string
    {
        $r = self::lastResult();
        if ($r === null) {
            return Lang::t('panel.retention.last_none');
        }
        return Lang::t('panel.retention.last', [
            'date' => date('Y-m-d H:i', (int) $r['at']),
            'n'    => array_sum(array_map('intval', (array) $r['deleted'])),
        ]);
    }

    /** @return array{at:int,days:int,manual:bool,deleted:array<string,int>}|null */
    public static function lastResult(): ?array
    {
        $j = json_decode(Settings::text('log_retention_last_result'), true);
        return is_array($j) && isset($j['at'], $j['deleted']) ? $j : null;
    }
}
