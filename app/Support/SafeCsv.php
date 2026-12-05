<?php

namespace App\Support;

final class SafeCsv
{
    public static function write($handle, array $cells): void
    {
        $cells = array_map(static function ($value) {
            if (is_string($value) && preg_match('/^[\s\x00-\x1f]*[=+@-]/u', $value)) {
                return "'".$value;
            }
            return $value;
        }, $cells);
        if (fputcsv($handle, $cells, ',', '"', '') === false) {
            throw new \RuntimeException('CSV output failed.');
        }
    }
}
