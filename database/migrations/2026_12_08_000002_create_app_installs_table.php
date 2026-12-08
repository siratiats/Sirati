<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_installs')) {
            Schema::create('app_installs', function (Blueprint $table) {
                $table->id();
                $table->string('install_id', 64)->unique();
                $table->string('platform', 20)->index();
                $table->string('app_version', 40)->nullable();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('source', 40)->default('app_launch');
                $table->timestamps();

                $table->index(['platform', 'created_at']);
                $table->index('created_at');
            });
        }

        // Backfill historical installs from distinct device_id rows in user_fcm_tokens
        // so existing iOS/Android users are represented immediately.
        if (Schema::hasTable('user_fcm_tokens')) {
            $rows = DB::table('user_fcm_tokens')
                ->selectRaw('device_id, MIN(platform) as platform, MIN(app_version) as app_version, MIN(user_id) as user_id, MIN(created_at) as first_seen_at')
                ->whereNotNull('device_id')
                ->where('device_id', '!=', '')
                ->whereIn('platform', ['ios', 'android'])
                ->groupBy('device_id')
                ->get();

            foreach ($rows as $row) {
                $installId = substr((string) $row->device_id, 0, 64);
                $timestamp = $row->first_seen_at ?: now();

                DB::table('app_installs')->insertOrIgnore([
                    'install_id' => $installId,
                    'platform' => (string) $row->platform,
                    'app_version' => $row->app_version ? substr((string) $row->app_version, 0, 40) : null,
                    'user_id' => $row->user_id,
                    'source' => 'fcm_backfill',
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_installs');
    }
};
