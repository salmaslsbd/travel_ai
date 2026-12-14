<?php
// app/Console/Commands/SurveyTemplate.php
namespace App\Console\Commands;

use App\Models\Place;
use Illuminate\Console\Command;

class SurveyTemplate extends Command
{
    protected $signature = 'places:survey-template
        {--out= : Path file CSV keluaran (bawaan storage/app/template_survei.csv)}
        {--all : Sertakan juga tempat yang harganya sudah terisi}';

    protected $description = 'Buat template CSV survei lapangan (harga dan jam) untuk tempat nyata yang datanya masih kosong';

    public function handle(): int
    {
        $costFields = config('rag.cost_fields');

        // Hanya tempat valid nyata: data manual_seed tidak ikut karena bukan data penelitian
        $places = Place::where('is_valid', true)
            ->whereDoesntHave('sources', fn ($s) => $s->where('source', 'manual_seed'))
            ->orderBy('category')->orderBy('name')
            ->get()
            ->filter(function (Place $p) use ($costFields) {
                if ($this->option('all')) {
                    return true;
                }

                $field = $costFields[$p->category] ?? null;

                return ($field !== null && $p->{$field} === null) || empty($p->opening_hours);
            });

        if ($places->isEmpty()) {
            $this->warn('Tidak ada tempat nyata yang perlu disurvei. Jalankan places:seed lebih dulu (butuh billing Google).');
            return self::SUCCESS;
        }

        $path = $this->option('out') ?: storage_path('app/template_survei.csv');
        $out  = fopen($path, 'wb');

        // BOM agar Excel membaca huruf UTF-8 dengan benar
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, [
            'google_place_id', 'nama', 'kategori', 'alamat', 'kolom_harga',
            'ticket_price', 'avg_meal_cost',
            'jam_default', 'jam_sen', 'jam_sel', 'jam_rab', 'jam_kam', 'jam_jum', 'jam_sab', 'jam_min',
            'tanggal_survei', 'catatan',
        ], ',', '"', '\\');

        foreach ($places as $p) {
            fputcsv($out, [
                $p->google_place_id, $p->name, $p->category, $p->address,
                $costFields[$p->category] ?? '(tidak ada komponen biaya)',
                $p->ticket_price, $p->avg_meal_cost,
                '', '', '', '', '', '', '', '', '', '',
            ], ',', '"', '\\');
        }

        fclose($out);

        $this->info($places->count() . " tempat ditulis ke: {$path}");
        $this->line('Isi hasil survei: harga angka rupiah, jam seperti 08:00-17:00 (beberapa rentang dipisah ;), "tutup", atau "24 jam".');
        $this->line('Kolom tanggal_survei wajib (YYYY-MM-DD). Lalu: php artisan places:import-survey {file} --dry-run');

        return self::SUCCESS;
    }
}
