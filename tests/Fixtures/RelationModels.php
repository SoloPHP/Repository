<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Fixtures;

use Closure;

/** Models that keep their row and record what a relation load assigns to them. */
trait RelationModels
{
    private static function model(array $row): object
    {
        return new class ($row) {
            private array $relations = [];

            public function __construct(private readonly array $row)
            {
            }

            public function value(string $column): mixed
            {
                return $this->row[$column];
            }

            public function relation(string $name): mixed
            {
                return $this->relations[$name];
            }

            public function loaded(string $name): bool
            {
                return array_key_exists($name, $this->relations);
            }

            public function with(string $name, mixed $related): self
            {
                $copy = clone $this;
                $copy->relations[$name] = $related;
                return $copy;
            }
        };
    }

    private static function assign(string $name): Closure
    {
        return static fn(object $owner, mixed $related): object => $owner->with($name, $related);
    }

    private static function ids(array $models): array
    {
        return array_map(static fn(object $model): int|string => $model->value('id'), $models);
    }
}
