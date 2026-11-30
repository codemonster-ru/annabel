<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->table('site_settings', static function (Blueprint $table): void {
            $table->integer('revision')->unsigned()->default(1);
        });
    }

    public function down(): void
    {
        schema()->table('site_settings', static function (Blueprint $table): void {
            $table->dropColumn('revision');
        });
    }
};
