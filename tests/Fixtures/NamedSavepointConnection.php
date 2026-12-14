<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Fixtures;

use Doctrine\DBAL\Connection;

/** A connection with savepoint names of its own, which DBAL allows a subclass. */
final class NamedSavepointConnection extends Connection
{
    protected function _getNestedTransactionSavePointName(): string
    {
        return 'APP_' . $this->getTransactionNestingLevel();
    }
}
