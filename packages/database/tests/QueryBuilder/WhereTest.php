<?php

namespace Codemonster\Database\Tests\QueryBuilder;

use Codemonster\Database\Connection;
use Codemonster\Database\Query\QueryBuilder;
use Codemonster\Database\Tests\TestCase;

class WhereTest extends TestCase
{
    public function test_basic_where(): void
    {
        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        $sql = $qb->where('id', '=', 5)->toSql();

        $this->assertStringContainsString('WHERE `id` = ?', $sql);
    }

    public function test_callable_function_name_is_treated_as_column(): void
    {
        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        $sql = $qb->where('key', '=', 'account')->toSql();

        $this->assertStringContainsString('WHERE `key` = ?', $sql);
        $this->assertSame(['account'], $qb->getBindings());
    }

    public function test_nested_where_groups(): void
    {
        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        $qb->where(function (QueryBuilder $q): void {
            $q->where('age', '>', 18)
                ->orWhere('role', '=', 'admin');
        });

        $sql = $qb->toSql();

        $this->assertStringContainsString(
            '(`age` > ? OR `role` = ?)',
            $sql,
        );
    }

    public function test_or_where_shorthand_binds_values_as_equality(): void
    {
        $query = $this->fakeConnection()->table('users')
            ->where('active', 1)
            ->orWhere('role', 'LIKE')
            ->orWhere('priority', 0)
            ->orWhere('nickname', null);

        self::assertSame(
            'SELECT * FROM `users` WHERE `active` = ? OR `role` = ? OR `priority` = ? OR `nickname` = ?',
            $query->toSql(),
        );
        self::assertSame([1, 'LIKE', 0, null], $query->getBindings());
    }

    public function test_or_where_preserves_explicit_operators_and_groups(): void
    {
        $query = $this->fakeConnection()->table('users')
            ->where('active', 1)
            ->orWhere(static function (QueryBuilder $group): void {
                $group->where('priority', '>=', 5)
                    ->orWhere('role', 'LIKE', 'admin%')
                    ->orWhere('nickname', 'IS NULL', null);
            });

        self::assertSame(
            'SELECT * FROM `users` WHERE `active` = ? OR (`priority` >= ? OR `role` LIKE ? OR `nickname` IS NULL)',
            $query->toSql(),
        );
        self::assertSame([1, 5, 'admin%'], $query->getBindings());
    }

    public function test_or_where_preserves_unary_null_checks_and_allows_explicit_literal_comparisons(): void
    {
        $connection = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $connection->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, nickname TEXT, active INTEGER)');
        $connection->statement("INSERT INTO users VALUES (1, 'member', 0), (2, NULL, 0), (3, 'IS NULL', 0), (4, 'IS NOT NULL', 0), (5, 'is null', 0)");

        foreach ([
            'IS NULL' => [[2], [3]],
            'IS NOT NULL' => [[1, 3, 4, 5], [4]],
        ] as $operator => [$unaryIds, $literalIds]) {
            $query = $connection->table('users')->where('id', 0)->orWhere('nickname', $operator);
            self::assertSame([0], $query->getBindings());
            self::assertSame($unaryIds, $query->orderBy('id')->pluck('id'));

            $literal = $connection->table('users')->where('id', 0)->orWhere('nickname', '=', $operator);
            self::assertSame([0, $operator], $literal->getBindings());
            self::assertSame($literalIds, $literal->pluck('id'));
        }

        self::assertSame([5], $connection->table('users')->orWhere('nickname', 'is null')->pluck('id'));
        self::assertSame(1, $connection->table('users')->where('id', 0)->orWhere('nickname', 'IS NULL')->update(['active' => 1]));
        self::assertSame([2], $connection->table('users')->where('active', 1)->pluck('id'));
    }

    public function test_or_where_shorthand_filters_reads_and_writes_on_sqlite(): void
    {
        $connection = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $connection->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT, active INTEGER)');
        $connection->statement("INSERT INTO users VALUES (1, 'member', 0), (2, 'admin', 0), (3, 'guest', 0), (4, NULL, 0)");

        $query = $connection->table('users')
            ->where('id', 1)
            ->orWhere('role', 'admin')
            ->orWhere('role', '=', null);

        self::assertSame([1, 2], $query->orderBy('id')->pluck('id'));
        self::assertSame(2, $query->update(['active' => 1]));
        self::assertSame([1, 2], $connection->table('users')->where('active', 1)->orderBy('id')->pluck('id'));
        self::assertSame(2, $query->delete());
        self::assertSame([3, 4], $connection->table('users')->orderBy('id')->pluck('id'));
        self::assertSame([4], $connection->table('users')->where('id', 0)->orWhereNull('role')->pluck('id'));
    }

    public function test_where_in_with_empty_values(): void
    {
        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        $sql = $qb->whereIn('id', [])->toSql();

        $this->assertStringContainsString('WHERE (0 = 1)', $sql);
    }

    public function test_where_not_in_with_empty_values(): void
    {
        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        $sql = $qb->whereNotIn('id', [])->toSql();

        $this->assertStringContainsString('WHERE (1 = 1)', $sql);
    }

    public function test_where_raw_preserves_expression_and_bindings(): void
    {
        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        $sql = $qb->whereRaw('age > ?', [18])->toSql();

        $this->assertStringContainsString('WHERE (age > ?)', $sql);
        $this->assertSame([18], $qb->getBindings());
    }

    public function test_empty_where_in_behavior_can_return_all(): void
    {
        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        $sql = $qb
            ->setEmptyWhereInBehavior(QueryBuilder::EMPTY_CONDITION_ALL)
            ->whereIn('id', [])
            ->toSql();

        $this->assertStringContainsString('WHERE (1 = 1)', $sql);
    }

    public function test_empty_where_not_in_behavior_can_return_none(): void
    {
        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        $sql = $qb
            ->setEmptyWhereNotInBehavior(QueryBuilder::EMPTY_CONDITION_NONE)
            ->whereNotIn('id', [])
            ->toSql();

        $this->assertStringContainsString('WHERE (0 = 1)', $sql);
    }

    public function test_empty_where_in_behavior_can_throw(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $qb = new QueryBuilder($this->fakeConnection(), 'users');

        $qb
            ->setEmptyWhereInBehavior(QueryBuilder::EMPTY_CONDITION_EXCEPTION)
            ->whereIn('id', []);
    }
}
