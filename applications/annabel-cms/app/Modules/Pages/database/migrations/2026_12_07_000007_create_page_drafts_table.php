<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('page_drafts', function (Blueprint $table): void {
            $table->integer('page_id')->unsigned()->primary();
            $table->integer('revision')->unsigned();
            $table->longText('editorial_fields');
            $table->longText('content');
            $table->longText('content_document')->nullable();
            $table->datetime('scheduled_at')->nullable();
            $table->integer('scheduled_by')->unsigned()->nullable();
            $table->string('schedule_error', 40)->nullable();
            $table->index(['scheduled_at', 'page_id']);
            $table->foreign('page_id')->references('id')->on('pages')->cascadeOnDelete();
            $table->foreign('scheduled_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Restore the matching database when reverting page drafts.');
    }
};
