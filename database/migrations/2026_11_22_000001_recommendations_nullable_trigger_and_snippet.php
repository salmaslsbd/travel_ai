<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Satu-satunya perubahan database pada batch ini. Tidak menghapus kolom atau data.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recommendations', function (Blueprint $table) {
            // Koordinat boleh kosong: itinerary bisa dibuat tanpa izin GPS (proposal 3.A.1)
            $table->decimal('trigger_lat', 10, 7)->nullable()->change();
            $table->decimal('trigger_lng', 10, 7)->nullable()->change();

            // Alasan rekomendasi dari Gemini (contextual_snippet di ERD proposal)
            $table->text('contextual_snippet')->nullable()->after('context_snapshot');
        });
    }

    public function down(): void
    {
        // Kolom trigger_lat dan trigger_lng sengaja tidak dikembalikan ke NOT NULL
        // karena baris yang dibuat tanpa GPS akan membuat rollback gagal.
        Schema::table('recommendations', function (Blueprint $table) {
            $table->dropColumn('contextual_snippet');
        });
    }
};
