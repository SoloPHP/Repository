<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\TransactionManager;
use Solo\Repository\Visibility;

final class PurgeAllTest extends TestCase
{
    private const string UNFILTERED_WRITE = 'A write requires a nonempty filter; purgeAll() deletes every row, '
        . 'and other all-row writes are SQL.';

    private const array ROWS = [
        [1, 'a', null],
        [2, 'b', '2026-01-01 00:00:00'],
        [3, 'c', null],
    ];

    private Connection $connection;
    private QueryLog $log;
    private Repository $items;

    protected function setUp(): void
    {
        $this->log = new QueryLog();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($this->log)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->connection->executeStatement('CREATE TABLE items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sku TEXT NOT NULL,
            deleted_at DATETIME
        )');
        $this->connection->executeStatement('CREATE TABLE others (id INTEGER PRIMARY KEY, sku TEXT NOT NULL)');
        foreach (self::ROWS as $row) {
            $this->connection->insert('items', array_combine(['id', 'sku', 'deleted_at'], $row));
        }
        $this->connection->insert('others', ['id' => 1, 'sku' => 'kept']);
        $this->items = new Repository($this->connection, $this->mapping());
        $this->log->reset();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testDeletesActiveAndSoftDeletedRowsWithOneDeleteAndReturnsTheirCount(): void
    {
        self::assertSame(2, $this->items->count());
        self::assertSame(3, $this->items->withVisibility(Visibility::All)->count());
        $this->log->reset();

        self::assertSame(3, $this->items->purgeAll());

        // DELETE, which a transaction can roll back, and no filter: not even the one of visibility.
        self::assertSame(['DELETE FROM "items"'], $this->log->statements());
        self::assertSame([], $this->stored());
        self::assertSame(0, $this->items->withVisibility(Visibility::All)->count());
        // Only the mapped table is purged.
        self::assertSame([[1, 'kept']], $this->connection->fetchAllNumeric('SELECT id, sku FROM others'));
    }

    public function testAnEmptyTableIsPurgedOfNoRows(): void
    {
        self::assertSame(3, $this->items->purgeAll());
        $this->log->reset();

        self::assertSame(0, $this->items->purgeAll());

        self::assertSame(['DELETE FROM "items"'], $this->log->statements());
        self::assertSame([], $this->stored());
    }

    public function testAMappingWithoutSoftDeletePurgesEveryRowToo(): void
    {
        $items = new Repository($this->connection, $this->mapping(softDelete: false));

        self::assertSame(3, $items->purgeAll());

        self::assertSame([], $this->stored());
    }

    public function testAFailedTransactionRollsThePurgeBack(): void
    {
        $transactions = new TransactionManager($this->connection);
        $failure = new RuntimeException('Abort the operation');

        try {
            $transactions->run(function () use ($failure): void {
                self::assertSame(3, $this->items->purgeAll());
                self::assertSame([], $this->stored());
                throw $failure;
            });
            self::fail('The operation must fail.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertSame(self::ROWS, $this->stored());
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testASuccessfulTransactionCommitsThePurgeAndReturnsItsCount(): void
    {
        $transactions = new TransactionManager($this->connection);

        self::assertSame(3, $transactions->run(fn (): int => $this->items->purgeAll()));

        self::assertSame([], $this->stored());
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testACaughtFailureInsideANestedRunRestoresTheRowsOfItsSavepoint(): void
    {
        $transactions = new TransactionManager($this->connection);

        $transactions->run(function () use ($transactions): void {
            try {
                $transactions->run(function (): void {
                    self::assertSame(3, $this->items->purgeAll());
                    throw new RuntimeException('Abort the inner operation');
                });
                self::fail('The inner operation must fail.');
            } catch (RuntimeException $caught) {
                self::assertSame('Abort the inner operation', $caught->getMessage());
            }
            self::assertSame(self::ROWS, $this->stored());
        });

        self::assertSame(self::ROWS, $this->stored());
    }

    public function testTheIdSequenceIsNotResetSoALaterInsertGetsAHigherId(): void
    {
        self::assertSame(3, $this->items->purgeAll());

        self::assertSame(4, $this->items->insertGetId(['sku' => 'after the purge']));
        self::assertSame([[4, 'after the purge', null]], $this->stored());
    }

    #[DataProvider('writesWithoutAFilter')]
    public function testEveryOtherWriteStillRejectsAFilterThatAsksNothing(Closure $write): void
    {
        try {
            $write($this->items);
            self::fail('A write without a filter must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(InvalidArgumentException::class, $exception::class);
            self::assertSame(self::UNFILTERED_WRITE, $exception->getMessage());
        }

        self::assertSame([], $this->log->statements());
        self::assertSame(self::ROWS, $this->stored());
    }

    public static function writesWithoutAFilter(): iterable
    {
        yield 'updateBy() with empty criteria' => [
            static fn(Repository $items): int => $items->updateBy([], ['sku' => 'all']),
        ];
        yield 'updateBy() with Filter::all()' => [
            static fn(Repository $items): int => $items->updateBy(Filter::all(), ['sku' => 'all']),
        ];
        yield 'updateBy() with empty criteria and an empty patch' => [
            static fn(Repository $items): int => $items->updateBy([], []),
        ];
        yield 'deleteBy() with empty criteria' => [
            static fn(Repository $items): int => $items->deleteBy([]),
        ];
        yield 'deleteBy() with Filter::all()' => [
            static fn(Repository $items): int => $items->deleteBy(Filter::all()),
        ];
        yield 'purgeBy() with empty criteria' => [
            static fn(Repository $items): int => $items->purgeBy([]),
        ];
        yield 'purgeBy() with Filter::all()' => [
            static fn(Repository $items): int => $items->purgeBy(Filter::all()),
        ];
        yield 'purgeBy() with Filter::all() of parts that ask nothing' => [
            static fn(Repository $items): int => $items->purgeBy(Filter::all([], Filter::all())),
        ];
    }

    public function testHardDeletingWritesOfAMappingWithoutSoftDeleteRejectEmptyCriteriaToo(): void
    {
        $items = new Repository($this->connection, $this->mapping(softDelete: false));

        foreach ([[], Filter::all()] as $criteria) {
            try {
                $items->deleteBy($criteria);
                self::fail('A write without a filter must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame(self::UNFILTERED_WRITE, $exception->getMessage());
            }
        }

        self::assertSame([], $this->log->statements());
        self::assertSame(self::ROWS, $this->stored());
    }

    public function testAMappingWithoutAPrimaryKeyOrAHydratorIsPurgedToo(): void
    {
        $this->connection->executeStatement('CREATE TABLE stocks (
            product_id INTEGER NOT NULL,
            store_id INTEGER NOT NULL,
            quantity INTEGER NOT NULL,
            PRIMARY KEY (product_id, store_id)
        )');
        $stocks = new Repository($this->connection, new Mapping(
            table: 'stocks',
            columns: ['product_id' => Types::INTEGER, 'store_id' => Types::INTEGER, 'quantity' => Types::INTEGER],
            primaryKey: null,
        ));
        $stocks->insertMany([
            ['product_id' => 1, 'store_id' => 1, 'quantity' => 5],
            ['product_id' => 1, 'store_id' => 2, 'quantity' => 0],
        ]);
        $this->log->reset();

        self::assertSame(2, $stocks->purgeAll());

        self::assertSame(['DELETE FROM "stocks"'], $this->log->statements());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM stocks'));
        // The rows of other mappings on the connection stay.
        self::assertSame(self::ROWS, $this->stored());
    }

    public function testATableNamedByAReservedWordIsQuoted(): void
    {
        $this->connection->executeStatement('CREATE TABLE "order" ("key" TEXT PRIMARY KEY, "select" TEXT)');
        $this->connection->insert('"order"', ['"key"' => 'a', '"select"' => 'x']);
        $orders = new Repository($this->connection, new Mapping(
            table: 'order',
            columns: ['key' => Types::STRING, 'select' => Types::STRING],
            primaryKey: 'key',
            generatedId: false,
        ));
        $this->log->reset();

        self::assertSame(1, $orders->purgeAll());

        self::assertSame(['DELETE FROM "order"'], $this->log->statements());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM "order"'));
    }

    private function mapping(bool $softDelete = true): Mapping
    {
        return new Mapping(
            table: 'items',
            columns: ['id' => Types::INTEGER, 'sku' => Types::STRING, 'deleted_at' => Types::DATETIME_IMMUTABLE],
            hydrate: static fn(array $row): object => (object) $row,
            softDeleteColumn: $softDelete ? 'deleted_at' : null,
        );
    }

    /**
     * The rows as the table holds them, read past the repository and its visibility.
     *
     * @return list<list<mixed>>
     */
    private function stored(): array
    {
        return $this->connection->fetchAllNumeric('SELECT id, sku, deleted_at FROM items ORDER BY id');
    }
}
