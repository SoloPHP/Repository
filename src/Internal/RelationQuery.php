<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Closure;
use Doctrine\DBAL\Query\QueryBuilder;
use Generator;
use LogicException;
use Solo\Repository\Relations\BelongsToMany;
use Solo\Repository\Relations\Relation;

/**
 * One relation's target SELECT and its key matching strategy. Each batch gets its own bindings.
 *
 * @internal
 */
final readonly class RelationQuery
{
    /** @var ReadExecutor<object> */
    public ReadExecutor $target;
    private string $ownerColumn;
    private string $targetColumn;
    /** Extra column carrying the canonical owner ID when SQL matches string keys. */
    private ?string $ownerAlias;
    /** @var positive-int */
    private int $batchSize;

    private QueryBuilder $query;
    private ?QueryBuilder $links;
    private string $keyType;
    private Sql $sql;

    /** @param ReadExecutor<object> $owner */
    public function __construct(private ReadExecutor $owner, Relation $relation, LoadNode $node)
    {
        $this->sql = $owner->sql;
        $load = $node->load;
        $mapping = $relation->resolve($owner->mapping);
        $mapping->requireHydrator(sprintf('Loading relation "%s"', $load->name));
        $this->ownerColumn = $relation->ownerKey($owner->mapping);
        $this->targetColumn = $relation->targetKey($mapping);
        $join = !$relation instanceof BelongsToMany
            && KeyType::of($mapping->columnType($this->targetColumn)) !== KeyType::Integer;
        if ($join && $owner->mapping->primaryKey === null) {
            throw new LogicException(sprintf(
                'Loading relation "%s" by string keys requires a primary key; mapping "%s" has none.',
                $load->name,
                $owner->mapping->table,
            ));
        }

        $this->target = new ReadExecutor(
            new RowMapper($mapping, $this->sql),
            $load->visibility,
            $owner->locale,
            loads: $node->children,
            conditions: [$load->criteria],
        );
        $this->query = $this->target->selectAll($load->orderBy ?: $relation->orderBy);
        $this->batchSize = $this->sql->keyBatchSize(Sql::boundCount($this->query));
        $this->ownerAlias = $join ? $this->joinOwners($relation) : null;

        if ($join || $relation instanceof BelongsToMany) {
            $key = $owner->mapping->requirePrimaryKey('Matching relation owners');
            $this->keyType = $owner->mapping->columnType($key);
        } else {
            $this->keyType = $mapping->columnType($this->targetColumn);
        }

        if ($relation instanceof BelongsToMany) {
            $this->links = $this->prepareLinks($relation);
        } else {
            $this->links = null;
            $column = $join ? $this->ownerKey() : $this->sql->qualified(ReadExecutor::ALIAS, $this->targetColumn);
            $this->query->andWhere($column . ' IN (:br_keys)');
        }
    }

    /**
     * Return groups in owner order, including an empty group for a missing or null key.
     *
     * @param list<Record<object>> $owners
     * @param array<int, int|string> $ids Canonical IDs, empty for keyless owners.
     * @param Closure(list<Record<object>>): void $loadChildren
     * @return Generator<int, list<object>>
     */
    public function groups(array $owners, array $ids, Closure $loadChildren): Generator
    {
        // An integer FK is itself the lookup key, even for owners without a primary key.
        // Joined rows and pivot rows refer to the owner's canonical primary key instead.
        $byId = $this->ownerAlias !== null || $this->ownerColumn === $this->owner->mapping->primaryKey;
        $values = [];
        $keys = [];
        foreach ($owners as $index => $owner) {
            $value = $owner->row[$this->ownerColumn];
            if ($value === null) {
                continue;
            }
            $id = $byId ? $ids[$index] : PrimaryKey::keyValue($value);
            $key = PrimaryKey::index($id);
            $keys[$index] = $key;
            $values[$key] = $id;
        }

        $groups = [];
        foreach (array_chunk($values, $this->batchSize) as $chunk) {
            // Each match key occurs in exactly one batch.
            $this->sql->bindKeys($this->query, $this->keyType, $chunk);
            $groups += $this->ownerAlias !== null
                ? $this->joined($loadChildren)
                : $this->byKey($chunk, $loadChildren);
        }

        foreach ($owners as $index => $_) {
            yield $index => isset($keys[$index]) ? ($groups[$keys[$index]] ?? []) : [];
        }
    }

    /**
     * @param non-empty-list<int|string> $keys
     * @param Closure(list<Record<object>>): void $loadChildren
     * @return array<string, list<object>>
     */
    private function byKey(array $keys, Closure $loadChildren): array
    {
        $links = $this->linkedOwners($keys);
        if ($links === []) {
            return [];
        }

        $groups = [];
        $records = $this->target->records($this->query);
        $loadChildren($records);
        foreach ($records as $record) {
            $value = $record->row[$this->targetColumn];
            if ($links === null) {
                $groups[PrimaryKey::index($value)][] = $record->entity;
                continue;
            }

            $target = $this->target->mapper->key()->indexFromDatabase($value);
            foreach ($links[$target] ?? [] as $owner => $_) {
                $groups[$owner][] = $record->entity;
            }
        }

        return $groups;
    }

    /**
     * A JOIN can return one target for several owners. Hydrate it and load its children once.
     *
     * @param Closure(list<Record<object>>): void $loadChildren
     * @return array<string, list<object>>
     */
    private function joined(Closure $loadChildren): array
    {
        $mapper = $this->target->mapper;
        $primaryKey = $mapper->mapping->primaryKey;
        $records = [];
        $pairs = [];
        foreach ($this->sql->rows($this->query) as $row) {
            $ownerKey = $this->owner->mapper->key()->indexFromDatabase($row[$this->ownerAlias]);
            unset($row[$this->ownerAlias]);
            // A keyless HasOne or HasMany row joins only one owner.
            $key = $primaryKey === null
                ? count($records)
                : $mapper->key()->indexFromDatabase($row[$primaryKey]);
            if (!isset($records[$key])) {
                $row = $mapper->convert($row);
                $records[$key] = new Record($row, $mapper->hydrate($row));
            }
            $pairs[] = [$ownerKey, $records[$key]];
        }
        $loadChildren(array_values($records));

        $groups = [];
        foreach ($pairs as [$key, $record]) {
            $groups[$key][] = $record->entity;
        }

        return $groups;
    }

    /** Match foreign keys under the referenced column's collation and select the owner's stored ID. */
    private function joinOwners(Relation $relation): string
    {
        $column = 'br_owner_id';
        $target = $this->target->mapping;
        $fields = $target->readColumns();
        while (isset($fields[$column])) {
            $column .= '_';
        }

        $owner = $this->owner->mapping;
        $this->query->innerJoin(
            ReadExecutor::ALIAS,
            $this->sql->quote($owner->table),
            'br_owner',
            $relation->joinCondition($this->sql, 'br_owner', $owner, ReadExecutor::ALIAS, $target),
        )->addSelect($this->ownerKey() . ' AS ' . $this->sql->quote($column));

        return $column;
    }

    /** @param BelongsToMany<object, object> $relation */
    private function prepareLinks(BelongsToMany $relation): QueryBuilder
    {
        // Bind owners, so even a large collection stays in one ordered result.
        $links = $this->pivot($relation)
            ->select(
                $this->ownerKey() . ' AS br_owner_id',
                $this->sql->qualified('br_target', $this->targetColumn) . ' AS br_target_id',
            )
            ->innerJoin(
                'br_pivot',
                $this->sql->quote($this->target->mapping->table),
                'br_target',
                $this->targetJoin($relation, 'br_target'),
            );
        $pivot = $this->pivot($relation)->select('1')
            ->andWhere($this->targetJoin($relation, ReadExecutor::ALIAS));
        $this->query->andWhere('EXISTS (' . $pivot->getSQL() . ')');

        return $links;
    }

    /**
     * Resolve both sides of the pivot to stored primary keys before comparing them in PHP.
     *
     * @param non-empty-list<int|string> $keys
     * @return array<string, array<string, true>>|null Owner keys by target key, null for direct relations.
     */
    private function linkedOwners(array $keys): ?array
    {
        $query = $this->links;
        if ($query === null) {
            return null;
        }

        $this->sql->bindKeys($query, $this->keyType, $keys);
        $owners = [];
        foreach ($this->sql->rows($query) as $row) {
            $owner = $this->owner->mapper->key()->indexFromDatabase($row['br_owner_id']);
            $target = $this->target->mapper->key()->indexFromDatabase($row['br_target_id']);
            $owners[$target][$owner] = true;
        }

        return $owners;
    }

    /**
     * Both the pivot read and the target's EXISTS restrict the same owners. A subquery
     * binds its parameters on the enclosing SELECT.
     *
     * @param BelongsToMany<object, object> $via
     */
    private function pivot(BelongsToMany $via): QueryBuilder
    {
        $pivot = $this->sql->builder()->from($this->sql->quote($via->pivotTable), 'br_pivot')
            ->innerJoin(
                'br_pivot',
                $this->sql->quote($this->owner->mapping->table),
                'br_owner',
                $this->ownerKey() . ' = ' . $this->sql->qualified('br_pivot', $via->foreignPivotKey),
            );

        return $pivot->where($this->ownerKey() . ' IN (:br_keys)');
    }

    /** @param BelongsToMany<object, object> $via */
    private function targetJoin(BelongsToMany $via, string $alias): string
    {
        return $this->sql->qualified($alias, $this->targetColumn)
            . ' = ' . $this->sql->qualified('br_pivot', $via->relatedPivotKey);
    }

    private function ownerKey(): string
    {
        return $this->sql->qualified('br_owner', $this->owner->mapping->requirePrimaryKey('Matching relation owners'));
    }
}
