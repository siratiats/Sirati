<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('generated_cvs', 'edit_backup')) {
            Schema::table('generated_cvs', function (Blueprint $table): void {
                // Form fields that match the stored document while an AI edit is pending.
                $table->json('edit_backup')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('generated_cvs', 'edit_backup')) {
            Schema::table('generated_cvs', function (Blueprint $table): void {
                $table->dropColumn('edit_backup');
            });
        }
    }
};
