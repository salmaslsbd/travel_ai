<?php

namespace App\Services\Data;

/**
 * Mengubah satu baris CSV hidden gem menjadi data kandidat yang bersih.
 * Aturan utama: nilai "Belum Terverifikasi" menjadi null, tidak pernah ditebak atau diisi angka pengganti.
 * Hasil: ['data' => [...], 'errors' => [...], 'warnings' => [...]]
 */
class CandidateParser
{
    private const NOTE_COLUMNS = [
        'popularity assessment'    => 'popularity_assessment',
        'aesthetic value'          => 'aesthetic_value',
        'comfort level'            => 'comfort_level',
        'accessibility'            => 'accessibility',
        'unique selling point'     => 'unique_selling_point',
        'hidden gem justification' => 'hidden_gem_justification',
        'research justification'   => 'research_justification',
    ];

    public function __construct(private array $sourceTypes)
    {
    }

    public function fromRow(array $assoc): array
    {
        // Judul kolom dibandingkan tanpa membedakan huruf besar dan kecil
        $row = [];
        foreach ($assoc as $key => $value) {
            $row[strtolower(trim((string) $key))] = is_string($value) ? trim($value) : $value;
        }

        $errors   = [];
        $warnings = [];

        $name = $this->text($row['nama tempat'] ?? null);
        if ($name === null) {
            return ['data' => [], 'errors' => ['Kolom Nama Tempat kosong.'], 'warnings' => []];
        }

        $lat = $this->coordinate($row['latitude'] ?? null, 90, $warnings, 'Latitude');
        $lng = $this->coordinate($row['longitude'] ?? null, 180, $warnings, 'Longitude');
        if (($lat === null) !== ($lng === null)) {
            $warnings[] = 'Latitude dan Longitude harus terisi berpasangan, keduanya diabaikan.';
            $lat = $lng = null;
        }

        $rating = $this->number($row['google maps rating'] ?? null);
        if ($rating !== null && ($rating < 0 || $rating > 5)) {
            $warnings[] = 'Rating di luar 0 sampai 5 diabaikan.';
            $rating = null;
        }

        $reviews = $this->number($row['google maps review count'] ?? null);
        if ($reviews !== null && ($reviews < 0 || floor($reviews) != $reviews)) {
            $warnings[] = 'Jumlah ulasan harus bilangan bulat tidak negatif, diabaikan.';
            $reviews = null;
        }

        $hoursText = $this->text($row['opening hours'] ?? null);

        $types = [];
        foreach ([1, 2] as $n) {
            $type = $this->text($row["source $n type"] ?? null);
            if ($type !== null && ! in_array($type, $this->sourceTypes, true)) {
                $errors[] = "Source $n Type \"$type\" tidak dikenal. Pilihan: " . implode(', ', $this->sourceTypes) . '.';
                $type = null;
            }
            $types[$n] = $type;
        }

        $verifiedAt = $this->date($row['verified at'] ?? null, $warnings, 'Verified At');

        $confidence = $this->number($row['confidence'] ?? null);
        if ($confidence !== null && ($confidence < 0 || $confidence > 1)) {
            $warnings[] = 'Confidence harus antara 0 dan 1, diabaikan.';
            $confidence = null;
        }

        $notes = [];
        foreach (self::NOTE_COLUMNS as $column => $key) {
            $notes[$key] = $this->text($row[$column] ?? null);
        }

        $data = [
            'name'                  => $name,
            'name_key'              => self::nameKey($name),
            'category_csv'          => $this->text($row['kategori'] ?? null),
            'subcategory'           => $this->text($row['subkategori'] ?? null),
            'district'              => $this->text($row['kecamatan'] ?? null),
            'address'               => $this->text($row['alamat lengkap'] ?? null),
            'latitude'              => $lat,
            'longitude'             => $lng,
            'google_place_id'       => $this->text($row['google place id'] ?? null),
            'google_rating'         => $rating,
            'google_review_count'   => $reviews === null ? null : (int) $reviews,
            'google_maps_url'       => $this->url($row['google maps url'] ?? null),
            'official_site'         => $this->text($row['official website / instagram'] ?? null),
            'price_min'             => $this->number($row['estimasi harga minimum'] ?? null),
            'price_max'             => $this->number($row['estimasi harga maksimum'] ?? null),
            'price_category'        => $this->text($row['price category'] ?? null),
            // Harga hasil survei lapangan, diisi terpisah dari estimasi min dan maks di atas
            'ticket_price'          => $this->number($row['ticket price'] ?? null),
            'avg_meal_cost'         => $this->number($row['avg meal cost'] ?? null),
            'opening_hours_text'    => $hoursText,
            'opening_hours'         => HoursParser::fromText($hoursText),
            'hours_verification'    => $this->verification($row['opening hours verification'] ?? null),
            'price_verification'    => $this->verification($row['price verification'] ?? null),
            'verification_note'     => $this->joinNotes([
                $this->text($row['opening hours verification'] ?? null),
                $this->text($row['price verification'] ?? null),
            ]),
            'verified_at'           => $verifiedAt,
            'source_1_url'          => $this->url($row['source 1'] ?? null),
            'source_1_type'         => $types[1],
            'source_2_url'          => $this->url($row['source 2'] ?? null),
            'source_2_type'         => $types[2],
            'is_top_destination'    => $this->boolean($row['is top destination'] ?? null),
            'confidence'            => $confidence,
            'notes'                 => $notes,
            'collected_at'          => $this->date($row['data collection date'] ?? null, $warnings, 'Data Collection Date'),
            'raw_row'               => $assoc,
        ];

        foreach (['source 1', 'source 2', 'google maps url'] as $column) {
            $raw = $this->text($row[$column] ?? null);
            if ($raw !== null && preg_match('#^https?://#i', $raw) && strlen($raw) > 255 && $column !== 'google maps url') {
                $warnings[] = ucfirst($column) . ' lebih dari 255 karakter dan tidak bisa disimpan sebagai jejak sumber, persingkat URL-nya.';
            }
        }

        if ($hoursText !== null && $data['opening_hours'] === null) {
            $warnings[] = 'Jam operasional berupa teks yang tidak bisa diurai otomatis, isi lewat survei.';
        }

        return ['data' => $data, 'errors' => $errors, 'warnings' => $warnings];
    }

    // Kunci unik dari nama: huruf kecil, hanya a-z dan 0-9 dipisah tanda hubung
    public static function nameKey(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($name))), '-');
    }

    // Teks apa adanya. Kosong atau diawali "Belum Terverifikasi" berarti belum ada data (null)
    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return ($value === '' || stripos($value, 'belum terverifikasi') === 0) ? null : $value;
    }

    // Angka dengan pemisah ribuan titik (9.000) atau desimal koma (4,5)
    private function number(mixed $value): ?float
    {
        return Num::parse($value);
    }

    // Koordinat: titik tetap desimal (110.824 bukan 110824), koma diubah jadi titik
    private function coordinate(mixed $value, int $limit, array &$warnings, string $label): ?float
    {
        $text = $this->text(is_scalar($value) ? (string) $value : null);

        if ($text === null) {
            return null;
        }

        if (strpos($text, ',') !== false && strpos($text, '.') === false) {
            $text = str_replace(',', '.', $text);
        }

        if (! is_numeric($text) || abs((float) $text) > $limit) {
            $warnings[] = "$label \"$text\" tidak valid, diabaikan.";
            return null;
        }

        return (float) $text;
    }

    private function url(mixed $value): ?string
    {
        $text = $this->text(is_string($value) ? $value : null);

        // Hanya URL http(s) yang diterima, dan harus muat di place_sources.source_ref (255 karakter)
        return ($text !== null && preg_match('#^https?://#i', $text) && strlen($text) <= 255) ? $text : null;
    }

    private function date(mixed $value, array &$warnings, string $label): ?string
    {
        $text = $this->text(is_string($value) ? $value : null);

        if ($text === null) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', $text);

        if (! $parsed || $parsed->format('Y-m-d') !== $text) {
            $warnings[] = "$label \"$text\" bukan tanggal berformat YYYY-MM-DD, diabaikan.";
            return null;
        }

        return $text;
    }

    private function boolean(mixed $value): ?bool
    {
        $text = $this->text(is_string($value) ? $value : null);

        if ($text === null) {
            return null;
        }

        return match (strtolower($text)) {
            'ya', 'true', '1', 'yes'    => true,
            'tidak', 'false', '0', 'no' => false,
            default                     => null,
        };
    }

    // Status verifikasi: verified, partial, atau unverified. null bila selnya kosong
    private function verification(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $lower = strtolower(trim($value));

        return match (true) {
            str_starts_with($lower, 'partially') => 'partial',
            str_starts_with($lower, 'verified')  => 'verified',
            default                              => 'unverified',
        };
    }

    private function joinNotes(array $parts): ?string
    {
        $parts = array_values(array_filter($parts));

        return $parts === [] ? null : implode(' | ', $parts);
    }
}
