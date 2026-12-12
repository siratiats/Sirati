<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('generated_cvs') && ! Schema::hasColumn('generated_cvs', 'source_analysis_id')) {
            Schema::table('generated_cvs', function (Blueprint $table): void {
                $table->foreignId('source_analysis_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('cv_analyses')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('generated_cvs') && Schema::hasColumn('generated_cvs', 'source_analysis_id')) {
            try {
                Schema::table('generated_cvs', function (Blueprint $table): void {
                    $table->dropForeign(['source_analysis_id']);
                });
            } catch (Throwable) {
                // SQLite or environments without named FK constraint
            }

            Schema::table('generated_cvs', function (Blueprint $table): void {
                $table->dropColumn('source_analysis_id');
            });
        }
    }
};
