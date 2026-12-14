<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Doctrine\DBAL\Types\Types;
use Solo\Repository\Database;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;

final class TransactionActivityTest extends SqliteTestCase
{
    public function testActivityFollowsNestedTransactionsUntilTheOuterCommit(): void
    {
        $tx = $this->db;
        self::assertFalse($tx->inTransaction());
        $this->connection->executeStatement('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        self::assertFalse($tx->inTransaction());

        $tx->transaction(static function () use ($tx): void {
            self::assertTrue($tx->inTransaction());
            $tx->transaction(static function () use ($tx): void {
                self::assertTrue($tx->inTransaction());
                self::assertTrue($tx->transaction($tx->inTransaction(...)));
            });
            self::assertTrue($tx->inTransaction());
        });
        self::assertFalse($tx->inTransaction());
    }

    public function testActivityFollowsTransactionsStartedDirectlyThroughDbal(): void
    {
        $tx = $this->db;
        $this->connection->beginTransaction();
        self::assertTrue($tx->inTransaction());
        self::assertTrue($tx->transaction($tx->inTransaction(...)));
        self::assertTrue($tx->inTransaction());
        $this->connection->beginTransaction();
        self::assertTrue($tx->inTransaction());
        $this->connection->rollBack();
        self::assertTrue($tx->inTransaction());
        $this->connection->commit();
        self::assertFalse($tx->inTransaction());
    }

    public function testActivityBelongsToOneConnection(): void
    {
        $tx = $this->db;
        $shared = Database::fromDbal($this->connection);
        $other = Database::connect(['driver' => 'sqlite', 'memory' => true]);
        $tx->transaction(static function () use ($shared, $other): void {
            self::assertTrue($shared->inTransaction());
            self::assertFalse($other->inTransaction());
        });

        $other->dbal()->beginTransaction();
        self::assertTrue($other->inTransaction());
        self::assertFalse($tx->inTransaction());
        self::assertFalse($shared->inTransaction());
        $other->dbal()->rollBack();
        self::assertFalse($other->inTransaction());
    }

    public function testATransactionARepositoryOpensForItsOwnStatementsIsOverWhenTheWriteReturns(): void
    {
        $this->connection->executeStatement('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $tx = $this->db;
        $items = new Repository($this->db, new Mapping('items', ['id' => Types::INTEGER]));

        // A split batch runs in a transaction of its own.
        self::assertSame(3, $items->insertMany([['id' => 1], ['id' => 2], ['id' => 3]], batchSize: 1));
        self::assertFalse($tx->inTransaction());

        // Inside a transaction the same write leaves the caller's transaction open.
        $tx->transaction(static function () use ($items, $tx): void {
            self::assertSame(2, $items->insertMany([['id' => 4], ['id' => 5]], batchSize: 1));
            self::assertTrue($tx->inTransaction());
        });
        self::assertFalse($tx->inTransaction());
        self::assertSame(5, $items->count());
    }
}
