<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

/** An immutable model with a string key, built by a hand-written hydrator. */
final readonly class WriteCurrency
{
    public function __construct(
        public string $code,
        public string $name,
        public int $decimals,
    ) {
    }
}
