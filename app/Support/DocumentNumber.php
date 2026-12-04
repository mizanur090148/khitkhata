<?php

namespace App\Support;

/**
 * Document numbers are unique across all factories, so the next one must be
 * computed without tenant scopes.
 */
class DocumentNumber
{
    public static function next(string $model, string $column, string $prefix, int $pad = 4, int $floor = 0): string
    {
        $max = $model::withoutGlobalScopes()
            ->where($column, 'like', $prefix . '%')
            ->pluck($column)
            ->map(fn ($v) => (int) preg_replace('/\D/', '', substr((string) $v, strlen($prefix))))
            ->max() ?? 0;

        return $prefix . str_pad((string) (max($max, $floor) + 1), $pad, '0', STR_PAD_LEFT);
    }
}
