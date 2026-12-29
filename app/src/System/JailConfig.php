<?php
declare(strict_types=1);

namespace App\System;

use App\Support\Env;

use function App\I18n\t;

final class JailConfig
{
    public const JAILS = [
        'portal'   => 'mailpanel-portal',
        'dovecot'  => 'dovecot',
        'postfix'  => 'postfix-sasl',
        'recidive' => 'recidive',
    ];
    public const UNITS = ['m' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800];

    private const HELPER   = '/usr/local/sbin/mailpanel-f2b-apply';
    private const MIN_TIME = 60;
    private const MAX_TIME = 31536000;
    private const RETRIES  = [1, 100];

    private static function file(): string
    {
        $override = PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server' ? Env::get('F2B_JAIL_LOCAL') : null;
        return $override ?? '/etc/fail2ban/jail.local';
    }

    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function fields(): array
    {
        $f = [
            'f2b_default_findtime'          => ['DEFAULT', 'findtime', 'time'],
            'f2b_default_bantime'           => ['DEFAULT', 'bantime', 'bantime'],
            'f2b_default_maxretry'          => ['DEFAULT', 'maxretry', 'retry'],
            'f2b_default_bantime_increment' => ['DEFAULT', 'bantime.increment', 'check'],
            'f2b_default_bantime_factor'    => ['DEFAULT', 'bantime.factor', 'float'],
            'f2b_default_bantime_maxtime'   => ['DEFAULT', 'bantime.maxtime', 'time'],
            'f2b_default_ignoreip'          => ['DEFAULT', 'ignoreip', 'ips'],
        ];
        foreach (self::JAILS as $p => $jail) {
            $f["f2b_{$p}_enabled"]  = [$jail, 'enabled', 'check'];
            $f["f2b_{$p}_findtime"] = [$jail, 'findtime', 'time'];
            $f["f2b_{$p}_maxretry"] = [$jail, 'maxretry', 'retry'];
            $f["f2b_{$p}_bantime"]  = [$jail, 'bantime', 'bantime'];
        }
        return $f;
    }

    /** @return array<string,array<string,string>>|null */
    public static function load(): ?array
    {
        $text = @file_get_contents(self::file());
        return $text === false ? null : self::parse($text);
    }

    /** @return array<string,array<string,string>> */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (self::walk(explode("\n", $text)) as [$section, $key, $value]) {
            $out[$section] ??= [];
            if ($key !== '') {
                $out[$section][$key] = $value;
            }
        }
        return $out;
    }

    /**
     * @param string[] $lines
     * @return array<int,array{0:string,1:string,2:string}>
     */
    private static function walk(array $lines): array
    {
        $out     = [];
        $section = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*\[([^\]]+)\]/', $line, $m) === 1) {
                $section = trim($m[1]);
                $out[$i] = [$section, '', ''];
            } elseif ($section !== null && preg_match('/^\s*([A-Za-z0-9_.]+)\s*=\s*(.*?)\s*$/', $line, $m) === 1) {
                $out[$i] = [$section, $m[1], $m[2]];
            }
        }
        return $out;
    }

    /**
     * @param ?array<string,array<string,string>> $config
     * @return array<string,array{value:string,source:string}>
     */
    public static function state(?array $config): array
    {
        $out = [];
        foreach (self::fields() as $name => [$section, $key, $kind]) {
            $own  = $config[$section][$key] ?? null;
            $base = $section === 'DEFAULT' || !isset($config[$section]) ? null : ($config['DEFAULT'][$key] ?? null);
            $raw  = $own ?? $base ?? '';
            $out[$name] = [
                'value'  => $kind === 'check' ? (self::isTrue($raw) ? '1' : '') : $raw,
                'source' => $own !== null ? 'file' : ($base !== null ? 'default' : 'none'),
            ];
        }
        return $out;
    }

    public static function isTrue(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'yes', 'true', 'on'], true);
    }

    public static function seconds(string $value): ?int
    {
        $value = trim($value);
        if ($value === '-1') {
            return -1;
        }
        if (preg_match('/^\d{1,9}$/D', $value) === 1) {
            return (int) $value;
        }
        if (preg_match('/^(\d{1,6}(s|m|h|d|w)\s*)+$/D', $value) !== 1) {
            return null;
        }
        preg_match_all('/(\d{1,6})(s|m|h|d|w)/', $value, $m, PREG_SET_ORDER);
        $sum = 0;
        foreach ($m as [, $n, $unit]) {
            $sum += (int) $n * (self::UNITS[$unit] ?? 1);
        }
        return $sum;
    }

    /** @return array{0:int,1:string} */
    public static function split(int $seconds): array
    {
        foreach (array_reverse(self::UNITS) as $unit => $size) {
            if ($seconds >= $size && $seconds % $size === 0) {
                return [intdiv($seconds, $size), $unit];
            }
        }
        return [max(1, (int) round($seconds / 60)), 'm'];
    }

    public static function banSeconds(string $jail): ?int
    {
        $config = self::load();
        $raw    = $config[$jail]['bantime'] ?? $config['DEFAULT']['bantime'] ?? null;
        return $raw === null ? null : self::seconds($raw);
    }

    /**
     * @param array<string,mixed> $post
     * @return array{text:string,errors:string[],notes:string[],changes:string[]}
     */
    public static function propose(string $text, array $post): array
    {
        $lines   = explode("\n", rtrim($text, "\n"));
        $places  = self::walk($lines);
        $current = self::parse($text);
        $errors  = $notes = $changes = [];

        foreach (self::fields() as $name => [$section, $key, $kind]) {
            if (!isset($current[$section][$key])) {
                continue;
            }
            if ($kind !== 'check' && !isset($post[$name])) {
                continue;
            }
            $old = $current[$section][$key];
            $new = self::value($kind, $post, $name, $old, $section . ': ' . $key, $errors, $notes);
            if ($new === null || $new === $old) {
                continue;
            }
            foreach ($places as $i => [$s, $k]) {
                if ($s === $section && $k === $key) {
                    $lines[$i] = $key . ' = ' . $new;
                }
            }
            $changes[] = '[' . $section . '] ' . $key . ': ' . $old . ' → ' . $new;
        }
        return ['text' => implode("\n", $lines) . "\n", 'errors' => $errors, 'notes' => $notes, 'changes' => $changes];
    }

    /**
     * @param array<string,mixed> $post
     * @param string[] $errors
     * @param string[] $notes
     */
    private static function value(string $kind, array $post, string $name, string $old, string $label, array &$errors, array &$notes): ?string
    {
        if ($kind === 'check') {
            $on = !empty($post[$name]);
            return $on === self::isTrue($old) ? $old : ($on ? 'true' : 'false');
        }
        $raw  = trim(str_replace(["\r", "\n"], ' ', (string) $post[$name]));
        $unit = (string) ($post[$name . '_unit'] ?? '');
        if ($kind === 'bantime' && ($unit === 'forever' || $raw === '-1')) {
            return self::seconds($old) === -1 ? $old : '-1';
        }
        if ($raw === '') {
            return $kind === 'ips' && $old !== '' ? '' : null;
        }
        $bad = static function () use (&$errors, $label, $raw): void {
            $errors[] = t('msg.f2b.bad_value', ['field' => $label, 'value' => mb_substr($raw, 0, 60)]);
        };
        if ($kind === 'time' || $kind === 'bantime') {
            $sec = isset(self::UNITS[$unit]) && ctype_digit($raw) && strlen($raw) <= 8 ? (int) $raw * self::UNITS[$unit] : self::seconds($raw);
            if ($sec === null || $sec < 1) {
                $bad();
                return null;
            }
            $fit = max(self::MIN_TIME, min(self::MAX_TIME, $sec));
            if ($fit !== $sec) {
                $notes[] = t('msg.f2b.clamped', ['field' => $label, 'value' => $raw . (isset(self::UNITS[$unit]) ? $unit : ''), 'now' => implode('', self::split($fit))]);
            }
            return self::seconds($old) === $fit ? $old : implode('', self::split($fit));
        }
        if ($kind === 'retry') {
            if (!ctype_digit($raw)) {
                $bad();
                return null;
            }
            $fit = max(self::RETRIES[0], min(self::RETRIES[1], (int) $raw));
            if ($fit !== (int) $raw) {
                $notes[] = t('msg.f2b.clamped', ['field' => $label, 'value' => $raw, 'now' => $fit]);
            }
            return (string) $fit === $old ? $old : (string) $fit;
        }
        if ($kind === 'float') {
            $raw = str_replace(',', '.', $raw);
            if (!is_numeric($raw)) {
                $bad();
                return null;
            }
            $fit = max(1.0, min(10.0, (float) $raw));
            if ($fit !== (float) $raw) {
                $notes[] = t('msg.f2b.clamped', ['field' => $label, 'value' => $raw, 'now' => $fit]);
            }
            return is_numeric($old) && (float) $old === $fit ? $old : (string) $fit;
        }
        $known = preg_split('/[\s,]+/', $old, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $list  = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($list as $entry) {
            if (!in_array($entry, $known, true) && !self::ignoreEntryOk($entry)) {
                $raw = $entry;
                $bad();
                return null;
            }
        }
        return $list === $known ? $old : implode(' ', array_values(array_unique($list)));
    }

    public static function ignoreEntryOk(string $entry): bool
    {
        if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        if (str_contains($entry, '/')) {
            [$addr, $mask] = explode('/', $entry, 2);
            return ctype_digit($mask)
                && ((filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && (int) $mask >= 8 && (int) $mask <= 32)
                    || (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && (int) $mask >= 32 && (int) $mask <= 128));
        }
        return preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD', $entry) === 1;
    }

    /**
     * @param array<string,mixed> $post
     * @return array{text:string,errors:string[],notes:string[],changes:string[]}|null
     */
    public static function plan(array $post): ?array
    {
        $text = @file_get_contents(self::file());
        return $text === false ? null : self::propose($text, $post);
    }

    public static function install(string $text): ?string
    {
        $r = Shell::sudoPipe([self::HELPER], $text);
        if ($r['code'] === 0) {
            return null;
        }
        $key = [1 => 'cmd.f2b_refused', 2 => 'cmd.f2b_reload_failed', 3 => 'cmd.f2b_write_failed', 4 => 'cmd.f2b_read_only', 5 => 'cmd.f2b_replaced'][$r['code']] ?? 'cmd.f2b_failed';
        return t($key, ['out' => trim($r['out']), 'code' => $r['code']]);
    }
}
