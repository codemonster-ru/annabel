<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('cms_auth_throttle', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->integer('attempts')->default(0);
            $table->bigInteger('expires_at');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        schema()->dropIfExists('cms_auth_throttle');
    }
};
