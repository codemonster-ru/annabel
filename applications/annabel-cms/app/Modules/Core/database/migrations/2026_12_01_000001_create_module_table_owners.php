<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('module_table_owners', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('module', 120);
            $table->index('module');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a matching backup to roll back module table ownership.');
    }
};
