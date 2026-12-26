<?php
declare(strict_types=1);

namespace App\Panel;

use PDO;

use function App\I18n\t;

final class LogRepository
{
    public const REASONS = ['rate', 'interval', 'total', 'network', 'day', 'blocked', 'approved'];
    public const DETAILS = ['signed_in', 'bad_password', 'bad_code'];
    public const SOURCES = ['panel', 'scanner', 'fail2ban'];
    public const ENDINGS = ['panel', 'time', 'fail2ban'];
    public const ACTIONS = [
        'ADMIN_ADD', 'ADMIN_PASS_CHANGE', 'ANTISPAM_UPDATE', 'BAN_IP', 'CREATE_USER', 'DELETE_ALIAS', 'DELETE_USER', 'F2B_BAN',
        'FAIL2BAN_UPDATE', 'HEALTH_CHECK', 'LANGUAGE', 'LOG_EXPORT', 'LOG_RETENTION', 'LOG_RETENTION_SET', 'MAILBOX_FILES',
        'MOVE_BAN', 'NOTIFY_UPDATE', 'PANEL_ENTRY', 'PASSWORD_RULES', 'PENDING_ACCEPT', 'PENDING_REJECT', 'QUOTA_ALL', 'REAUTH_FAILED',
        'REAUTH_LOCKOUT', 'RESTORE_USER', 'SECURITY_UPDATE', 'SETTINGS_UPDATE', 'TEXTS_UPDATE', 'TOTP_BACKUP', 'TOTP_OFF',
        'TOTP_ON', 'TRUSTED_UPDATE', 'UNBAN_IP', 'USER_DISCONNECT', 'USER_PASS_RESET', 'USER_QUOTA',
    ];

    private const LISTS = [
        'reg' => [
            'table'  => 'registration_events',
            'fields' => 'ip, email, status, reason, created_at',
            'sorts'  => ['created' => 'created_at', 'ip' => 'ip', 'email' => 'email', 'status' => 'status'],
            'hay'    => "INET6_NTOA(ip), email, reason, created_at, CASE status WHEN 'success' THEN ? WHEN 'pending' THEN ? WHEN 'blocked' THEN CONCAT(?, ' ', ?) ELSE CONCAT(?, ' ', ?) END",
            'words'  => ['rows.reg_status.success', 'rows.reg_status.pending', 'rows.reg_status.blocked', 'rows.error', 'rows.reg_status.failed', 'rows.error'],
            'named'  => ['reason' => [self::REASONS, 'rows.reason.']],
        ],
        'admin' => [
            'table'  => 'admin_login_attempts',
            'fields' => 'ip, username, success, details, created_at',
            'sorts'  => ['created' => 'created_at', 'ip' => 'ip', 'email' => 'username', 'status' => 'success'],
            'hay'    => 'INET6_NTOA(ip), username, details, created_at, IF(success = 1, ?, ?)',
            'words'  => ['rows.success', 'rows.error'],
            'named'  => ['details' => [self::DETAILS, 'rows.detail.']],
        ],
        'audit' => [
            'table'  => 'admin_audit_logs',
            'fields' => 'created_at, admin_email, ip, action_type, details',
            'sorts'  => ['created' => 'created_at', 'ip' => 'ip', 'admin' => 'admin_email', 'action' => 'action_type'],
            'hay'    => 'INET6_NTOA(ip), admin_email, action_type, details, created_at',
            'words'  => [],
            'named'  => ['action_type' => [self::ACTIONS, 'rows.action.']],
        ],
        'history' => [
            'table'  => 'ban_history',
            'fields' => 'ip, jail, reason, source, banned_at, until_ts, ended_at, ended_by',
            'sorts'  => ['created' => 'banned_at', 'ip' => 'ip', 'jail' => 'jail', 'ended' => 'ended_at'],
            'hay'    => 'INET6_NTOA(ip), jail, reason, source, banned_at, ended_at',
            'words'  => [],
            'named'  => ['source' => [self::SOURCES, 'rows.source.'], 'ended_by' => [self::ENDINGS, 'rows.ended_by.']],
        ],
    ];

    public function __construct(private PDO $pdo) {}

    public static function known(string $list): bool
    {
        return isset(self::LISTS[$list]);
    }

    /** @return array<string,string> */
    public static function sort(string $list, string $raw): array
    {
        return ListQuery::sort($raw, self::LISTS[$list]['sorts']);
    }

    // Phrases separated by ";" must all match; spaces belong to the phrase.
    /** @return array{0:string,1:array<int,string>} */
    private static function where(string $list, string $search): array
    {
        $def    = self::LISTS[$list];
        $conds  = [];
        $params = [];
        foreach (array_filter(array_map('trim', explode(';', $search)), static fn(string $p): bool => $p !== '') as $phrase) {
            $conds[] = 'CONCAT_WS(\' \', ' . $def['hay'] . ') LIKE ?';
            foreach ($def['words'] as $word) {
                $params[] = t($word);
            }
            $params[] = '%' . addcslashes($phrase, '\\%_') . '%';
            foreach ($def['named'] as $column => [$codes, $prefix]) {
                $named = array_values(array_filter($codes, static fn(string $code): bool => mb_stripos(t($prefix . strtolower($code)), $phrase) !== false));
                if ($named !== []) {
                    $conds[] = '(' . array_pop($conds) . " OR $column IN (" . implode(', ', array_fill(0, count($named), '?')) . '))';
                    array_push($params, ...$named);
                }
            }
        }
        return $conds === [] ? ['', []] : [' WHERE ' . implode(' AND ', $conds), $params];
    }

    public static function actionName(string $code): string
    {
        return in_array($code, self::ACTIONS, true) ? t('rows.action.' . strtolower($code)) : $code;
    }

    public function count(string $list, string $search = ''): int
    {
        [$where, $params] = self::where($list, $search);
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM ' . self::LISTS[$list]['table'] . $where);
        $s->execute($params);
        return (int) $s->fetchColumn();
    }

    /**
     * @param array<string,string> $sort
     * @return iterable<array<string,mixed>>
     */
    public function rows(string $list, string $search = '', array $sort = [], ?int $per = null, int $off = 0): iterable
    {
        [$where, $params] = self::where($list, $search);
        $def   = self::LISTS[$list];
        $order = [];
        foreach ($sort as $field => $dir) {
            $order[] = $def['sorts'][$field] . ' ' . $dir;
        }
        $order[] = 'id DESC';
        $s = $this->pdo->prepare("SELECT {$def['fields']} FROM {$def['table']}$where ORDER BY " . implode(', ', $order) . ($per === null ? '' : " LIMIT $per OFFSET $off"));
        $s->execute($params);
        return $per === null ? $s : $s->fetchAll();
    }
}
