<?php
declare(strict_types=1);

namespace App\System;

use App\I18n\Lang;

final class Health
{
    private const CHECK = '/usr/local/sbin/mailpanel-check';
    private const FILE  = '/var/lib/roundcontrol/check.json';
    private const STALE = 129600;

    public static ?string $file = null;

    public static function run(): bool
    {
        return in_array(Shell::sudo([self::CHECK, 'run'], Shell::SLOW)['code'], [0, 1], true);
    }

    /** @return array{state:string,at:?int,items:array<int,array{id:string,state:string,text:string,fix:string}>} */
    public static function report(?int $now = null): array
    {
        $file = self::$file ?? self::FILE;
        $raw  = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($raw) || !isset($raw['at'], $raw['items']) || !is_array($raw['items'])) {
            return ['state' => 'none', 'at' => null, 'items' => []];
        }
        $items = [];
        foreach ($raw['items'] as $item) {
            $state = (string) ($item['state'] ?? 'skip');
            if (!in_array($state, ['ok', 'warn', 'fail'], true)) {
                continue;
            }
            $text = (array) ($item['text'] ?? []);
            $items[] = [
                'id'    => (string) ($item['id'] ?? ''),
                'state' => $state,
                'text'  => (string) ($text[Lang::current()] ?? $text['en'] ?? $text['pl'] ?? ''),
                'fix'   => $state === 'ok' ? '' : (string) ($item['fix'] ?? ''),
            ];
        }
        $rank = ['fail' => 0, 'warn' => 1, 'ok' => 2];
        usort($items, static fn(array $a, array $b): int => $rank[$a['state']] <=> $rank[$b['state']]);
        $state = $items === [] ? 'none' : $items[0]['state'];
        if (($now ?? time()) - (int) $raw['at'] > self::STALE && $state !== 'fail') {
            $state = 'stale';
        }
        return ['state' => $state, 'at' => (int) $raw['at'], 'items' => $items];
    }
}
