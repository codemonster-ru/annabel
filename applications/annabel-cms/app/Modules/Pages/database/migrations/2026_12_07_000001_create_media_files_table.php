<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('media_files', function (Blueprint $table): void {
            $table->string('id', 32)->primary();
            $table->string('name');
            $table->string('mime', 40);
            $table->integer('size')->unsigned();
            $table->integer('width')->unsigned()->nullable();
            $table->integer('height')->unsigned()->nullable();
            $table->string('alt')->default('');
            $table->integer('revision')->unsigned()->default(1);
            $table->timestamp('created_at');
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Restore the matching database and private media storage when reverting the media library.');
    }
};
