<?php

use Codemonster\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        db()->statement('CREATE TABLE IF NOT EXISTS theme_preview_sessions (
            handoff_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
            actor_id BIGINT UNSIGNED NOT NULL,
            auth_version INT UNSIGNED NOT NULL,
            source_binding VARCHAR(140) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            theme_id VARCHAR(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            artifact_version VARCHAR(29) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            artifact_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            asset_generation CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            settings_revision BIGINT UNSIGNED NOT NULL,
            schema_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            settings JSON NOT NULL,
            issued_at BIGINT UNSIGNED NOT NULL,
            redeem_until BIGINT UNSIGNED NOT NULL,
            expires_at BIGINT UNSIGNED NOT NULL,
            KEY (actor_id, issued_at),
            KEY (expires_at)
        ) ENGINE=InnoDB');
    }

    public function down(): void
    {
        throw new LogicException('Retain the theme tables when reverting the CMS release.');
    }
};
