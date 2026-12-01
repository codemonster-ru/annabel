<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->table('pages', static function (Blueprint $table): void {
            $table->mediumText('content_document')->nullable();
        });
    }

    public function down(): void
    {
        if (db()->table('pages')->whereNotNull('content_document')->exists()) {
            throw new RuntimeException('Structured Pages require a verified recovery before removing the content document column.');
        }

        schema()->table('pages', static function (Blueprint $table): void {
            $table->dropColumn('content_document');
        });
    }
};
