<?php
declare(strict_types=1);

namespace App\System;

use App\Support\Env;

final class Shell
{
    public const QUICK = 20;
    public const SLOW  = 120;

    /** @var ?\Closure(string[], ?string): array{code:int,out:string[]} */
    public static ?\Closure $fake = null;

    public static function enabled(): bool
    {
        return self::$fake !== null || (!Env::isDev() && PHP_OS_FAMILY !== 'Windows' && function_exists('exec'));
    }

    /**
     * @param string[] $args
     * @return array{code:int,out:string[]}
     */
    public static function run(array $args, int $timeout = 0, bool $stderr = false): array
    {
        if (self::$fake !== null) {
            return (self::$fake)($args, null);
        }
        if (!self::enabled()) {
            return ['code' => -1, 'out' => []];
        }
        if ($timeout > 0) {
            array_unshift($args, 'timeout', (string) $timeout);
        }
        $out = [];
        $ret = 0;
        exec(implode(' ', array_map('escapeshellarg', $args)) . ($stderr ? ' 2>&1' : ' 2>/dev/null'), $out, $ret);
        return ['code' => $ret, 'out' => $out];
    }

    /**
     * @param string[] $args
     * @return array{code:int,out:string[]}
     */
    public static function sudo(array $args, int $timeout = 0, bool $stderr = false): array
    {
        return self::run(array_merge(['sudo', '-n'], $args), $timeout, $stderr);
    }

    /**
     * @param string[] $args
     * @return array{code:int,out:string}
     */
    public static function sudoPipe(array $args, string $stdin): array
    {
        if (self::$fake !== null) {
            $r = (self::$fake)(array_merge(['sudo', '-n'], $args), $stdin);
            return ['code' => $r['code'], 'out' => implode("\n", $r['out'])];
        }
        return self::enabled()
            ? self::pipe(implode(' ', array_map('escapeshellarg', array_merge(['sudo', '-n'], $args))) . ' 2>&1', $stdin)
            : ['code' => -1, 'out' => ''];
    }

    /** @return array{code:int,out:string} */
    public static function pipe(string $cmd, string $stdin): array
    {
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return ['code' => -1, 'out' => ''];
        }
        $written = @fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($proc);
        $all  = $written !== false && $written >= strlen($stdin);
        return ['code' => $all || $code !== 0 ? $code : -1, 'out' => $out];
    }

    /** @param string[] $args */
    public static function answers(string $key, array $args, string $expected): bool
    {
        if (!self::enabled()) {
            return false;
        }
        $saved = $_SESSION['_probe'][$key] ?? null;
        if (is_array($saved) && time() - $saved[1] < 300) {
            return (bool) $saved[0];
        }
        $ok = str_contains(implode(' ', self::sudo($args, self::QUICK, true)['out']), $expected);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['_probe'][$key] = [$ok, time()];
        }
        return $ok;
    }
}
