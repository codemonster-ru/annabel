<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('s3_demo', static function (Blueprint $table): void {
            $table->id();
            $table->string('value');
        });
    }

    public function down(): void
    {
        schema()->dropIfExists('s3_demo');
    }
};
