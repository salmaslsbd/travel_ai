<?php
// app/Console/Commands/ImportCandidates.php
namespace App\Console\Commands;

use App\Models\PlaceCandidate;
use App\Services\Data\CandidateParser;
use App\Services\Data\CsvFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportCandidates extends Command
{
    protected $signature = 'candidates:import
        {file : Path file CSV hidden gem}
        {--dry-run : Periksa isi file tanpa menulis ke database}';

    protected $description = 'Jalur B: masukkan CSV hidden gem ke tabel staging place_candidates (belum dibaca sistem rekomendasi)';

    public function handle(): int
    {
        try {
            $csv = CsvFile::read($this->argument('file'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $parser   = new CandidateParser(config('pathb.source_types'));
        $parsed   = [];
        $seen     = [];
        $hasError = false;
        $report   = [];

        foreach ($csv['rows'] as $index => $row) {
            $line   = $index + 2; // baris 1 adalah judul kolom
            $result = $parser->fromRow($row);
            $name   = $result['data']['name'] ?? '(tanpa nama)';

            // Nama yang sama dua kali dalam satu file dianggap kesalahan
            if (isset($result['data']['name_key'])) {
                if (isset($seen[$result['data']['name_key']])) {
                    $result['errors'][] = 'Nama duplikat dalam file (sama dengan baris ' . $seen[$result['data']['name_key']] . ').';
                }
                $seen[$result['data']['name_key']] ??= $line;
            }

            $existing = isset($result['data']['name_key'])
                ? PlaceCandidate::where('name_key', $result['data']['name_key'])->first()
                : null;

            if ($result['errors'] !== []) {
                $action   = 'ERROR';
                $hasError = true;
            } elseif ($existing && $existing->path_b_status === 'promoted') {
                $action = 'lewati (sudah dipromosikan)';
            } else {
                $action = $existing ? 'perbarui' : 'buat';
            }

            $report[] = [$line, $name, $action, count($result['warnings'])];
            $parsed[] = compact('line', 'name', 'result', 'existing', 'action');
        }

        $this->table(['Baris', 'Nama', 'Aksi', 'Peringatan'], $report);

        foreach ($parsed as $p) {
            foreach ($p['result']['errors'] as $e) {
                $this->error("Baris {$p['line']} ({$p['name']}): $e");
            }
            if ($this->output->isVerbose()) {
                foreach ($p['result']['warnings'] as $w) {
                    $this->warn("Baris {$p['line']} ({$p['name']}): $w");
                }
            }
        }

        if ($this->option('dry-run')) {
            $this->info('Dry-run: tidak ada yang ditulis. Tambahkan -v untuk melihat semua peringatan.');
            return $hasError ? self::FAILURE : self::SUCCESS;
        }

        $written = 0;

        DB::transaction(function () use ($parsed, &$written) {
            foreach ($parsed as $p) {
                if (! in_array($p['action'], ['buat', 'perbarui'], true)) {
                    continue;
                }

                $this->upsert($p['result']['data'], $p['existing']);
                $written++;
            }
        });

        $this->info("Selesai: {$written} kandidat ditulis. Yang bertanda ERROR dilewati.");
        $this->line('Berikutnya: php artisan candidates:enrich (cari Place ID di Google), lalu candidates:promote --dry-run.');

        return $hasError ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Tulis kandidat. Sel CSV yang kosong atau "Belum Terverifikasi" tidak menghapus data
     * yang sudah ada (misalnya Place ID dari Google), hanya nilai yang terisi yang menimpa.
     */
    private function upsert(array $data, ?PlaceCandidate $existing): void
    {
        $notes = array_filter($data['notes'] ?? [], fn ($v) => $v !== null);
        unset($data['notes']);

        $incoming = array_filter($data, fn ($v) => $v !== null);

        if ($existing) {
            $incoming['notes'] = array_merge($existing->notes ?? [], $notes);
            $existing->update($incoming);
            return;
        }

        $incoming['notes'] = $notes;
        PlaceCandidate::create($incoming);
    }
}
