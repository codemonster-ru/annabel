<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->table('site_settings', static function (Blueprint $table): void {
            $table->string('timezone', 64)->default('UTC');
            $table->string('date_format', 8)->default('Y-m-d');
            $table->string('time_format', 8)->default('H:i');
        });
    }

    public function down(): void
    {
        schema()->table('site_settings', static function (Blueprint $table): void {
            $table->dropColumn('time_format');
            $table->dropColumn('date_format');
            $table->dropColumn('timezone');
        });
    }
};
