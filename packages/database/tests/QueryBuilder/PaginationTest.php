<?php

namespace Codemonster\Database\Tests\QueryBuilder;

use Codemonster\Database\Connection;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\Query\QueryBuilder;
use Codemonster\Database\Tests\TestCase;
use PDO;

class PaginationTest extends TestCase
{
    public function test_first_does_not_mutate_builder(): void
    {
        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        try {
            $qb->first();
        } catch (\Throwable $e) {
        }

        $sql = $qb->toSql();

        $this->assertStringNotContainsString('LIMIT', $sql);
    }

    public function test_offset_without_limit_returns_remaining_rows_on_sqlite(): void
    {
        $connection = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $connection->statement('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $connection->statement('INSERT INTO users VALUES (1), (2), (3)');

        $query = $connection->table('users')->orderBy('id')->offset(1);
        $sql = 'SELECT * FROM `users` ORDER BY `id` ASC LIMIT -1 OFFSET 1';
        self::assertSame($sql, $query->toSql());
        self::assertSame(['id' => 2], $query->first());
        self::assertSame($sql, $query->toSql());
        self::assertSame([['id' => 2], ['id' => 3]], $query->get());
        self::assertSame(3, $query->count());
        self::assertSame([['id' => 2]], (clone $query)->limit(1)->get());
        self::assertSame([], (clone $query)->limit(0)->get());
        self::assertSame([1, 2, 3], (clone $query)->offset(-1)->pluck('id'));
        self::assertSame([], (clone $query)->offset(3)->get());
    }

    public function test_offset_uses_mysql_limit_only_when_a_limit_is_absent(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('getPdo')->willReturn($pdo);
        $query = new QueryBuilder($connection, 'users');

        self::assertSame('SELECT * FROM `users` LIMIT 18446744073709551615 OFFSET 2', $query->offset(2)->toSql());
        self::assertSame('SELECT * FROM `users` LIMIT 1 OFFSET 2', $query->limit(1)->toSql());
        self::assertSame('SELECT * FROM `users` LIMIT 0 OFFSET 2', $query->limit(0)->toSql());
    }
}
