<?php

declare(strict_types=1);

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->create('m_northstar_noticeboard_options', function (Blueprint $table): void {
            $table->id();
            $table->integer('revision')->unsigned();
            $table->boolean('enabled');
            $table->string('heading', 120);
            $table->string('message', 320);
            $table->string('tone', 16);
            $table->integer('contact_extension')->unsigned();
        });
    }

    public function down(): void
    {
        throw new LogicException('Restore a matching backup for this module.');
    }
};
