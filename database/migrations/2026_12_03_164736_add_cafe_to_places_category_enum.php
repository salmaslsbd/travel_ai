<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE places MODIFY COLUMN category ENUM('tourist_attraction','restaurant','lodging','shopping_mall','cafe') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE places MODIFY COLUMN category ENUM('tourist_attraction','restaurant','lodging','shopping_mall') NOT NULL");
    }
};