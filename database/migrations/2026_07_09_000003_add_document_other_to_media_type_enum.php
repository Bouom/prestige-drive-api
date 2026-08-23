<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE media MODIFY media_type ENUM('image', 'video', 'audio', 'document', 'other') NOT NULL DEFAULT 'other'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE media MODIFY media_type ENUM('image', 'video', 'audio') NOT NULL");
    }
};
