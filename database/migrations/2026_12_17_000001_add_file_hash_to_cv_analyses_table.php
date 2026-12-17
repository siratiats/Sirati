<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cv_analyses', function (Blueprint $table) {
            $table->string('file_hash', 64)->nullable()->after('original_filename');
            $table->index(['user_id', 'file_hash'], 'cv_analyses_user_file_hash_idx');
        });
    }

    public function down(): void
    {
        Schema::table('cv_analyses', function (Blueprint $table) {
            $table->dropIndex('cv_analyses_user_file_hash_idx');
            $table->dropColumn('file_hash');
        });
    }
};
