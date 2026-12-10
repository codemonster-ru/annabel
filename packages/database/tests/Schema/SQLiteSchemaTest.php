<?php

declare(strict_types=1);

namespace Codemonster\Database\Tests\Schema;

use Codemonster\Database\Connection;
use Codemonster\Database\Exceptions\QueryException;
use Codemonster\Database\Schema\Blueprint;
use Codemonster\Database\Tests\TestCase;

class SQLiteSchemaTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
    }

    public function test_id_generates_the_same_value_as_last_insert_id_and_does_not_reuse_deleted_ids(): void
    {
        $this->connection->schema()->create('widgets', static function (Blueprint $table): void {
            $table->id('widget_id');
            $table->string('name');
        });

        $id = $this->connection->table('widgets')->insertGetId(['name' => 'initial']);
        self::assertSame(1, $id);
        self::assertSame(['widget_id' => 1], $this->connection->selectOne('SELECT widget_id FROM widgets'));
        $this->assertRejected(fn () => $this->connection->insert('INSERT INTO widgets VALUES (1, ?)', ['duplicate']), 'UNIQUE constraint failed');

        $this->connection->delete('DELETE FROM widgets');
        self::assertSame(2, $this->connection->table('widgets')->insertGetId(['name' => 'next']));
        self::assertSame(['widget_id' => 2], $this->connection->selectOne('SELECT widget_id FROM widgets'));
    }

    public function test_declared_composite_keys_enforce_duplicates_and_primary_keys_disallow_nulls(): void
    {
        $this->connection->schema()->create('memberships', static function (Blueprint $table): void {
            $table->integer('team_id');
            $table->integer('user_id');
            $table->string('nickname')->nullable();
            $table->primary(['team_id', 'user_id']);
            $table->unique(['team_id', 'nickname'], 'team_nickname');
        });

        $this->connection->statement("INSERT INTO memberships VALUES (1, 1, 'Sam'), (2, 1, 'Sam'), (1, 2, NULL), (1, 3, NULL)");
        $this->assertRejected(fn () => $this->connection->insert("INSERT INTO memberships VALUES (1, 1, 'Alex')"), 'UNIQUE constraint failed: memberships.team_id, memberships.user_id');
        $this->assertRejected(fn () => $this->connection->insert("INSERT INTO memberships VALUES (1, 4, 'Sam')"), 'UNIQUE constraint failed: memberships.team_id, memberships.nickname');
        $this->assertRejected(fn () => $this->connection->insert('INSERT INTO memberships VALUES (1, NULL, NULL)'), 'NOT NULL constraint failed: memberships.user_id');
        self::assertSame(['total' => 4], $this->connection->selectOne('SELECT COUNT(*) AS total FROM memberships'));
    }

    public function test_explicit_index_names_can_be_reused_on_separate_tables(): void
    {
        $schema = $this->connection->schema();
        $defineDirectory = static function (Blueprint $table): void {
            $table->integer('team_id');
            $table->string('nickname');
            $table->index(['team_id', 'nickname'], 'directory');
        };
        $schema->create('people', $defineDirectory);
        $schema->create('contractors', $defineDirectory);

        $indexes = $this->connection->select(
            "SELECT tbl_name FROM sqlite_schema WHERE type = 'index' AND tbl_name IN ('people', 'contractors') ORDER BY tbl_name",
        );
        self::assertSame([
            ['tbl_name' => 'contractors'],
            ['tbl_name' => 'people'],
        ], $indexes);
    }

    public function test_failed_create_index_rolls_back_table_creation_inside_transaction(): void
    {
        $this->connection->transaction(function (Connection $connection): void {
            $connection->statement('CREATE TABLE kept (id INTEGER)');

            $this->assertRejected(fn () => $connection->schema()->create('discarded', static function (Blueprint $table): void {
                $table->id();
                $table->index('missing_column');
            }), 'no such column: missing_column');

            self::assertTrue($connection->getPdo()->inTransaction());
            $connection->statement('INSERT INTO kept VALUES (1)');
        });

        self::assertSame(['id' => 1], $this->connection->selectOne('SELECT id FROM kept'));
        self::assertNull($this->connection->selectOne("SELECT name FROM sqlite_schema WHERE name = 'discarded'"));
    }

    private function assertRejected(callable $statement, string $message): void
    {
        try {
            $statement();
            self::fail('SQLite unexpectedly accepted the statement.');
        } catch (QueryException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }
}
