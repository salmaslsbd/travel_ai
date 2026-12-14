<?php

namespace App\Services\Rag;

/**
 * Pembaca jam operasional.
 * Format JSON di kolom places.opening_hours:
 *   {"default":[{"open":"16:00","close":"01:00"}]}
 * dengan kunci opsional per hari (sun, mon, tue, wed, thu, fri, sat) yang menimpa "default".
 * close yang lebih kecil dari open berarti lewat tengah malam. Daftar kosong berarti tutup.
 * Nilai null berarti jam buka tidak diketahui.
 */
class Hours
{
    private const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    // Jendela buka pada hari tertentu (0 = Minggu). null = tidak diketahui, [] = tutup.
    public static function windows(?array $hours, int $weekday): ?array
    {
        if (! $hours) {
            return null;
        }

        $key = self::DAYS[$weekday % 7];

        if (array_key_exists($key, $hours)) {
            $list = $hours[$key];
        } elseif (array_key_exists('default', $hours)) {
            $list = $hours['default'];
        } else {
            return null;
        }

        if (! is_array($list)) {
            return null;
        }

        $windows = [];
        foreach ($list as $window) {
            $open  = self::toMinutes($window['open'] ?? null);
            $close = self::toMinutes($window['close'] ?? null);
            if ($open === null || $close === null) {
                continue;
            }
            if ($close <= $open) {
                $close += 1440; // lewat tengah malam
            }
            $windows[] = [$open, $close];
        }

        // Daftar berisi data tapi semuanya tidak valid dianggap tidak diketahui
        if ($list !== [] && $windows === []) {
            return null;
        }

        return $windows;
    }

    // Apakah rentang [start, end] (menit sejak 00:00) berada dalam jam buka. null = tidak diketahui.
    public static function isOpen(?array $hours, int $weekday, int $start, int $end): ?bool
    {
        $windows = self::windows($hours, $weekday);

        if ($windows === null) {
            return null;
        }

        foreach ($windows as [$open, $close]) {
            if ($start >= $open && $end <= $close) {
                return true;
            }
        }

        return false;
    }

    // Teks jam buka untuk prompt dan pesan pelanggaran, contoh "16:00-01:00"
    public static function label(?array $hours, int $weekday): string
    {
        $windows = self::windows($hours, $weekday);

        if ($windows === null) {
            return 'belum tersedia';
        }
        if ($windows === []) {
            return 'tutup';
        }

        return implode(', ', array_map(
            fn ($w) => self::format($w[0]) . '-' . self::format($w[1] % 1440),
            $windows
        ));
    }

    private static function toMinutes(?string $value): ?int
    {
        if ($value === null || ! preg_match('/^(\d{1,2}):(\d{2})$/', $value, $m)) {
            return null;
        }

        $h = (int) $m[1];
        $i = (int) $m[2];

        return ($h > 24 || $i > 59) ? null : $h * 60 + $i;
    }

    private static function format(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
