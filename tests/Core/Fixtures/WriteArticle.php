<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

use DateTimeImmutable;

/** An immutable model Mapping::of() maps from its constructor: the row a write returns after reading it back. */
final readonly class WriteArticle
{
    public function __construct(
        public int $id,
        public string $title,
        public WriteArticleStatus $status,
        public int $views,
        public bool $featured,
        public ?DateTimeImmutable $deleted_at,
    ) {
    }
}
