<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('places', function (Blueprint $table) {
            // Keterangan singkat di bawah nama lokasi (misal: "Belanja barang antik & suvenir khas Solo")
            $table->string('activity_summary', 255)->nullable()->after('local_notes');
        });

        Schema::create('place_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained('places')->cascadeOnDelete();
            $table->string('name'); // Misal: "Photobooth", "Workshop Membatik", "Nongkrong & Ngopi"
            $table->text('description')->nullable();
            $table->decimal('price_min', 10, 2)->default(0);
            $table->decimal('price_max', 10, 2)->nullable(); // Diisi jika berupa range harga
            $table->string('price_unit', 50)->nullable(); // Misal: "/sesi", "/orang", "/porsi"
            $table->unsignedInteger('sort_order')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_activities');
        Schema::table('places', function (Blueprint $table) {
            $table->dropColumn('activity_summary');
        });
    }
};