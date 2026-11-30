<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->table('module_installations', function (Blueprint $table): void {
            $table->string('artifact_digest', 64)->nullable();
            $table->string('pending_digest', 64)->nullable();
            $table->string('pending_operation', 16)->nullable();
            $table->boolean('previous_enabled')->nullable();
        });
        schema()->create('module_migration_owners', function (Blueprint $table): void {
            $table->id();
            $table->string('migration', 255)->unique();
            $table->string('module', 120);
            $table->string('digest', 64);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a verified pre-S3 backup to roll back module admission.');
    }
};
