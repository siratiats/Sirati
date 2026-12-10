<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cities', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name_ar', 120);
            $table->string('name_en', 120);
            $table->string('region', 32)->index();
            $table->string('province_ar', 120)->nullable();
            $table->string('province_en', 120)->nullable();
            $table->json('synonyms')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->string('city_code', 64)->nullable()->after('location')->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['city_code']);
            $table->dropColumn('city_code');
        });

        Schema::dropIfExists('cities');
    }
};
