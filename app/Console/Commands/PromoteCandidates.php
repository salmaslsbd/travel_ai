<?php
// app/Console/Commands/PromoteCandidates.php
namespace App\Console\Commands;

use App\Models\Place;
use App\Models\PlaceCandidate;
use App\Models\PlaceSource;
use App\Services\Data\PathBEvaluator;
use App\Services\Data\Stats;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PromoteCandidates extends Command
{
    protected $signature = 'candidates:promote
        {--dry-run : Hanya periksa kelayakan, tanpa menulis ke tabel places}
        {--id= : Hanya kandidat dengan id ini (menampilkan semua alasan kegagalan)}';

    protected $description = 'Jalur B: periksa syarat hidden gem dan pindahkan kandidat yang lolos ke tabel places';

    public function handle(): int
    {
        $median    = $this->median();
        $evaluator = new PathBEvaluator(config('pathb'), config('rag.cost_fields'));

        $candidates = PlaceCandidate::where('path_b_status', '!=', 'promoted')
            ->when($this->option('id'), fn ($q, $id) => $q->where('id', $id))
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('Tidak ada kandidat yang perlu diperiksa.');
            return self::SUCCESS;
        }

        $this->line('Median ulasan: ' . ($median === null ? 'belum dapat dihitung' : $median)
            . ' (cakupan: ' . (config('pathb.median_scope') ?: 'belum ditetapkan') . ')');

        $eligible = [];
        $rows     = [];
        $detail   = $this->option('id') !== null || $this->output->isVerbose();

        foreach ($candidates as $c) {
            $existing = $c->google_place_id !== null && Place::where('google_place_id', $c->google_place_id)->exists();
            $result   = $evaluator->evaluate($c->toArray(), $median, $existing);

            if ($result['eligible']) {
                $eligible[] = $c;
            }

            $rows[] = [
                $c->id,
                $c->name,
                $result['eligible'] ? 'LOLOS' : 'tertahan',
                implode(', ', array_unique(array_column($result['failures'], 'check'))) ?: '-',
            ];

            if ($detail) {
                foreach ($result['failures'] as $failure) {
                    $this->warn("  [{$c->id}] {$failure['check']}: {$failure['detail']}");
                }
            }
        }

        $this->table(['Id', 'Nama', 'Hasil', 'Syarat yang belum terpenuhi'], $rows);

        $this->info(count($eligible) . ' dari ' . $candidates->count() . ' kandidat lolos. Tambahkan -v untuk melihat penjelasan tiap syarat.');

        if ($this->option('dry-run') || $eligible === []) {
            return self::SUCCESS;
        }

        foreach ($eligible as $c) {
            DB::transaction(fn () => $this->promote($c, $evaluator));
            $this->info("Dipromosikan: {$c->name}");
        }

        return self::SUCCESS;
    }

    // Median ulasan POI valid nyata (selain manual_seed) menurut cakupan yang ditetapkan peneliti
    private function median(): ?float
    {
        $scope = config('pathb.median_scope');

        if (! in_array($scope, ['all_valid', 'path_a_only'], true)) {
            return null;
        }

        $query = Place::where('is_valid', true)
            ->whereDoesntHave('sources', fn ($s) => $s->where('source', 'manual_seed'));

        if ($scope === 'path_a_only') {
            $query->where('data_path', 'google');
        }

        return Stats::median($query->pluck('review_count')->all());
    }

    // Pindahkan satu kandidat yang lolos ke tabel places beserta jejak sumbernya
    private function promote(PlaceCandidate $c, PathBEvaluator $evaluator): void
    {
        $category = config('pathb.category_map')[$c->category_csv];
        // Tanggal pemeriksaan lapangan. Bila aturan wajib verifikasi dimatikan dan tanggalnya kosong, pakai hari ini
        $verifiedAt = $c->verified_at ?? now();

        $attributes = [
            'google_place_id'  => $c->google_place_id,
            'name'             => $c->name,
            'category'         => $category,
            'data_path'        => 'curated',
            'address'          => $c->address,
            'latitude'         => $c->latitude,
            'longitude'        => $c->longitude,
            'rating'           => $c->google_rating,
            'review_count'     => $c->google_review_count,
            'ticket_price'     => $c->ticket_price,
            'avg_meal_cost'    => $c->avg_meal_cost,
            'price_source'     => 'field_survey',
            'opening_hours'    => $c->opening_hours,
            'hours_source'     => 'field_survey',
            'source_count'     => $evaluator->sourceCount($c->toArray()),
            'is_top_destination' => false,
            'is_hidden_gem'    => true,
            'local_notes'      => $c->notes['unique_selling_point'] ?? null,
            'is_valid'         => true,
            // Tanggal pemeriksaan lapangan, bukan waktu perintah ini dijalankan
            'last_verified_at' => $verifiedAt,
        ];

        // confidence hanya diisi bila peneliti memberikannya, selain itu memakai nilai bawaan database
        if ($c->confidence !== null) {
            $attributes['confidence'] = $c->confidence;
        }

        $place = Place::create($attributes);

        // Jejak sumber: Google, dua sumber riset, dan survei lapangan
        $this->recordSource($place, 'google_places', $c->google_place_id, [
            'rating' => $c->google_rating, 'review_count' => $c->google_review_count,
        ], $c->notes['google_fetched_at'] ?? null);

        foreach ([1, 2] as $n) {
            if ($c->{"source_{$n}_url"} !== null) {
                $this->recordSource($place, $c->{"source_{$n}_type"}, $c->{"source_{$n}_url"}, ['kandidat_id' => $c->id], null);
            }
        }

        $this->recordSource($place, 'field_survey', 'survei:' . $verifiedAt->format('Y-m-d'), [
            'ticket_price' => $c->ticket_price, 'avg_meal_cost' => $c->avg_meal_cost, 'opening_hours' => $c->opening_hours,
        ], $verifiedAt->format('Y-m-d'));

        $c->update(['path_b_status' => 'promoted', 'promoted_place_id' => $place->id]);
    }

    private function recordSource(Place $place, string $source, string $ref, array $payload, ?string $fetchedAt): void
    {
        PlaceSource::updateOrCreate(
            ['place_id' => $place->id, 'source' => $source, 'source_ref' => $ref],
            [
                'payload'      => $payload,
                'payload_hash' => hash('sha256', json_encode($payload)),
                'fetched_at'   => $fetchedAt ?? now(),
            ]
        );
    }
}
