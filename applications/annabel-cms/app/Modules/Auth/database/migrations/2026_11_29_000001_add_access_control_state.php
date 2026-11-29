<?php

use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Schema\Blueprint;

return new class () extends Migration {
    public function up(): void
    {
        $userColumns = $this->columns('users');
        if (array_diff(['is_active', 'auth_version', 'access_revision', 'temporary_password'], $userColumns) !== []) {
            schema()->table('users', static function (Blueprint $table) use ($userColumns): void {
                if (!in_array('is_active', $userColumns, true)) {
                    $table->boolean('is_active')->default(true);
                }
                if (!in_array('auth_version', $userColumns, true)) {
                    $table->integer('auth_version')->unsigned()->default(1);
                }
                if (!in_array('access_revision', $userColumns, true)) {
                    $table->integer('access_revision')->unsigned()->default(1);
                }
                if (!in_array('temporary_password', $userColumns, true)) {
                    $table->boolean('temporary_password')->default(false);
                }
            });
        }
        if (!in_array('access_revision', $this->columns('roles'), true)) {
            schema()->table('roles', static function (Blueprint $table): void {
                $table->integer('access_revision')->unsigned()->default(1);
            });
        }
        if (!in_array('auth_version', $this->columns('password_reset_tokens'), true)) {
            schema()->table('password_reset_tokens', static function (Blueprint $table): void {
                $table->integer('auth_version')->unsigned()->default(0);
            });
        }
        if ($this->columns('access_audit') === []) {
            schema()->create('access_audit', static function (Blueprint $table): void {
                $table->id();
                $table->string('actor', 80);
                $table->string('action', 80);
                $table->string('target', 100);
                $table->text('changes');
                $table->timestamp('created_at');
            });
        }

        db()->table('users')->update(['remember_token' => null]);
        db()->table('password_reset_tokens')->delete();
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        $rows = db()->select(
            'SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table],
        );

        return array_column($rows, 'name');
    }

    public function down(): void
    {
        throw new LogicException('Restore the pre-upgrade database backup to revert access-control state.');
    }
};
