<?php
// app/Console/Commands/EnrichCandidates.php
namespace App\Console\Commands;

use App\Models\PlaceCandidate;
use App\Services\GooglePlacesService;
use Illuminate\Console\Command;

class EnrichCandidates extends Command
{
    protected $signature = 'candidates:enrich
        {--id= : Hanya kandidat dengan id ini}
        {--force : Cari ulang walau sudah punya Place ID atau saran}';

    protected $description = 'Jalur B: cari saran Place ID, koordinat, rating, dan ulasan di Google untuk tiap kandidat (hanya saran, perlu dikonfirmasi)';

    // Pusat kota Solo sebagai bias pencarian
    private const BIAS_LAT = -7.5755;
    private const BIAS_LNG = 110.8243;

    public function handle(GooglePlacesService $service): int
    {
        if (! config('services.google.places_key')) {
            $this->error('GOOGLE_PLACES_API_KEY belum diisi di .env.');
            return self::FAILURE;
        }

        $candidates = PlaceCandidate::where('path_b_status', '!=', 'promoted')
            ->when($this->option('id'), fn ($q, $id) => $q->where('id', $id))
            ->when(! $this->option('force'), fn ($q) => $q->whereNull('google_place_id')->whereNull('match_suggestions'))
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('Tidak ada kandidat yang perlu dicari. Pakai --force untuk mencari ulang.');
            return self::SUCCESS;
        }

        foreach ($candidates as $c) {
            $query = trim($c->name . ' ' . ($c->district ?? '') . ' Surakarta');

            try {
                $suggestions = $service->searchText($c->name, $query, self::BIAS_LAT, self::BIAS_LNG);
            } catch (\RuntimeException $e) {
                // Berhenti di kegagalan pertama (biasanya key atau billing)
                $this->error($e->getMessage());
                return self::FAILURE;
            }

            $c->update(['match_suggestions' => $suggestions]);

            $this->newLine();
            $this->line("<options=bold>[{$c->id}] {$c->name}</> (pencarian: \"{$query}\")");

            if ($suggestions === []) {
                $this->warn('  Tidak ada hasil. Isi Google Place ID manual di CSV.');
                continue;
            }

            $this->table(
                ['Place ID', 'Nama di Google', 'Alamat', 'Rating', 'Ulasan', 'Kemiripan nama'],
                array_map(fn ($s) => [
                    $s['place_id'], $s['name'], $s['address'], $s['rating'] ?? '-', $s['review_count'] ?? '-', $s['name_match'] . '%',
                ], $suggestions)
            );

            usleep(150000);
        }

        $this->newLine();
        $this->info('Periksa saran di atas. Bila cocok: php artisan candidates:confirm {id} {place_id}');

        return self::SUCCESS;
    }
}
