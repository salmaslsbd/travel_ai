<?php
// app/Console/Commands/ConfirmCandidate.php
namespace App\Console\Commands;

use App\Models\Place;
use App\Models\PlaceCandidate;
use Illuminate\Console\Command;

class ConfirmCandidate extends Command
{
    protected $signature = 'candidates:confirm
        {id : Id kandidat}
        {place_id? : Place ID dari saran Google}
        {--clear : Batalkan pencocokan (hapus data Google pada kandidat)}';

    protected $description = 'Jalur B: konfirmasi pencocokan kandidat dengan satu saran Google, lalu salin data Google-nya';

    public function handle(): int
    {
        $candidate = PlaceCandidate::find($this->argument('id'));

        if (! $candidate) {
            $this->error('Kandidat tidak ditemukan.');
            return self::FAILURE;
        }

        if ($candidate->path_b_status === 'promoted') {
            $this->error('Kandidat sudah dipromosikan, tidak bisa diubah.');
            return self::FAILURE;
        }

        if ($this->option('clear')) {
            $candidate->update([
                'google_place_id' => null, 'latitude' => null, 'longitude' => null,
                'google_rating' => null, 'google_review_count' => null, 'google_maps_url' => null,
            ]);
            $this->info("Pencocokan {$candidate->name} dibatalkan.");
            return self::SUCCESS;
        }

        $placeId = $this->argument('place_id');

        // Hanya Place ID yang benar-benar ada di saran Google yang boleh dikonfirmasi
        $match = collect($candidate->match_suggestions ?? [])->firstWhere('place_id', $placeId);

        if (! $placeId || ! $match) {
            $this->error('Place ID tidak ada di saran untuk kandidat ini. Jalankan candidates:enrich lebih dulu.');
            return self::FAILURE;
        }

        if (PlaceCandidate::where('google_place_id', $placeId)->where('id', '!=', $candidate->id)->exists()) {
            $this->error('Place ID itu sudah dipakai kandidat lain.');
            return self::FAILURE;
        }

        if (Place::where('google_place_id', $placeId)->exists()) {
            $this->warn('Place ID itu sudah ada di tabel places (kemungkinan lewat Jalur A). Promosi akan ditolak sebagai duplikat.');
        }

        // Data Google dicatat beserta waktu pengambilannya (rating dan ulasan perlu diperbarui berkala)
        $candidate->update([
            'google_place_id'     => $placeId,
            'latitude'            => $match['latitude'],
            'longitude'           => $match['longitude'],
            'google_rating'       => $match['rating'],
            'google_review_count' => $match['review_count'],
            'google_maps_url'     => $match['maps_url'] ?? $candidate->google_maps_url,
            'address'             => $candidate->address ?? $match['address'],
            'notes'               => array_merge($candidate->notes ?? [], ['google_fetched_at' => now()->toIso8601String()]),
        ]);

        $this->info("{$candidate->name} dicocokkan dengan \"{$match['name']}\" (rating {$match['rating']}, {$match['review_count']} ulasan).");

        return self::SUCCESS;
    }
}
