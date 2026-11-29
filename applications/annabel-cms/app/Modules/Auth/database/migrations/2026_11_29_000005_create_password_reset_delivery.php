<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('cms_password_reset_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->integer('attempts');
            $table->integer('max_attempts');
            $table->bigInteger('reserved_at')->nullable();
            $table->bigInteger('available_at');
            $table->bigInteger('created_at');
            $table->index('created_at');
        });

        schema()->create('cms_password_reset_failed', function (Blueprint $table): void {
            $table->id();
            $table->string('connection');
            $table->string('queue');
            $table->longText('payload');
            $table->text('exception')->nullable();
            $table->bigInteger('failed_at');
            $table->index('failed_at');
        });
    }

    public function down(): void
    {
        schema()->dropIfExists('cms_password_reset_failed');
        schema()->dropIfExists('cms_password_reset_jobs');
    }
};
