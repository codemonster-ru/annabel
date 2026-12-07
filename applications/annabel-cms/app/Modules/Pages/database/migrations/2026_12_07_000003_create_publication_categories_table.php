<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('publication_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 120)->unique();
            $table->integer('revision')->unsigned()->default(1);
        });
    }

    public function down(): void
    {
        throw new LogicException('Restore the matching database when reverting publication categories.');
    }
};
