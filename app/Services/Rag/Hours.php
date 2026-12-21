<?php

namespace App\Services\Rag;

/**
 * Pembaca jam operasional.
 * Mendukung dua format JSON di kolom places.opening_hours:
 *   1. {"default":[{"open":"16:00","close":"01:00"}]} (kunci sun..sat atau default)
 *   2. {"monday":"09:00-14:00", ...} (kunci penuh monday..sunday atau sun..sat, nilai string / daftar string)
 * close yang lebih kecil dari open berarti lewat tengah malam. Daftar kosong / "tutup" / "closed" berarti tutup.
 * Nilai null atau format tidak dikenali berarti jam buka tidak diketahui.
 */
class Hours
{
    private const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
    private const DAYS_FULL = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    // Jendela buka pada hari tertentu (0 = Minggu). null = tidak diketahui, [] = tutup.
    public static function windows(?array $hours, int $weekday): ?array
    {
        if (! $hours) {
            return null;
        }

        $normalized = array_change_key_case($hours, CASE_LOWER);
        $index      = (($weekday % 7) + 7) % 7;
        $shortKey   = self::DAYS[$index];
        $fullKey    = self::DAYS_FULL[$index];

        if (array_key_exists($shortKey, $normalized)) {
            $raw = $normalized[$shortKey];
        } elseif (array_key_exists($fullKey, $normalized)) {
            $raw = $normalized[$fullKey];
        } elseif (array_key_exists('default', $normalized)) {
            $raw = $normalized['default'];
        } else {
            return null;
        }

        if ($raw === null) {
            return null;
        }

        if (is_string($raw)) {
            return self::parseString($raw);
        }

        if (! is_array($raw)) {
            return null;
        }

        if ($raw === []) {
            return [];
        }

        // Format satu objek: {"open": "09:00", "close": "14:00"}
        if (array_key_exists('open', $raw) || array_key_exists('close', $raw)) {
            $raw = [$raw];
        }

        $windows   = [];
        $sawClosed = false;

        foreach ($raw as $entry) {
            if (is_string($entry)) {
                $parsed = self::parseString($entry);
                if ($parsed === []) {
                    $sawClosed = true;
                } elseif (is_array($parsed)) {
                    array_push($windows, ...$parsed);
                }
                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            $open  = self::toMinutes(is_string($entry['open'] ?? null) ? $entry['open'] : null);
            $close = self::toMinutes(is_string($entry['close'] ?? null) ? $entry['close'] : null);
            if ($open === null || $close === null) {
                continue;
            }
            if ($close <= $open) {
                $close += 1440; // lewat tengah malam
            }
            $windows[] = [$open, $close];
        }

        // Daftar berisi data tapi semuanya tidak valid dianggap tidak diketahui
        if ($windows === []) {
            return $sawClosed ? [] : null;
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
            fn ($w) => ($w[0] === 0 && $w[1] === 1440)
                ? '24 jam'
                : self::format($w[0]) . '-' . self::format($w[1] % 1440),
            $windows
        ));
    }

    // Parse string seperti "09:00-14:00", "09:00-14:00, 16:00-21:00", "24 jam", atau "tutup".
    private static function parseString(string $value): ?array
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $lower = strtolower($trimmed);
        if (in_array($lower, ['tutup', 'closed', 'libur'], true)) {
            return [];
        }

        if (preg_match('/^(?:buka\s+|open\s+)?24\s*(?:jam|hours?|\/7)$/i', $lower)) {
            return [[0, 1440]];
        }

        $parts   = preg_split('/\s*[,;]\s*/', $trimmed) ?: [];
        $windows = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (! preg_match('/^(\d{1,2}[:.]\d{2})(?:\s*wib)?\s*(?:[-–—]|to|s\/d)\s*(\d{1,2}[:.]\d{2})(?:\s*wib)?$/iu', $part, $m)) {
                continue;
            }

            $open  = self::toMinutes($m[1]);
            $close = self::toMinutes($m[2]);
            if ($open === null || $close === null) {
                continue;
            }
            if ($close <= $open) {
                $close += 1440;
            }
            $windows[] = [$open, $close];
        }

        return $windows === [] ? null : $windows;
    }

    private static function toMinutes(?string $value): ?int
    {
        if ($value === null || ! preg_match('/^(\d{1,2})[:.](\d{2})$/', trim($value), $m)) {
            return null;
        }

        $h = (int) $m[1];
        $i = (int) $m[2];

        return ($h > 24 || $i > 59 || ($h === 24 && $i > 0)) ? null : $h * 60 + $i;
    }

    private static function format(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}