<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cv_creations')) {
            if (! Schema::hasColumn('cv_creations', 'generated_cv_id')) {
                Schema::table('cv_creations', function (Blueprint $table): void {
                    // Intentionally un-constrained so deleting a CV never removes or cascades its creation log.
                    $table->unsignedBigInteger('generated_cv_id')->nullable()->index()->after('user_id');
                });
            }

            if (! Schema::hasColumn('cv_creations', 'refunded_at')) {
                Schema::table('cv_creations', function (Blueprint $table): void {
                    $table->timestamp('refunded_at')->nullable()->after('generated_cv_id');
                });
            }
        }

        if (! Schema::hasTable('cv_edit_regenerations')) {
            Schema::create('cv_edit_regenerations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('generated_cv_id')->nullable()->index();
                $table->timestamp('refunded_at')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cv_edit_regenerations');

        if (Schema::hasTable('cv_creations')) {
            if (Schema::hasColumn('cv_creations', 'generated_cv_id')) {
                Schema::table('cv_creations', function (Blueprint $table): void {
                    $table->dropIndex(['generated_cv_id']);
                    $table->dropColumn('generated_cv_id');
                });
            }

            if (Schema::hasColumn('cv_creations', 'refunded_at')) {
                Schema::table('cv_creations', function (Blueprint $table): void {
                    $table->dropColumn('refunded_at');
                });
            }
        }
    }
};
