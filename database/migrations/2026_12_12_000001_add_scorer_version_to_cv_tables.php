<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cv_analyses') && ! Schema::hasColumn('cv_analyses', 'scorer_version')) {
            Schema::table('cv_analyses', function (Blueprint $table): void {
                $table->string('scorer_version', 16)->nullable()->after('grade');
            });
        }

        if (Schema::hasTable('generated_cvs') && ! Schema::hasColumn('generated_cvs', 'scorer_version')) {
            Schema::table('generated_cvs', function (Blueprint $table): void {
                $table->string('scorer_version', 16)->nullable()->after('grade');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cv_analyses') && Schema::hasColumn('cv_analyses', 'scorer_version')) {
            Schema::table('cv_analyses', function (Blueprint $table): void {
                $table->dropColumn('scorer_version');
            });
        }

        if (Schema::hasTable('generated_cvs') && Schema::hasColumn('generated_cvs', 'scorer_version')) {
            Schema::table('generated_cvs', function (Blueprint $table): void {
                $table->dropColumn('scorer_version');
            });
        }
    }
};
