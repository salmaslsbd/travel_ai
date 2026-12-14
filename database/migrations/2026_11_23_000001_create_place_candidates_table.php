<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Tabel baru untuk tahap staging hidden gem (Jalur B). Tidak mengubah tabel lain.
// Kandidat tidak dibaca sistem rekomendasi. Hanya yang lolos promosi yang masuk ke tabel places.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('place_candidates', function (Blueprint $table) {
            $table->id();

            // Identitas
            $table->string('name_key')->unique();          // kunci unik dari nama, untuk import berulang
            $table->string('name');
            $table->string('category_csv', 60)->nullable(); // kategori asli di CSV (Kuliner, Atraksi Wisata)
            $table->string('subcategory')->nullable();
            $table->string('district', 100)->nullable();
            $table->string('address')->nullable();

            // Data Google (kosong sampai diverifikasi)
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('google_place_id')->nullable()->unique();
            $table->decimal('google_rating', 2, 1)->nullable();
            $table->unsignedInteger('google_review_count')->nullable();
            $table->text('google_maps_url')->nullable();
            $table->text('official_site')->nullable();

            // Harga: min, maks, kategori adalah referensi riset. ticket_price dan avg_meal_cost hasil survei lapangan.
            $table->decimal('price_min', 12, 2)->nullable();
            $table->decimal('price_max', 12, 2)->nullable();
            $table->string('price_category', 60)->nullable();
            $table->decimal('ticket_price', 12, 2)->nullable();
            $table->decimal('avg_meal_cost', 12, 2)->nullable();

            // Jam operasional: teks asli dan hasil urai terstruktur
            $table->text('opening_hours_text')->nullable();
            $table->json('opening_hours')->nullable();

            // Verifikasi
            $table->string('hours_verification', 20)->default('unverified'); // unverified, partial, verified
            $table->string('price_verification', 20)->default('unverified');
            $table->text('verification_note')->nullable();
            $table->date('verified_at')->nullable();                         // tanggal survei lapangan

            // Sumber informasi
            $table->text('source_1_url')->nullable();
            $table->string('source_1_type', 30)->nullable();
            $table->text('source_2_url')->nullable();
            $table->string('source_2_type', 30)->nullable();

            // Syarat Jalur B
            $table->boolean('is_top_destination')->nullable();  // null = belum diperiksa terhadap data BPS
            $table->decimal('confidence', 3, 2)->nullable();

            // Catatan kualitatif riset dan jejak
            $table->json('notes')->nullable();
            $table->json('match_suggestions')->nullable();      // saran Place ID dari Google, menunggu konfirmasi
            $table->json('raw_row')->nullable();                // baris CSV asli, supaya tidak ada informasi yang hilang
            $table->date('collected_at')->nullable();

            // Status dan hasil promosi
            $table->string('path_b_status', 20)->default('needs_verification'); // needs_verification, promoted
            $table->unsignedBigInteger('promoted_place_id')->nullable();
            $table->foreign('promoted_place_id')->references('id')->on('places')->nullOnDelete();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_candidates');
    }
};
