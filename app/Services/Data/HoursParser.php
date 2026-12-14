<?php

namespace App\Services\Data;

/**
 * Mengubah jam operasional dari teks atau kolom survei ke format internal places.opening_hours:
 *   {"default":[{"open":"08:00","close":"17:00"}], "mon":[...], "sun":[]}
 * Daftar kosong untuk sebuah hari berarti tutup. close yang lebih kecil dari open berarti lewat tengah malam.
 */
class HoursParser
{
    // Kolom survei per hari
    public const DAY_COLUMNS = [
        'jam_sen' => 'mon', 'jam_sel' => 'tue', 'jam_rab' => 'wed', 'jam_kam' => 'thu',
        'jam_jum' => 'fri', 'jam_sab' => 'sat', 'jam_min' => 'sun',
    ];

    private const DASH = '(?:-|\x{2013}|\x{2014}|sampai|s\/d)';

    /**
     * Teks bebas dari riset, contoh "Setiap hari 08.00-18.00 (satu sumber)".
     * Hanya teks tanpa nama hari yang diurai. Teks lain menghasilkan null agar tidak salah tafsir.
     */
    public static function fromText(?string $text): ?array
    {
        if ($text === null || trim($text) === '' || stripos(trim($text), 'belum') === 0) {
            return null;
        }

        // Teks yang membatasi hari tertentu tidak bisa diurai dengan aman
        if (preg_match('/\b(senin|selasa|rabu|kamis|jumat|jum\'at|sabtu|minggu|ahad|libur|tutup)\b/iu', $text)) {
            return null;
        }

        if (preg_match('/\b24\s*jam\b/iu', $text)) {
            return ['default' => [['open' => '00:00', 'close' => '23:59']]];
        }

        $windows = self::extractWindows($text);

        return $windows === [] ? null : ['default' => $windows];
    }

    /**
     * Kolom survei: jam_default dan jam_sen sampai jam_min.
     * Isi sel: "08:00-17:00", beberapa rentang dipisah ";", "tutup", atau "24 jam".
     * Hasil: ['hours' => array|null, 'errors' => [...]]
     */
    public static function fromSurvey(array $row): array
    {
        $hours  = [];
        $errors = [];

        $columns = ['jam_default' => 'default'] + self::DAY_COLUMNS;

        foreach ($columns as $column => $key) {
            $cell = trim((string) ($row[$column] ?? ''));

            if ($cell === '') {
                continue;
            }

            $windows = self::parseCell($cell);

            if ($windows === null) {
                $errors[] = 'Kolom ' . $column . ' tidak valid: "' . $cell . '".';
                continue;
            }

            $hours[$key] = $windows;
        }

        return ['hours' => $hours === [] ? null : $hours, 'errors' => $errors];
    }

    // Satu sel survei menjadi daftar jendela. [] = tutup, null = format tidak valid
    private static function parseCell(string $cell): ?array
    {
        if (strcasecmp($cell, 'tutup') === 0) {
            return [];
        }
        if (preg_match('/^24\s*jam$/i', $cell)) {
            return [['open' => '00:00', 'close' => '23:59']];
        }

        $windows = [];
        foreach (explode(';', $cell) as $part) {
            $found = self::extractWindows($part, true);
            if ($found === null) {
                return null;
            }
            $windows = array_merge($windows, $found);
        }

        return $windows === [] ? null : $windows;
    }

    // Ambil semua rentang jam. Mode ketat: seluruh teks harus berupa satu rentang, jika tidak null.
    private static function extractWindows(string $text, bool $strict = false): ?array
    {
        $pattern = '/(\d{1,2})[.:](\d{2})\s*' . self::DASH . '\s*(\d{1,2})[.:](\d{2})/u';

        if ($strict && ! preg_match('/^\s*' . substr($pattern, 1, -2) . '\s*$/u', $text)) {
            return null;
        }

        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER);

        $windows = [];
        foreach ($matches as $m) {
            [$h1, $i1, $h2, $i2] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]];

            if ($h1 > 24 || $h2 > 24 || $i1 > 59 || $i2 > 59) {
                return $strict ? null : [];
            }

            $windows[] = [
                'open'  => sprintf('%02d:%02d', $h1, $i1),
                'close' => sprintf('%02d:%02d', $h2 === 24 ? 0 : $h2, $i2),
            ];
        }

        return $windows;
    }
}
