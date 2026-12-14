<?php
// app/Console/Commands/SeedPlacesFromGoogle.php
namespace App\Console\Commands;

use App\Services\Data\GridPlanner;
use App\Services\GooglePlacesService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class SeedPlacesFromGoogle extends Command
{
    protected $signature = 'places:seed
        {--dry-run : Hanya hitung jumlah sel dan panggilan, tanpa menghubungi Google}
        {--cell-km=3 : Radius tiap sel pencarian dalam km}
        {--outer-km=15 : Radius area dari pusat kota dalam km (proposal: 15 km)}
        {--type=* : Batasi kategori: tourist_attraction, restaurant, lodging, shopping_mall}
        {--skip=0 : Lewati N panggilan pertama (untuk melanjutkan proses yang berhenti di tengah)}
        {--yes : Lewati konfirmasi sebelum memanggil Google}';

    protected $description = 'Jalur A: ambil data tempat dari Google Places API (New) dengan pencarian bergrid';

    // Pusat kota Solo dari proposal (bagian 2.3)
    private const CENTER_LAT = -7.5755;
    private const CENTER_LNG = 110.8243;

    private const TYPES = ['tourist_attraction', 'restaurant', 'lodging', 'shopping_mall'];

    public function handle(GooglePlacesService $service): int
    {
        $types = $this->option('type') ?: self::TYPES;

        if (array_diff($types, self::TYPES) !== []) {
            $this->error('Kategori tidak dikenal. Pilihan: ' . implode(', ', self::TYPES));
            return self::FAILURE;
        }

        $cellKm  = (float) $this->option('cell-km');
        $outerKm = (float) $this->option('outer-km');

        if ($cellKm <= 0 || $outerKm <= 0 || $cellKm > 50) {
            $this->error('cell-km dan outer-km harus positif, dan cell-km maksimal 50.');
            return self::FAILURE;
        }

        // Nearby Search hanya memberi maksimal 20 tempat per panggilan, jadi area dibagi menjadi sel
        $cells = GridPlanner::cells(self::CENTER_LAT, self::CENTER_LNG, $outerKm, $cellKm);
        $calls = count($cells) * count($types);

        $this->info("Area radius {$outerKm} km, sel radius {$cellKm} km: " . count($cells) . ' sel x ' . count($types) . " kategori = {$calls} panggilan.");
        $this->line('Biaya tiap panggilan bergantung pada field yang diminta (rating dan jam buka termasuk tingkat yang lebih mahal). Cek harga resmi Google sebelum lanjut.');

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if (! config('services.google.places_key')) {
            $this->error('GOOGLE_PLACES_API_KEY belum diisi di .env.');
            return self::FAILURE;
        }

        // Panggilan Google berbayar, jadi pastikan database bisa ditulis sebelum memulai
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->error('Database tidak dapat dihubungi (cek MySQL sudah menyala dan DB_* di .env). Tidak ada panggilan ke Google yang dibuat.');
            return self::FAILURE;
        }

        if (! $this->option('yes') && ! $this->confirm("Lanjutkan {$calls} panggilan ke Google Places API?")) {
            return self::SUCCESS;
        }

        $summary = array_fill_keys($types, ['returned' => 0, 'stored' => 0, 'full' => 0]);
        $radiusM = (int) round($cellKm * 1000);
        $skip    = max(0, (int) $this->option('skip'));
        $index   = 0; // urutan panggilan: kategori di luar, sel di dalam
        $done    = 0; // panggilan yang benar-benar sukses pada proses ini

        $this->output->progressStart($calls);

        foreach ($types as $type) {
            foreach ($cells as [$lat, $lng]) {
                $index++;

                // Melanjutkan proses yang sebelumnya berhenti: lewati panggilan yang sudah sukses
                if ($index <= $skip) {
                    $this->output->progressAdvance();
                    continue;
                }

                try {
                    $result = $service->fetchAndStorePlaces($lat, $lng, $type, $radiusM);
                } catch (\RuntimeException $e) {
                    // Berhenti di kegagalan pertama supaya tidak membuang kuota. Bar progres sengaja tidak ditandai selesai.
                    $this->newLine(2);
                    $this->error($e->getMessage());

                    if (str_contains($e->getMessage(), 'status 429')) {
                        $this->warn('Kuota Places API habis (bukan masalah billing). Cek kuota "SearchNearbyRequest per day" di Cloud Console, atau tunggu kuota harian disetel ulang.');
                    }

                    $this->reportStop($done, $index - 1, $calls);
                    return self::FAILURE;
                } catch (QueryException $e) {
                    // Database gagal menyimpan hasil: berhenti agar panggilan berbayar berikutnya tidak sia-sia
                    $this->newLine(2);
                    $this->error('Database gagal menyimpan hasil Google, proses dihentikan: ' . $e->getMessage());
                    $this->reportStop($done, $index - 1, $calls);
                    return self::FAILURE;
                }

                $done++;
                $summary[$type]['returned'] += $result['returned'];
                $summary[$type]['stored']   += $result['stored'];
                $summary[$type]['full']     += $result['returned'] >= 20 ? 1 : 0;

                $this->output->progressAdvance();
                usleep(150000); // jeda kecil agar tidak melewati batas laju
            }
        }

        $this->output->progressFinish();

        $this->table(
            ['Kategori', 'Hasil mentah', 'Lolos kriteria', 'Sel penuh (20)'],
            array_map(fn ($t, $s) => [$t, $s['returned'], $s['stored'], $s['full']], array_keys($summary), $summary)
        );

        if (array_sum(array_column($summary, 'full')) > 0) {
            $this->warn('Ada sel yang penuh (20 hasil), kemungkinan ada tempat yang terlewat. Ulangi dengan --cell-km yang lebih kecil.');
        }

        $this->info('Selesai. Data lama bertanda manual_seed tidak disentuh dan tetap dikecualikan di mode penelitian.');

        return self::SUCCESS;
    }

    // Laporan saat proses berhenti di tengah: berapa yang sukses dan cara melanjutkannya
    private function reportStop(int $done, int $lastIndex, int $calls): void
    {
        $this->line("Panggilan sukses pada proses ini: {$done} dari {$calls}.");

        if ($lastIndex > 0) {
            $this->line("Untuk melanjutkan tanpa mengulang yang sudah sukses: php artisan places:seed --skip={$lastIndex}");
        }
    }
}