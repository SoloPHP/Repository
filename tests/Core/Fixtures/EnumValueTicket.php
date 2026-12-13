<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

/**
 * A model Mapping::of() reads with a string-backed enum, a nullable int-backed one and a
 * string-backed one of numbers that its table keeps in an integer column.
 */
final class EnumValueTicket
{
    public ?object $category = null;

    /** @var list<object> */
    public array $comments = [];

    public function __construct(
        public readonly int $id,
        public readonly ?int $category_id,
        public readonly string $title,
        public readonly ModelOrderStatus $status,
        public readonly ?ModelOrderPriority $priority,
        public readonly ModelVatRate $vat,
    ) {
    }
}
