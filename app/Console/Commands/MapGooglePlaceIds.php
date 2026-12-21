<?php

namespace App\Console\Commands;

use App\Models\Place;
use App\Services\Rag\Geo;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class MapGooglePlaceIds extends Command
{
    protected $signature = 'places:map-google-ids
        {--apply : Terapkan hasil COCOK dari file simulasi ke database (hanya mengubah google_place_id)}
        {--only= : Ambil ulang ID tertentu saja (dipisah koma, misal --only=838,6)}
        {--query= : Query kustom saat memakai --only dengan tepat satu ID}
        {--exclude= : Lewati ID tertentu saat --apply (dipisah koma, misal --exclude=838,16)}';

    protected $description = 'Petakan google_place_id dummy (solo_*/curated_*) ke Place ID resmi Google (ChIJ...) menggunakan Text Search API';

    private const CENTER_LAT = -7.5755;
    private const CENTER_LNG = 110.8243;
    private const BIAS_RADIUS_M = 15000.0;
    private const DISTANCE_WARN_M = 1500;

    public function handle(): int
    {
        $planFile = storage_path('app/google_place_id_map.json');

        if ($this->option('apply')) {
            return $this->applyPlan($planFile);
        }

        return $this->runDryRun($planFile);
    }

    private function runDryRun(string $planFile): int
    {
        if (! config('services.google.places_key')) {
            $this->error('GOOGLE_PLACES_API_KEY belum diisi di .env.');
            return self::FAILURE;
        }

        $onlyIds = $this->parseIdList($this->option('only'));
        $customQuery = $this->option('query');

        if ($customQuery !== null && count($onlyIds) !== 1) {
            $this->error('Opsi --query hanya boleh dipakai bersama tepat satu ID di --only (misal: --only=838 --query="...").');
            return self::FAILURE;
        }

        $places = $this->nonChijPlaces($onlyIds);

        if ($places->isEmpty()) {
            $this->info('Tidak ada tempat non-ChIJ yang cocok untuk dipetakan.');
            return self::SUCCESS;
        }

        // Jika memakai --only, gabungkan ke hasil simulasi sebelumnya agar kuota tidak terbuang
        $plan = $onlyIds !== [] ? $this->loadPlan($planFile) : [];

        $this->info("Menjalankan simulasi Text Search untuk {$places->count()} tempat (belum mengubah database)...");
        $key = (string) config('services.google.places_key');

        foreach ($places as $place) {
            $query = $this->buildQuery($place, $customQuery);

            try {
                $response = Http::withHeaders([
                    'X-Goog-Api-Key' => $key,
                    'X-Goog-FieldMask' => 'places.id,places.displayName,places.formattedAddress,places.location',
                ])
                    ->timeout(15)
                    ->post('https://places.googleapis.com/v1/places:searchText', [
                        'textQuery' => $query,
                        'languageCode' => 'id',
                        'maxResultCount' => 3,
                        'locationBias' => [
                            'circle' => [
                                'center' => [
                                    'latitude' => self::CENTER_LAT,
                                    'longitude' => self::CENTER_LNG,
                                ],
                                'radius' => self::BIAS_RADIUS_M,
                            ],
                        ],
                    ]);
            } catch (\Throwable $e) {
                $this->savePlan($planFile, $plan);
                $this->error("Gagal menghubungi Google Places API pada #{$place->id} ({$place->name}): {$e->getMessage()}");
                return self::FAILURE;
            }

            if ($response->failed()) {
                $this->savePlan($planFile, $plan);
                $msg = $response->json('error.message') ?? substr($response->body(), 0, 200);
                $this->error("Google Places API error {$response->status()} pada #{$place->id} ({$place->name}): {$msg}");
                return self::FAILURE;
            }

            $candidates = $response->json('places') ?? [];
            $first = $candidates[0] ?? null;

            $alternatives = [];
            foreach (array_slice($candidates, 1, 2) as $alt) {
                $alternatives[] = [
                    'id' => $alt['id'] ?? '',
                    'name' => $alt['displayName']['text'] ?? '',
                    'address' => $alt['formattedAddress'] ?? '',
                ];
            }

            $distM = null;
            $loc = $first['location'] ?? null;
            if (
                $place->latitude !== null
                && $place->longitude !== null
                && isset($loc['latitude'], $loc['longitude'])
            ) {
                $distM = (int) round(Geo::km(
                    (float) $place->latitude,
                    (float) $place->longitude,
                    (float) $loc['latitude'],
                    (float) $loc['longitude']
                ) * 1000);
            }

            $plan[(string) $place->id] = [
                'place_id' => (int) $place->id,
                'db_name' => (string) $place->name,
                'old_id' => (string) $place->google_place_id,
                'data_path' => (string) $place->data_path,
                'query' => $query,
                'candidate_id' => (string) ($first['id'] ?? ''),
                'google_name' => (string) ($first['displayName']['text'] ?? ''),
                'google_address' => (string) ($first['formattedAddress'] ?? ''),
                'distance_m' => $distM,
                'alternatives' => $alternatives,
                'status' => '',
                'note' => '',
            ];

            usleep(120000);
        }

        $plan = $this->assignStatuses($plan, $this->existingChijMap());
        $this->savePlan($planFile, $plan);
        $this->printReport($plan);

        $this->newLine();
        $this->info("Hasil simulasi tersimpan di: {$planFile}");
        $this->line('Cek daftar di atas dulu (terutama yang DUPLIKAT, TIDAK_KETEMU, atau CEK JARAK).');
        $this->line('Jika sudah sesuai, jalankan: php artisan places:map-google-ids --apply');

        return self::SUCCESS;
    }

    private function applyPlan(string $planFile): int
    {
        if (! is_file($planFile)) {
            $this->error("File hasil simulasi belum ada ({$planFile}). Jalankan dulu: php artisan places:map-google-ids");
            return self::FAILURE;
        }

        $plan = $this->assignStatuses($this->loadPlan($planFile), $this->existingChijMap());
        $excludeIds = $this->parseIdList($this->option('exclude'));

        $updated = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($plan as $row) {
            $placeId = (int) ($row['place_id'] ?? 0);
            $newId = (string) ($row['candidate_id'] ?? '');
            $status = (string) ($row['status'] ?? '');

            if ($placeId <= 0 || $status !== 'COCOK') {
                $skipped++;
                continue;
            }

            if (in_array($placeId, $excludeIds, true)) {
                $this->line("[LEWATI --exclude] #{$placeId} {$row['db_name']}");
                $skipped++;
                continue;
            }

            $current = DB::table('places')
                ->select('id', 'name', 'google_place_id')
                ->where('id', $placeId)
                ->first();

            if (! $current) {
                $this->warn("[LEWATI] #{$placeId} tidak ditemukan di tabel places.");
                $skipped++;
                continue;
            }

            if (is_string($current->google_place_id) && str_starts_with($current->google_place_id, 'ChIJ')) {
                $this->line("[SUDAH ChIJ] #{$placeId} {$current->name} ({$current->google_place_id})");
                $skipped++;
                continue;
            }

            $conflict = DB::table('places')
                ->where('google_place_id', $newId)
                ->where('id', '!=', $placeId)
                ->first(['id', 'name']);

            if ($conflict) {
                $this->warn("[DUPLIKAT DB] #{$placeId} {$current->name} bentrok dengan #{$conflict->id} {$conflict->name}");
                $skipped++;
                continue;
            }

            try {
                DB::table('places')
                    ->where('id', $placeId)
                    ->update(['google_place_id' => $newId]);

                $this->info("[OK] #{$placeId} {$current->name} -> {$newId}");
                $updated++;
            } catch (\Throwable $e) {
                $this->error("[GAGAL] #{$placeId} {$current->name}: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->newLine();
        $this->info("Selesai: {$updated} diperbarui, {$skipped} dilewati, {$failed} gagal.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function nonChijPlaces(array $onlyIds): Collection
    {
        $query = Place::where(function ($q) {
            $q->whereNull('google_place_id')
                ->orWhere('google_place_id', '')
                ->orWhere('google_place_id', 'not like', 'ChIJ%');
        })
            ->select('id', 'name', 'google_place_id', 'data_path', 'address', 'latitude', 'longitude')
            ->orderBy('id');

        if ($onlyIds !== []) {
            $query->whereIn('id', $onlyIds);
        }

        return $query->get();
    }

    private function existingChijMap(): array
    {
        $map = [];
        $rows = DB::table('places')
            ->where('google_place_id', 'like', 'ChIJ%')
            ->select('id', 'name', 'google_place_id')
            ->get();

        foreach ($rows as $row) {
            $map[(string) $row->google_place_id] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
            ];
        }

        return $map;
    }

    private function buildQuery(Place $place, ?string $customQuery): string
    {
        if ($customQuery !== null && trim($customQuery) !== '') {
            return trim($customQuery);
        }

        // Hapus keterangan tambahan dalam kurung agar pencarian nama tempat lebih akurat
        $cleanName = trim((string) preg_replace('/\s*\([^)]*\)\s*/', ' ', (string) $place->name));
        $query = $cleanName !== '' ? $cleanName : (string) $place->name;

        if (! str_contains(strtolower($query), 'solo') && ! str_contains(strtolower($query), 'surakarta')) {
            $query .= ' Solo';
        }

        return $query;
    }

    private function assignStatuses(array $plan, array $existingChij): array
    {
        uksort($plan, fn ($a, $b) => (int) $a <=> (int) $b);
        $claimed = [];

        foreach ($plan as $key => $row) {
            $candidateId = (string) ($row['candidate_id'] ?? '');
            $noteParts = [];

            if ($candidateId === '') {
                $status = 'TIDAK_KETEMU';
            } elseif (! str_starts_with($candidateId, 'ChIJ')) {
                $status = 'NON_CHIJ';
                $noteParts[] = "ID bukan ChIJ ({$candidateId})";
            } elseif (isset($existingChij[$candidateId])) {
                $existing = $existingChij[$candidateId];
                $status = 'DUPLIKAT';
                $noteParts[] = "Sudah dipakai DB #{$existing['id']} ({$existing['name']})";
            } elseif (isset($claimed[$candidateId])) {
                $prev = $claimed[$candidateId];
                $status = 'DUPLIKAT';
                $noteParts[] = "Bentrok di batch dengan #{$prev['place_id']} ({$prev['db_name']})";
            } else {
                $status = 'COCOK';
                $claimed[$candidateId] = $row;
            }

            if ($row['distance_m'] !== null && (int) $row['distance_m'] > self::DISTANCE_WARN_M) {
                $noteParts[] = "CEK JARAK ({$row['distance_m']} m dari titik DB)";
            }

            $plan[$key]['status'] = $status;
            $plan[$key]['note'] = implode(' | ', $noteParts);
        }

        return $plan;
    }

    private function printReport(array $plan): void
    {
        $counts = [
            'COCOK' => 0,
            'DUPLIKAT' => 0,
            'TIDAK_KETEMU' => 0,
            'NON_CHIJ' => 0,
        ];
        $warnCount = 0;

        foreach ($plan as $row) {
            $status = $row['status'] ?? 'TIDAK_KETEMU';
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $hasWarn = str_contains((string) ($row['note'] ?? ''), 'CEK JARAK');
            if ($hasWarn) {
                $warnCount++;
            }

            $this->line("[#{$row['place_id']}] {$row['db_name']} ({$row['old_id']})");
            $dist = $row['distance_m'] !== null ? "{$row['distance_m']} m" : 'n/a';
            $this->line("  => [{$status}] {$row['google_name']} | {$row['candidate_id']} | {$dist} | {$row['google_address']}");

            if ($row['note'] !== '') {
                $this->warn("     Catatan: {$row['note']}");
            }

            if (($status !== 'COCOK' || $hasWarn) && ! empty($row['alternatives'])) {
                foreach ($row['alternatives'] as $alt) {
                    $this->line("     Alternatif: {$alt['name']} | {$alt['id']} | {$alt['address']}");
                }
            }
        }

        $this->newLine();
        $this->info(
            "Ringkasan: COCOK={$counts['COCOK']}, DUPLIKAT={$counts['DUPLIKAT']}, " .
            "TIDAK_KETEMU={$counts['TIDAK_KETEMU']}, NON_CHIJ={$counts['NON_CHIJ']}, CEK_JARAK={$warnCount}"
        );
    }

    private function parseIdList(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', explode(',', $raw)),
            fn (int $id) => $id > 0
        )));
    }

    private function loadPlan(string $planFile): array
    {
        if (! is_file($planFile)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($planFile), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function savePlan(string $planFile, array $plan): void
    {
        $dir = dirname($planFile);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents(
            $planFile,
            json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }
}