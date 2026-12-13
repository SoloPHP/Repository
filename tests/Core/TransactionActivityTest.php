<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Error;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;
use Solo\Repository\TransactionManager;

final class TransactionActivityTest extends TestCase
{
    private Connection $connection;
    private TransactionManager $transactions;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->transactions = new TransactionManager($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testIsInactiveOutsideATransaction(): void
    {
        self::assertFalse($this->transactions->isActive());

        // Statements outside a transaction do not begin one.
        $this->connection->executeStatement('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $this->connection->executeStatement('INSERT INTO items (id) VALUES (1)');
        self::assertFalse($this->transactions->isActive());
    }

    public function testIsActiveInsideRunAndInactiveAgainAfterItCommits(): void
    {
        $inside = $this->transactions->run(fn (): bool => $this->transactions->isActive());

        self::assertTrue($inside);
        self::assertFalse($this->transactions->isActive());
    }

    public function testIsActiveInsideANestedRunAndStaysActiveUntilTheOuterRunEnds(): void
    {
        $seen = [];
        $this->transactions->run(function () use (&$seen): void {
            $seen['outer, before'] = $this->transactions->isActive();
            $this->transactions->run(function () use (&$seen): void {
                $seen['inner'] = $this->transactions->isActive();
                $this->transactions->run(function () use (&$seen): void {
                    $seen['innermost'] = $this->transactions->isActive();
                });
            });
            // The inner runs released their savepoints; the transaction is still the outer one's.
            $seen['outer, after'] = $this->transactions->isActive();
        });

        self::assertSame(
            ['outer, before' => true, 'inner' => true, 'innermost' => true, 'outer, after' => true],
            $seen,
        );
        self::assertFalse($this->transactions->isActive());
    }

    public function testStaysActiveAfterACaughtFailureOfANestedRun(): void
    {
        $this->transactions->run(function (): void {
            try {
                $this->transactions->run(function (): void {
                    self::assertTrue($this->transactions->isActive());
                    throw new RuntimeException('Abort the inner operation');
                });
                self::fail('The inner operation must fail.');
            } catch (RuntimeException $caught) {
                self::assertSame('Abort the inner operation', $caught->getMessage());
            }

            // Only the savepoint was rolled back.
            self::assertTrue($this->transactions->isActive());
        });

        self::assertFalse($this->transactions->isActive());
    }

    public function testIsInactiveAgainAfterARunThatIsRolledBack(): void
    {
        $failure = new Error('Abort the operation');
        $inside = null;

        try {
            $this->transactions->run(function () use ($failure, &$inside): void {
                $inside = $this->transactions->isActive();
                throw $failure;
            });
            self::fail('The operation must fail.');
        } catch (Error $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertTrue($inside);
        self::assertFalse($this->transactions->isActive());
    }

    public function testIsActiveInATransactionTheApplicationBeganOnTheConnectionAndInactiveAfterItsCommit(): void
    {
        $this->connection->beginTransaction();
        self::assertTrue($this->transactions->isActive());

        // A run inside it is a savepoint of the application's transaction, which goes on after it.
        self::assertTrue($this->transactions->run(fn (): bool => $this->transactions->isActive()));
        self::assertTrue($this->transactions->isActive());

        $this->connection->commit();
        self::assertFalse($this->transactions->isActive());
    }

    public function testIsInactiveAfterTheApplicationRollsItsTransactionBack(): void
    {
        $this->connection->beginTransaction();
        self::assertTrue($this->transactions->isActive());

        $this->connection->rollBack();

        self::assertFalse($this->transactions->isActive());
    }

    public function testIsActiveInsideTheConnectionsOwnTransactionalCallback(): void
    {
        $inside = $this->connection->transactional(fn (): bool => $this->transactions->isActive());

        self::assertTrue($inside);
        self::assertFalse($this->transactions->isActive());
    }

    public function testFollowsTheApplicationsNestedTransactionsUntilTheOutermostEnds(): void
    {
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        self::assertTrue($this->transactions->isActive());

        $this->connection->rollBack();
        self::assertTrue($this->transactions->isActive());

        $this->connection->commit();
        self::assertFalse($this->transactions->isActive());
    }

    public function testEveryManagerOfTheConnectionSeesItsTransactionAndNoOtherConnectionDoes(): void
    {
        $sameConnection = new TransactionManager($this->connection);
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            $otherConnection = new TransactionManager($other);

            $this->transactions->run(function () use ($sameConnection, $otherConnection): void {
                self::assertTrue($sameConnection->isActive());
                self::assertFalse($otherConnection->isActive());
            });

            $other->beginTransaction();
            self::assertTrue($otherConnection->isActive());
            self::assertFalse($this->transactions->isActive());
            self::assertFalse($sameConnection->isActive());
            $other->rollBack();
            self::assertFalse($otherConnection->isActive());
        } finally {
            $other->close();
        }
    }

    public function testATransactionARepositoryOpensForItsOwnStatementsIsOverWhenTheWriteReturns(): void
    {
        $this->connection->executeStatement('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $items = new Repository($this->connection, new Mapping('items', ['id' => Types::INTEGER]));

        // A split batch runs in a transaction of its own.
        self::assertSame(3, $items->insertMany([['id' => 1], ['id' => 2], ['id' => 3]], batchSize: 1));
        self::assertFalse($this->transactions->isActive());

        // Inside a run the same write leaves the caller's transaction open.
        $this->transactions->run(function () use ($items): void {
            self::assertSame(2, $items->insertMany([['id' => 4], ['id' => 5]], batchSize: 1));
            self::assertTrue($this->transactions->isActive());
        });
        self::assertFalse($this->transactions->isActive());
        self::assertSame(5, $items->count());
    }
}
