<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MergeDuplicatePlaces extends Command
{
    protected $signature = 'places:merge-duplicates
        {--apply : Terapkan perubahan ke database (tanpa flag ini hanya simulasi)}';

    protected $description = 'Gabungkan ID ChIJ/jam buka/sumber ke hotel kurasi aktif, nonaktifkan duplikat #1, dan salin sub-aktivitas #2 -> #75';

    // [curated_id (valid=1), google_id (valid=0)]
    private const HOTEL_PAIRS = [
        [11, 627],  // The Sunan Hotel Solo
        [842, 690], // Loji Hotel Solo
        [843, 371], // Favehotel Manahan Solo
        [844, 632], // Grand HAP Hotel Solo
        [845, 460], // Adhiwangsa Hotel & Convention Hall Solo
        [846, 647], // Solia Yosodipuro Solo
        [847, 629], // Solia Zigna Kampung Batik Laweyan
        [848, 628], // Swiss-Belinn Saripetojo Solo
        [849, 651], // Sahid Jaya Solo
        [851, 372], // Harris Hotel & Conventions Solo
        [852, 644], // The Royal Surakarta Heritage
    ];

    private const NOVOTEL_CURATED_ID = 642;
    private const NOVOTEL_CHIJ = 'ChIJdxIsgYcWei4RhTT8TC0P8Gk';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $this->info($apply
            ? 'Menjalankan penggabungan duplikat (MENULIS ke database)...'
            : 'Mode SIMULASI (belum mengubah database). Tambahkan --apply untuk menyimpan.');

        $runner = function () use ($apply) {
            $this->newLine();
            $this->line('--- 1. Transfer ChIJ + jam buka + place_sources (11 hotel curated <- google) ---');
            foreach (self::HOTEL_PAIRS as [$curatedId, $googleId]) {
                $this->transferHotel($curatedId, $googleId, $apply);
            }

            $this->newLine();
            $this->line('--- 2. Pasang ChIJ langsung ke #642 Novotel Solo ---');
            $this->assignNovotel($apply);

            $this->newLine();
            $this->line('--- 3. Nonaktifkan duplikat aktif #1 Keraton Surakarta (pakai #78) ---');
            $this->deactivateKeratonDuplicate($apply);

            $this->newLine();
            $this->line('--- 4. Salin place_activities dari #2 -> #75 Pura Mangkunegaran ---');
            $this->copyMangkunegaranActivities($apply);
        };

        if ($apply) {
            DB::transaction($runner);
        } else {
            $runner();
        }

        $this->newLine();
        $this->info($apply
            ? 'Selesai! Semua perubahan sudah tersimpan dalam satu transaksi database.'
            : 'Simulasi selesai. Jika semua baris terlihat aman, jalankan: php artisan places:merge-duplicates --apply');

        return self::SUCCESS;
    }

    private function transferHotel(int $curatedId, int $googleId, bool $apply): void
    {
        $curated = DB::table('places')->where('id', $curatedId)->first();
        $google = DB::table('places')->where('id', $googleId)->first();

        if (! $curated || ! $google) {
            $this->warn("[LEWATI] Pasangan #{$curatedId} / #{$googleId} tidak ditemukan lengkap.");
            return;
        }

        if (is_string($curated->google_place_id) && str_starts_with($curated->google_place_id, 'ChIJ')) {
            $this->line("[SUDAH BERES] #{$curatedId} {$curated->name} sudah pakai {$curated->google_place_id}");
            return;
        }

        if (! is_string($google->google_place_id) || ! str_starts_with($google->google_place_id, 'ChIJ')) {
            $this->warn("[LEWATI] #{$googleId} ({$google->name}) tidak memegang ID ChIJ ({$google->google_place_id}).");
            return;
        }

        $chij = $google->google_place_id;
        $copyHours = $this->isEmptyHours($curated->opening_hours) && ! $this->isEmptyHours($google->opening_hours);

        $googleSources = DB::table('place_sources')->where('place_id', $googleId)->get();
        $movableSourceIds = [];
        foreach ($googleSources as $src) {
            $exists = DB::table('place_sources')
                ->where('place_id', $curatedId)
                ->where('source', $src->source)
                ->where(function ($q) use ($src) {
                    if ($src->source_ref === null) {
                        $q->whereNull('source_ref');
                    } else {
                        $q->where('source_ref', $src->source_ref);
                    }
                })
                ->exists();

            if (! $exists) {
                $movableSourceIds[] = $src->id;
            }
        }

        $this->line(sprintf(
            '[%s] #%d %s <- #%d (%s) | jam_buka=%s | pindah_source=%d',
            $apply ? 'OK' : 'RENCANA',
            $curatedId,
            $curated->name,
            $googleId,
            $chij,
            $copyHours ? 'salin' : 'tetap',
            count($movableSourceIds)
        ));

        if (! $apply) {
            return;
        }

        // Kosongkan dulu ChIJ di baris google agar tidak bentrok UNIQUE index
        DB::table('places')
            ->where('id', $googleId)
            ->update(['google_place_id' => "merged_into_{$curatedId}"]);

        $updates = ['google_place_id' => $chij];
        if ($copyHours) {
            $updates['opening_hours'] = $google->opening_hours;
            $updates['hours_source'] = $google->hours_source;
        }

        DB::table('places')->where('id', $curatedId)->update($updates);

        if ($movableSourceIds !== []) {
            DB::table('place_sources')
                ->whereIn('id', $movableSourceIds)
                ->update(['place_id' => $curatedId]);

            $actualSources = DB::table('place_sources')->where('place_id', $curatedId)->count();
            if ($actualSources > (int) $curated->source_count) {
                DB::table('places')
                    ->where('id', $curatedId)
                    ->update(['source_count' => $actualSources]);
            }
        }
    }

    private function assignNovotel(bool $apply): void
    {
        $novotel = DB::table('places')->where('id', self::NOVOTEL_CURATED_ID)->first();
        if (! $novotel) {
            $this->warn('[LEWATI] #642 tidak ditemukan.');
            return;
        }

        if ($novotel->google_place_id === self::NOVOTEL_CHIJ) {
            $this->line('[SUDAH BERES] #642 Novotel Solo sudah memakai ' . self::NOVOTEL_CHIJ);
            return;
        }

        $conflict = DB::table('places')
            ->where('google_place_id', self::NOVOTEL_CHIJ)
            ->where('id', '!=', self::NOVOTEL_CURATED_ID)
            ->first(['id', 'name']);

        if ($conflict) {
            $this->warn("[BENTROK] " . self::NOVOTEL_CHIJ . " sudah dipakai #{$conflict->id} {$conflict->name}");
            return;
        }

        $this->line(sprintf(
            '[%s] #%d %s -> %s',
            $apply ? 'OK' : 'RENCANA',
            self::NOVOTEL_CURATED_ID,
            $novotel->name,
            self::NOVOTEL_CHIJ
        ));

        if ($apply) {
            DB::table('places')
                ->where('id', self::NOVOTEL_CURATED_ID)
                ->update(['google_place_id' => self::NOVOTEL_CHIJ]);
        }
    }

    private function deactivateKeratonDuplicate(bool $apply): void
    {
        $p1 = DB::table('places')->where('id', 1)->first(['id', 'name', 'is_valid']);
        $p78 = DB::table('places')->where('id', 78)->first(['id', 'name', 'is_valid', 'google_place_id']);

        if (! $p1 || ! $p78) {
            $this->warn('[LEWATI] #1 atau #78 tidak ditemukan.');
            return;
        }

        if (! $p78->is_valid || ! str_starts_with((string) $p78->google_place_id, 'ChIJ')) {
            $this->warn('[LEWATI] #78 tidak aktif atau tidak memiliki ID ChIJ.');
            return;
        }

        if (! $p1->is_valid) {
            $this->line('[SUDAH BERES] #1 Keraton Surakarta sudah is_valid=0.');
            return;
        }

        $this->line(sprintf('[%s] Set #1 %s menjadi is_valid=0 (pakai #78 %s)', $apply ? 'OK' : 'RENCANA', $p1->name, $p78->google_place_id));

        if ($apply) {
            DB::table('places')->where('id', 1)->update(['is_valid' => 0]);
        }
    }

    private function copyMangkunegaranActivities(bool $apply): void
    {
        $existing75 = DB::table('place_activities')->where('place_id', 75)->count();
        if ($existing75 > 0) {
            $this->line("[SUDAH BERES] #75 Pura Mangkunegaran sudah punya {$existing75} place_activities.");
            return;
        }

        $rows = DB::table('place_activities')->where('place_id', 2)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            $this->warn('[LEWATI] #2 tidak punya place_activities.');
            return;
        }

        $this->line(sprintf('[%s] Salin %d place_activities dari #2 -> #75', $apply ? 'OK' : 'RENCANA', $rows->count()));

        if (! $apply) {
            return;
        }

        foreach ($rows as $row) {
            $data = (array) $row;
            unset($data['id']);
            $data['place_id'] = 75;
            DB::table('place_activities')->insert($data);
        }
    }

    private function isEmptyHours(mixed $value): bool
    {
        return $value === null || $value === '' || $value === 'null' || $value === '[]' || $value === '{}';
    }
}