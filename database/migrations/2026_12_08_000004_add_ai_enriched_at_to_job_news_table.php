<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('job_news') || Schema::hasColumn('job_news', 'ai_enriched_at')) {
            return;
        }

        Schema::table('job_news', function (Blueprint $table) {
            $table->timestamp('ai_enriched_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('job_news') || ! Schema::hasColumn('job_news', 'ai_enriched_at')) {
            return;
        }

        Schema::table('job_news', function (Blueprint $table) {
            $table->dropColumn('ai_enriched_at');
        });
    }
};
