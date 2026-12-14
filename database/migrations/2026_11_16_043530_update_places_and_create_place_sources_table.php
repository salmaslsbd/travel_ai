
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Tambahkan kolom yang belum tersedia di tabel places
        Schema::table('places', function (Blueprint $table) {

            if (!Schema::hasColumn('places', 'data_path')) {
                $table->enum('data_path', ['google', 'curated'])
                    ->default('google')
                    ->after('is_valid');
            }

            if (!Schema::hasColumn('places', 'ticket_price')) {
                $table->decimal('ticket_price', 12, 2)
                    ->default(0.00)
                    ->after('data_path');
            }

            if (!Schema::hasColumn('places', 'avg_meal_cost')) {
                $table->decimal('avg_meal_cost', 12, 2)
                    ->default(0.00)
                    ->after('ticket_price');
            }

            if (!Schema::hasColumn('places', 'price_source')) {
                $table->string('price_source')
                    ->nullable()
                    ->after('avg_meal_cost');
            }

            if (!Schema::hasColumn('places', 'hours_source')) {
                $table->string('hours_source')
                    ->nullable()
                    ->after('price_source');
            }

            if (!Schema::hasColumn('places', 'source_count')) {
                $table->integer('source_count')
                    ->default(1)
                    ->after('hours_source');
            }

            if (!Schema::hasColumn('places', 'confidence')) {
                $table->decimal('confidence', 3, 2)
                    ->default(1.00)
                    ->after('source_count');
            }

            if (!Schema::hasColumn('places', 'is_top_destination')) {
                $table->boolean('is_top_destination')
                    ->default(false)
                    ->after('confidence');
            }

            if (!Schema::hasColumn('places', 'is_hidden_gem')) {
                $table->boolean('is_hidden_gem')
                    ->default(false)
                    ->after('is_top_destination');
            }

            if (!Schema::hasColumn('places', 'local_notes')) {
                $table->text('local_notes')
                    ->nullable()
                    ->after('is_hidden_gem');
            }
        });

        // 2. Buat tabel place_sources jika belum tersedia
        if (!Schema::hasTable('place_sources')) {
            Schema::create('place_sources', function (Blueprint $table) {
                $table->id();

                $table->foreignId('place_id')
                    ->constrained('places')
                    ->onDelete('cascade');

                $table->enum('source_type', [
                    'Google Places API',
                    'OpenStreetMap',
                    'official_portal',
                    'venue_operator',
                    'field_survey',
                    'Wikidata',
                    'local_media',
                    'manual_seed'
                ]);

                $table->string('attribute_provided')->nullable();
                $table->text('source_detail')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Hapus tabel place_sources
        Schema::dropIfExists('place_sources');

        // Hapus kolom tambahan dari tabel places
        $columns = [
            'data_path',
            'ticket_price',
            'avg_meal_cost',
            'price_source',
            'hours_source',
            'source_count',
            'confidence',
            'is_top_destination',
            'is_hidden_gem',
            'local_notes'
        ];

        foreach ($columns as $column) {
            if (Schema::hasColumn('places', $column)) {
                Schema::table('places', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
