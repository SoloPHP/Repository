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
     * @param list<array<string, mixed>|self> $parts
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
     * Combine a map of field comparisons and named filters with AND.
     * A filter's key is only a label. Other keys are ordinary field conditions.
     *
     * @param array<array-key, mixed> $criteria
     */
    public static function fromArray(array $criteria): self
    {
        $parts = [];
        foreach ($criteria as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Filter::fromArray() requires string keys.');
            }
            $parts[] = $value instanceof self ? $value : [$key => $value];
        }

        return self::all(...$parts);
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

    /**
     * At least one part holds. Without parts no row matches.
     *
     * @param array<string, mixed>|self ...$parts
     */
    public static function any(array|self ...$parts): self
    {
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
