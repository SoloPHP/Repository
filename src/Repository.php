<?php

declare(strict_types=1);

namespace Solo\Repository;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use Solo\Repository\Internal\Dialect;
use Solo\Repository\Internal\FieldValue;
use Solo\Repository\Internal\Insert;
use Solo\Repository\Internal\PredicateCompiler;
use Solo\Repository\Internal\ReadExecutor;
use Solo\Repository\Internal\RowMapper;
use Solo\Repository\Internal\SoftDelete;
use Solo\Repository\Internal\Sql;

/**
 * Explicit writes and independent read queries over one mapped table.
 *
 * Extend MappedRepository for a fixed mapping or Repository for a custom constructor.
 * Read modifiers return an independent query without writes.
 *
 * @template-covariant T of object
 * @extends ReadQuery<T>
 */
readonly class Repository extends ReadQuery
{
    private Sql $sql;
    /** @var RowMapper<T> */
    private RowMapper $mapper;

    /** @param Mapping<T> $mapping */
    public function __construct(protected Database $db, private Mapping $mapping)
    {
        if (func_num_args() > 2) {
            throw new InvalidArgumentException('Configure the parameter limit on Database.');
        }
        $this->sql = $db->sql;
        $this->mapper = new RowMapper($mapping, $this->sql);
        parent::__construct(new ReadExecutor($this->mapper));
    }

    final public function links(string $relation): LinkSet
    {
        return new LinkSet($this->db, $this->mapper, $relation);
    }

    final public function translations(): TranslationStore
    {
        return new TranslationStore($this->db, $this->mapper);
    }

    /** @param array<string, mixed> $data */
    final public function insert(array $data): int
    {
        return $this->insertQuery()->execute([$this->validateInsert($data)]);
    }

    /** @param array<string, mixed> $data */
    final public function insertAndGetId(array $data): int|string
    {
        $key = $this->mapping->requirePrimaryKey('insertAndGetId()');

        return $this->insertValidatedGetId($key, $this->validateInsert($data));
    }

    /** @param array<string, mixed> $data */
    private function insertValidatedGetId(string $key, array $data): int|string
    {
        if (array_key_exists($key, $data)) {
            /** @var int|string $id Normalized by validateInsert(). */
            $id = $data[$key];
            $this->insertQuery()->execute([$data]);

            return $id;
        }

        return $this->mapper->key()->fromDatabase($this->insertQuery()->generatedId($data));
    }

    /**
     * Insert and hydrate the stored row, including database defaults, in one transaction.
     *
     * @param array<string, mixed> $data
     * @return T
     */
    final public function insertAndFetch(array $data): object
    {
        $key = $this->mapping->requirePrimaryKey('insertAndFetch()');
        $this->mapping->requireHydrator('insertAndFetch()');
        $data = $this->validateInsert($data);
        // The read binds the new key and, for a translated mapping, its default locale.
        if ($this->mapping->translations?->defaultLocale !== null) {
            $this->sql->assertParameters(2);
        }

        return $this->db->transaction(function () use ($key, $data): object {
            $id = $this->insertValidatedGetId($key, $data);

            return $this->withVisibility(Visibility::All)->findOrFail($id);
        });
    }

    /**
     * Inserts one rectangular batch atomically, splitting SQL at the parameter limit. A batch
     * that fits one statement runs as that statement, which is atomic on its own; a split batch
     * runs its statements in one transaction.
     *
     * @param list<array<string, mixed>> $rows
     */
    final public function insertMany(array $rows, int $batchSize = 500): int
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Expected a positive batch size.');
        }
        $rows = $this->validateRows($rows);
        if ($rows === []) {
            return 0;
        }

        return $this->insertQuery()->execute($rows, $batchSize);
    }

    /**
     * Inserts the row of a unique key, or updates the row that already holds the key, in one
     * statement. $data is written either way and $onInsert only into a new row, such as its
     * explicit ID or creation time; the key of an existing row stays as it is, and with empty
     * $data so does the rest of the row. The row holding the key is updated even when it is
     * soft-deleted, and stays deleted.
     *
     * The key names the columns of one unique index or of the primary key: PostgreSQL and SQLite
     * reject a key without one, while MySQL updates the row on a conflict over any unique index
     * and inserts another row when no unique index covers the key.
     *
     * @param array<string, mixed> $key
     * @param array<string, mixed> $data
     * @param array<string, mixed> $onInsert
     */
    final public function upsert(array $key, array $data, array $onInsert = []): void
    {
        if ($key === []) {
            throw new InvalidArgumentException('An upsert requires the columns of a unique key.');
        }
        if (in_array(null, $key, true)) {
            throw new InvalidArgumentException('Upsert key values cannot be NULL.');
        }
        $row = $key + $data + $onInsert;
        if (count($row) !== count($key) + count($data) + count($onInsert)) {
            throw new InvalidArgumentException(
                'An upsert names each column once: in the key, the data or the insert-only values.',
            );
        }
        // A new row may get an explicit ID, but no upsert changes one, and none changes visibility.
        $this->assertUnreserved($data, $this->mapping->primaryKey);
        $this->assertUnreserved($row, $this->mapping->softDeleteColumn);
        /** @var non-empty-array<string, mixed> $row It names the key. */
        $row = $this->validateInsert($row);

        $this->insertQuery()->upsert([$row], array_keys($key), array_intersect_key($row, $data));
    }

    /** @param array<string, mixed> $patch */
    final public function update(int|string $id, array $patch): int
    {
        return $this->updateBy($this->mapper->key('update()')->criteria($id), $patch);
    }

    /**
     * @param array<string, mixed>|Filter $criteria
     * @param array<string, mixed> $patch
     */
    final public function updateBy(array|Filter $criteria, array $patch): int
    {
        return $this->executeUpdate($criteria, $this->validatePatch($patch), Visibility::Active);
    }

    /**
     * Lock the active row, apply the patch and hydrate the result in one transaction.
     * An empty patch only reads. Unchanged values still return the matching model.
     *
     * @param array<string, mixed> $patch
     * @return T
     * @throws RecordNotFoundException When no active row has the ID.
     */
    final public function updateAndFetch(int|string $id, array $patch): object
    {
        $key = $this->mapper->key('updateAndFetch()');
        $this->mapping->requireHydrator('updateAndFetch()');
        $patch = $this->validatePatch($patch);
        if ($patch === []) {
            return $this->findOrFail($id);
        }
        $criteria = $key->criteria($id);

        return $this->db->transaction(function () use ($id, $criteria, $patch): object {
            $locked = $this->forUpdate();
            if (!$locked->where($criteria)->exists()) {
                throw new RecordNotFoundException($this->mapping->table, $id);
            }
            $this->executeUpdate($criteria, $patch, Visibility::Active);

            // A plain SELECT may still see an older MySQL snapshot after a no-op UPDATE.
            return $locked->findOrFail($id);
        });
    }

    final public function delete(int|string $id): int
    {
        return $this->deleteBy($this->mapper->key('delete()')->criteria($id));
    }

    /** @param array<string, mixed>|Filter $criteria */
    final public function deleteBy(array|Filter $criteria): int
    {
        $column = $this->mapping->softDeleteColumn;
        if ($column === null) {
            return $this->executeDelete($criteria, Visibility::Active);
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $value = in_array(
            $this->mapping->columnType($column),
            [Types::DATETIME_MUTABLE, Types::DATETIMETZ_MUTABLE],
            true,
        ) ? DateTime::createFromImmutable($now) : $now;

        return $this->executeUpdate($criteria, [$column => $value], Visibility::Active);
    }

    final public function restore(int|string $id): int
    {
        if ($this->mapping->softDeleteColumn === null) {
            throw new LogicException('Restore requires a soft-delete column.');
        }

        return $this->executeUpdate(
            $this->mapper->key('restore()')->criteria($id),
            [$this->mapping->softDeleteColumn => null],
            Visibility::Deleted,
        );
    }

    final public function purge(int|string $id): int
    {
        return $this->purgeBy($this->mapper->key('purge()')->criteria($id));
    }

    /** @param array<string, mixed>|Filter $criteria */
    final public function purgeBy(array|Filter $criteria): int
    {
        return $this->executeDelete($criteria, Visibility::All);
    }

    /**
     * Locks the physical rows with these primary keys until the surrounding transaction ends.
     * Each statement locks in key order, and integer keys are sorted before splitting, so the
     * order holds across statements. SQLite has no row locks and only runs the SELECT.
     *
     * @param int|string|list<int|string> $ids
     */
    final public function lockForUpdate(int|string|array $ids): void
    {
        $primary = $this->mapper->key('lockForUpdate()');
        $ids = $primary->ordered(is_array($ids) ? $ids : [$ids]);
        $this->sql->assertTransaction();

        $key = $this->sql->quote($primary->column);
        foreach (array_chunk($ids, $this->sql->keyBatchSize()) as $chunk) {
            $query = $this->sql->builder()
                ->select($key)
                ->from($this->sql->quote($this->mapping->table))
                ->orderBy($key);
            $query->where($this->sql->inList($query, $key, $primary->type, $chunk));
            $this->sql->fetch($query, static fn (Result $result) => $result->fetchFirstColumn(), locked: true);
        }
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>
     */
    private function validateInsert(array $data): array
    {
        $data = $this->validateColumns($data);
        $key = $this->mapping->primaryKey;
        if ($key === null) {
            if ($data === []) {
                throw new InvalidArgumentException('Rows of a mapping without a primary key need at least one column.');
            }
        } elseif (array_key_exists($key, $data)) {
            if (!is_int($data[$key]) && !is_string($data[$key])) {
                throw new InvalidArgumentException('An explicit primary key must be an integer or string.');
            }
            $data[$key] = $this->mapper->key()->normalize($data[$key]);
            if ($this->mapping->generatedId && $data[$key] === 0 && $this->sql->dialect() === Dialect::MySQL) {
                throw new InvalidArgumentException('Omit the MySQL generated ID instead of supplying zero.');
            }
        } elseif (!$this->mapping->generatedId) {
            throw new InvalidArgumentException('An explicit primary key is required by this mapping.');
        }
        $this->sql->assertParameters(count($data));

        return $data;
    }

    /**
     * @param array<array-key, mixed> $rows
     * @return list<array<string, mixed>>
     */
    private function validateRows(array $rows): array
    {
        if (!array_is_list($rows)) {
            throw new InvalidArgumentException('Expected a list of insert rows.');
        }
        $validated = [];
        $first = null;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Every insert row must be an array.');
            }
            $row = $this->validateInsert($row);
            $first ??= $row;
            if (count($row) !== count($first) || array_diff_key($row, $first) !== []) {
                throw new InvalidArgumentException('Every insert row must contain the same columns.');
            }
            $validated[] = $row;
        }

        return $validated;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>
     */
    private function validateColumns(array $data): array
    {
        // A copy of the input array would still share its references with the caller.
        $validated = [];
        foreach ($data as $column => $value) {
            if (!is_string($column)) {
                throw new InvalidArgumentException('Data must be keyed by mapped column names.');
            }
            $type = $this->mapping->columnType($column);
            $validated[$column] = $value === null ? null : FieldValue::accept($column, $type, $value);
        }

        return $validated;
    }

    /**
     * @param array<array-key, mixed> $patch
     * @return array<string, mixed> The patch as it is bound.
     */
    private function validatePatch(array $patch): array
    {
        $patch = $this->validateColumns($patch);
        $this->sql->assertParameters(count($patch));
        $this->assertUnreserved($patch, $this->mapping->primaryKey, $this->mapping->softDeleteColumn);

        return $patch;
    }

    private function insertQuery(): Insert
    {
        return new Insert($this->db, $this->mapping->table, $this->mapping->columns, $this->mapping->primaryKey);
    }

    /**
     * @param array<array-key, mixed> $columns
     * @param string|null ...$reserved Columns that only dedicated operations write.
     */
    private function assertUnreserved(array $columns, ?string ...$reserved): void
    {
        foreach ($reserved as $column) {
            if ($column !== null && array_key_exists($column, $columns)) {
                throw new InvalidArgumentException('Use dedicated operations instead of changing ID or visibility.');
            }
        }
    }

    /**
     * @param array<string, mixed>|Filter $criteria
     * @param array<string, mixed> $patch
     */
    private function executeUpdate(array|Filter $criteria, array $patch, Visibility $visibility): int
    {
        $builder = $this->sql->builder()->update($this->sql->quote($this->mapping->table));
        foreach ($patch as $column => $value) {
            $builder->set(
                $this->sql->quote($column),
                $builder->createNamedParameter($value, $this->mapping->columnType($column)),
            );
        }
        $matches = $this->restrictWrite($builder, $criteria, $visibility);

        return $patch === [] || !$matches ? 0 : $this->sql->execute($builder);
    }

    /** @param array<string, mixed>|Filter $criteria */
    private function executeDelete(array|Filter $criteria, Visibility $visibility): int
    {
        $builder = $this->sql->builder()->delete($this->sql->quote($this->mapping->table));

        return $this->restrictWrite($builder, $criteria, $visibility)
            ? $this->sql->execute($builder)
            : 0;
    }

    /** @param array<string, mixed>|Filter $criteria */
    private function restrictWrite(QueryBuilder $builder, array|Filter $criteria, Visibility $visibility): bool
    {
        $condition = (new PredicateCompiler($this->sql, $this->mapping, $builder))->compile($criteria);
        if ($condition === true) {
            throw new InvalidArgumentException('A write requires a nonempty filter; use DBAL for all-row writes.');
        }
        if ($condition === false) {
            return false;
        }
        $builder->where($condition);
        $visible = SoftDelete::condition($this->mapping, $visibility, $this->sql->quote(...));
        if ($visible !== null) {
            $builder->andWhere($visible);
        }

        return true;
    }
}
