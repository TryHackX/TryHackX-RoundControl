<?php
declare(strict_types=1);

namespace App\Panel;

final class ListQuery
{
    /** @return array{search:string,sort:string,per:int,page:int} */
    public static function read(): array
    {
        $in = static fn(string $k): string => is_string($_POST[$k] ?? $_GET[$k] ?? null) ? (string) ($_POST[$k] ?? $_GET[$k]) : '';
        return ['search' => $in('search'), 'sort' => $in('sort'), 'per' => Pagination::perOrDefault($in('per') !== '' ? $in('per') : 20), 'page' => (int) $in('page')];
    }

    /**
     * @param array<string,string> $allowed
     * @return array<string,string>
     */
    public static function sort(string $raw, array $allowed): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $raw))) as $part) {
            [$field, $dir] = array_pad(explode(':', $part, 2), 2, 'asc');
            if (isset($allowed[$field])) {
                $out[$field] = strtolower($dir) === 'desc' ? 'DESC' : 'ASC';
            }
        }
        return $out;
    }
}
