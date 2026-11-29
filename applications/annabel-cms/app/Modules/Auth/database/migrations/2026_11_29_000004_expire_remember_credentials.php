<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        schema()->table('users', function (Blueprint $table): void {
            $table->bigInteger('remember_expires_at')->nullable();
            $table->bigInteger('remember_auth_until')->nullable();
        });
        db()->table('users')->whereNotNull('remember_token')->update(['remember_token' => null]);
    }

    public function down(): void
    {
        db()->table('users')->whereNotNull('remember_token')->update(['remember_token' => null]);
        schema()->table('users', function (Blueprint $table): void {
            $table->dropColumn('remember_expires_at');
            $table->dropColumn('remember_auth_until');
        });
    }
};
