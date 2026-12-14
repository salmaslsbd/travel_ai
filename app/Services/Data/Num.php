<?php

namespace App\Services\Data;

class Num
{
    /**
     * Angka dari teks CSV: pemisah ribuan titik (9.000), desimal koma (4,5), awalan Rp.
     * Kosong atau "Belum Terverifikasi..." berarti belum ada data (null).
     */
    public static function parse(mixed $value): ?float
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '' || stripos($text, 'belum terverifikasi') === 0) {
            return null;
        }

        $text = preg_replace('/^rp\.?\s*/i', '', $text);

        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $text)) {
            $text = str_replace('.', '', $text);
        } elseif (strpos($text, ',') !== false && strpos($text, '.') === false) {
            $text = str_replace(',', '.', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }
}
