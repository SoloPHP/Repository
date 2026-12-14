<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Closure;
use Doctrine\DBAL\ArrayParameters\Exception as ParameterException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\NoActiveTransaction;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException as DbalUniqueViolation;
use Doctrine\DBAL\Result;
use PDO;
use PDOException;
use ReflectionObject;
use Solo\Repository\DatabaseException;
use Solo\Repository\RetryableTransactionException;
use Solo\Repository\UniqueConstraintViolationException;
use SQLite3;
use Throwable;

/**
 * Translates DBAL failures and keeps transaction cleanup on the connection that ran the operation.
 *
 * @internal
 */
final class Session
{
    /** MySQL and MariaDB: ER_SP_DOES_NOT_EXIST, also for a savepoint. */
    private const int MISSING_SAVEPOINT = 1305;

    /** DBAL reports a missing named parameter by an exception outside its own hierarchy. */
    public static function translate(DbalException|ParameterException $e): DatabaseException
    {
        $class = match (true) {
            $e instanceof DbalUniqueViolation => UniqueConstraintViolationException::class,
            $e instanceof RetryableException => RetryableTransactionException::class,
            default => DatabaseException::class,
        };

        return new $class($e->getMessage(), (int) $e->getCode(), $e);
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public static function run(Connection $connection, Closure $operation): mixed
    {
        $inTransaction = $connection->isTransactionActive();
        try {
            return $operation();
        } catch (DbalException | ParameterException $e) {
            // A surrounding DBAL transactional() must see ConnectionLost to skip rollback
            // when this statement has already closed its transaction.
            if ($e instanceof ConnectionLost && $inTransaction && !$connection->isConnected()) {
                throw $e;
            }

            throw self::translate($e);
        }
    }

    /**
     * @template T
     * @param Closure(): Result $execute
     * @param Closure(Result): T $read
     * @return T
     */
    public static function read(Connection $connection, Closure $execute, Closure $read): mixed
    {
        return self::run($connection, static function () use ($execute, $read) {
            $result = $execute();
            try {
                return $read($result);
            } finally {
                $result->free();
            }
        });
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public static function transaction(Connection $connection, Closure $operation): mixed
    {
        $committing = false;
        $callback = static function (Connection $connection) use ($operation, &$committing) {
            $level = $connection->getTransactionNestingLevel();
            // A lost connection can leave DBAL marked rollback-only. Only restart our own
            // top-level transaction, never an outer one owned by the caller or DBAL.
            if ($level === 1 && $connection->isRollbackOnly()) {
                $connection->rollBack();
                $connection->beginTransaction();
            }

            try {
                $result = self::run($connection, $operation);
                $committing = $level === 1;

                return $result;
            } catch (Throwable $e) {
                // DBAL closes a lost connection and clears its transaction level.
                // A failure on another connection must still roll back this one.
                $cause = $e instanceof DatabaseException ? $e->getPrevious() : null;
                if ($cause instanceof ConnectionLost && !$connection->isTransactionActive()) {
                    throw $cause;
                }

                if (self::restoreSavepoints($connection, $level)) {
                    throw self::deadlock($e) ?? $e;
                }

                throw $e;
            }
        };

        try {
            return self::run($connection, static fn () => $connection->transactional($callback));
        } catch (DatabaseException $e) {
            if (!$committing || $connection->isTransactionActive() || !$connection->isConnected()) {
                throw $e;
            }

            throw self::recoverSqliteCommit($connection, $e);
        }
    }

    /**
     * SQLite keeps the transaction open on a busy commit or a deferred FK violation.
     * DBAL has already dropped its level, so its own rollback can mask the driver error.
     */
    private static function recoverSqliteCommit(Connection $connection, DatabaseException $failure): DatabaseException
    {
        $cause = $failure->getPrevious();
        if ($cause instanceof NoActiveTransaction) {
            $cause = $cause->getPrevious();
        }
        if (
            !($cause instanceof LockWaitTimeoutException || $cause instanceof ForeignKeyConstraintViolationException)
            || Dialect::of($connection->getDatabasePlatform()) !== Dialect::SQLite
        ) {
            return $failure;
        }

        $native = $connection->getNativeConnection();
        if ($native instanceof PDO && $native->inTransaction()) {
            // A raw ROLLBACK would leave PDO's own transaction flag set.
            try {
                $native->rollBack();
            } catch (PDOException $e) {
                throw new DatabaseException($e->getMessage(), (int) $e->getCode(), $e);
            }
        } elseif ($native instanceof SQLite3) {
            self::run($connection, static fn () => $connection->executeStatement('ROLLBACK'));
        }

        return self::translate($cause);
    }

    /**
     * Lets DBAL roll back to the given level when the server has already dropped the savepoints.
     * A deadlock makes InnoDB roll back the whole transaction with its savepoints. DBAL's rollback
     * to one of them then fails, hides the deadlock and leaves the transaction level behind. An
     * empty transaction with the same savepoints takes the place of the lost one. It can only be
     * rolled back, since the earlier writes of the outer levels are lost.
     *
     * @param int $level The level of the failed operation; a nested DBAL transaction that could not
     *                   roll back has left a deeper one.
     * @return bool Whether the server had dropped the savepoints.
     */
    private static function restoreSavepoints(Connection $connection, int $level): bool
    {
        $deepest = $connection->getTransactionNestingLevel();
        if ($deepest < 2 || Dialect::of($connection->getDatabasePlatform()) !== Dialect::MySQL) {
            return false;
        }
        // A subclass may name its savepoints otherwise; a missing one then tells nothing. The method
        // is protected: without it, or with other names, DBAL's own handling applies.
        $method = '_getNestedTransactionSavePointName';
        $class = new ReflectionObject($connection);
        $savepoint = 'DOCTRINE_' . $deepest;
        if (!$class->hasMethod($method) || $class->getMethod($method)->invoke($connection) !== $savepoint) {
            return false;
        }

        try {
            // A connection wrapper may swallow error 1305 in rollbackSavepoint().
            // Probe the server directly so later writes cannot escape the rollback.
            $connection->executeStatement($connection->getDatabasePlatform()->rollbackSavePoint($savepoint));

            return false;
        } catch (DriverException $e) {
            if ($e->getCode() !== self::MISSING_SAVEPOINT) {
                throw $e;
            }
        }

        $connection->setRollbackOnly();
        $connection->executeStatement('ROLLBACK');
        $connection->executeStatement('START TRANSACTION');
        for ($nested = 2; $nested <= $deepest; ++$nested) {
            $connection->createSavepoint('DOCTRINE_' . $nested);
        }
        while ($connection->getTransactionNestingLevel() > $level) {
            $connection->rollBack();
        }

        return true;
    }

    /** The deadlock that a failed rollback to a savepoint has replaced, if any. */
    private static function deadlock(Throwable $e): ?DatabaseException
    {
        if ($e::class !== DatabaseException::class) {
            return null;
        }
        for ($cause = $e->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof DeadlockException) {
                return self::translate($cause);
            }
        }

        return null;
    }
}
