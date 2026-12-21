<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const USERS_EMAIL_LOWER_INDEX = 'users_email_lower_idx';

    private const GENERATED_CVS_INDEX = 'generated_cvs_user_updated_id_idx';

    private const JOB_NEWS_INDEX = 'job_news_pub_published_id_idx';

    private const MOBILE_NOTIFICATIONS_INDEX = 'mobile_notifications_user_read_created_idx';

    public function up(): void
    {
        if (Schema::hasTable('users') && $this->supportsMysqlFunctionalIndexes()) {
            if (! $this->mysqlIndexExists('users', self::USERS_EMAIL_LOWER_INDEX)) {
                DB::statement('CREATE INDEX '.self::USERS_EMAIL_LOWER_INDEX.' ON `users` ((LOWER(`email`)))');
            }
        }

        if (Schema::hasTable('generated_cvs') && ! Schema::hasIndex('generated_cvs', self::GENERATED_CVS_INDEX)) {
            Schema::table('generated_cvs', function (Blueprint $table): void {
                $table->index(['user_id', 'updated_at', 'id'], self::GENERATED_CVS_INDEX);
            });
        }

        if (Schema::hasTable('job_news') && ! Schema::hasIndex('job_news', self::JOB_NEWS_INDEX)) {
            Schema::table('job_news', function (Blueprint $table): void {
                $table->index(['is_published', 'published_at', 'id'], self::JOB_NEWS_INDEX);
            });
        }

        // Note: vault_files already has vault_files_user_folder_created_idx
        // on (user_id, folder_id, created_at) which covers (user_id, folder_id)
        // as a leftmost prefix. vault_folders already has vault_folders_user_sort_idx
        // on (user_id, sort_order), which in InnoDB implicitly includes PK `id`.
        // mobile_notifications has no composite index on (user_id, read_at, created_at).
        if (Schema::hasTable('mobile_notifications') && ! Schema::hasIndex('mobile_notifications', self::MOBILE_NOTIFICATIONS_INDEX)) {
            Schema::table('mobile_notifications', function (Blueprint $table): void {
                $table->index(['user_id', 'read_at', 'created_at'], self::MOBILE_NOTIFICATIONS_INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && DB::getDriverName() === 'mysql') {
            if ($this->mysqlIndexExists('users', self::USERS_EMAIL_LOWER_INDEX)) {
                DB::statement('DROP INDEX '.self::USERS_EMAIL_LOWER_INDEX.' ON `users`');
            }
        }

        if (Schema::hasTable('generated_cvs') && Schema::hasIndex('generated_cvs', self::GENERATED_CVS_INDEX)) {
            Schema::table('generated_cvs', function (Blueprint $table): void {
                $table->dropIndex(self::GENERATED_CVS_INDEX);
            });
        }

        if (Schema::hasTable('job_news') && Schema::hasIndex('job_news', self::JOB_NEWS_INDEX)) {
            Schema::table('job_news', function (Blueprint $table): void {
                $table->dropIndex(self::JOB_NEWS_INDEX);
            });
        }

        if (Schema::hasTable('mobile_notifications') && Schema::hasIndex('mobile_notifications', self::MOBILE_NOTIFICATIONS_INDEX)) {
            Schema::table('mobile_notifications', function (Blueprint $table): void {
                $table->dropIndex(self::MOBILE_NOTIFICATIONS_INDEX);
            });
        }
    }

    private function supportsMysqlFunctionalIndexes(): bool
    {
        if (DB::getDriverName() !== 'mysql') {
            return false;
        }

        $row = DB::selectOne('SELECT VERSION() AS version');
        $version = is_object($row) && isset($row->version) ? (string) $row->version : '';

        if ($version === '' || str_contains(strtolower($version), 'mariadb')) {
            return false;
        }

        if (preg_match('/^(\d+\.\d+\.\d+)/', $version, $matches) !== 1) {
            return false;
        }

        return version_compare($matches[1], '8.0.13', '>=');
    }

    private function mysqlIndexExists(string $table, string $indexName): bool
    {
        $row = DB::selectOne(
            'SELECT COUNT(*) AS cnt FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
            [$table, $indexName]
        );

        return is_object($row) && (int) ($row->cnt ?? 0) > 0;
    }
};
