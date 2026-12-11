<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->table('cms_password_reset_jobs', function (Blueprint $table): void {
            $table->string('reservation_token', 32)->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('Keep the reservation token column when rolling back queue workers.');
    }
};
