<?php

declare(strict_types=1);

namespace Solo\Repository;

use RuntimeException;

/**
 * No visible row has the requested ID. Keep the supplied ID out of the message.
 */
final class RecordNotFoundException extends RuntimeException
{
    public function __construct(
        public readonly string $table,
        public readonly int|string $id,
    ) {
        parent::__construct(sprintf('No visible row of "%s" has the requested ID.', $table));
    }
}
