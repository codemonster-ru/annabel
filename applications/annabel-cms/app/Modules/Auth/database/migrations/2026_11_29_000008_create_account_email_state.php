<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->table('users', static function (Blueprint $table): void {
            $table->string('admin_locale', 2)->nullable();
        });
        schema()->create('cms_account_email_tokens', static function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('user_id')->unsigned();
            $table->string('purpose', 20);
            $table->string('email', 254);
            $table->integer('auth_version')->unsigned();
            $table->string('request_id', 32);
            $table->string('token_hash', 64)->nullable();
            $table->bigInteger('expires_at');
            $table->unique(['user_id', 'purpose']);
            $table->unique('token_hash');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        schema()->dropIfExists('cms_account_email_tokens');
        schema()->table('users', static function (Blueprint $table): void {
            $table->dropColumn('admin_locale');
        });
    }
};
