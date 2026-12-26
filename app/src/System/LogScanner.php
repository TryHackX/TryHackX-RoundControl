<?php
declare(strict_types=1);

namespace App\System;

final class LogScanner
{
    public const SOURCES = ['ssh', 'dovecot', 'postfix', 'portal'];

    /** @return array{code:int,rows:array<int,array{ip:string,svc:string,c:int}>} */
    public static function scan(string $from, string $to, string $source): array
    {
        if (!Shell::enabled() || !in_array($source, self::SOURCES, true)) {
            return ['code' => -1, 'rows' => []];
        }
        $r = Shell::sudo(['/usr/local/bin/mailpanel-scan.sh', $from, $to, $source], Shell::SLOW);
        return ['code' => $r['code'], 'rows' => self::parse($r['out'])];
    }

    /**
     * @param string[] $lines
     * @return array<int,array{ip:string,svc:string,c:int}>
     */
    public static function parse(array $lines): array
    {
        $rows = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*(\d+)\s+(\S+)\s+(\S+)\s*$/', $line, $m) === 1 && filter_var($m[3], FILTER_VALIDATE_IP) !== false) {
                $rows[] = ['ip' => $m[3], 'svc' => $m[2], 'c' => (int) $m[1]];
            }
        }
        return $rows;
    }
}
