<?php
declare(strict_types=1);

namespace App\System;

final class Postfix
{
    public const OPTIONS = [
        'message_rate_limit'     => 'smtpd_client_message_rate_limit',
        'connection_rate_limit'  => 'smtpd_client_connection_rate_limit',
        'connection_count_limit' => 'smtpd_client_connection_count_limit',
    ];
    public const SAVED_NOT_RELOADED = 5;

    private const HELPER   = '/usr/local/bin/update-postfix-limits.sh';
    private const POSTCONF = '/usr/sbin/postconf';

    public static function available(): bool
    {
        return Shell::answers('postfix', [self::HELPER], 'Inputs must be integers');
    }

    /** @return array<string,int>|null */
    public static function limits(): ?array
    {
        $r = Shell::run(array_merge([self::POSTCONF, '-h'], array_values(self::OPTIONS)), Shell::QUICK);
        $v = array_values(array_filter(array_map('trim', $r['out']), static fn(string $s): bool => ctype_digit($s)));
        return $r['code'] === 0 && count($v) === 3 ? array_combine(array_keys(self::OPTIONS), array_map('intval', $v)) : null;
    }

    /** @return array<string,int>|null */
    public static function submissionLimits(): ?array
    {
        $r = Shell::run([self::POSTCONF, '-P'], Shell::QUICK);
        if ($r['code'] !== 0) {
            return null;
        }
        $own = [];
        foreach ($r['out'] as $line) {
            foreach (self::OPTIONS as $key => $option) {
                if (preg_match('~^submission/inet/' . $option . '\s*=\s*(\d+)\s*$~', $line, $m) === 1) {
                    $own[$key] = (int) $m[1];
                }
            }
        }
        return $own;
    }

    /**
     * @param array<string,int> $limits
     * @return array{ok:bool,code:int,output:string}
     */
    public static function apply(array $limits, bool $submission = false): array
    {
        $args = array_merge([self::HELPER], $submission ? ['submission'] : [], array_map(static fn(string $k): string => (string) $limits[$k], array_keys(self::OPTIONS)));
        $r    = Shell::sudo($args, 0, true);
        return ['ok' => $r['code'] === 0, 'code' => $r['code'], 'output' => trim(implode(' ', $r['out']))];
    }
}
