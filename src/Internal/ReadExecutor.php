<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Generator;
use InvalidArgumentException;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\Visibility;

/**
 * Executes reads for one mapping. Each terminal operation owns its statement and batches.
 *
 * @internal
 * @template T of object
 */
final readonly class ReadExecutor
{
    public const string ALIAS = 'br_base';

    public Sql $sql;
    /** @var Mapping<T> */
    public Mapping $mapping;
    public ?Locale $locale;
    public LoadPlan $loads;

    /**
     * @param RowMapper<T> $mapper
     * @param list<array<string, mixed>|Filter> $conditions
     */
    public function __construct(
        public RowMapper $mapper,
        public Visibility $visibility = Visibility::Active,
        ?Locale $locale = null,
        public bool $locked = false,
        ?LoadPlan $loads = null,
        public array $conditions = [],
    ) {
        $this->sql = $mapper->sql;
        $this->mapping = $mapper->mapping;
        SoftDelete::assertSupported($this->mapping, $visibility);
        $this->locale = Locale::effective($locale, $this->mapping);
        $this->loads = $loads ?? LoadPlan::from([]);
    }

    /**
     * @param array<array-key, mixed> $columns
     * @param array<array-key, mixed> $orderBy
     */
    private function select(
        array $columns,
        array $orderBy = [],
        ?int $limit = null,
        int $offset = 0,
    ): QueryBuilder {
        if ($columns === [] || !array_is_list($columns)) {
            throw new InvalidArgumentException('Select columns must be a non-empty list.');
        }
        if (($limit !== null && $limit < 0) || $offset < 0) {
            throw new InvalidArgumentException('Limit and offset must not be negative.');
        }

        $fields = $this->fields();
        $projection = [];
        foreach ($columns as $column) {
            if (!is_string($column)) {
                throw new InvalidArgumentException('Select columns must be strings.');
            }
            $projection[] = $fields->projection($column);
        }
        $query = $fields->query->select(...$projection);
        foreach (OrderBy::normalize($orderBy) as $field => $direction) {
            $query->addOrderBy($fields->orderExpression($field), $direction);
        }

        return $this->applyCriteria($fields)->setMaxResults($limit)->setFirstResult($offset);
    }

    /**
     * Every read field, as model reads and relation loads select them.
     *
     * @param array<array-key, mixed> $orderBy
     */
    public function selectAll(
        array $orderBy = [],
        ?int $limit = null,
        int $offset = 0,
    ): QueryBuilder {
        return $this->select(array_keys($this->mapping->readColumns()), $orderBy, $limit, $offset);
    }

    /**
     * The visible rows that match the criteria, under the caller's alias, with nothing selected.
     */
    public function filtered(string $alias): QueryBuilder
    {
        return $this->applyCriteria($this->fields($alias));
    }

    /**
     * One value selected over the visible rows that match the criteria.
     *
     * @param '1'|'COUNT(*)'|'SUM'|'MIN'|'MAX'|'AVG' $select
     */
    public function scalar(
        string $select,
        ?string $field = null,
        ?int $limit = null,
    ): mixed {
        $fields = $this->fields();
        $fields->query->select($field === null ? $select : $select . '(' . $fields->expression($field) . ')');

        return $this->sql->fetch(
            $this->applyCriteria($fields)->setMaxResults($limit),
            static fn (Result $result) => $result->fetchOne(),
            $this->locked,
            self::ALIAS,
        );
    }

    /**
     * @param array<array-key, mixed> $columns
     * @param array<string, string> $orderBy
     * @return list<array<string, mixed>>
     */
    public function rows(array $columns, array $orderBy, ?int $limit, int $offset): array
    {
        $query = $this->select($columns, $orderBy, $limit, $offset);

        return iterator_to_array($this->convertedRows($query), false);
    }

    /**
     * The converted values of one field, without a row array around each.
     *
     * @param array<string, string> $orderBy
     * @return list<mixed>
     */
    public function column(string $field, array $orderBy, ?int $limit, int $offset): array
    {
        $query = $this->select([$field], $orderBy, $limit, $offset);
        if ($limit === 0) {
            $this->assertLockTransaction();

            return [];
        }

        $values = $this->sql->fetch(
            $query,
            static fn (Result $result) => $result->fetchFirstColumn(),
            $this->locked,
            self::ALIAS,
        );
        foreach ($values as $index => $value) {
            $values[$index] = $this->mapper->convertValue($field, $value);
        }

        return $values;
    }

    /**
     * @param array<string, string> $orderBy
     * @return list<T>
     */
    public function entities(array $orderBy, ?int $limit, int $offset): array
    {
        $this->mapping->requireHydrator('Reading entities');
        $query = $this->selectAll($orderBy, $limit, $offset);
        if ($this->loads->nodes !== []) {
            $loader = new RelationLoader($this);
            $records = $this->records($query);
            $loader->load($records);

            return array_map(static fn (Record $record): object => $record->entity, $records);
        }

        $entities = [];
        foreach ($this->convertedRows($query) as $row) {
            $entities[] = $this->mapper->hydrate($row);
        }

        return $entities;
    }

    /**
     * @param list<int|string> $ids
     * @return array<T>
     */
    public function findMany(array $ids): array
    {
        $primary = $this->entityKey('findMany()');
        $key = $primary->column;
        $ids = $primary->ordered($ids);
        $loader = new RelationLoader($this);
        if ($ids === []) {
            // Validate the scope without binding translations needed only for the result.
            if ($this->conditions !== []) {
                $this->select([$key]);
            }

            return [];
        }

        $base = $this->selectAll([$key => 'ASC']);
        $size = $this->sql->keyBatchSize(Sql::boundCount($base));
        $base->andWhere($this->sql->keysIn($this->sql->qualified(self::ALIAS, $key)));
        $loads = $this->loads->nodes !== [];
        $entities = [];
        $records = [];
        foreach (array_chunk($ids, $size) as $chunk) {
            $this->sql->bindKeys($base, $primary->type, $chunk);
            foreach ($this->convertedRows($base) as $row) {
                // Database collation can match the same row in different batches.
                $id = $primary->fromDatabase($row[$key]);
                if ($loads) {
                    $records[$id] ??= new Record($row, $this->mapper->hydrate($row));
                } else {
                    $entities[$id] ??= $this->mapper->hydrate($row);
                }
            }
        }
        if (!$loads) {
            return $entities;
        }
        $loader->load(array_values($records));

        return array_map(static fn (Record $record): object => $record->entity, $records);
    }

    /**
     * Validate the whole read now, including space for the continuation parameter.
     *
     * @return Generator<int, T>
     */
    public function iterateById(int $batchSize): Generator
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be greater than zero.');
        }
        $this->mapping->requireHydrator('Reading entities');
        $key = $this->mapping->primaryKey;
        if ($key === null || $this->mapper->key()->family !== KeyType::Integer) {
            throw new InvalidArgumentException('Keyset iteration requires an integer primary key.');
        }

        $query = $this->selectAll([$key => 'ASC'], $batchSize);
        $this->sql->assertParameters(Sql::boundCount($query) + 1);

        return $this->iterate($query, $key, $batchSize, new RelationLoader($this));
    }

    /** @return Generator<int, T> */
    private function iterate(QueryBuilder $query, string $key, int $batchSize, RelationLoader $loader): Generator
    {
        $first = true;
        while ($records = $this->records($query)) {
            $size = count($records);
            $lastId = $this->mapper->key()->fromDatabase($records[$size - 1]->row[$key]);
            $loader->load($records);
            foreach ($records as $record) {
                yield $record->entity;
            }
            unset($records, $record);

            if ($size < $batchSize) {
                return;
            }

            // This builder belongs to the iterator. Only the cursor changes between pages.
            if ($first) {
                $query->andWhere($this->sql->qualified(self::ALIAS, $key) . ' > :br_cursor');
                $first = false;
            }
            $query->setParameter('br_cursor', $lastId, $this->mapping->columnType($key));
        }
    }

    /** @return list<Record<T>> */
    public function records(QueryBuilder $query): array
    {
        $records = [];
        foreach ($this->convertedRows($query) as $row) {
            $records[] = new Record($row, $this->mapper->hydrate($row));
        }

        return $records;
    }

    /** @return Generator<int, array<string, mixed>> */
    private function convertedRows(QueryBuilder $query): Generator
    {
        foreach ($this->sql->rows($query, $this->locked, self::ALIAS) as $row) {
            yield $this->mapper->convert($row);
        }
    }

    /** Check read prerequisites before handling a malformed ID or an empty list. */
    public function entityKey(string $operation): PrimaryKey
    {
        $key = $this->mapper->key($operation);
        $this->mapping->requireHydrator('Reading entities');
        $this->assertLockTransaction();

        return $key;
    }

    /** Reads that end before their SQL still require a transaction when locked. */
    private function assertLockTransaction(): void
    {
        if ($this->locked) {
            $this->sql->assertTransaction();
        }
    }

    private function fields(string $alias = self::ALIAS): FieldResolver
    {
        $query = $this->sql->builder()->from($this->sql->quote($this->mapping->table), $alias);

        return new FieldResolver($this->sql, $this->mapping, $query, $alias, $this->locale);
    }

    private function applyCriteria(FieldResolver $fields): QueryBuilder
    {
        $query = $fields->query;
        $criteria = Filter::all(...$this->conditions);
        $predicate = (new PredicateCompiler($this->sql, $this->mapping, $query, $fields))->compile($criteria);
        $query->where(is_bool($predicate) ? ($predicate ? '1 = 1' : '1 = 0') : $predicate);

        SoftDelete::restrict($query, $this->mapping, $this->visibility, $fields->expression(...));
        // Every part of the statement has bound its values by now, translation joins included.
        $this->sql->assertParameters(Sql::boundCount($query));

        return $query;
    }
}
