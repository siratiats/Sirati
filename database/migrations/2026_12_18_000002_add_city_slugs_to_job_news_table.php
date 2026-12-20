<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_news', function (Blueprint $table): void {
            if (! Schema::hasColumn('job_news', 'city_raw')) {
                $table->string('city_raw')->nullable()->after('city');
            }
            if (! Schema::hasColumn('job_news', 'city_slugs')) {
                $table->json('city_slugs')->nullable()->after('city_raw');
            }
        });
    }

    public function down(): void
    {
        Schema::table('job_news', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['city_slugs', 'city_raw'],
                static fn (string $col): bool => Schema::hasColumn('job_news', $col),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
