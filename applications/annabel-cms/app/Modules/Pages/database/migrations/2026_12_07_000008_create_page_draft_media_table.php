<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('page_draft_media', function (Blueprint $table): void {
            $table->integer('page_id')->unsigned();
            $table->string('media_id', 32);
            $table->primary(['page_id', 'media_id']);
            $table->index('media_id');
            $table->foreign('page_id')->references('page_id')->on('page_drafts')->cascadeOnDelete();
            $table->foreign('media_id')->references('id')->on('media_files')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain draft media links when reverting the CMS release.');
    }
};
