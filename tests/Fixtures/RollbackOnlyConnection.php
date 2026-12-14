<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

/** A wrapper that handles a missing savepoint by refusing the outer commit. */
final class RollbackOnlyConnection extends Connection
{
    public function rollbackSavepoint(string $savepoint): void
    {
        try {
            parent::rollbackSavepoint($savepoint);
        } catch (DriverException $error) {
            if ($error->getCode() !== 1305) {
                throw $error;
            }
            $this->setRollbackOnly();
        }
    }
}
