<?php

namespace App\Services\Data;

class Stats
{
    // Median dari daftar angka. null bila daftar kosong. Jumlah genap dirata-ratakan dari dua nilai tengah.
    public static function median(array $numbers): ?float
    {
        $numbers = array_values(array_map('floatval', $numbers));
        $count   = count($numbers);

        if ($count === 0) {
            return null;
        }

        sort($numbers);
        $mid = intdiv($count, 2);

        return $count % 2 === 1 ? $numbers[$mid] : ($numbers[$mid - 1] + $numbers[$mid]) / 2;
    }
}
