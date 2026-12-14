<?php

declare(strict_types=1);

namespace Solo\Repository;

use Closure;

/**
 * Transaction boundaries over one application-owned connection, shared by all participants.
 * DBAL owns nesting and rollback; the manager never retries the operation or closes the connection.
 */
interface TransactionManager
{
    /**
     * Runs once, returning the operation's result after DBAL commits or releases its savepoint.
     * The callback receives no arguments. A successful nested run is not an outer commit.
     *
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function transaction(Closure $operation): mixed;

    /**
     * Whether DBAL tracks an active transaction, including one started by the application
     * through DBAL. Transactions opened with raw BEGIN or directly on the native driver
     * are invisible here. Check this before an operation that must own its commit.
     */
    public function inTransaction(): bool;
}
