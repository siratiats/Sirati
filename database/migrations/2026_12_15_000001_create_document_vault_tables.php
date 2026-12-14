<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vault_folders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('icon', 40)->default('folder');
            $table->string('color', 24)->default('teal');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'sort_order'], 'vault_folders_user_sort_idx');
        });

        Schema::create('vault_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('folder_id')->constrained('vault_folders')->cascadeOnDelete();
            $table->string('display_name', 160);
            $table->string('original_filename', 255);
            $table->string('disk', 32)->default('vault_local');
            $table->string('storage_path', 255);
            $table->string('mime_type', 100);
            $table->string('extension', 16);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('source', 16)->default('upload'); // upload | scan
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'folder_id', 'created_at'], 'vault_files_user_folder_created_idx');
            $table->index(['user_id', 'size_bytes'], 'vault_files_user_size_idx');
            $table->unique(['user_id', 'idempotency_key'], 'vault_files_user_idempotency_unique');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('vault_frozen_since')->nullable()->after('admin_plan_id');
            $table->timestamp('vault_delete_after')->nullable()->after('vault_frozen_since');
            $table->timestamp('vault_warned_30d_at')->nullable()->after('vault_delete_after');
            $table->timestamp('vault_warned_7d_at')->nullable()->after('vault_warned_30d_at');

            $table->index('vault_delete_after', 'users_vault_delete_after_idx');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex('users_vault_delete_after_idx');
            $table->dropColumn([
                'vault_frozen_since',
                'vault_delete_after',
                'vault_warned_30d_at',
                'vault_warned_7d_at',
            ]);
        });

        Schema::dropIfExists('vault_files');
        Schema::dropIfExists('vault_folders');
    }
};
