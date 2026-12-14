<?php

namespace App\Services\Data;

use App\Services\Rag\Geo;

/**
 * Perencana titik pencarian. Nearby Search hanya mengembalikan maksimal 20 tempat per panggilan,
 * jadi area kota dibagi menjadi sel-sel kecil yang saling menutupi.
 */
class GridPlanner
{
    /**
     * Daftar titik pusat sel [lat, lng] di dalam lingkaran area.
     * Jarak antar titik = radius sel x akar 2, supaya seluruh area tertutup tanpa celah.
     */
    public static function cells(float $lat, float $lng, float $outerKm, float $cellKm): array
    {
        $step = $cellKm * M_SQRT2;
        $dLat = $step / 111.32;
        $dLng = $step / (111.32 * cos(deg2rad($lat)));
        $n    = (int) ceil($outerKm / $step);
        $out  = [];

        for ($i = -$n; $i <= $n; $i++) {
            for ($j = -$n; $j <= $n; $j++) {
                $cLat = $lat + $i * $dLat;
                $cLng = $lng + $j * $dLng;

                if (Geo::km($lat, $lng, $cLat, $cLng) <= $outerKm) {
                    $out[] = [round($cLat, 6), round($cLng, 6)];
                }
            }
        }

        return $out;
    }
}
