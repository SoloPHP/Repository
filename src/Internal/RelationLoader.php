<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Closure;
use LogicException;
use UnexpectedValueException;

/**
 * Prepares the load tree before the first read. Child loads complete before assignment,
 * so every owner sees the final instance of a shared target.
 *
 * @internal
 */
final readonly class RelationLoader
{
    /** @var list<array{RelationQuery, self, Closure, bool}> */
    private array $loads;

    /** @param ReadExecutor<object> $owner */
    public function __construct(private ReadExecutor $owner)
    {
        $loads = [];
        foreach ($owner->loads->nodes as $node) {
            $name = $node->load->name;
            $relation = $owner->mapping->relation($name);
            $assign = $relation->assign
                ?? throw new LogicException(sprintf('Relation "%s" has no assign callback to load into.', $name));
            $query = new RelationQuery($owner, $relation, $node);
            $loads[] = [$query, new self($query->target), $assign, $relation->isMany()];
        }
        $this->loads = $loads;
    }

    /** @param list<Record<object>> $records */
    public function load(array $records): void
    {
        if ($records === [] || $this->loads === []) {
            return;
        }

        $ids = [];
        $primaryKey = $this->owner->mapping->primaryKey;
        if ($primaryKey !== null) {
            $key = $this->owner->mapper->key();
            foreach ($records as $index => $record) {
                $ids[$index] = $key->fromDatabase($record->row[$primaryKey]);
            }
        }
        foreach ($this->loads as [$query, $children, $assign, $many]) {
            foreach ($query->groups($records, $ids, $children->load(...)) as $index => $group) {
                if (!$many && count($group) > 1) {
                    throw new UnexpectedValueException('A HasOne or BelongsTo relation matched more than one record.');
                }
                $owner = $records[$index];
                /** @var mixed $entity */
                $entity = $assign($owner->entity, $many ? $group : ($group[0] ?? null));
                if (!is_object($entity)) {
                    throw new UnexpectedValueException('A relation assign callback must return an object.');
                }
                $owner->entity = $entity;
            }
        }
    }
}
