<?php

use Codemonster\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        db()->statement('CREATE TABLE IF NOT EXISTS theme_setting_revisions (
            theme_id VARCHAR(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            artifact_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            revision BIGINT UNSIGNED NOT NULL,
            schema_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            settings JSON NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (theme_id, artifact_digest, revision)
        ) ENGINE=InnoDB');
        db()->statement('CREATE TABLE IF NOT EXISTS theme_selection (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY CHECK (id = 1),
            theme_id VARCHAR(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            artifact_version VARCHAR(29) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            artifact_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            asset_generation CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            settings_revision BIGINT UNSIGNED NOT NULL,
            activation_revision BIGINT UNSIGNED NOT NULL,
            FOREIGN KEY (theme_id, artifact_digest, settings_revision) REFERENCES theme_setting_revisions (theme_id, artifact_digest, revision)
        ) ENGINE=InnoDB');
    }

    public function down(): void
    {
        throw new LogicException('Retain the theme tables when reverting the CMS release.');
    }
};
