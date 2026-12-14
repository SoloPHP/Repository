<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Doctrine\DBAL\Result;

/**
 * INSERT statements for validated rows. The first row determines the order of every tuple.
 *
 * @internal
 */
final readonly class Insert
{
    /** @param array<string, string> $types DBAL column types by name. */
    public function __construct(
        private Sql $sql,
        private string $table,
        private array $types,
        private ?string $primaryKey = null,
    ) {
    }

    /** @param array<string, mixed> $row */
    public function generatedId(array $row): mixed
    {
        assert($this->primaryKey !== null);
        $dialect = $this->sql->requireDialect('Generated IDs');
        if ($dialect === Dialect::PostgreSQL) {
            $columns = array_keys($row);

            return $this->sql->query(
                $this->statement($columns, 1) . ' RETURNING ' . $this->sql->quote($this->primaryKey),
                array_values($row),
                array_map(fn (string $column) => $this->types[$column], $columns),
                static fn (Result $result) => $result->fetchNumeric()[0] ?? null,
            );
        }

        $this->execute([$row]);

        return $this->sql->lastInsertId();
    }

    /**
     * @param non-empty-list<array<string, mixed>> $rows
     * @param positive-int $batchSize
     */
    public function execute(array $rows, int $batchSize = PHP_INT_MAX): int
    {
        return $this->batches($rows, $batchSize);
    }

    /**
     * MySQL binds the common patch again. PostgreSQL and SQLite take those columns from
     * the incoming row, aliasing the target in case the table itself is named "excluded".
     *
     * @param non-empty-list<array<string, mixed>> $rows
     * @param non-empty-list<string> $key
     * @param array<string, mixed> $patch Values shared by every row in this insert.
     */
    public function upsert(array $rows, array $key, array $patch, string $feature = 'Upserts'): int
    {
        $dialect = $this->sql->requireDialect($feature);
        $assignments = [];
        foreach (array_keys($patch) as $column) {
            $name = $this->sql->quote($column);
            $assignments[] = $name . ' = ' . ($dialect === Dialect::MySQL ? '?' : 'excluded.' . $name);
        }

        if ($dialect === Dialect::MySQL) {
            if ($assignments === []) {
                // A self-assignment leaves a conflicting row unchanged.
                $name = $this->sql->quote($key[0]);
                $assignments[] = $name . ' = ' . $name;
            }
            $this->sql->assertParameters(count($rows[0]) + count($patch));
            $clause = ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);

            return $this->batches($rows, clause: $clause, extra: $patch);
        }

        $clause = ' ON CONFLICT (' . implode(', ', array_map($this->sql->quote(...), $key)) . ')'
            . ($assignments === [] ? ' DO NOTHING' : ' DO UPDATE SET ' . implode(', ', $assignments));

        return $this->batches($rows, clause: $clause, alias: 'br_target');
    }

    /**
     * Skips the rows whose key is stored already; a platform without upserts inserts them all.
     *
     * @param non-empty-list<array<string, mixed>> $rows
     * @param non-empty-list<string> $key
     */
    public function insertMissing(array $rows, array $key): void
    {
        if ($this->sql->dialect() === null) {
            $this->execute($rows);
        } else {
            $this->upsert($rows, $key, []);
        }
    }

    /**
     * @param non-empty-list<array<string, mixed>> $rows
     * @param positive-int $batchSize
     * @param array<string, mixed> $extra
     */
    private function batches(
        array $rows,
        int $batchSize = PHP_INT_MAX,
        string $clause = '',
        array $extra = [],
        ?string $alias = null,
    ): int {
        $columns = array_keys($rows[0]);
        $size = $columns === [] ? 1 : min($batchSize, $this->sql->batchSize(count($columns), count($extra)));
        $chunks = count($rows) <= $size ? [$rows] : array_chunk($rows, $size);

        $insert = function () use ($chunks, $columns, $clause, $extra, $alias): int {
            $affected = 0;
            foreach ($chunks as $chunk) {
                $params = [];
                $types = [];
                foreach ($chunk as $row) {
                    foreach ($columns as $column) {
                        $params[] = $row[$column];
                        $types[] = $this->types[$column];
                    }
                }
                foreach ($extra as $column => $value) {
                    $params[] = $value;
                    $types[] = $this->types[$column];
                }
                $statement = $this->statement($columns, count($chunk), $alias) . $clause;
                $affected += $this->sql->statement($statement, $params, $types);
            }

            return $affected;
        };

        return count($chunks) === 1 ? $insert() : $this->sql->transaction($insert);
    }

    /** @param list<string> $columns */
    private function statement(array $columns, int $rows, ?string $alias = null): string
    {
        $table = $this->sql->quote($this->table);
        if ($columns === []) {
            assert($this->primaryKey !== null);

            return $this->sql->platform()->getEmptyIdentityInsertSQL($table, $this->sql->quote($this->primaryKey));
        }

        $tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        return 'INSERT INTO ' . $table . ($alias === null ? '' : ' AS ' . $this->sql->quote($alias))
            . ' (' . implode(', ', array_map($this->sql->quote(...), $columns)) . ') VALUES '
            . implode(', ', array_fill(0, $rows, $tuple));
    }
}
