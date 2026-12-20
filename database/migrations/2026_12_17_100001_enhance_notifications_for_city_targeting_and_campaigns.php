<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notification_preferences')) {
            Schema::table('notification_preferences', function (Blueprint $table): void {
                if (! Schema::hasColumn('notification_preferences', 'preferred_city')) {
                    $table->string('preferred_city', 64)->nullable()->index();
                }
                if (! Schema::hasColumn('notification_preferences', 'city_digest_enabled')) {
                    $table->boolean('city_digest_enabled')->default(true);
                }
                if (! Schema::hasColumn('notification_preferences', 'general_tips_enabled')) {
                    $table->boolean('general_tips_enabled')->default(true);
                }
                if (! Schema::hasColumn('notification_preferences', 'consecutive_unopened')) {
                    $table->unsignedSmallInteger('consecutive_unopened')->default(0);
                }
                if (! Schema::hasColumn('notification_preferences', 'backoff_level')) {
                    $table->unsignedTinyInteger('backoff_level')->default(0);
                }
            });
        }

        if (Schema::hasTable('notification_decisions')) {
            Schema::table('notification_decisions', function (Blueprint $table): void {
                if (! Schema::hasColumn('notification_decisions', 'source')) {
                    $table->string('source', 32)->default('planner')->index();
                }
                if (! Schema::hasColumn('notification_decisions', 'opened_at')) {
                    $table->timestamp('opened_at')->nullable();
                }
                if (! Schema::hasColumn('notification_decisions', 'campaign_id')) {
                    $table->unsignedBigInteger('campaign_id')->nullable()->index();
                }
            });
        }

        if (! Schema::hasTable('notification_campaigns')) {
            Schema::create('notification_campaigns', function (Blueprint $table): void {
                $table->id();
                $table->string('title')->default('');
                $table->text('body')->nullable();
                $table->string('title_ar')->nullable();
                $table->string('title_en')->nullable();
                $table->text('body_ar')->nullable();
                $table->text('body_en')->nullable();
                $table->string('type', 60)->default('info');
                $table->string('action_type', 60)->nullable();
                $table->string('action_url')->nullable();
                $table->string('audience', 40)->default('all');
                $table->string('target_city', 64)->nullable()->index();
                $table->string('target_language', 8)->nullable()->index();
                $table->string('target_segment', 40)->default('all');
                $table->string('deep_link_type', 40)->default('jobs');
                $table->json('deep_link_payload')->nullable();
                $table->boolean('urgent_bypass_quiet_hours')->default(false);
                $table->string('sent_by')->nullable();
                $table->unsignedInteger('recipients_queued')->default(0);
                $table->unsignedInteger('delivered')->default(0);
                $table->unsignedInteger('failed')->default(0);
                $table->unsignedInteger('chunks_total')->default(0);
                $table->unsignedInteger('chunks_completed')->default(0);
                $table->unsignedInteger('sent_count')->default(0);
                $table->unsignedInteger('skipped_count')->default(0);
                $table->unsignedInteger('opened_count')->default(0);
                $table->string('status', 20)->default('draft')->index();
                $table->timestamp('scheduled_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable()->index();
                $table->timestamps();
            });
        } else {
            Schema::table('notification_campaigns', function (Blueprint $table): void {
                if (! Schema::hasColumn('notification_campaigns', 'title_ar')) {
                    $table->string('title_ar')->nullable();
                }
                if (! Schema::hasColumn('notification_campaigns', 'title_en')) {
                    $table->string('title_en')->nullable();
                }
                if (! Schema::hasColumn('notification_campaigns', 'body_ar')) {
                    $table->text('body_ar')->nullable();
                }
                if (! Schema::hasColumn('notification_campaigns', 'body_en')) {
                    $table->text('body_en')->nullable();
                }
                if (! Schema::hasColumn('notification_campaigns', 'target_city')) {
                    $table->string('target_city', 64)->nullable()->index();
                }
                if (! Schema::hasColumn('notification_campaigns', 'target_language')) {
                    $table->string('target_language', 8)->nullable()->index();
                }
                if (! Schema::hasColumn('notification_campaigns', 'target_segment')) {
                    $table->string('target_segment', 40)->default('all');
                }
                if (! Schema::hasColumn('notification_campaigns', 'deep_link_type')) {
                    $table->string('deep_link_type', 40)->default('jobs');
                }
                if (! Schema::hasColumn('notification_campaigns', 'deep_link_payload')) {
                    $table->json('deep_link_payload')->nullable();
                }
                if (! Schema::hasColumn('notification_campaigns', 'urgent_bypass_quiet_hours')) {
                    $table->boolean('urgent_bypass_quiet_hours')->default(false);
                }
                if (! Schema::hasColumn('notification_campaigns', 'sent_count')) {
                    $table->unsignedInteger('sent_count')->default(0);
                }
                if (! Schema::hasColumn('notification_campaigns', 'skipped_count')) {
                    $table->unsignedInteger('skipped_count')->default(0);
                }
                if (! Schema::hasColumn('notification_campaigns', 'opened_count')) {
                    $table->unsignedInteger('opened_count')->default(0);
                }
                if (! Schema::hasColumn('notification_campaigns', 'scheduled_at')) {
                    $table->timestamp('scheduled_at')->nullable();
                }
                if (! Schema::hasColumn('notification_campaigns', 'sent_at')) {
                    $table->timestamp('sent_at')->nullable();
                }
                if (! Schema::hasColumn('notification_campaigns', 'created_by')) {
                    $table->unsignedBigInteger('created_by')->nullable()->index();
                }
                if (Schema::hasColumn('notification_campaigns', 'status')) {
                    $table->string('status', 20)->default('draft')->change();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('notification_preferences')) {
            Schema::table('notification_preferences', function (Blueprint $table): void {
                if (Schema::hasIndex('notification_preferences', ['preferred_city'])) {
                    $table->dropIndex(['preferred_city']);
                }
                foreach (['preferred_city', 'city_digest_enabled', 'general_tips_enabled', 'consecutive_unopened', 'backoff_level'] as $column) {
                    if (Schema::hasColumn('notification_preferences', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('notification_decisions')) {
            Schema::table('notification_decisions', function (Blueprint $table): void {
                foreach (['source', 'campaign_id'] as $indexedColumn) {
                    if (Schema::hasIndex('notification_decisions', [$indexedColumn])) {
                        $table->dropIndex([$indexedColumn]);
                    }
                }
                foreach (['source', 'campaign_id'] as $column) {
                    if (Schema::hasColumn('notification_decisions', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('notification_campaigns')) {
            Schema::table('notification_campaigns', function (Blueprint $table): void {
                foreach (['target_city', 'target_language', 'created_by'] as $indexedColumn) {
                    if (Schema::hasIndex('notification_campaigns', [$indexedColumn])) {
                        $table->dropIndex([$indexedColumn]);
                    }
                }
                foreach ([
                    'title_ar', 'title_en', 'body_ar', 'body_en',
                    'target_city', 'target_language', 'target_segment',
                    'deep_link_type', 'deep_link_payload', 'urgent_bypass_quiet_hours',
                    'sent_count', 'skipped_count', 'opened_count',
                    'scheduled_at', 'sent_at', 'created_by',
                ] as $column) {
                    if (Schema::hasColumn('notification_campaigns', $column)) {
                        $table->dropColumn($column);
                    }
                }
                if (Schema::hasColumn('notification_campaigns', 'status')) {
                    $table->string('status', 20)->default('queued')->change();
                }
            });
        }
    }
};
