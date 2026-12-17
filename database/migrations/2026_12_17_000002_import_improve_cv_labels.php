<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    public function up(): void
    {
        // Imports the "حسّن سيرتك" (Improve Your CV) and updated Premium labels
        // so the remote i18n catalog and Admin Labels stay 100% aligned with the
        // mobile app without overwriting admin-published edits.
        $exitCode = Artisan::call('i18n:import-arb');
        if ($exitCode !== 0) {
            throw new RuntimeException(
                "i18n:import-arb failed with exit code {$exitCode}: ".trim(Artisan::output())
            );
        }
    }

    public function down(): void
    {
        //
    }
};
