<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_share_clicks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_news_id')->nullable()->index();
            $table->string('event', 32)->index();
            $table->string('ref_code', 32)->nullable()->index();
            $table->string('utm_source', 64)->nullable();
            $table->string('platform', 16)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_share_clicks');
    }
};
