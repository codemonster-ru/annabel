<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('page_content_revisions', function (Blueprint $table): void {
            $table->id();
            $table->integer('page_id')->unsigned();
            $table->integer('revision')->unsigned();
            $table->string('state', 12);
            $table->integer('actor_id')->unsigned()->nullable();
            $table->datetime('saved_at')->nullable();
            $table->string('title');
            $table->text('editorial_fields');
            $table->longText('content');
            $table->longText('content_document')->nullable();
            $table->index(['page_id', 'id']);
            $table->foreign('page_id')->references('id')->on('pages')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Restore the matching database when reverting page content revisions.');
    }
};
