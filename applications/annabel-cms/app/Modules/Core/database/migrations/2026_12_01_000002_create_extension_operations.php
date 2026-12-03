<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('extension_operations', function (Blueprint $table): void {
            $table->bigInteger('id')->primary()->autoIncrement()->unsigned();
            $table->string('operation_id', 32)->unique();
            $table->string('installation_id', 32);
            $table->string('active_installation_id', 32)->nullable()->unique();
            $table->string('actor_id', 32);
            $table->string('actor_authority', 32);
            $table->string('extension_kind', 16);
            $table->string('extension_id', 100);
            $table->string('operation', 24);
            $table->string('fingerprint', 64);
            $table->string('correlation_id', 32)->unique();
            $table->text('plan');
            $table->integer('revision');
            $table->string('phase', 24);
            $table->mediumText('receipts')->nullable();
            $table->string('failure_category', 48)->nullable();
            $table->string('recovery_point', 64)->nullable();
            $table->string('backup_reference', 64)->nullable();
            $table->datetime('created_at');
            $table->datetime('updated_at');
            $table->datetime('finished_at')->nullable();
            $table->index(['installation_id', 'extension_kind', 'extension_id', 'id'], 'ext_ops_extension_revision');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a matching backup to roll back the extension operation journal.');
    }
};
