<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Solo\Repository\Database;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\RecordsStatements;
use Solo\Repository\UniqueConstraintViolationException;
use Solo\Repository\Visibility;
use Stringable;

final class RepositoryTest extends SqliteTestCase
{
    use RecordsStatements;

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection->executeStatement('CREATE TABLE items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sku TEXT NOT NULL UNIQUE DEFAULT \'default\',
            amount DECIMAL(12, 2),
            active INTEGER,
            occurred_at DATETIME,
            metadata TEXT,
            deleted_at DATETIME,
            unexposed TEXT DEFAULT \'not mapped\'
        )');
        $this->repository = new Repository($this->db, $this->mapping());
        $this->log->reset();
    }

    private function mapping(bool $softDelete = false): Mapping
    {
        return new Mapping(
            table: 'items',
            columns: [
                'id' => Types::INTEGER,
                'sku' => Types::STRING,
                'amount' => Types::DECIMAL,
                'active' => Types::BOOLEAN,
                'occurred_at' => Types::DATETIME_IMMUTABLE,
                'metadata' => Types::JSON,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: static fn(array $row): object => (object) $row,
            softDeleteColumn: $softDelete ? 'deleted_at' : null,
        );
    }

    public function testCrudDoesNotHydrateOrReadAfterWrite(): void
    {
        $id = $this->repository->insertAndGetId(['sku' => 'one']);
        self::assertSame(1, $id);
        self::assertCount(1, $this->log->statements());
        self::assertStringStartsWith('INSERT', $this->log->statements()[0]);

        $this->log->reset();
        self::assertSame(1, $this->repository->update($id, ['sku' => 'updated']));
        self::assertCount(1, $this->log->statements());
        self::assertStringStartsWith('UPDATE', $this->log->statements()[0]);
        self::assertSame('updated', $this->repository->find($id)->sku);

        $this->log->reset();
        self::assertSame(1, $this->repository->delete($id));
        self::assertCount(1, $this->log->statements());
        self::assertStringStartsWith('DELETE', $this->log->statements()[0]);
        self::assertNull($this->repository->find($id));
    }

    public function testInsertReturnsAffectedRowsAndTypesRoundTrip(): void
    {
        $date = new DateTimeImmutable('2026-01-02 03:04:05');
        self::assertSame(1, $this->repository->insert([
            'id' => 10,
            'sku' => 'types',
            'amount' => '12.34',
            'active' => false,
            'occurred_at' => $date,
            'metadata' => ['enabled' => true, 'tags' => ['a', 'b']],
        ]));
        $item = $this->repository->find(10);
        self::assertSame(10, $item->id);
        self::assertSame('12.34', $item->amount);
        self::assertFalse($item->active);
        self::assertEquals($date, $item->occurred_at);
        self::assertSame(['enabled' => true, 'tags' => ['a', 'b']], $item->metadata);
        self::assertObjectNotHasProperty('unexposed', $item);

        self::assertSame(1, $this->repository->update(10, ['amount' => null, 'active' => true]));
        $updated = $this->repository->find(10);
        self::assertNull($updated->amount);
        self::assertTrue($updated->active);
        self::assertSame('types', $updated->sku);
        self::assertSame($item->metadata, $updated->metadata);
    }

    public function testEmptyInsertUsesDatabaseDefaults(): void
    {
        self::assertSame(1, $this->repository->insertAndGetId([]));
        self::assertSame('default', $this->repository->find(1)->sku);
    }

    public function testExplicitIntegerIdIsReturnedWithMappedType(): void
    {
        self::assertSame(12, $this->repository->insertAndGetId(['id' => '12', 'sku' => 'manual']));
        self::assertSame(12, $this->repository->find('12')->id);
    }

    public function testStringKeysAndQuotedIdentifiers(): void
    {
        $this->connection->executeStatement('CREATE TABLE "order" ("key" TEXT PRIMARY KEY, "select" TEXT)');
        $repository = new Repository($this->db, new Mapping(
            table: 'order',
            primaryKey: 'key',
            generatedId: false,
            columns: ['key' => Types::STRING, 'select' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
        ));
        self::assertSame('a-b', $repository->insertAndGetId(['key' => 'a-b', 'select' => 'initial']));
        self::assertSame(1, $repository->update('a-b', ['select' => 'changed']));
        self::assertSame('changed', $repository->find('a-b')->select);
        self::assertSame(1, $repository->delete('a-b'));
        self::assertFalse($repository->exists());

        $this->log->reset();
        $this->expectException(InvalidArgumentException::class);
        try {
            $repository->insert(['select' => 'missing key']);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public function testUnknownColumnsFailBeforeSql(): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->repository->insert(['sku' => 'safe', 'sku) VALUES (?) --' => 'attack']);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public function testWrittenValuesMustFitTheColumnTypeBeforeSql(): void
    {
        $id = $this->repository->insertAndGetId(['sku' => 'kept', 'amount' => '1.25', 'active' => true]);
        $this->log->reset();
        $writes = [
            [
                'Field "id" requires an integer or a canonical decimal string.',
                fn () => $this->repository->insert(['id' => '5x', 'sku' => 'id']),
            ],
            [
                'Field "active" requires a boolean, 0 or 1.',
                fn () => $this->repository->insertAndGetId(['sku' => 'flag', 'active' => 'false']),
            ],
            [
                'Field "sku" requires a string, an integer or a Stringable.',
                fn () => $this->repository->insertMany([['sku' => 'first'], ['sku' => 1.5]]),
            ],
            [
                'Field "amount" requires a finite number or a decimal string.',
                fn () => $this->repository->update($id, ['amount' => 'abc']),
            ],
            [
                'Field "active" requires a boolean, 0 or 1.',
                fn () => $this->repository->updateBy(['sku' => 'kept'], ['active' => 2]),
            ],
        ];
        foreach ($writes as [$message, $write]) {
            try {
                $write();
                self::fail('Expected a value the driver would coerce to be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        self::assertSame([], $this->log->statements());
        $item = $this->repository->find($id);
        self::assertSame(['kept', '1.25', true], [$item->sku, $item->amount, $item->active]);
    }

    public function testWrittenValuesInTheirTypeFormsAreStored(): void
    {
        $sku = new class implements Stringable {
            public function __toString(): string
            {
                return 'stringable';
            }
        };
        $id = $this->repository->insertAndGetId(['sku' => $sku, 'amount' => 3, 'active' => '1']);
        self::assertSame(1, $this->repository->update($id, ['amount' => '2.75', 'active' => 0]));

        $item = $this->repository->find($id);
        self::assertSame(['stringable', '2.75', false], [$item->sku, $item->amount, $item->active]);
    }

    #[DataProvider('invalidIds')]
    public function testInvalidIdCannotAccidentallyUpdateAnotherRow(mixed $id): void
    {
        $this->repository->insert(['id' => 0, 'sku' => 'zero']);
        $this->log->reset();
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->repository->update($id, ['sku' => 'wrong']);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public static function invalidIds(): iterable
    {
        yield ['garbage'];
        yield ['0garbage'];
        yield ['1.5'];
        yield [''];
    }

    #[DataProvider('reservedPatches')]
    public function testReservedColumnsCannotBePatched(array $patch): void
    {
        $repository = new Repository($this->db, $this->mapping(true));
        $this->expectException(InvalidArgumentException::class);
        try {
            $repository->update(1, $patch);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public static function reservedPatches(): iterable
    {
        yield [['id' => 2]];
        yield [['deleted_at' => null]];
    }

    public function testEmptyPatchAndImpossibleFilterDoNotExecuteSql(): void
    {
        self::assertSame(0, $this->repository->update(1, []));
        self::assertSame(0, $this->repository->updateBy(['id IN' => []], ['sku' => 'nobody']));
        self::assertSame(0, $this->repository->deleteBy(['id IN' => []]));
        self::assertSame([], $this->log->statements());
    }

    #[DataProvider('allRowFilters')]
    public function testAllRowWritesAreRejectedBeforeVisibilityIsAdded(array|Filter $filter): void
    {
        $repository = new Repository($this->db, $this->mapping(true));
        $this->expectException(InvalidArgumentException::class);
        try {
            $repository->deleteBy($filter);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public static function allRowFilters(): iterable
    {
        yield [[]];
        yield [['id NOT IN' => []]];
        yield [Filter::any([], ['sku' => 'anything'])];
        yield [Filter::not(['id IN' => []])];
    }

    public function testEmptyUpdateFilterIsRejectedEvenWithEmptyPatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repository->updateBy([], []);
    }

    public function testBulkPredicateKeepsOrGroupingAndSoftDeleteConstraint(): void
    {
        $this->repository->insertMany([
            ['sku' => 'a'],
            ['sku' => 'b'],
            ['sku' => 'c'],
        ]);
        $repository = new Repository($this->db, $this->mapping(true));
        self::assertSame(1, $repository->delete(2));
        self::assertSame(1, $repository->updateBy(Filter::any(['id' => 1], ['id' => 2]), ['active' => true]));
        self::assertTrue($repository->find(1)->active);
        self::assertNull($repository->withVisibility(Visibility::All)->find(2)->active);
    }

    public function testSoftDeleteRestoreAndPurge(): void
    {
        $repository = new Repository($this->db, $this->mapping(true));
        $id = $repository->insertAndGetId(['sku' => 'soft']);
        self::assertSame(1, $repository->delete($id));
        self::assertNull($repository->find($id));
        $deleted = $repository->withVisibility(Visibility::Deleted)->find($id);
        self::assertInstanceOf(DateTimeImmutable::class, $deleted->deleted_at);
        self::assertSame(0, $repository->delete($id));
        self::assertEquals(
            $deleted->deleted_at,
            $repository->withVisibility(Visibility::All)->find($id)->deleted_at,
        );
        self::assertSame(0, $repository->update($id, ['sku' => 'not active']));
        self::assertSame(1, $repository->restore($id));
        self::assertSame(0, $repository->restore($id));
        self::assertNull($repository->find($id)->deleted_at);
        self::assertSame(1, $repository->purge($id));
        self::assertSame(0, $repository->purge($id));
    }

    public function testRestoreRequiresSoftDeleteMapping(): void
    {
        $this->expectException(LogicException::class);
        $this->repository->restore(1);
    }

    public function testInsertManyAcceptsAnyKeyOrderAndSplitsStatements(): void
    {
        self::assertSame(3, $this->repository->insertMany([
            ['sku' => 'a', 'active' => true],
            ['active' => false, 'sku' => 'b'],
            ['sku' => 'c', 'active' => true],
        ], batchSize: 2));
        self::assertCount(2, $this->log->statements());
        self::assertSame([
            ['sku' => 'a', 'active' => true],
            ['sku' => 'b', 'active' => false],
            ['sku' => 'c', 'active' => true],
        ], $this->repository->rows(['sku', 'active'], orderBy: ['id' => 'ASC']));
    }

    public function testDefaultRowsUseSeparateStatementsAndRollBackTogether(): void
    {
        // Both rows use the same default for the unique SKU.
        try {
            $this->repository->insertMany([[], []]);
            self::fail('The second default SKU must conflict.');
        } catch (UniqueConstraintViolationException) {
            self::assertCount(2, $this->log->statements());
            self::assertFalse($this->db->inTransaction());
            self::assertSame(0, $this->repository->count());
        }
    }

    public function testInsertManyRunsABatchThatFitsOneStatementWithoutATransaction(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects(self::never())->method('transactional');
        $connection->expects(self::once())->method('executeStatement')->with(
            'INSERT INTO "items" ("sku") VALUES (?), (?)',
            ['a', 'b'],
            [Types::STRING, Types::STRING],
        )->willReturn(2);

        self::assertSame(2, (new Repository(Database::fromDbal($connection), $this->mapping()))->insertMany([['sku' => 'a'], ['sku' => 'b']]));
    }

    public function testInsertManyCapsBoundParameters(): void
    {
        $rows = [];
        for ($i = 0; $i < 1001; $i++) {
            $rows[] = ['sku' => "row-$i", 'active' => true];
        }
        $repository = new Repository(Database::fromDbal($this->connection, parameterLimit: 900), $this->mapping());
        self::assertSame(1001, $repository->insertMany($rows, batchSize: 10000));
        self::assertCount(3, $this->log->statements()); // floor(900 / 2) rows per statement
        self::assertSame(1001, $this->repository->count());
    }

    public function testDefaultParameterLimitFollowsTheSqliteVersion(): void
    {
        $limit = version_compare($this->connection->getServerVersion(), '3.32.0', '>=') ? 32766 : 900;
        $rows = [];
        for ($i = 0; $i < 1001; $i++) {
            $rows[] = ['sku' => "row-$i", 'active' => true];
        }
        self::assertSame(1001, $this->repository->insertMany($rows, batchSize: 10000));
        self::assertCount((int) ceil(1001 / intdiv($limit, 2)), $this->log->statements());
        self::assertCount(1001, $this->repository->where(['id IN' => range(1, $limit)])->rows(['id']));

        $this->log->reset();
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->repository->where(['id IN' => range(1, $limit + 1)])->rows(['id']);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public function testOldPositionalParameterLimitCannotBeSilentlyIgnored(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Configure the parameter limit on Database.');
        new Repository($this->db, $this->mapping(), 1);
    }

    public function testInsertManyValidatesAllColumnSetsBeforeFirstWrite(): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->repository->insertMany([['sku' => 'a'], ['sku' => 'b', 'active' => true]], batchSize: 1);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public function testFailedLaterChunkRollsBackEarlierChunks(): void
    {
        try {
            $this->repository->insertMany([['sku' => 'a'], ['sku' => 'b'], ['sku' => 'a']], batchSize: 1);
            self::fail('Expected a unique constraint violation.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame(0, $this->repository->count());
            self::assertFalse($this->connection->isTransactionActive());
        }
    }

    public function testFailedBatchUsesSavepointInsideOuterTransaction(): void
    {
        $this->connection->transactional(function (): void {
            $this->repository->insert(['sku' => 'outer']);
            try {
                $this->repository->insertMany([['sku' => 'inner'], ['sku' => 'outer']], batchSize: 1);
                self::fail('Expected a unique constraint violation.');
            } catch (UniqueConstraintViolationException) {
                self::assertTrue($this->connection->isTransactionActive());
                self::assertFalse($this->repository->where(['sku' => 'inner'])->exists());
            }
        });
        self::assertSame(['outer'], array_column($this->repository->rows(['sku']), 'sku'));
    }

    public function testCallerTransactionRollsBackSingleWrites(): void
    {
        try {
            $this->connection->transactional(function (): void {
                $this->repository->insert(['sku' => 'rolled-back']);
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException $error) {
            self::assertSame('abort', $error->getMessage());
        }
        self::assertSame(0, $this->repository->count());
    }

    public function testEmptyBatchIsNoOpAndInvalidBatchSizeFails(): void
    {
        self::assertSame(0, $this->repository->insertMany([]));
        self::assertSame([], $this->log->statements());
        $this->expectException(InvalidArgumentException::class);
        $this->repository->insertMany([], batchSize: 0);
    }

    public function testPostgresGeneratedIdUsesReturningAndFreesResult(): void
    {
        $result = $this->createMock(Result::class);
        $result->expects(self::once())->method('fetchNumeric')->willReturn(['42']);
        $result->expects(self::once())->method('free');
        $connection = $this->createMock(Connection::class);
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $platform = new PostgreSQLPlatform();
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->expects(self::never())->method('lastInsertId');
        $connection->expects(self::once())->method('executeQuery')->with(
            'INSERT INTO "items" ("sku") VALUES (?) RETURNING "id"',
            ['postgres'],
            [Types::STRING],
        )->willReturn($result);

        $repository = new Repository(Database::fromDbal($connection), $this->mapping());
        self::assertSame(42, $repository->insertAndGetId(['sku' => 'postgres']));
    }

    public function testMysqlZeroIdIsRejectedBeforeItCanBecomeADifferentGeneratedId(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->expects(self::never())->method('executeStatement');
        $repository = new Repository(Database::fromDbal($connection), $this->mapping());

        $this->expectException(InvalidArgumentException::class);
        $repository->insertAndGetId(['id' => 0, 'sku' => 'mysql']);
    }

    public function testLockForUpdateRequiresATransactionAndLocksDistinctKeysInOrder(): void
    {
        try {
            $this->repository->lockForUpdate(1);
            self::fail('Row locks outside a transaction end immediately.');
        } catch (LogicException) {
            self::assertSame([], $this->log->statements());
        }

        $this->connection->transactional(function (): void {
            $this->repository->lockForUpdate([3, '1', 1]);
            $this->repository->lockForUpdate([]);
        });
        self::assertSame(['SELECT "id" FROM "items" WHERE "id" IN (?, ?) ORDER BY "id"'], $this->log->statements());
    }

    #[DataProvider('invalidLockIds')]
    public function testInvalidLockIdsAreRejectedBeforeSql(mixed $ids): void
    {
        $this->connection->beginTransaction();
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->repository->lockForUpdate($ids);
        } finally {
            self::assertSame([], $this->log->statements());
            $this->connection->rollBack();
        }
    }

    public static function invalidLockIds(): iterable
    {
        yield 'noncanonical' => ['01'];
        yield 'nested' => [[[1]]];
        yield 'associative' => [['id' => 1]];
        yield 'null' => [[null]];
    }

    public function testLockForUpdateUsesTheServerRowLockAndSplitsSortedKeySets(): void
    {
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform());

        // Sorting before the split keeps one key order across statements.
        (new Repository(Database::fromDbal($connection, parameterLimit: 2), $this->mapping()))->lockForUpdate([3, 1, 2]);

        // DBAL expands each key list into one placeholder per key when it executes the statement.
        $sql = 'SELECT "id" FROM "items" WHERE "id" IN (:dcValue1) ORDER BY "id" FOR UPDATE';
        self::assertSame([
            [$sql, [[1, 2]], [ArrayParameterType::INTEGER]],
            [$sql, [[3]], [ArrayParameterType::INTEGER]],
        ], $statements->getArrayCopy());
    }

    public function testLockForUpdateCapsKeysPerStatementBelowThePlatformBudget(): void
    {
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform());

        // A longer IN list can make MySQL scan, and lock, the whole table.
        (new Repository(Database::fromDbal($connection), $this->mapping()))->lockForUpdate(range(5001, 1, -1));

        self::assertSame([[range(1, 5000)], [[5001]]], array_column($statements->getArrayCopy(), 1));
    }

    public function testPurgeByDeletesPhysicallyRegardlessOfVisibility(): void
    {
        $repository = new Repository($this->db, $this->mapping(true));
        $repository->insertMany([['sku' => 'a', 'active' => true], ['sku' => 'b', 'active' => true]]);
        $repository->delete(1);

        self::assertSame(2, $repository->purgeBy(['active' => true]));
        self::assertSame(0, $repository->withVisibility(Visibility::All)->count());

        $this->log->reset();
        $this->expectException(InvalidArgumentException::class);
        try {
            $repository->purgeBy([]);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }
}
