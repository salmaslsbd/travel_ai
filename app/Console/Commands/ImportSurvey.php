<?php
// app/Console/Commands/ImportSurvey.php
namespace App\Console\Commands;

use App\Models\Place;
use App\Models\PlaceSource;
use App\Services\Data\CsvFile;
use App\Services\Data\SurveyRowParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportSurvey extends Command
{
    protected $signature = 'places:import-survey
        {file : Path CSV hasil survei lapangan}
        {--dry-run : Periksa isi file tanpa menulis ke database}
        {--allow-seed : Izinkan mengisi tempat dummy manual_seed (tidak disarankan)}';

    protected $description = 'Isi harga tiket, biaya makan, dan jam operasional tempat dari hasil survei lapangan';

    public function handle(): int
    {
        try {
            $csv = CsvFile::read($this->argument('file'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $parser   = new SurveyRowParser();
        $today    = now(config('rag.timezone'))->format('Y-m-d');
        $hasError = false;
        $apply    = [];
        $report   = [];

        foreach ($csv['rows'] as $index => $row) {
            $line   = $index + 2; // baris 1 adalah judul kolom
            $result = $parser->parse($row, $today);
            $data   = $result['data'];
            $errors = $result['errors'];
            $place  = null;

            if ($data['google_place_id'] !== '') {
                $place = Place::where('google_place_id', $data['google_place_id'])->first();

                if (! $place) {
                    $errors[] = 'google_place_id tidak ditemukan di tabel places.';
                } elseif (! $this->option('allow-seed') && $place->sources()->where('source', 'manual_seed')->exists()) {
                    $errors[] = 'Tempat ini data dummy (manual_seed), bukan data penelitian. Pakai --allow-seed bila memang untuk uji teknis.';
                }
            }

            foreach ($errors as $e) {
                $this->error("Baris {$line}: {$e}");
            }
            foreach ($result['warnings'] as $w) {
                $this->warn("Baris {$line}: {$w}");
            }

            if ($errors !== []) {
                $hasError = true;
                $status   = 'ERROR';
            } elseif ($result['warnings'] !== []) {
                $status = 'dilewati';
            } else {
                $status  = 'diterapkan';
                $apply[] = [$place, $data];
            }

            $report[] = [$line, $place?->name ?? ($data['google_place_id'] ?: '-'), $status];
        }

        $this->table(['Baris', 'Tempat', 'Status'], $report);

        if ($this->option('dry-run')) {
            $this->info('Dry-run: tidak ada yang ditulis.');
            return $hasError ? self::FAILURE : self::SUCCESS;
        }

        // Semua baris valid ditulis dalam satu transaksi. Baris ERROR dilewati.
        DB::transaction(function () use ($apply) {
            foreach ($apply as [$place, $data]) {
                $this->apply($place, $data);
            }
        });

        $this->info(count($apply) . ' tempat diperbarui. last_verified_at tidak diubah (itu milik pembaruan data Google).');

        return $hasError ? self::FAILURE : self::SUCCESS;
    }

    private function apply(Place $place, array $data): void
    {
        $update  = [];
        $payload = [];

        foreach (['ticket_price', 'avg_meal_cost'] as $field) {
            if ($data[$field] !== null) {
                $update[$field]  = $data[$field];
                $payload[$field] = $data[$field];
                $update['price_source'] = 'field_survey';
            }
        }

        if ($data['opening_hours'] !== null) {
            $update['opening_hours'] = $data['opening_hours'];
            $update['hours_source']  = 'field_survey';
            $payload['opening_hours'] = $data['opening_hours'];
        }

        if ($data['note'] !== null) {
            $payload['catatan'] = $data['note'];
        }

        $place->update($update);

        // Jejak sumber: setiap survei dicatat dengan tanggalnya (harga diverifikasi ulang minimal tiap 3 bulan)
        PlaceSource::updateOrCreate(
            ['place_id' => $place->id, 'source' => 'field_survey', 'source_ref' => 'survei:' . $data['surveyed_at']],
            [
                'payload'      => $payload,
                'payload_hash' => hash('sha256', json_encode($payload)),
                'fetched_at'   => $data['surveyed_at'],
            ]
        );
    }
}
