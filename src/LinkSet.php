<?php

declare(strict_types=1);

namespace Solo\Repository;

use Doctrine\DBAL\Result;
use InvalidArgumentException;
use Solo\Repository\Internal\Dialect;
use Solo\Repository\Internal\Insert;
use Solo\Repository\Internal\KeyType;
use Solo\Repository\Internal\PrimaryKey;
use Solo\Repository\Internal\RowMapper;
use Solo\Repository\Internal\Sql;
use Solo\Repository\Relations\BelongsToMany;

/**
 * Physical pivot writes. A pair another writer stored first is skipped, not raised; transactions
 * provide rollback, not serialization of concurrent edits to one set.
 */
final readonly class LinkSet
{
    /** SQLite allows 500 compound SELECT terms by default (SQLITE_MAX_COMPOUND_SELECT). */
    private const int COMPOUND_SELECT_BATCH = 450;

    /** @var BelongsToMany<object, object> */
    private BelongsToMany $relation;

    private PrimaryKey $ownerKey;
    private PrimaryKey $targetKey;
    private Sql $sql;

    /**
     * @internal Obtain link sets from Repository::links().
     * @param RowMapper<object> $ownerMapper
     */
    public function __construct(RowMapper $ownerMapper, string $relation)
    {
        $this->sql = $ownerMapper->sql;
        $mapping = $ownerMapper->mapping;
        $definition = $mapping->relation($relation);
        if (!$definition instanceof BelongsToMany) {
            throw new InvalidArgumentException('LinkSet requires a BelongsToMany relation.');
        }
        $this->relation = $definition;
        $this->ownerKey = $ownerMapper->key('Matching a relation owner');
        $this->targetKey = new PrimaryKey($definition->resolve($mapping), $this->sql);
    }

    /** @param list<int|string> $ids */
    public function attach(int|string $id, array $ids): void
    {
        $this->writeLinks($id, $ids, removeMissing: false);
    }

    /** @param list<int|string> $ids */
    public function detach(int|string $id, array $ids): void
    {
        $id = $this->ownerKey->normalize($id);
        $ids = $this->targetKey->normalizeMany($ids);
        if ($ids === []) {
            return;
        }

        $this->sql->transaction(fn () => $this->deleteLinks($id, $ids));
    }

    /** @param list<int|string> $ids */
    public function sync(int|string $id, array $ids): void
    {
        $this->writeLinks($id, $ids, removeMissing: true);
    }

    /** @param list<int|string> $ids */
    private function writeLinks(int|string $id, array $ids, bool $removeMissing): void
    {
        $id = $this->ownerKey->normalize($id);
        $ids = $this->targetKey->normalizeMany($ids);

        if (!$removeMissing && $ids === []) {
            return;
        }

        $this->sql->transaction(function () use ($id, $ids, $removeMissing): void {
            if ($ids === []) {
                $condition = $this->ownerCondition();
                $this->sql->statement(
                    'DELETE FROM ' . $this->sql->quote($this->relation->pivotTable) . ' WHERE ' . $condition,
                    [$id],
                    [$this->ownerKey->type],
                );

                return;
            }
            $this->lockSqlite();
            $id = $this->canonicalOwnerId($id);
            $ids = $this->canonicalTargetIds($ids);
            $existing = $this->existingIds($id, $removeMissing ? null : $ids);
            if ($removeMissing) {
                $this->deleteLinks($id, array_diff_key($existing, $ids));
            }
            $this->insertLinks($id, array_diff_key($ids, $existing));
        });
    }

    /**
     * SQLite ignores its busy timeout when a transaction that has already read starts to write
     * during another write. A DELETE of no rows takes the write lock before the first read, so the
     * operation waits for the other writer instead of failing at once.
     */
    private function lockSqlite(): void
    {
        if ($this->sql->dialect() === Dialect::SQLite) {
            $this->sql->statement(
                'DELETE FROM ' . $this->sql->quote($this->relation->pivotTable) . ' WHERE 1 = 0',
                [],
                [],
            );
        }
    }

    /**
     * The links the owner has, all of them or, given the targets to look for, at least those among
     * them: an owner may have many more links than one attach() adds. Every link is read when the
     * targets do not fit one statement, and for string keys, which the pivot may spell differently.
     *
     * @param array<string, int|string>|null $among
     * @return array<string, int|string>
     */
    private function existingIds(int|string $id, ?array $among): array
    {
        $condition = $this->ownerCondition('br_link_pivot');
        $physical = $this->sql->qualified('br_link_pivot', $this->relation->relatedPivotKey);
        $parameters = [$id];
        $types = [$this->ownerKey->type];
        if (
            $among !== null
            && $this->targetKey->family !== KeyType::String
            && count($among) <= $this->sql->keyBatchSize(1)
        ) {
            $condition .= ' AND ' . $physical . self::in(count($among));
            array_push($parameters, ...array_values($among));
            array_push($types, ...array_fill(0, count($among), $this->targetKey->type));
        }
        $canonical = $this->sql->qualified('br_link_target', $this->targetKey->column);
        $values = $this->sql->query(
            'SELECT COALESCE(' . $canonical . ', ' . $physical . ')'
                . ' FROM ' . $this->sql->quote($this->relation->pivotTable) . ' ' . $this->sql->quote('br_link_pivot')
                . ' LEFT JOIN ' . $this->sql->quote($this->targetKey->table) . ' ' . $this->sql->quote('br_link_target')
                . ' ON ' . $canonical . ' = ' . $physical
                . ' WHERE ' . $condition,
            $parameters,
            $types,
            static fn (Result $result) => $result->fetchFirstColumn(),
        );

        return $this->targetKey->normalizeMany($values);
    }

    private function canonicalOwnerId(int|string $id): int|string
    {
        if ($this->ownerKey->family !== KeyType::String) {
            return $id;
        }
        $canonical = $this->sql->query(
            'SELECT ' . $this->sql->quote($this->ownerKey->column)
                . ' FROM ' . $this->sql->quote($this->ownerKey->table)
                . ' WHERE ' . $this->sql->quote($this->ownerKey->column) . ' = ?',
            [$id],
            [$this->ownerKey->type],
            static fn (Result $result) => $result->fetchOne(),
        );

        return $canonical === false ? $id : $this->ownerKey->fromDatabase($canonical);
    }

    /**
     * @param array<string, int|string> $ids
     * @return array<string, int|string>
     */
    private function canonicalTargetIds(array $ids): array
    {
        if ($this->targetKey->family !== KeyType::String) {
            return $ids;
        }

        $canonical = [];
        $size = min(self::COMPOUND_SELECT_BATCH, $this->sql->parameterLimit());
        foreach (array_chunk($ids, $size) as $chunk) {
            // The empty first branch gives PostgreSQL UUID parameters their column type.
            $input = 'SELECT ' . $this->sql->quote($this->targetKey->column) . ' AS link_id FROM '
                . $this->sql->quote($this->targetKey->table) . ' WHERE 1 = 0'
                . str_repeat(' UNION ALL SELECT ?', count($chunk));
            $target = $this->sql->qualified('br_link_target', $this->targetKey->column);
            $candidate = $this->sql->qualified('br_link_input', 'link_id');
            $values = $this->sql->query(
                'SELECT COALESCE(' . $target . ', ' . $candidate . ')'
                    . ' FROM (' . $input . ') ' . $this->sql->quote('br_link_input')
                    . ' LEFT JOIN ' . $this->sql->quote($this->targetKey->table)
                    . ' ' . $this->sql->quote('br_link_target')
                    . ' ON ' . $target . ' = ' . $candidate,
                $chunk,
                array_fill(0, count($chunk), $this->targetKey->type),
                static fn (Result $result) => $result->fetchFirstColumn(),
            );
            $canonical += $this->targetKey->normalizeMany($values);
        }

        return $canonical;
    }

    /**
     * Matches the pivot rows of the owner whose ID the statement binds.
     *
     * @param string|null $pivot The alias of the pivot table; a DELETE has none.
     */
    private function ownerCondition(?string $pivot = null): string
    {
        return $this->keyCondition($this->ownerKey, $this->relation->foreignPivotKey, ' = ?', $pivot);
    }

    /**
     * Compares one side of the pivot rows with bound IDs. A string key is compared in its own
     * table, whose collation decides which spellings are equal.
     */
    private function keyCondition(
        PrimaryKey $key,
        string $pivotColumn,
        string $comparison,
        ?string $pivot = null,
    ): string {
        $foreign = $this->sql->qualified($pivot ?? $this->relation->pivotTable, $pivotColumn);
        if ($key->family !== KeyType::String) {
            return $foreign . $comparison;
        }

        $alias = $this->relation->pivotTable === 'br_link_key' ? 'br_link_key_1' : 'br_link_key';
        $primary = $this->sql->qualified($alias, $key->column);

        return 'EXISTS (SELECT 1 FROM ' . $this->sql->quote($key->table) . ' ' . $this->sql->quote($alias)
            . ' WHERE ' . $primary . ' = ' . $foreign . ' AND ' . $primary . $comparison . ')';
    }

    private static function in(int $count): string
    {
        return ' IN (' . implode(', ', array_fill(0, $count, '?')) . ')';
    }

    /**
     * Inserts the pairs the operation found missing. Another writer may store one of them after
     * that read: the pair then conflicts over the pivot's required UNIQUE pair and is skipped,
     * since it is the link the caller asked for. Every other error, a foreign-key violation
     * among them, still propagates.
     *
     * @param array<string, int|string> $ids
     */
    private function insertLinks(int|string $id, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $owner = $this->relation->foreignPivotKey;
        $target = $this->relation->relatedPivotKey;
        $columns = [$owner => $this->ownerKey->type, $target => $this->targetKey->type];
        $rows = [];
        foreach ($ids as $targetId) {
            $rows[] = [$owner => $id, $target => $targetId];
        }
        $insert = new Insert($this->sql, $this->relation->pivotTable, $columns);
        $insert->insertMissing($rows, [$owner, $target]);
    }

    /** @param array<string, int|string> $ids */
    private function deleteLinks(int|string $id, array $ids): void
    {
        $condition = $this->ownerCondition();
        foreach (array_chunk($ids, $this->sql->keyBatchSize(1)) as $chunk) {
            $targets = $this->keyCondition($this->targetKey, $this->relation->relatedPivotKey, self::in(count($chunk)));
            $this->sql->statement(
                'DELETE FROM ' . $this->sql->quote($this->relation->pivotTable)
                    . ' WHERE ' . $condition . ' AND ' . $targets,
                [$id, ...$chunk],
                [$this->ownerKey->type, ...array_fill(0, count($chunk), $this->targetKey->type)],
            );
        }
    }
}
