<?php

namespace App\Services\Data;

/**
 * Satu baris CSV survei lapangan (harga dan jam operasional) untuk tempat yang sudah ada di tabel places.
 * Kolom: google_place_id, ticket_price, avg_meal_cost, jam_default, jam_sen ... jam_min, tanggal_survei, catatan.
 * Hasil: ['data' => [...], 'errors' => [...], 'warnings' => [...]]
 */
class SurveyRowParser
{
    public function parse(array $assoc, string $today): array
    {
        $row = [];
        foreach ($assoc as $key => $value) {
            $row[strtolower(trim((string) $key))] = is_string($value) ? trim($value) : $value;
        }

        $errors   = [];
        $warnings = [];

        $placeId = trim((string) ($row['google_place_id'] ?? ''));
        if ($placeId === '') {
            $errors[] = 'google_place_id kosong.';
        }

        // Tanggal survei wajib, bukan tanggal masa depan
        $date = trim((string) ($row['tanggal_survei'] ?? ''));
        $parsed = $date !== '' ? \DateTimeImmutable::createFromFormat('Y-m-d', $date) : false;
        if (! $parsed || $parsed->format('Y-m-d') !== $date) {
            $errors[] = 'tanggal_survei wajib berformat YYYY-MM-DD.';
            $date = null;
        } elseif ($date > $today) {
            $errors[] = 'tanggal_survei tidak boleh di masa depan.';
            $date = null;
        }

        $prices = [];
        foreach (['ticket_price', 'avg_meal_cost'] as $field) {
            $raw   = $row[$field] ?? '';
            $value = Num::parse($raw);

            if (trim((string) $raw) !== '' && $value === null) {
                $errors[] = $field . ' bukan angka: "' . $raw . '".';
            } elseif ($value !== null && $value < 0) {
                $errors[] = $field . ' tidak boleh negatif.';
            }

            $prices[$field] = $value;
        }

        $hours = HoursParser::fromSurvey($row);
        foreach ($hours['errors'] as $e) {
            $errors[] = $e;
        }

        if ($prices['ticket_price'] === null && $prices['avg_meal_cost'] === null && $hours['hours'] === null && $errors === []) {
            $warnings[] = 'Tidak ada harga maupun jam pada baris ini, dilewati.';
        }

        return [
            'data' => [
                'google_place_id' => $placeId,
                'surveyed_at'     => $date,
                'ticket_price'    => $prices['ticket_price'],
                'avg_meal_cost'   => $prices['avg_meal_cost'],
                'opening_hours'   => $hours['hours'],
                'note'            => ($row['catatan'] ?? '') !== '' ? $row['catatan'] : null,
            ],
            'errors'   => $errors,
            'warnings' => $warnings,
        ];
    }
}
