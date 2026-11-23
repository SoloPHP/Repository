<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Fixtures;

/** The row of a table whose smallint, integer and text columns Mapping::of() reads as bigint and string. */
final readonly class Counter
{
    public function __construct(
        public int $id,
        public int $small,
        public int $medium,
        public string $label,
        public ?string $body,
        public string $status,
    ) {
    }
}
