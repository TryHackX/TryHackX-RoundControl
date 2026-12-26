<?php
declare(strict_types=1);

namespace App\System;

use App\Users\Accounts;

use function App\I18n\t;

final class Mailboxes
{
    public const NO_FILES = 4;

    private const DELETE  = '/usr/local/bin/mailpanel-delete-user.sh';
    private const RESTORE = '/usr/local/bin/mailpanel-restore-user.sh';
    private const DOVEADM = '/usr/bin/doveadm';

    public static function canDelete(): bool
    {
        return Shell::answers('delete', [self::DELETE], 'Invalid email format');
    }

    public static function canRestore(): bool
    {
        return Shell::answers('restore', [self::RESTORE], 'Invalid arguments');
    }

    /** @return array{ok:bool,code:int} */
    public static function delete(string $email): array
    {
        $code = self::canDelete() ? Shell::sudo([self::DELETE, Accounts::normalize($email)], 0, true)['code'] : -1;
        return ['ok' => $code === 0 || $code === self::NO_FILES, 'code' => $code];
    }

    public static function deleteText(int $code): string
    {
        return match ($code) {
            0       => t('cmd.mailbox_moved'),
            4       => t('cmd.mailbox_no_dir'),
            6       => t('cmd.mailbox_still_in_dovecot'),
            7       => t('cmd.mailbox_dovecot_unchecked'),
            -1      => t('cmd.mailbox_not_moved_no_sudo'),
            default => t('cmd.mailbox_not_moved', ['code' => $code]),
        };
    }

    /** @return array<int,array{email:string,stamp:string,kb:int,purge:int}>|null */
    public static function quarantine(): ?array
    {
        if (!self::canRestore()) {
            return null;
        }
        $r = Shell::sudo([self::RESTORE, 'list'], Shell::QUICK);
        return $r['code'] === 0 ? self::parseQuarantine($r['out']) : null;
    }

    /**
     * @param string[] $lines
     * @return array<int,array{email:string,stamp:string,kb:int,purge:int}>
     */
    public static function parseQuarantine(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $f = explode("\t", trim($line, "\r\n"));
            if (count($f) === 4 && preg_match('/^\d{14}$/D', $f[1]) === 1) {
                $out[] = ['email' => $f[0], 'stamp' => $f[1], 'kb' => (int) $f[2], 'purge' => (int) $f[3]];
            }
        }
        return $out;
    }

    public static function restore(string $email, string $stamp): int
    {
        return Shell::sudo([self::RESTORE, Accounts::normalize($email), $stamp], 0, true)['code'];
    }

    public static function restoreText(int $code): string
    {
        return in_array($code, [2, 4, 6, 7], true) ? t('cmd.restore_' . $code) : t('cmd.restore_failed', ['code' => $code]);
    }

    public static function disconnect(string $email): bool
    {
        if (!Shell::enabled()) {
            return false;
        }
        $email = Accounts::normalize($email);
        $flush = Shell::sudo([self::DOVEADM, 'auth', 'cache', 'flush', $email], Shell::QUICK, true);
        $kick  = Shell::sudo([self::DOVEADM, 'kick', $email], Shell::QUICK, true);
        $text  = strtolower(implode(' ', array_merge($flush['out'], $kick['out'])));
        return $flush['code'] === 0 && !str_contains($text, 'a password is required') && !str_contains($text, 'not allowed')
            && !str_contains($text, 'fatal') && $kick['code'] !== 124;
    }

    /** @return array<int,array{service:string,ip:string,count:int}>|null */
    public static function connections(string $email): ?array
    {
        $r = Shell::sudo([self::DOVEADM, '-f', 'tab', 'who', Accounts::normalize($email)], Shell::QUICK);
        return $r['code'] === 0 ? self::parseConnections($r['out'], Accounts::normalize($email)) : null;
    }

    /**
     * @param string[] $lines
     * @return array<int,array{service:string,ip:string,count:int}>
     */
    public static function parseConnections(array $lines, string $email): array
    {
        $head = array_map('trim', explode("\t", (string) array_shift($lines)));
        $col  = array_flip($head);
        $out  = [];
        foreach ($lines as $line) {
            $f = array_map('trim', explode("\t", $line));
            if (($f[$col['username'] ?? 0] ?? '') !== $email) {
                continue;
            }
            preg_match_all('/[0-9a-fA-F:.]{2,}/', $f[$col['(ips)'] ?? $col['ips'] ?? 4] ?? '', $ips);
            $service = $f[$col['service'] ?? $col['proto'] ?? 2] ?? '';
            foreach ($ips[0] !== [] ? $ips[0] : [''] as $ip) {
                $key = $service . '|' . $ip;
                $out[$key] = ['service' => $service, 'ip' => $ip, 'count' => ($out[$key]['count'] ?? 0) + (count($ips[0]) > 1 ? 1 : max(1, (int) ($f[$col['#'] ?? 1] ?? 1)))];
            }
        }
        return array_values($out);
    }

    /** @return array{used_kb:int,limit_kb:int,pct:int,msgs:int}|null */
    public static function quota(string $email): ?array
    {
        $r = Shell::sudo([self::DOVEADM, '-f', 'flow', 'quota', 'get', '-u', $email], Shell::QUICK);
        return $r['code'] === 0 ? self::parseQuota($r['out']) : null;
    }

    /**
     * @param string[] $lines
     * @return array{used_kb:int,limit_kb:int,pct:int,msgs:int}|null
     */
    public static function parseQuota(array $lines): ?array
    {
        $num = static fn(string $name, string $line): int => preg_match('/' . $name . '=(\d+)/', $line, $m) === 1 ? (int) $m[1] : 0;
        $out = null;
        $msgs = 0;
        foreach ($lines as $line) {
            if (str_contains($line, 'Type=STORAGE')) {
                $used  = $num('Value', $line);
                $limit = $num('Limit', $line);
                $out   = ['used_kb' => $used, 'limit_kb' => $limit, 'pct' => $limit > 0 ? min(100, (int) round($used * 100 / $limit)) : 0];
            } elseif (str_contains($line, 'Type=MESSAGE')) {
                $msgs = $num('Value', $line);
            }
        }
        return $out === null ? null : $out + ['msgs' => $msgs];
    }

    public static function forgetWebmail(string $email): bool
    {
        if (!Shell::enabled()) {
            return false;
        }
        $php = is_executable('/usr/bin/php') ? '/usr/bin/php' : 'php';
        $r   = Shell::run([$php, PROJECT_ROOT . '/bin/deluser.sh', Accounts::normalize($email)], Shell::SLOW, true);
        $out = implode(' ', $r['out']);
        if (str_contains($out, 'Successfully deleted') || str_contains($out, 'User not found')) {
            return true;
        }
        error_log('mailpanel: the webmail data of a deleted account could not be removed: ' . mb_substr($out, 0, 200));
        return false;
    }
}
