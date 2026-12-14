<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Solo\Repository\Database;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\ReadQuery;
use Solo\Repository\RecordNotFoundException;
use Solo\Repository\Repository;
use Solo\Repository\Visibility;
use WeakReference;

final class ReadQueryTest extends SqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->connection->executeStatement(
            'CREATE TABLE items ('
            . 'id INTEGER PRIMARY KEY, name TEXT NOT NULL, enabled BOOLEAN NOT NULL, '
            . 'price DECIMAL(10, 2), created_at DATETIME, deleted_at DATETIME, extra TEXT)'
        );
        foreach ([-7, 0, 3, 11, 20, 80] as $id) {
            $this->connection->insert('items', [
                'id' => $id,
                'name' => 'item-' . $id,
                'enabled' => $id !== 20 ? 1 : 0,
                'price' => '12.50',
                'created_at' => '2026-01-02 03:04:05',
                'deleted_at' => $id === 11 ? '2026-02-03 04:05:06' : null,
                'extra' => 'not mapped',
            ]);
        }
        $this->log->reset();
    }

    public function testFindAndFindOneHaveOneLimitedSelectAndOnlyMappedColumns(): void
    {
        $query = $this->query($this->mapping());
        self::assertSame(0, $query->find('0')->id);
        self::assertCount(1, $this->log->statements());
        self::assertStringContainsString('LIMIT 1', $this->log->statements()[0]);
        self::assertStringNotContainsString('*', $this->log->statements()[0]);
        self::assertStringNotContainsString('extra', $this->log->statements()[0]);

        $this->log->reset();
        self::assertSame(80, $query->first(['id' => 'DESC'])->id);
        self::assertCount(1, $this->log->statements());
        self::assertStringContainsString('LIMIT 1', $this->log->statements()[0]);
        self::assertNull($query->find(999));
        self::assertNull($query->find(11));
    }

    public function testFindOrFailAnswersAnIdNoVisibleRowHasAsNotFound(): void
    {
        $query = $this->query($this->mapping());
        self::assertSame(3, $query->findOrFail('3')->id);
        self::assertSame(11, $query->withVisibility(Visibility::All)->findOrFail(11)->id);

        $exception = $this->notFound($query, 999);
        self::assertSame('items', $exception->table);
        self::assertSame('No visible row of "items" has the requested ID.', $exception->getMessage());
        self::assertSame(11, $this->notFound($query, 11)->id);
    }

    public function testBothLookupsRejectMalformedIdsBeforeSql(): void
    {
        $query = $this->query($this->mapping());
        foreach (['find', 'findOrFail'] as $method) {
            foreach (['007', '3.0', ' 3', '', '99999999999999999999'] as $id) {
                try {
                    $query->{$method}($id);
                    self::fail('Expected an invalid ID.');
                } catch (InvalidArgumentException) {
                    self::assertSame([], $this->log->statements());
                }
            }
        }
    }

    public function testVisibilityBranchesRemainIndependentAndReusable(): void
    {
        $active = $this->query($this->mapping());
        $all = $active->withVisibility(Visibility::All);
        $deleted = $all->withVisibility(Visibility::Deleted);

        self::assertSame(5, $active->count());
        self::assertSame(1, $deleted->count());
        self::assertSame(6, $all->count());
        self::assertSame(5, $active->count());
        self::assertSame(11, $deleted->find(11)->id);
        self::assertNull($active->find(11));
        self::assertSame(11, $all->find(11)->id);
    }

    public function testRowsConvertOnlyTheProjectionWithoutHydrating(): void
    {
        $mapping = $this->mapping(static function (): object {
            throw new RuntimeException('Projection must not hydrate a model.');
        });
        $query = $this->query($mapping);
        $rows = $query->where(['id' => 20])->rows(['id', 'enabled', 'price', 'created_at']);

        self::assertCount(1, $rows);
        self::assertSame(['id', 'enabled', 'price', 'created_at'], array_keys($rows[0]));
        self::assertSame(20, $rows[0]['id']);
        self::assertFalse($rows[0]['enabled']);
        self::assertIsString($rows[0]['price']);
        self::assertSame(12.5, (float) $rows[0]['price']);
        self::assertInstanceOf(DateTimeImmutable::class, $rows[0]['created_at']);
        self::assertSame('2026-01-02 03:04:05', $rows[0]['created_at']->format('Y-m-d H:i:s'));
        self::assertCount(1, $this->log->statements());
        self::assertStringNotContainsString('"name"', $this->log->statements()[0]);
    }

    public function testQueryBuilderFiltersVisibleRowsForCustomSql(): void
    {
        $this->connection->executeStatement('CREATE TABLE tags (item_id INTEGER NOT NULL, tag TEXT NOT NULL)');
        foreach ([[0, 'a'], [3, 'a'], [3, 'b'], [11, 'a'], [20, 'c']] as [$item, $tag]) {
            $this->connection->insert('tags', ['item_id' => $item, 'tag' => $tag]);
        }
        $this->log->reset();
        $query = $this->query($this->mapping(static function (): object {
            throw new RuntimeException('A query builder must not hydrate.');
        }));

        $builder = $query->where(['id >=' => 0])->dbalQuery('i');
        $builder->select('i.id', 'COUNT(*) AS tags')
            ->innerJoin('i', 'tags', 't', 't.item_id = i.id AND t.tag <> ' . $builder->createNamedParameter('c'))
            ->groupBy('i.id')
            ->orderBy('i.id');

        self::assertSame([], $this->log->statements());
        self::assertSame([['id' => 0, 'tags' => 1], ['id' => 3, 'tags' => 2]], $builder->fetchAllAssociative());
        self::assertStringContainsString('FROM "items" i', $this->log->statements()[0]);
        self::assertStringContainsString('"i"."deleted_at" IS NULL', $this->log->statements()[0]);
        self::assertSame(
            [11],
            $query->withVisibility(Visibility::Deleted)->dbalQuery('i')->select('i.id')->fetchFirstColumn(),
        );
    }

    public function testHydrationReceivesConvertedValues(): void
    {
        $item = $this->query($this->mapping())->find(-7);

        self::assertSame(-7, $item->id);
        self::assertTrue($item->enabled);
        self::assertIsString($item->price);
        self::assertInstanceOf(DateTimeImmutable::class, $item->created_at);
        self::assertNull($item->deleted_at);
        self::assertObjectNotHasProperty('extra', $item);
    }

    public function testSoftDeleteIsOutsideOrGroupsAndEmptyInIsFalse(): void
    {
        $query = $this->query($this->mapping());
        $criteria = Filter::any(['id' => 11], ['id' => 0]);

        self::assertSame([0], array_column($query->where($criteria)->rows(['id']), 'id'));
        self::assertSame(1, $query->where($criteria)->count());
        self::assertFalse($query->where(['id IN' => []])->exists());
        self::assertSame([], $query->where(['id IN' => []])->all());
    }

    public function testCountAndExistsDoNotHydrateOrRunExtraQueries(): void
    {
        $mapping = $this->mapping(static function (): object {
            throw new RuntimeException('Scalar reads must not hydrate.');
        });
        $query = $this->query($mapping);

        self::assertTrue($query->where(['enabled' => true])->exists());
        self::assertCount(1, $this->log->statements());
        self::assertStringContainsString('SELECT 1', $this->log->statements()[0]);
        self::assertStringContainsString('LIMIT 1', $this->log->statements()[0]);

        $this->log->reset();
        self::assertSame(4, $query->where(['enabled' => true])->count());
        self::assertCount(1, $this->log->statements());
        self::assertStringContainsString('COUNT(*)', $this->log->statements()[0]);
        self::assertStringNotContainsString('LIMIT', $this->log->statements()[0]);
    }

    public function testOrderAndPaginationHaveStableExplicitSemantics(): void
    {
        $query = $this->query($this->mapping());

        self::assertSame([20, 3], array_column($query->all(['id' => 'desc'], 2, 1), 'id'));
        self::assertCount(1, $this->log->statements());
        self::assertStringContainsString('LIMIT 2 OFFSET 1', $this->log->statements()[0]);
    }

    public function testZeroLimitReturnsWithoutSql(): void
    {
        $query = $this->query($this->mapping());

        self::assertSame([], $query->where(['enabled' => true])->all(['id' => 'ASC'], 0));
        self::assertSame([], $query->rows(['id'], limit: 0));
        self::assertSame([], $this->log->statements());
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidReadOptionsFailBeforeSql(string $method, array $arguments, array $criteria = []): void
    {
        $query = $this->query($this->mapping());
        try {
            $query->where($criteria)->{$method}(...$arguments);
            self::fail('Expected invalid read options to be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->log->statements());
        }
    }

    public static function invalidRequests(): array
    {
        return [
            'discarded count filter' => ['count', [['id' => 1]]],
            'discarded existence filter' => ['exists', [['id' => 1]]],
            'discarded aggregate filter' => ['max', ['id', ['id' => 1]]],
            'empty projection' => ['rows', [[]]],
            'unknown projection' => ['rows', [['extra']]],
            'invalid projection' => ['rows', [[42]]],
            'associative projection' => ['rows', [['alias' => 'id']]],
            'unknown sort column' => ['all', [['extra' => 'ASC']]],
            'invalid sort direction' => ['all', [['id' => 'ASC; DROP TABLE items']]],
            'invalid sort type' => ['all', [['id' => 1]]],
            'negative limit' => ['all', [[], -1]],
            'negative offset' => ['all', [[], null, -1]],
            'unknown criteria with zero limit' => ['all', [[], 0], ['extra' => 1]],
            'unknown sort with zero limit' => ['all', [['extra' => 'ASC'], 0]],
            'unknown page order' => ['page', [new PageRequest(1, 10, ['extra' => 'ASC'])]],
            'unknown page criteria' => ['page', [new PageRequest(1, 10)], ['extra' => 1]],
            'invalid page criteria value' => ['page', [new PageRequest(1, 10)], ['id' => '1abc']],
            'unknown projection with zero limit' => ['rows', [['extra'], [], 0]],
            'invalid ID' => ['find', ['not-an-integer']],
            'invalid batch size' => ['iterateById', [0]],
            'negative batch size' => ['iterateById', [-1]],
            'unknown keyset filter' => ['iterateById', [2], ['extra' => 1]],
            'keyset parameter reserve' => ['iterateById', [2], ['id IN' => range(1, 900)]],
            'empty query alias' => ['dbalQuery', ['']],
            'uppercase query alias' => ['dbalQuery', ['I']],
            'quoted query alias' => ['dbalQuery', ['"i"']],
            'qualified query alias' => ['dbalQuery', ['main.i']],
            'query alias with a leading digit' => ['dbalQuery', ['1i']],
            'unknown query builder criteria' => ['dbalQuery', ['i'], ['extra' => 1]],
            'invalid query builder value' => ['dbalQuery', ['i'], ['id' => '1abc']],
        ];
    }

    public function testDeletedVisibilityRequiresSoftDeleteButAllRemainsValid(): void
    {
        $query = $this->query($this->mapping(softDelete: false));
        self::assertSame(6, $query->count());
        self::assertSame(6, $query->withVisibility(Visibility::All)->count());

        $this->expectException(InvalidArgumentException::class);
        $query->withVisibility(Visibility::Deleted);
    }

    public function testKeysetUsesDatabaseKeysWithGapsAndNegativeIdsWithoutPublicModelIds(): void
    {
        $mapping = $this->mapping(static fn(array $row): object => new class ($row['name']) {
            public function __construct(private readonly string $name)
            {
            }

            public function name(): string
            {
                return $this->name;
            }
        });
        $query = $this->query($mapping);
        $iterable = $query->where(Filter::any(['enabled' => true], ['id' => 20]))->iterateById(2);
        self::assertSame([], $this->log->statements());

        $names = [];
        foreach ($iterable as $item) {
            $names[] = $item->name();
        }

        self::assertSame(['item--7', 'item-0', 'item-3', 'item-20', 'item-80'], $names);
        self::assertCount(3, $this->log->statements());
        foreach ($this->log->statements() as $sql) {
            self::assertStringContainsString('ORDER BY "br_base"."id" ASC LIMIT 2', $sql);
            self::assertStringNotContainsString('OFFSET', $sql);
            self::assertStringNotContainsString('COUNT(', $sql);
        }
        self::assertStringContainsString('"id" >', $this->log->statements()[1]);
    }

    public function testIteratorsOfOneReadKeepIndependentCursors(): void
    {
        $query = $this->query($this->mapping())->where(Filter::any(['id <' => 1], ['id >' => 2]));
        $first = $query->iterateById(batchSize: 1);
        $second = $query->where(['id >=' => 0])->iterateById(batchSize: 1);

        self::assertSame(-7, $first->current()->id);
        self::assertSame(0, $second->current()->id);
        $first->next();
        $second->next();
        self::assertSame(0, $first->current()->id);
        self::assertSame(3, $second->current()->id);
        $first->next();
        self::assertSame(3, $first->current()->id);
        self::assertSame([-7, 0, 3, 20, 80], $query->pluck('id', orderBy: ['id' => 'ASC']));
    }

    public function testKeysetHonorsVisibilityAndExactBatchBoundary(): void
    {
        $query = $this->query($this->mapping());
        $items = iterator_to_array($query->withVisibility(Visibility::All)->iterateById(batchSize: 2), false);

        self::assertSame([-7, 0, 3, 11, 20, 80], array_column($items, 'id'));
        self::assertCount(4, $this->log->statements());
    }

    public function testKeysetStopsAfterFirstBatchWhenConsumerStops(): void
    {
        $query = $this->query($this->mapping());
        foreach ($query->iterateById(batchSize: 2) as $item) {
            self::assertSame(-7, $item->id);
            break;
        }

        self::assertCount(1, $this->log->statements());
        self::assertSame(5, $query->count());
    }

    public function testKeysetDoesNotRetainModelsFromCompletedBatches(): void
    {
        $query = $this->query($this->mapping())->withVisibility(Visibility::All);
        $batchReferences = [];
        $processed = 0;

        foreach ($query->iterateById(batchSize: 2) as $item) {
            if ($processed > 0 && $processed % 2 === 0) {
                foreach ($batchReferences as $reference) {
                    self::assertNull($reference->get(), 'A completed batch must not retain its models.');
                }
                $batchReferences = [];
            }

            $batchReferences[] = WeakReference::create($item);
            ++$processed;
        }

        unset($item);
        self::assertSame(6, $processed);
        foreach ($batchReferences as $reference) {
            self::assertNull($reference->get(), 'Completed iteration must release the final batch.');
        }
    }

    public function testKeysetRejectsNonIntegerKeyBeforeIteration(): void
    {
        $mapping = new Mapping(
            table: 'items',
            columns: ['name' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
            primaryKey: 'name',
            generatedId: false,
        );
        $query = $this->query($mapping);

        $this->expectException(InvalidArgumentException::class);
        $query->iterateById();
    }

    #[DataProvider('modelReads')]
    public function testResultIsFreedBeforeUserHydration(string $read): void
    {
        $freed = false;
        $driverResult = $this->createMock(DriverResult::class);
        $driverResult->method('fetchAllAssociative')->willReturn([['id' => 1, 'name' => 'first']]);
        $driverResult->expects(self::once())->method('free')->willReturnCallback(
            static function () use (&$freed): void {
                $freed = true;
            }
        );
        $connection = $this->resultConnection($driverResult);
        $mapping = new Mapping(
            table: 'items',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING],
            hydrate: static function (array $row) use (&$freed): object {
                self::assertTrue($freed);
                return (object) $row;
            },
        );

        $query = $this->query($mapping, $connection);
        $item = match ($read) {
            'all' => $query->all()[0],
            'first' => $query->where(['id' => 1])->first(),
            'iterateById' => iterator_to_array($query->iterateById(batchSize: 2), false)[0],
        };

        self::assertSame(1, $item->id);
    }

    public static function modelReads(): iterable
    {
        yield 'all' => ['all'];
        yield 'first' => ['first'];
        yield 'iterateById' => ['iterateById'];
    }

    public function testResultIsFreedWhenFetchingFails(): void
    {
        $driverResult = $this->createMock(DriverResult::class);
        $driverResult->method('fetchAllAssociative')->willThrowException(new RuntimeException('Fetch failed.'));
        $driverResult->expects(self::once())->method('free');
        $query = $this->query($this->mapping(), $this->resultConnection($driverResult));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Fetch failed.');
        $query->all();
    }

    private function mapping(?\Closure $hydrate = null, bool $softDelete = true): Mapping
    {
        return new Mapping(
            table: 'items',
            columns: [
                'id' => Types::INTEGER,
                'name' => Types::STRING,
                'enabled' => Types::BOOLEAN,
                'price' => Types::DECIMAL,
                'created_at' => Types::DATETIME_IMMUTABLE,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: $hydrate ?? static fn(array $row): object => (object) $row,
            softDeleteColumn: $softDelete ? 'deleted_at' : null,
        );
    }

    private function notFound(ReadQuery $query, int|string $id): RecordNotFoundException
    {
        try {
            $query->findOrFail($id);
        } catch (RecordNotFoundException $exception) {
            return $exception;
        }

        self::fail(sprintf('ID %s must not be found.', var_export($id, true)));
    }

    private function query(Mapping $mapping, ?Connection $connection = null): ReadQuery
    {
        return (new Repository(Database::fromDbal($connection ?? $this->connection, parameterLimit: 900), $mapping));
    }

    private function resultConnection(DriverResult $driverResult): Connection
    {
        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfiguration', 'getDatabasePlatform', 'executeQuery'])
            ->getMock();
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $connection->expects(self::once())->method('executeQuery')->willReturn(new Result($driverResult, $connection));

        return $connection;
    }
}
