<?php

declare(strict_types=1);

namespace Solo\Repository;

use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use Solo\Repository\Internal\LoadPlan;
use Solo\Repository\Internal\Locale;
use Solo\Repository\Internal\PrimaryKey;
use Solo\Repository\Internal\ReadExecutor;
use UnexpectedValueException;

/**
 * Shared read operations. A repository starts with the default settings.
 * Calling a modifier always returns a fresh ReadQuery without write methods.
 *
 * @template-covariant T of object
 */
readonly class ReadQuery
{
    /** Field types whose sum and average keep their meaning; other types would corrupt the result. */
    private const array NUMERIC_TYPES = [
        Types::SMALLINT,
        Types::INTEGER,
        Types::BIGINT,
        Types::DECIMAL,
        Types::FLOAT,
        Types::SMALLFLOAT,
    ];

    private const string ALIAS_PATTERN = '/\A[a-z_][a-z0-9_]*\z/';

    /**
     * @internal Start from a Repository.
     * @param ReadExecutor<T> $executor
     */
    protected function __construct(private ReadExecutor $executor)
    {
    }

    /**
     * Restrict all reads on the returned query. Each call adds an AND condition.
     *
     * @param array<string, mixed>|Filter $criteria
     * @return self<T>
     */
    final public function where(array|Filter $criteria): self
    {
        return $this->copy(condition: $criteria);
    }

    /** @return self<T> */
    final public function withVisibility(Visibility $visibility): self
    {
        return $this->copy(visibility: $visibility);
    }

    /** @return self<T> */
    final public function withLocale(string $locale, ?string $fallback = null): self
    {
        return $this->copy(locale: new Locale($locale, $fallback));
    }

    /**
     * @param list<string|Load> $relations
     * @return self<T>
     */
    final public function with(array $relations): self
    {
        return $this->copy(loads: LoadPlan::from($relations));
    }

    /**
     * The same read as a locking one: find(), findOrFail(), findMany(), first(), all(),
     * rows(), pluck(), pairs(), value(), exists() and iterateById() run SELECT ... FOR UPDATE
     * and lock the rows they read until the surrounding transaction ends. Outside a transaction
     * they throw LogicException. A locking read never answers from the snapshot of a
     * REPEATABLE READ transaction. MySQL reads the latest
     * committed rows, while PostgreSQL, and MariaDB with innodb_snapshot_isolation (its default
     * since 11.6), reject a row changed since the snapshot as a serialization failure. The lock
     * covers the rows of this table (MariaDB, which has no FOR UPDATE OF, also locks the rows
     * the statement joins). Relation loads read without locks. Aggregates, page() and dbalQuery()
     * throw LogicException. SQLite has no row locks and runs the plain SELECT.
     *
     * @return self<T>
     */
    final public function forUpdate(): self
    {
        return $this->copy(locked: true);
    }

    /** @return T|null */
    final public function find(int|string $id): ?object
    {
        return $this->findEntity('find()', $id);
    }

    /**
     * @return T
     * @throws RecordNotFoundException When the read sees no row with the ID.
     */
    final public function findOrFail(int|string $id): object
    {
        return $this->findEntity('findOrFail()', $id)
            ?? throw new RecordNotFoundException($this->executor->mapping->table, $id);
    }

    /** @return T|null */
    private function findEntity(string $operation, int|string $id): ?object
    {
        return $this->where($this->requireEntityKey($operation)->criteria($id))->first();
    }

    /**
     * The entities with these IDs that the read sees, by ID: an ID without a visible row has no
     * entry, and an ID given twice has one. Any number of IDs is read, in statements of at most
     * 5000, each within the parameter limit. Integer keys come in ascending order; other keys in
     * the order of the database within a statement. As find() does, it rejects an ID the type of
     * the key rejects. Each key uses the ID stored in the database, even when a case-insensitive
     * collation or a UUID column matches a different spelling. PHP converts canonical integer
     * strings such as "7" to integer array keys when they fit in a PHP integer.
     *
     * @param list<int|string> $ids
     * @return array<T>
     */
    final public function findMany(array $ids): array
    {
        $key = $this->requireEntityKey('findMany()');

        return $this->executor->findMany($key, $ids);
    }

    /**
     * @param array<string, string> $orderBy Fields, or relation paths to fields of BelongsTo targets.
     * @return T|null
     */
    final public function first(array $orderBy = []): ?object
    {
        self::checkArguments(func_num_args(), 1);
        return $this->all($orderBy, 1)[0] ?? null;
    }

    /**
     * @param array<string, string> $orderBy Fields, or relation paths to fields of BelongsTo targets.
     * @return list<T>
     */
    final public function all(
        array $orderBy = [],
        ?int $limit = null,
        int $offset = 0,
    ): array {
        $this->executor->mapping->requireHydrator('Reading entities');

        return $this->executor->entities($orderBy, $limit, $offset);
    }

    /**
     * One page of the matching entities and the number of them on all pages: read in the
     * request's order ended by the primary key, or by the page order key of a mapping without one
     * (PageRequest::orderEndingWith()), and counted by count() only when the rows cannot tell the
     * total (Page::of()). A mapping with neither needs an order of its own, unique for stable
     * pages. A locking read throws LogicException, since the count would not lock what it counts.
     *
     * @return Page<T>
     */
    final public function page(PageRequest $request): Page
    {
        self::checkArguments(func_num_args(), 1);
        $this->assertUnlocked('Pages');
        $items = $this->all($this->pageOrder($request), $request->perPage, $request->offset());

        return Page::of($items, $request, $this->count(...));
    }

    final public function exists(): bool
    {
        self::checkArguments(func_num_args(), 0);
        return $this->executor->scalar('1', limit: 1) !== false;
    }

    final public function count(): int
    {
        self::checkArguments(func_num_args(), 0);
        $this->assertUnlocked('Aggregates');

        return (int) self::number($this->executor->scalar('COUNT(*)'), 'COUNT(*)');
    }

    /**
     * Sum of a numeric field over the matching rows, converted by the field type; zero when nothing matches.
     */
    final public function sum(string $field): mixed
    {
        self::checkArguments(func_num_args(), 1);
        $this->assertNumeric($field);

        return $this->convert($field, $this->aggregate('SUM', $field) ?? 0);
    }

    /**
     * Smallest value of a field over the matching rows, converted by the field type; NULL when nothing matches.
     */
    final public function min(string $field): mixed
    {
        self::checkArguments(func_num_args(), 1);
        return $this->convert($field, $this->aggregate('MIN', $field));
    }

    /**
     * Largest value of a field over the matching rows, converted by the field type; NULL when nothing matches.
     */
    final public function max(string $field): mixed
    {
        self::checkArguments(func_num_args(), 1);
        return $this->convert($field, $this->aggregate('MAX', $field));
    }

    /**
     * Average of a numeric field over the matching rows; NULL when nothing matches.
     */
    final public function avg(string $field): ?float
    {
        self::checkArguments(func_num_args(), 1);
        $this->assertNumeric($field);
        $average = $this->aggregate('AVG', $field);

        return $average === null ? null : (float) self::number($average, 'AVG()');
    }

    /**
     * @param list<string> $columns
     * @param array<string, string> $orderBy Fields, or relation paths to fields of BelongsTo targets.
     * @return list<array<string, mixed>>
     */
    final public function rows(
        array $columns,
        array $orderBy = [],
        ?int $limit = null,
        int $offset = 0,
    ): array {
        if ($this->executor->loads->nodes !== []) {
            throw new InvalidArgumentException('Rows cannot load relations; use with([]) for a partial projection.');
        }

        return $this->executor->rows($columns, $orderBy, $limit, $offset);
    }

    /**
     * The values of one field over the matching rows, converted by the field type: rows() of a
     * single column, without the row around each value.
     *
     * @param array<string, string> $orderBy Fields, or relation paths to fields of BelongsTo targets.
     * @return list<mixed>
     */
    final public function pluck(
        string $field,
        array $orderBy = [],
        ?int $limit = null,
        int $offset = 0,
    ): array {
        return array_column($this->rows([$field], $orderBy, $limit, $offset), $field);
    }

    /**
     * Keyed values in query order. The last row wins for a repeated key.
     *
     * @param array<string, string> $orderBy
     * @return array<int|string, mixed>
     */
    final public function pairs(
        string $key,
        string $value,
        array $orderBy = [],
        ?int $limit = null,
        int $offset = 0,
    ): array {
        $columns = $key === $value ? [$key] : [$key, $value];
        $pairs = [];
        foreach ($this->rows($columns, $orderBy, $limit, $offset) as $row) {
            $index = $row[$key];
            if (!is_int($index) && !is_string($index)) {
                throw new UnexpectedValueException(sprintf('Key "%s" must be an integer or string.', $key));
            }
            $pairs[$index] = $row[$value];
        }

        return $pairs;
    }

    /**
     * The field of the first matching row in the order given, converted by the field type. NULL
     * is the answer both when no row matches and when the field of that row is NULL: exists()
     * tells them apart.
     *
     * @param array<string, string> $orderBy Fields, or relation paths to fields of BelongsTo targets.
     */
    final public function value(string $field, array $orderBy = []): mixed
    {
        self::checkArguments(func_num_args(), 2);
        return $this->rows([$field], $orderBy, 1)[0][$field] ?? null;
    }

    /**
     * A DBAL query over the visible rows that match the criteria, for SQL the read methods cannot
     * express. It selects nothing: add the SELECT and any joins, grouping or order, naming this
     * table by the alias. Add conditions with andWhere(), never where(): where() replaces the
     * whole WHERE clause and silently drops the criteria and the soft-delete condition. Values
     * are bound as named parameters, so bind further values with createNamedParameter(). An IN
     * list is one ArrayParameterType parameter that DBAL expands when it runs the statement, so
     * run the builder itself or pass getParameterTypes() along with getParameters(). Its rows
     * are not converted through the mapping.
     *
     * @param string $alias A lowercase SQL identifier, so that unquoted references match it on every platform.
     */
    final public function dbalQuery(string $alias): QueryBuilder
    {
        self::checkArguments(func_num_args(), 1);
        $this->assertUnlocked('Query builders');
        if ($this->executor->loads->nodes !== []) {
            throw new InvalidArgumentException('Query builders cannot load relations; use with([]) for SQL.');
        }
        if (preg_match(self::ALIAS_PATTERN, $alias) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Query alias "%s" must be a lowercase SQL identifier.', $alias),
            );
        }

        return $this->executor->filtered($alias);
    }

    /**
     * Read ascending integer primary keys in bounded batches, without a snapshot guarantee.
     * Validation runs immediately; SQL starts when the iterable is consumed.
     *
     * @return iterable<T>
     */
    final public function iterateById(int $batchSize = 500): iterable
    {
        return $this->executor->iterateById($batchSize);
    }

    /**
     * @param 'SUM'|'MIN'|'MAX'|'AVG' $function
     */
    private function aggregate(string $function, string $field): mixed
    {
        $this->assertUnlocked('Aggregates');

        return $this->executor->scalar($function, $field);
    }

    /** @return array<string, 'ASC'|'DESC'> */
    private function pageOrder(PageRequest $request): array
    {
        $mapping = $this->executor->mapping;
        $key = $mapping->primaryKey === null ? $mapping->pageOrderKey : [$mapping->primaryKey];
        if ($key !== []) {
            return $request->orderEndingWith(...$key);
        }
        if ($request->orderBy === []) {
            // Without an order the database picks one per statement, and pages overlap.
            throw new InvalidArgumentException(sprintf(
                'Pages of mapping "%s" need an order: it has neither a primary key nor a page order key.',
                $mapping->table,
            ));
        }

        return $request->orderBy;
    }

    /**
     * The same read with the given settings replaced; a lock, once asked for, is kept.
     *
     * @param array<string, mixed>|Filter|null $condition
     * @return self<T>
     */
    private function copy(
        ?Visibility $visibility = null,
        ?Locale $locale = null,
        ?LoadPlan $loads = null,
        bool $locked = false,
        array|Filter|null $condition = null,
    ): self {
        $current = $this->executor;

        return new self(new ReadExecutor(
            $current->mapper,
            $visibility ?? $current->visibility,
            $locale ?? $current->locale,
            $locked || $current->locked,
            $loads ?? $current->loads,
            $condition === null ? $current->conditions : [...$current->conditions, $condition],
        ));
    }

    /** Check read prerequisites before handling a malformed ID or an empty list. */
    private function requireEntityKey(string $operation): PrimaryKey
    {
        $key = $this->executor->mapper->key($operation);
        $this->executor->mapping->requireHydrator('Reading entities');
        $this->executor->assertLockTransaction();

        return $key;
    }

    /** PHP silently accepts surplus positional arguments, which could discard a filter. */
    private static function checkArguments(int $given, int $expected): void
    {
        if ($given > $expected) {
            throw new InvalidArgumentException('Too many arguments for this read. Pass filters to where().');
        }
    }

    private function assertUnlocked(string $operation): void
    {
        if ($this->executor->locked) {
            throw new LogicException($operation . ' do not lock rows; lock them with a locking all() or rows().');
        }
    }

    private function assertNumeric(string $field): void
    {
        if (!in_array($this->executor->mapping->fieldType($field), self::NUMERIC_TYPES, true)) {
            throw new InvalidArgumentException(
                sprintf('Sums and averages require a numeric field; "%s" is not.', $field),
            );
        }
    }

    private function convert(string $field, mixed $value): mixed
    {
        return $this->executor->mapper->convert([$field => $value])[$field];
    }

    /** @return int|float|numeric-string */
    private static function number(mixed $value, string $expression): int|float|string
    {
        if (!is_numeric($value)) {
            throw new UnexpectedValueException($expression . ' did not return a number.');
        }

        return $value;
    }
}
