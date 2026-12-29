<?php
declare(strict_types=1);

namespace App\System;

final class Fail2ban
{
    private const CLIENT = 'fail2ban-client';

    /** @return array<string,string[]>|null */
    public static function banned(): ?array
    {
        if (!Shell::enabled()) {
            return null;
        }
        $r = Shell::sudo([self::CLIENT, 'banned'], Shell::QUICK);
        if ($r['code'] === 0 && ($all = self::parseBanned(implode('', $r['out']))) !== null) {
            return $all;
        }
        $jails = self::jails();
        if ($jails === null) {
            return null;
        }
        $all = [];
        foreach ($jails as $jail) {
            $all[$jail] = self::banList($jail) ?? [];
        }
        return $all;
    }

    /** @return array<string,string[]>|null */
    public static function parseBanned(string $text): ?array
    {
        $list = self::python($text);
        if ($list === null) {
            return null;
        }
        $all = [];
        foreach ($list as $entry) {
            foreach (is_array($entry) ? $entry : [] as $jail => $ips) {
                $all[(string) $jail] = array_map('strval', array_values((array) $ips));
            }
        }
        return $all;
    }

    /** @return array<mixed>|null */
    private static function python(string $text): ?array
    {
        $list = json_decode(str_replace("'", '"', trim($text)), true);
        return is_array($list) ? $list : null;
    }

    /** @return string[]|null */
    public static function jails(): ?array
    {
        $r = Shell::sudo([self::CLIENT, 'status'], Shell::QUICK);
        if ($r['code'] !== 0) {
            return null;
        }
        return preg_match('/Jail list:\s*(.*)/', implode("\n", $r['out']), $m) === 1
            ? (preg_split('/[\s,]+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [])
            : [];
    }

    /** @return string[]|null */
    public static function banList(string $jail): ?array
    {
        if (!self::jailOk($jail)) {
            return null;
        }
        $r = Shell::sudo([self::CLIENT, 'status', $jail], Shell::QUICK);
        if ($r['code'] !== 0 || preg_match('/Banned IP list:\s*(.*)/', implode("\n", $r['out']), $m) !== 1) {
            return null;
        }
        return preg_split('/[\s,]+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return array<string,array{end:?int,perm:bool}>|null */
    public static function endTimes(string $jail): ?array
    {
        if (!self::jailOk($jail)) {
            return null;
        }
        $r = Shell::sudo([self::CLIENT, 'get', $jail, 'banip', '--with-time'], Shell::QUICK);
        return $r['code'] === 0 ? self::parseEndTimes($r['out']) : null;
    }

    /**
     * @param string[] $lines
     * @return array<string,array{end:?int,perm:bool}>
     */
    public static function parseEndTimes(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (preg_match('/^(\S+)\s+\S+ \S+ \+ (-?\d+) = ((\d{4})-\d{2}-\d{2} \d{2}:\d{2}:\d{2})$/', trim($line), $m) !== 1) {
                continue;
            }
            $perm = (int) $m[2] < 0 || $m[4] === '9999';
            $end  = $perm ? false : strtotime($m[3]);
            $out[$m[1]] = ['end' => $end === false ? null : $end, 'perm' => $perm];
        }
        return $out;
    }

    /** @return string[]|null */
    public static function where(string $ip): ?array
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $r    = Shell::sudo([self::CLIENT, 'banned', $ip], Shell::QUICK);
        $list = $r['code'] === 0 ? self::python(implode('', $r['out'])) : null;
        if ($list !== null) {
            $first = $list[0] ?? [];
            return array_map('strval', is_array($first) ? array_values($first) : [$first]);
        }
        $all = self::banned();
        return $all === null ? null : array_keys(array_filter($all, static fn(array $ips): bool => in_array($ip, $ips, true)));
    }

    public static function unbanEverywhere(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (Shell::sudo([self::CLIENT, 'unban', $ip], Shell::QUICK)['code'] === 0) {
            return true;
        }
        $ok = true;
        foreach (self::where($ip) ?? [] as $jail) {
            $ok = self::unban($jail, $ip) && $ok;
        }
        return $ok;
    }

    public static function ban(string $jail, string $ip): bool
    {
        return self::set($jail, 'banip', $ip);
    }

    public static function unban(string $jail, string $ip): bool
    {
        return self::set($jail, 'unbanip', $ip);
    }

    private static function set(string $jail, string $what, string $ip): bool
    {
        return self::jailOk($jail) && filter_var($ip, FILTER_VALIDATE_IP) !== false
            && Shell::sudo([self::CLIENT, 'set', $jail, $what, $ip], Shell::QUICK)['code'] === 0;
    }

    private static function jailOk(string $jail): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+$/D', $jail) === 1;
    }
}
