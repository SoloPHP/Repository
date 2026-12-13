<?php

declare(strict_types=1);

namespace Solo\Repository;

use InvalidArgumentException;
use Solo\Repository\Internal\FilterOperator;
use Solo\Repository\Internal\Identifier;

/**
 * Boolean groups and relation predicates, created only through the static factories.
 * The properties describe the group to the compiler and are not part of the public API.
 */
final readonly class Filter
{
    /**
     * @param list<array<string, mixed>|self> $parts Empty only for all() of nothing.
     */
    private function __construct(
        /** @internal */
        public FilterOperator $operator,
        /** @internal */
        public array $parts,
        /** @internal */
        public string $relation = '',
        /** @internal */
        public Visibility $visibility = Visibility::Active,
    ) {
    }

    /**
     * Every part holds. Without parts nothing is asked, as with empty criteria: a read sees every
     * visible row, and a write, which requires a filter, rejects it. So conditions collected into
     * a list need no guard for the list being empty.
     *
     * @param array<string, mixed>|self ...$parts
     */
    public static function all(array|self ...$parts): self
    {
        return new self(FilterOperator::All, array_values($parts));
    }

    /** @param array<string, mixed>|self ...$parts */
    public static function any(array|self ...$parts): self
    {
        if ($parts === []) {
            throw new InvalidArgumentException('Filter::any() requires at least one part.');
        }

        return new self(FilterOperator::Any, array_values($parts));
    }

    /** @param array<string, mixed>|self $part */
    public static function not(array|self $part): self
    {
        return new self(FilterOperator::Not, [$part]);
    }

    /**
     * A dotted path nests one related filter per relation; the criteria and visibility
     * apply to the last one, and the relations before it see their active rows.
     *
     * @param array<string, mixed>|self $criteria
     */
    public static function related(
        string $relation,
        array|self $criteria = [],
        Visibility $visibility = Visibility::Active,
    ): self {
        if (!Identifier::isPath($relation)) {
            throw new InvalidArgumentException('A related filter requires a relation name or a dotted relation path.');
        }

        $path = explode('.', $relation);
        $filter = new self(FilterOperator::Related, [$criteria], array_pop($path), $visibility);
        foreach (array_reverse($path) as $owner) {
            $filter = new self(FilterOperator::Related, [$filter], $owner);
        }

        return $filter;
    }
}
