<?php

namespace App\Services\Data;

/**
 * Pemeriksa kelayakan Jalur B (hidden gem) sesuai proposal.
 * Memeriksa semua syarat dan mengembalikan daftar kegagalan. Tidak menebak data yang kosong,
 * dan tidak memutuskan sendiri aturan yang belum ditetapkan di config/pathb.php.
 */
class PathBEvaluator
{
    /**
     * $cfg      : isi config('pathb')
     * $costFields : isi config('rag.cost_fields') (kategori => kolom harga)
     */
    public function __construct(private array $cfg, private array $costFields)
    {
    }

    /**
     * $c        : kandidat (array)
     * $median   : median ulasan hasil perhitungan, null bila tidak dapat dihitung
     * $existing : true bila google_place_id sudah ada di tabel places
     * Hasil: ['eligible' => bool, 'failures' => [['check' => ..., 'detail' => ...], ...]]
     */
    public function evaluate(array $c, ?float $median, bool $existing = false): array
    {
        $f = [];

        // Kategori CSV harus bisa dipetakan ke kategori database
        $category = $this->cfg['category_map'][$c['category_csv'] ?? ''] ?? null;
        if ($category === null) {
            $f[] = $this->fail('category', 'Kategori "' . ($c['category_csv'] ?? '') . '" belum dapat dipetakan ke kategori database.');
        }

        // Data Google harus lengkap
        $missing = [];
        foreach (['google_place_id', 'latitude', 'longitude', 'google_rating', 'google_review_count'] as $field) {
            if (($c[$field] ?? null) === null) {
                $missing[] = $field;
            }
        }
        if ($missing !== []) {
            $f[] = $this->fail('google_data', 'Data Google belum lengkap: ' . implode(', ', $missing) . '.');
        }

        if ($existing) {
            $f[] = $this->fail('duplicate', 'google_place_id sudah ada di tabel places lewat jalur lain, putuskan secara manual.');
        }

        // Rating dan jumlah ulasan minimum
        if (($c['google_rating'] ?? null) !== null && $c['google_rating'] < $this->cfg['min_rating']) {
            $f[] = $this->fail('rating', 'Rating ' . $c['google_rating'] . ' di bawah minimum ' . $this->cfg['min_rating'] . '.');
        }
        if (($c['google_review_count'] ?? null) !== null && $c['google_review_count'] < $this->cfg['min_reviews']) {
            $f[] = $this->fail('reviews', 'Ulasan ' . $c['google_review_count'] . ' di bawah minimum ' . $this->cfg['min_reviews'] . '.');
        }

        // Jumlah ulasan harus di bawah median POI valid
        if (empty($this->cfg['median_scope'])) {
            $f[] = $this->fail('median', 'PATHB_MEDIAN_SCOPE belum ditetapkan (all_valid atau path_a_only).');
        } elseif ($median === null) {
            $f[] = $this->fail('median', 'Median belum dapat dihitung karena belum ada POI valid nyata (selain manual_seed).');
        } elseif (($c['google_review_count'] ?? null) !== null && $c['google_review_count'] >= $median) {
            $f[] = $this->fail('median', 'Ulasan ' . $c['google_review_count'] . ' tidak di bawah median ' . $median . '.');
        }

        // Bukan destinasi utama menurut data BPS
        if (($c['is_top_destination'] ?? null) === null) {
            $f[] = $this->fail('top_destination', 'Status destinasi utama (BPS Surakarta) belum diperiksa.');
        } elseif ($c['is_top_destination'] === true) {
            $f[] = $this->fail('top_destination', 'Termasuk destinasi utama.');
        }

        // Minimal dua sumber independen
        foreach ($this->sourceFailures($c) as $detail) {
            $f[] = $this->fail('sources', $detail);
        }

        // Jam dan harga harus lolos pemeriksaan lapangan
        if (! empty($this->cfg['require_field_verification'])) {
            foreach (['hours_verification' => 'Jam operasional', 'price_verification' => 'Harga'] as $field => $label) {
                if (($c[$field] ?? null) !== 'verified') {
                    $f[] = $this->fail('field_verification', $label . ' belum diverifikasi lapangan (status: ' . ($c[$field] ?? 'kosong') . ').');
                }
            }
            if (empty($c['verified_at'])) {
                $f[] = $this->fail('field_verification', 'Tanggal verifikasi lapangan (Verified At) belum diisi.');
            }
        }

        if (empty($c['opening_hours'])) {
            $f[] = $this->fail('hours', 'Jam operasional terstruktur belum tersedia.');
        }

        // Harga yang dibutuhkan kategorinya (konsisten dengan perhitungan biaya)
        $priceField = $category !== null ? ($this->costFields[$category] ?? null) : null;
        if ($priceField !== null && ($c[$priceField] ?? null) === null) {
            $f[] = $this->fail('price', 'Kolom ' . $priceField . ' hasil survei belum diisi.');
        }

        return ['eligible' => $f === [], 'failures' => $f];
    }

    // Kegagalan aturan sumber independen. Aturan yang belum ditetapkan membuat promosi tertahan.
    private function sourceFailures(array $c): array
    {
        $rule = $this->cfg['independence_rule'] ?? null;

        if (! in_array($rule, ['source_type', 'domain'], true)) {
            return ['PATHB_INDEPENDENCE_RULE belum ditetapkan (source_type atau domain).'];
        }
        if (($this->cfg['google_counts_as_source'] ?? null) === null) {
            return ['PATHB_GOOGLE_COUNTS_AS_SOURCE belum ditetapkan (true atau false).'];
        }

        // Jenis sumber wajib untuk setiap URL, karena place_sources.source tidak boleh kosong
        foreach ([1, 2] as $n) {
            if (($c["source_{$n}_url"] ?? null) !== null && ($c["source_{$n}_type"] ?? null) === null) {
                return ["Source $n Type belum diisi (wajib untuk setiap URL sumber)."];
            }
        }

        $count = $this->sourceCount($c);

        return $count >= $this->cfg['min_independent_sources']
            ? []
            : ['Sumber independen ' . $count . ' dari minimal ' . $this->cfg['min_independent_sources'] . '.'];
    }

    /**
     * Jumlah sumber independen menurut aturan yang berlaku di config.
     * Dipakai juga untuk mengisi places.source_count saat promosi.
     */
    public function sourceCount(array $c): int
    {
        $rule     = $this->cfg['independence_rule'] ?? null;
        $distinct = [];

        foreach ([1, 2] as $n) {
            $url  = $c["source_{$n}_url"] ?? null;
            $type = $c["source_{$n}_type"] ?? null;

            if ($url === null) {
                continue;
            }

            if ($rule === 'source_type') {
                if ($type !== null) {
                    $distinct['t:' . $type] = true;
                }
            } else {
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                $distinct['d:' . preg_replace('/^www\./', '', $host)] = true;
            }
        }

        $google = (($this->cfg['google_counts_as_source'] ?? false) && ! empty($c['google_place_id'])) ? 1 : 0;

        return count($distinct) + $google;
    }

    private function fail(string $check, string $detail): array
    {
        return ['check' => $check, 'detail' => $detail];
    }
}
