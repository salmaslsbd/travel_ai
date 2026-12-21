<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hallucination_runs', function (Blueprint $table) {
            $table->id();
            $table->string('prompt_code', 10)->index();
            $table->enum('condition', ['A', 'B', 'C'])->index();
            $table->unsignedTinyInteger('run_number');
            $table->unsignedTinyInteger('duration_days');
            $table->json('preferences');
            $table->text('prompt_text');
            $table->decimal('total_budget', 12, 2);
            $table->decimal('estimated_total', 12, 2)->default(0);
            $table->boolean('budget_compliant')->default(false);
            $table->boolean('route_feasible')->default(true);
            $table->string('validation_status', 30)->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->longText('raw_response')->nullable();
            $table->timestamps();
        });

        Schema::create('hallucination_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('hallucination_runs')->cascadeOnDelete();
            $table->unsignedTinyInteger('day_number');
            $table->string('time_slot', 20)->nullable();
            $table->unsignedBigInteger('place_id')->nullable();
            $table->string('place_name');
            $table->string('category', 50)->nullable();
            $table->string('address')->nullable();
            $table->text('reason')->nullable();
            $table->decimal('estimated_cost', 12, 2)->default(0);
            $table->decimal('db_reference_cost', 12, 2)->nullable();
            $table->boolean('h1_unverifiable')->default(false);
            $table->boolean('h2_wrong_attr')->default(false);
            $table->boolean('h3_wrong_price')->default(false);
            $table->boolean('h4_impossible_sched')->default(false);
            $table->boolean('h5_unsupported_claim')->default(false);
            $table->boolean('h6_wrong_history')->default(false);
            $table->text('auto_notes')->nullable();
            $table->boolean('manual_verified')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hallucination_items');
        Schema::dropIfExists('hallucination_runs');
    }
};