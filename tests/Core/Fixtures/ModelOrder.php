<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

use DateTime;
use DateTimeImmutable;

/** A model of every PHP type Mapping::of() maps by default, a decimal, a translated and an absent field. */
final readonly class ModelOrder
{
    /** @param array<array-key, mixed> $tags */
    public function __construct(
        public int $id,
        public string $number,
        public bool $paid,
        public float $weight,
        public array $tags,
        public DateTime $placed_at,
        public ?DateTimeImmutable $shipped_at,
        public ModelOrderStatus $status,
        public ?ModelOrderPriority $priority,
        public string $total,
        public ?string $note = null,
        public string $legacy = 'none',
    ) {
    }
}
