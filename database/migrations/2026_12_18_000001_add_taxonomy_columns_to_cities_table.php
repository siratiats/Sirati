<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cities')) {
            Schema::create('cities', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 64)->unique();
                $table->string('slug', 64)->unique();
                $table->string('name_ar', 120);
                $table->string('name_en', 120);
                $table->string('region', 32)->default('other')->index();
                $table->string('region_slug', 64)->nullable()->index();
                $table->string('metro_slug', 64)->nullable()->index();
                $table->string('province_ar', 120)->nullable();
                $table->string('province_en', 120)->nullable();
                $table->json('synonyms')->nullable();
                $table->json('aliases')->nullable();
                $table->unsignedSmallInteger('sort_weight')->default(100);
                $table->boolean('is_active')->default(true)->index();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
            });

            return;
        }

        Schema::table('cities', function (Blueprint $table): void {
            if (! Schema::hasColumn('cities', 'slug')) {
                $table->string('slug', 64)->nullable()->unique()->after('code');
            }
            if (! Schema::hasColumn('cities', 'region_slug')) {
                $table->string('region_slug', 64)->nullable()->index()->after('region');
            }
            if (! Schema::hasColumn('cities', 'metro_slug')) {
                $table->string('metro_slug', 64)->nullable()->index()->after('region_slug');
            }
            if (! Schema::hasColumn('cities', 'aliases')) {
                $table->json('aliases')->nullable()->after('synonyms');
            }
            if (! Schema::hasColumn('cities', 'sort_weight')) {
                $table->unsignedSmallInteger('sort_weight')->default(100)->after('aliases');
            }
        });

        DB::table('cities')
            ->whereNull('slug')
            ->update(['slug' => DB::raw('code')]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('cities')) {
            return;
        }

        Schema::table('cities', function (Blueprint $table): void {
            if (Schema::hasColumn('cities', 'slug')) {
                $table->dropUnique(['slug']);
                $table->dropColumn('slug');
            }
            if (Schema::hasColumn('cities', 'region_slug')) {
                $table->dropIndex(['region_slug']);
                $table->dropColumn('region_slug');
            }
            if (Schema::hasColumn('cities', 'metro_slug')) {
                $table->dropIndex(['metro_slug']);
                $table->dropColumn('metro_slug');
            }
            if (Schema::hasColumn('cities', 'aliases')) {
                $table->dropColumn('aliases');
            }
            if (Schema::hasColumn('cities', 'sort_weight')) {
                $table->dropColumn('sort_weight');
            }
        });
    }
};
