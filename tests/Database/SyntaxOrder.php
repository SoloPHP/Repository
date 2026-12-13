<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Database;

use DateTimeImmutable;

/** An order as Mapping::of() reads it: its enum columns are built from their backing values. */
final readonly class SyntaxOrder
{
    public function __construct(
        public int $id,
        public ?int $customer_id,
        public string $number,
        public SyntaxStatus $status,
        public SyntaxPriority $priority,
        public ?SyntaxNumber $vat,
        public bool $paid,
        public string $total,
        public ?DateTimeImmutable $placed_at,
        public ?DateTimeImmutable $deleted_at,
    ) {
    }
}
