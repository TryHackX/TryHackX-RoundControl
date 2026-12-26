<?php
declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class Qr
{
    private const VERSIONS = [
        1 => [16, 10, [[1, 16]]],
        2 => [28, 16, [[1, 28]]],
        3 => [44, 26, [[1, 44]]],
        4 => [64, 18, [[2, 32]]],
        5 => [86, 24, [[2, 43]]],
        6 => [108, 16, [[4, 27]]],
        7 => [124, 18, [[4, 31]]],
        8 => [154, 22, [[2, 38], [2, 39]]],
        9 => [182, 22, [[3, 36], [2, 37]]],
        10 => [216, 26, [[4, 43], [1, 44]]],
    ];
    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    /** @var int[] */
    private static array $exp = [];
    /** @var int[] */
    private static array $log = [];

    /** @return array<int,array<int,int>> */
    public static function matrix(string $text): array
    {
        $version = null;
        foreach (self::VERSIONS as $v => [$capacity]) {
            if (strlen($text) + ($v < 10 ? 2 : 3) <= $capacity) {
                $version = $v;
                break;
            }
        }
        if ($version === null) {
            throw new InvalidArgumentException('The text is too long for a QR code');
        }
        $bits = self::codewords($text, $version);
        $best = null;
        $low  = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $m = self::draw($bits, $version, $mask);
            $p = self::penalty($m);
            if ($p < $low) {
                $low  = $p;
                $best = $m;
            }
        }
        return $best;
    }

    public static function svg(string $text, int $border = 4): string
    {
        $m    = self::matrix($text);
        $size = count($m) + 2 * $border;
        $path = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $on) {
                if ($on) {
                    $path .= 'M' . ($x + $border) . ' ' . ($y + $border) . 'h1v1h-1z';
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" shape-rendering="crispEdges" role="img">'
            . '<path fill="#fff" d="M0 0h' . $size . 'v' . $size . 'H0z"/><path fill="#000" d="' . $path . '"/></svg>';
    }

    private static function codewords(string $text, int $version): string
    {
        [$capacity, $ecLen, $groups] = self::VERSIONS[$version];
        $bits = '0100' . str_pad(decbin(strlen($text)), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach (str_split($text) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $data = array_map('bindec', str_split($bits, 8));
        for ($i = 0; count($data) < $capacity; $i++) {
            $data[] = $i % 2 === 0 ? 0xEC : 0x11;
        }

        $blocks = [];
        $pos    = 0;
        foreach ($groups as [$n, $len]) {
            for ($i = 0; $i < $n; $i++) {
                $block    = array_slice($data, $pos, $len);
                $blocks[] = [$block, self::errorCorrection($block, $ecLen)];
                $pos += $len;
            }
        }
        $out = '';
        foreach ([0, 1] as $part) {
            $longest = max(array_map(static fn(array $b): int => count($b[$part]), $blocks));
            for ($i = 0; $i < $longest; $i++) {
                foreach ($blocks as $b) {
                    if (isset($b[$part][$i])) {
                        $out .= str_pad(decbin($b[$part][$i]), 8, '0', STR_PAD_LEFT);
                    }
                }
            }
        }
        return $out;
    }

    /**
     * @param int[] $data
     * @return int[]
     */
    private static function errorCorrection(array $data, int $len): array
    {
        if (self::$exp === []) {
            $x = 1;
            for ($i = 0; $i < 255; $i++) {
                self::$exp[$i] = $x;
                self::$log[$x] = $i;
                $x <<= 1;
                if ($x > 255) {
                    $x ^= 0x11D;
                }
            }
        }
        $mul = static fn(int $a, int $b): int => $a === 0 || $b === 0 ? 0 : self::$exp[(self::$log[$a] + self::$log[$b]) % 255];
        $gen = [1];
        for ($i = 0; $i < $len; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $c) {
                $next[$j]     ^= $c;
                $next[$j + 1] ^= $mul($c, self::$exp[$i]);
            }
            $gen = $next;
        }
        $rem = array_merge($data, array_fill(0, $len, 0));
        for ($i = 0; $i < count($data); $i++) {
            $lead = $rem[$i];
            if ($lead !== 0) {
                foreach ($gen as $j => $c) {
                    $rem[$i + $j] ^= $mul($c, $lead);
                }
            }
        }
        return array_slice($rem, count($data));
    }

    /** @return array<int,array<int,int>> */
    private static function draw(string $bits, int $version, int $mask): array
    {
        $size = 17 + 4 * $version;
        $m    = array_fill(0, $size, array_fill(0, $size, -1));
        foreach ([[0, 0], [$size - 7, 0], [0, $size - 7]] as [$cx, $cy]) {
            for ($y = -1; $y <= 7; $y++) {
                for ($x = -1; $x <= 7; $x++) {
                    if (isset($m[$cy + $y][$cx + $x])) {
                        $ring = max(abs($x - 3), abs($y - 3));
                        $m[$cy + $y][$cx + $x] = $ring === 2 || $ring > 3 ? 0 : 1;
                    }
                }
            }
        }
        $align = self::ALIGN[$version];
        $last  = $align === [] ? 0 : $align[count($align) - 1];
        foreach ($align as $cy) {
            foreach ($align as $cx) {
                if (($cx === 6 && $cy === 6) || ($cx === 6 && $cy === $last) || ($cx === $last && $cy === 6)) {
                    continue;
                }
                for ($y = -2; $y <= 2; $y++) {
                    for ($x = -2; $x <= 2; $x++) {
                        $m[$cy + $y][$cx + $x] = max(abs($x), abs($y)) === 1 ? 0 : 1;
                    }
                }
            }
        }
        for ($i = 8; $i < $size - 8; $i++) {
            $m[6][$i] = $m[$i][6] = ($i + 1) % 2;
        }

        $format = $mask;
        for ($i = 0; $i < 10; $i++) {
            $format = ($format << 1) ^ (($format >> 9) * 0x537);
        }
        $format = (($mask << 10) | $format) ^ 0x5412;
        $bit    = static fn(int $value, int $i): int => ($value >> $i) & 1;
        for ($i = 0; $i < 15; $i++) {
            $b = $bit($format, $i);
            if ($i < 6) {
                $m[$i][8] = $b;
            } elseif ($i < 8) {
                $m[$i + 1][8] = $b;
            } elseif ($i === 8) {
                $m[8][7] = $b;
            } else {
                $m[8][14 - $i] = $b;
            }
            if ($i < 8) {
                $m[8][$size - 1 - $i] = $b;
            } else {
                $m[$size - 15 + $i][8] = $b;
            }
        }
        $m[$size - 8][8] = 1;
        if ($version >= 7) {
            $rem = $version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $info = ($version << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $a = $size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $m[$b][$a] = $m[$a][$b] = $bit($info, $i);
            }
        }

        $i = 0;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($v = 0; $v < $size; $v++) {
                foreach ([$right, $right - 1] as $x) {
                    $y = (($right + 1) & 2) === 0 ? $size - 1 - $v : $v;
                    if ($m[$y][$x] !== -1) {
                        continue;
                    }
                    $on = $i < strlen($bits) ? (int) $bits[$i] : 0;
                    $i++;
                    $m[$y][$x] = $on ^ (self::masked($mask, $x, $y) ? 1 : 0);
                }
            }
        }
        return $m;
    }

    private static function masked(int $mask, int $x, int $y): bool
    {
        return match ($mask) {
            0 => ($x + $y) % 2 === 0,
            1 => $y % 2 === 0,
            2 => $x % 3 === 0,
            3 => ($x + $y) % 3 === 0,
            4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
            5 => $x * $y % 2 + $x * $y % 3 === 0,
            6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
            default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
        };
    }

    /** @param array<int,array<int,int>> $m */
    private static function penalty(array $m): int
    {
        $size = count($m);
        $sum  = 0;
        $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            $row = implode('', $m[$y]);
            $col = implode('', array_column($m, $y));
            $dark += substr_count($row, '1');
            foreach ([$row, $col] as $line) {
                preg_match_all('/0{5,}|1{5,}/', $line, $runs);
                foreach ($runs[0] as $run) {
                    $sum += strlen($run) - 2;
                }
                $sum += 40 * (preg_match_all('/(?=10111010000)/', $line) + preg_match_all('/(?=00001011101)/', $line));
            }
            for ($x = 0; $y < $size - 1 && $x < $size - 1; $x++) {
                if ($m[$y][$x] === $m[$y][$x + 1] && $m[$y][$x] === $m[$y + 1][$x] && $m[$y][$x] === $m[$y + 1][$x + 1]) {
                    $sum += 3;
                }
            }
        }
        return $sum + 10 * intdiv((int) abs($dark * 20 - $size * $size * 10), $size * $size);
    }
}
