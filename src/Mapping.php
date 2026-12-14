<?php

declare(strict_types=1);

namespace Solo\Repository;

use Closure;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use Solo\Repository\Internal\Identifier;
use Solo\Repository\Internal\KeyType;
use Solo\Repository\Internal\ModelColumns;
use Solo\Repository\Internal\UnknownName;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\Relation;

/**
 * @template-covariant T of object
 */
final readonly class Mapping
{
    /** @var array<string, string> */
    public array $columns;

    /** @var (Closure(array<string, mixed>): T)|null NULL for a mapping that is never read into entities. */
    public ?Closure $hydrate;

    /** Whether the database generates the primary key; always false without one. */
    public bool $generatedId;

    /** @var array<string, string> */
    private array $readColumns;

    /**
     * @param array<string, Type|string> $columns
     * @param (callable(array<string, mixed>): T)|null $hydrate NULL for a table read only through rows(),
     *                                                       aggregates and dbalQuery(); reads that build
     *                                                       entities then throw before SQL.
     * @param string|null $primaryKey NULL for a table without a single-column key, such as one with a
     *                                composite key; its rows are then read and changed by criteria only.
     * @param bool|null $generatedId NULL infers generation for integer primary keys only.
     * @param array<string, Relation> $relations
     * @param list<string> $pageOrderKey The columns that identify a row of a table without a primary
     *                                   key, such as those of its composite key, which ReadQuery::page()
     *                                   ends orders with as it ends a keyed mapping's with the primary
     *                                   key. Nothing else reads them: rows are still not addressed by them.
     * @param class-string<T>|null $model The class the hydrator builds, when the mapping names it, as of()
     *                                    does. The package does not read it: it is there for tools and tests.
     */
    public function __construct(
        public string $table,
        array $columns,
        ?callable $hydrate = null,
        public ?string $primaryKey = 'id',
        ?bool $generatedId = null,
        public ?string $softDeleteColumn = null,
        public ?Translations $translations = null,
        public array $relations = [],
        public array $pageOrderKey = [],
        public ?string $model = null,
    ) {
        Identifier::assert($table);
        if ($primaryKey !== null) {
            Identifier::assert($primaryKey);
        }
        $this->columns = self::normalizeColumns($columns);
        $this->validateRelations($relations);

        $translated = $translations->types ?? [];
        if (array_intersect_key($columns, $translated) !== []) {
            throw new InvalidArgumentException('Translated columns must not overlap with base columns.');
        }

        if ($primaryKey === null && $translations !== null) {
            throw new InvalidArgumentException('Translations require a primary key.');
        }
        $this->generatedId = $primaryKey !== null && $this->resolveGeneratedId($primaryKey, $generatedId);
        $this->validatePageOrderKey($pageOrderKey);

        if ($softDeleteColumn !== null) {
            Identifier::assert($softDeleteColumn);
            $softDeleteType = $this->columnType($softDeleteColumn);
            $dateTimeTypes = [
                Types::DATETIME_MUTABLE,
                Types::DATETIME_IMMUTABLE,
                Types::DATETIMETZ_MUTABLE,
                Types::DATETIMETZ_IMMUTABLE,
            ];

            if (!in_array($softDeleteType, $dateTimeTypes, true)) {
                throw new InvalidArgumentException('The soft-delete column must use a datetime or datetimetz type.');
            }
        }

        $this->hydrate = $hydrate === null ? null : Closure::fromCallable($hydrate);
        $this->readColumns = $this->columns + $translated;
    }

    /**
     * The mapping of a model whose constructor takes the row: each parameter is the column of the
     * same name, read as the DBAL type its PHP type implies (int: bigint, string: string, and so on;
     * see the API reference), and the hydrator passes the converted row to the constructor by name,
     * building a backed enum with from(). $types names the columns the default misreads, such as a
     * date, decimal or binary one. Translated fields are not columns: Translations names them.
     *
     * @template M of object
     * @param class-string<M> $model
     * @param array<string, Type|string> $types Column => type, for the columns the defaults miss.
     * @param list<string> $except Parameters with defaults that the table has no column for.
     * @param array<string, Relation> $relations
     * @param list<string> $pageOrderKey
     * @return self<M>
     */
    public static function of(
        string $model,
        string $table,
        array $types = [],
        array $except = [],
        ?string $primaryKey = 'id',
        ?bool $generatedId = null,
        ?string $softDeleteColumn = null,
        ?Translations $translations = null,
        array $relations = [],
        array $pageOrderKey = [],
    ): self {
        [$columns, $hydrate] = ModelColumns::of($model, $types, $except, $translations->types ?? []);

        return new self(
            table: $table,
            columns: $columns,
            hydrate: $hydrate,
            primaryKey: $primaryKey,
            generatedId: $generatedId,
            softDeleteColumn: $softDeleteColumn,
            translations: $translations,
            relations: $relations,
            pageOrderKey: $pageOrderKey,
            model: $model,
        );
    }

    /** @internal The primary key that an operation addresses rows by. */
    public function requirePrimaryKey(string $operation): string
    {
        return $this->primaryKey ?? throw new LogicException(
            sprintf('%s requires a primary key; mapping "%s" has none.', $operation, $this->table),
        );
    }

    /**
     * @internal The hydrator that an operation builds entities with.
     * @return Closure(array<string, mixed>): T
     */
    public function requireHydrator(string $operation): Closure
    {
        return $this->hydrate ?? throw new LogicException(
            sprintf('%s requires a hydrator; mapping "%s" has none.', $operation, $this->table),
        );
    }

    public function columnType(string $column): string
    {
        if (!array_key_exists($column, $this->columns)) {
            throw new InvalidArgumentException(
                UnknownName::message('column', $column, $this->table, array_keys($this->columns)),
            );
        }

        return $this->columns[$column];
    }

    public function fieldType(string $field): string
    {
        if (!array_key_exists($field, $this->readColumns)) {
            throw new InvalidArgumentException(
                UnknownName::message('field', $field, $this->table, array_keys($this->readColumns)),
            );
        }

        return $this->readColumns[$field];
    }

    /** @return array<string, string> */
    public function readColumns(): array
    {
        return $this->readColumns;
    }

    public function relation(string $name): Relation
    {
        if (!array_key_exists($name, $this->relations)) {
            throw new InvalidArgumentException(
                UnknownName::message('relation', $name, $this->table, array_keys($this->relations)),
            );
        }

        return $this->relations[$name];
    }

    /**
     * @internal The relation a path follows, which only BelongsTo can be: one target row per owner.
     * @return BelongsTo<object, object>
     */
    public function requireBelongsTo(string $name): BelongsTo
    {
        $relation = $this->relation($name);
        if (!$relation instanceof BelongsTo) {
            throw new InvalidArgumentException(
                sprintf('An order path follows BelongsTo relations only; "%s" is not one.', $name),
            );
        }

        return $relation;
    }

    /** @param array<mixed> $relations */
    private function validateRelations(array $relations): void
    {
        foreach ($relations as $name => $relation) {
            if (!is_string($name) || !$relation instanceof Relation) {
                throw new InvalidArgumentException(
                    'Mapping relations must map relation names to Relation definitions.',
                );
            }
            Identifier::assert($name);
            if ($this->primaryKey === null && !$relation instanceof BelongsTo) {
                throw new InvalidArgumentException(
                    sprintf('Relation "%s" requires a primary key on its owner.', $name),
                );
            }
            $this->columnType($relation->ownerKey($this));
        }
    }

    private function resolveGeneratedId(string $primaryKey, ?bool $generatedId): bool
    {
        $keyType = KeyType::of($this->columnType($primaryKey));
        if ($keyType === null) {
            throw new InvalidArgumentException(
                'The primary key must use an integer, string, ASCII string or GUID type.',
            );
        }

        if ($generatedId === true && $keyType !== KeyType::Integer) {
            throw new InvalidArgumentException('Generated IDs require a smallint, integer or bigint primary key.');
        }

        return $generatedId ?? $keyType === KeyType::Integer;
    }

    /** @param array<mixed> $pageOrderKey */
    private function validatePageOrderKey(array $pageOrderKey): void
    {
        if ($pageOrderKey === []) {
            return;
        }
        if ($this->primaryKey !== null) {
            throw new InvalidArgumentException('Only a mapping without a primary key takes a page order key.');
        }
        if (!array_is_list($pageOrderKey)) {
            throw new InvalidArgumentException('A page order key must list column names.');
        }
        foreach ($pageOrderKey as $column) {
            if (!is_string($column)) {
                throw new InvalidArgumentException('A page order key must list column names.');
            }
            $this->columnType($column);
        }
        if (count(array_unique($pageOrderKey)) !== count($pageOrderKey)) {
            throw new InvalidArgumentException('A page order key must name each column once.');
        }
    }

    /**
     * @param array<mixed> $columns
     * @return array<string, string>
     */
    private static function normalizeColumns(array $columns): array
    {
        $normalized = [];
        foreach ($columns as $column => $type) {
            $type = $type instanceof Type ? $type->value : $type;
            if (!is_string($column)) {
                throw new InvalidArgumentException('Mapping columns must be keyed by column names.');
            }

            Identifier::assert($column);

            // A mapping has no connection to ask which names are types: a Repository resolves them.
            if (!is_string($type)) {
                throw new InvalidArgumentException(
                    sprintf('Column "%s" must use a registered DBAL type name.', $column),
                );
            }
            $normalized[$column] = $type;
        }

        return $normalized;
    }
}
