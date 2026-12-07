<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('page_publication_categories', function (Blueprint $table): void {
            $table->integer('page_id')->unsigned();
            $table->integer('category_id')->unsigned();
            $table->primary(['page_id', 'category_id']);
            $table->index('category_id');
            $table->foreign('page_id')->references('page_id')->on('page_publications')->cascadeOnDelete();
            $table->foreign('category_id')->references('id')->on('publication_categories')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain publication category links when reverting the CMS release.');
    }
};
