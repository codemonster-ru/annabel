<?php

namespace Codemonster\Database\Schema\Grammars;

use Codemonster\Database\Schema\Blueprint;
use Codemonster\Database\Schema\ColumnDefinition;
use Codemonster\Database\Schema\ForeignKeyDefinition;
use Codemonster\Database\Schema\Grammar;
use InvalidArgumentException;

/** @phpstan-import-type IndexDefinition from Blueprint */
class SQLiteGrammar extends Grammar
{
    public function compileCreate(Blueprint $blueprint): array
    {
        $columns = [];
        $constraints = [];
        $indexes = [];
        $indexScope = null;
        $primary = null;

        foreach ($blueprint->indexes as $index) {
            switch ($index['type']) {
                case 'primary':
                    if ($primary !== null) {
                        throw new InvalidArgumentException('SQLite tables can only have one primary key.');
                    }
                    $primary = $index['columns'];
                    break;
                case 'unique':
                    $name = $index['name'];
                    $constraint = $name === null ? '' : 'CONSTRAINT ' . $this->quoteIdentifier($name) . ' ';
                    $constraints[] = $constraint . 'UNIQUE (' . $this->compileIndexColumns($index['columns']) . ')';
                    break;
                case 'index':
                    // SQLite keeps physical index names after a table rename.
                    $indexScope ??= 'annabel_' . bin2hex(random_bytes(16));
                    $indexes[] = $this->compileCreateIndex($blueprint->table, $index, $indexScope);
                    break;
            }
        }

        $primaryColumns = array_map('strtolower', $primary ?? []);
        $inlinePrimary = false;
        foreach ($blueprint->columns as $column) {
            $name = strtolower($column->name);

            if ($primaryColumns === [$name] && ($column->type === 'id' || !empty($column->modifiers['autoIncrement']))) {
                $column = (clone $column)->primary();
                $inlinePrimary = true;
                if ($column->type === 'id') {
                    $column->autoIncrement();
                }
            } elseif (in_array($name, $primaryColumns, true)) {
                $column = (clone $column)->nullable(false);
            }

            $columns[] = $this->compileColumn($column);
        }

        if ($primary !== null && !$inlinePrimary) {
            $constraints[] = 'PRIMARY KEY (' . $this->compileIndexColumns($primary) . ')';
        }

        foreach ($blueprint->foreignKeys as $fk) {
            $constraints[] = $this->compileInlineForeign($blueprint, $fk);
        }

        $sql = sprintf(
            'CREATE TABLE "%s" (%s)',
            $blueprint->table,
            implode(', ', [...$columns, ...$constraints]),
        );

        return [$sql, ...$indexes];
    }

    public function compileDrop(string $table): array
    {
        return [sprintf('DROP TABLE "%s"', $table)];
    }

    public function compileDropIfExists(string $table): array
    {
        return [sprintf('DROP TABLE IF EXISTS "%s"', $table)];
    }

    public function compileAlter(Blueprint $blueprint): array
    {
        $statements = [];

        // RENAME TABLE
        if ($blueprint->renameTable !== null) {
            $statements[] = $this->compileRenameTable($blueprint)[0];
        }

        // RENAME COLUMN
        foreach ($blueprint->renameColumns as $rename) {
            $statements[] = sprintf(
                'ALTER TABLE "%s" RENAME COLUMN "%s" TO "%s"',
                $blueprint->table,
                $rename['from'],
                $rename['to'],
            );
        }

        // ADD COLUMN
        foreach ($blueprint->columns as $column) {
            if (!$column->change) {
                $statements[] = sprintf(
                    'ALTER TABLE "%s" ADD COLUMN %s',
                    $blueprint->table,
                    $this->compileColumn($column),
                );
            }
        }

        return $statements;
    }

    public function compileRenameTable(Blueprint $blueprint): array
    {
        return [
            sprintf(
                'ALTER TABLE "%s" RENAME TO "%s"',
                $blueprint->table,
                $blueprint->renameTable,
            ),
        ];
    }

    protected function compileInlineForeign(Blueprint $blueprint, ForeignKeyDefinition $fk): string
    {
        $sql = sprintf(
            'FOREIGN KEY ("%s") REFERENCES "%s"("%s")',
            $fk->column,
            $fk->on,
            $fk->references,
        );

        if ($fk->onDelete) {
            $sql .= ' ON DELETE ' . $fk->onDelete;
        }

        if ($fk->onUpdate) {
            $sql .= ' ON UPDATE ' . $fk->onUpdate;
        }

        return $sql;
    }

    protected function compileForeign(Blueprint $blueprint, ForeignKeyDefinition $fk): string
    {
        // SQLite doesn't have a proper ALTER TABLE ADD CONSTRAINT FOREIGN KEY,
        // so we're leaving a placeholder/comment.
        return '-- SQLite does not support ADD CONSTRAINT FOREIGN KEY after table creation';
    }

    /** @param IndexDefinition $index */
    private function compileCreateIndex(string $table, array $index, string $indexScope): string
    {
        $name = $index['name'] ?? implode('_', [...$index['columns'], 'index']);

        return sprintf(
            'CREATE INDEX %s ON %s (%s)',
            $this->quoteIdentifier($indexScope . '_' . $table . '_' . $name),
            $this->quoteIdentifier($table),
            $this->compileIndexColumns($index['columns']),
        );
    }

    /** @param list<string> $columns */
    private function compileIndexColumns(array $columns): string
    {
        return implode(', ', array_map($this->quoteIdentifier(...), $columns));
    }

    private function quoteIdentifier(string $name): string
    {
        // Backticks keep unknown column names from being interpreted as string literals.
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * IMPORTANT: The name and signature must match Grammar::compileColumn()
     */
    protected function compileColumn(ColumnDefinition $col): string
    {
        $type = $this->mapType($col);

        $sql = sprintf('"%s" %s', $col->name, $type);

        // NOT NULL / NULL (SQLite allows NULL by default)
        if (($col->modifiers['nullable'] ?? true) === false || !empty($col->modifiers['primary'])) {
            $sql .= ' NOT NULL';
        }

        // DEFAULT
        if (array_key_exists('default', $col->modifiers)) {
            $default = $this->quoteDefault($col->modifiers['default']);
            $sql .= ' DEFAULT ' . $default;
        }

        // UNIQUE
        if (!empty($col->modifiers['unique'])) {
            $sql .= ' UNIQUE';
        }

        // PRIMARY KEY
        if (!empty($col->modifiers['primary'])) {
            $sql .= ' PRIMARY KEY';
        }

        // AUTOINCREMENT (SQLite: only on INTEGER PRIMARY KEY)
        if (!empty($col->modifiers['autoIncrement'])) {
            $sql .= ' AUTOINCREMENT';
        }

        return $sql;
    }

    protected function quoteDefault(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . str_replace("'", "''", $value) . "'";
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value === null) {
            return 'NULL';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new \InvalidArgumentException('Unsupported column default value.');
    }

    protected function mapType(ColumnDefinition $col): string
    {
        return match ($col->type) {
            'id',
            'integer',
            'bigInteger',
            'mediumInteger',
            'smallInteger',
            'tinyInteger' => 'INTEGER',

            'boolean' => 'INTEGER',

            'decimal',
            'double',
            'float' => 'REAL',

            'string',
            'char',
            'text',
            'mediumText',
            'longText',
            'json',
            'date',
            'datetime',
            'timestamp',
            'time',
            'year',
            'uuid' => 'TEXT',

            default => 'TEXT',
        };
    }
}
