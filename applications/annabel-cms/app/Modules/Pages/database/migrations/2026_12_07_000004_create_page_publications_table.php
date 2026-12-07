<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('page_publications', function (Blueprint $table): void {
            $table->integer('page_id')->unsigned()->primary();
            $table->string('kind', 12);
            $table->string('excerpt', 500);
            $table->string('author', 120);
            $table->string('cover_media_id', 32)->nullable();
            $table->index(['kind', 'page_id']);
            $table->foreign('page_id')->references('id')->on('pages')->cascadeOnDelete();
            $table->foreign('cover_media_id')->references('id')->on('media_files')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Restore the matching database and private media storage when reverting publications.');
    }
};
