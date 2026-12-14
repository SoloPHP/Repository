<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Solo\Repository\Database;
use Solo\Repository\Mapping;
use Solo\Repository\Page;
use Solo\Repository\PageRequest;
use Solo\Repository\ReadQuery;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\RecordsStatements;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;

final class LockingReadTest extends SqliteTestCase
{
    use RecordsStatements;

    private Repository $items;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection->executeStatement(
            'CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
        );
        $this->connection->executeStatement(
            'CREATE TABLE items (id INTEGER PRIMARY KEY, category_id INTEGER, amount INTEGER NOT NULL, '
            . 'deleted_at DATETIME)',
        );
        $this->connection->executeStatement(
            'CREATE TABLE item_translations (item_id INTEGER NOT NULL, locale TEXT NOT NULL, name TEXT, '
            . 'PRIMARY KEY (item_id, locale))',
        );
        $this->connection->insert('categories', ['id' => 1, 'name' => 'Chairs']);
        foreach ([[1, 1, 10, null], [2, null, 20, null], [3, 1, 30, '2026-01-01 00:00:00']] as $row) {
            $this->connection->insert(
                'items',
                array_combine(['id', 'category_id', 'amount', 'deleted_at'], $row),
            );
        }
        $this->connection->insert('item_translations', ['item_id' => 1, 'locale' => 'en', 'name' => 'Chair']);
        $this->items = new Repository($this->db, $this->mapping());
        $this->log->reset();
    }

    #[DataProvider('lockingReads')]
    public function testLockingReadsNeedATransactionAndRunThePlainSelectOnSqlite(\Closure $read, mixed $expected): void
    {
        try {
            $read($this->items->forUpdate());
            self::fail('A row lock outside a transaction would end with its statement.');
        } catch (LogicException $exception) {
            self::assertSame('Row locks require an active transaction.', $exception->getMessage());
            self::assertSame([], $this->log->statements());
        }

        $this->connection->beginTransaction();
        try {
            self::assertSame($expected, $read($this->items->forUpdate()));
        } finally {
            $this->connection->rollBack();
        }

        self::assertNotSame([], $this->log->selects());
        foreach ($this->log->selects() as $select) {
            self::assertStringNotContainsString('FOR UPDATE', $select['sql']);
        }
    }

    public static function lockingReads(): iterable
    {
        yield 'find' => [static fn(ReadQuery $read): ?int => $read->find(1)?->id, 1];
        yield 'findOrFail' => [static fn(ReadQuery $read): int => $read->findOrFail('1')->id, 1];
        yield 'first' => [static fn(ReadQuery $read): ?int => $read->where(['amount' => 20])->first()?->id, 2];
        yield 'all' => [
            static fn(ReadQuery $read): array => array_column($read->all(orderBy: ['id' => 'DESC']), 'id'),
            [2, 1],
        ];
        yield 'rows' => [
            static fn(ReadQuery $read): array => $read->where(['id' => 2])->rows(['amount']),
            [['amount' => 20]],
        ];
        yield 'exists' => [static fn(ReadQuery $read): bool => $read->where(['amount' => 10])->exists(), true];
        yield 'iterateById' => [
            static fn(ReadQuery $read): array => array_column(iterator_to_array($read->iterateById(), false), 'id'),
            [1, 2],
        ];
    }

    #[DataProvider('emptyLockingReads')]
    public function testEmptyLockingReadsRequireATransactionWithoutRunningSql(\Closure $read): void
    {
        $locked = $this->items->forUpdate();
        self::assertSame([], $this->connection->transactional(static fn() => $read($locked)));
        self::assertSame([], $this->log->statements());

        $this->expectExceptionObject(new LogicException('Row locks require an active transaction.'));
        try {
            $read($locked);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public static function emptyLockingReads(): iterable
    {
        yield 'all' => [static fn(ReadQuery $read) => $read->all(limit: 0)];
        yield 'rows' => [static fn(ReadQuery $read) => $read->rows(['id'], limit: 0)];
        yield 'pluck' => [static fn(ReadQuery $read) => $read->pluck('id', limit: 0)];
        yield 'pairs' => [static fn(ReadQuery $read) => $read->pairs('id', 'amount', limit: 0)];
    }

    public function testLockingIterationCanBePreparedBeforeTheTransaction(): void
    {
        $items = $this->items->forUpdate()->iterateById(batchSize: 1);
        self::assertSame([], $this->log->statements());

        $rows = $this->connection->transactional(static fn() => iterator_to_array($items, false));
        self::assertSame([1, 2], array_column($rows, 'id'));
    }

    public function testAnIdNoRowCanHaveDoesNotHideALockOutsideATransaction(): void
    {
        $this->expectExceptionObject(new LogicException('Row locks require an active transaction.'));
        try {
            $this->items->forUpdate()->findOrFail('007');
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    #[DataProvider('readsWithoutRows')]
    public function testAggregatesAndQueryBuildersCannotLock(\Closure $read, string $message): void
    {
        $this->connection->beginTransaction();
        try {
            $read($this->items->forUpdate());
            self::fail('Expected the locking read to be rejected.');
        } catch (LogicException $exception) {
            self::assertStringStartsWith($message, $exception->getMessage());
            self::assertSame([], $this->log->statements());
        } finally {
            $this->connection->rollBack();
        }
    }

    public static function readsWithoutRows(): iterable
    {
        yield 'count' => [static fn(ReadQuery $read): int => $read->count(), 'Aggregates do not lock rows'];
        yield 'sum' => [static fn(ReadQuery $read): mixed => $read->sum('amount'), 'Aggregates do not lock rows'];
        yield 'min' => [static fn(ReadQuery $read): mixed => $read->min('amount'), 'Aggregates do not lock rows'];
        yield 'max' => [static fn(ReadQuery $read): mixed => $read->max('amount'), 'Aggregates do not lock rows'];
        yield 'avg' => [static fn(ReadQuery $read): ?float => $read->avg('amount'), 'Aggregates do not lock rows'];
        yield 'page' => [
            static fn(ReadQuery $read): Page => $read->page(new PageRequest(1, 10)),
            'Pages do not lock rows',
        ];
        yield 'dbalQuery' => [
            static fn(ReadQuery $read): QueryBuilder => $read->dbalQuery('i'),
            'Query builders do not lock rows',
        ];
    }

    public function testDerivedReadsKeepTheLockAndTheOriginalStaysPlain(): void
    {
        $plain = $this->items;
        $locked = $plain->forUpdate();

        foreach (
            [
                $locked->withVisibility(Visibility::All),
                $locked->withLocale('en'),
                $locked->with(['category']),
            ] as $derived
        ) {
            try {
                $derived->find(1);
                self::fail('A derived read must keep the lock.');
            } catch (LogicException) {
                self::assertSame([], $this->log->statements());
            }
        }

        self::assertSame(1, $plain->find(1)?->id);
        self::assertSame(2, $plain->count());
    }

    public function testLockingReadKeepsVisibilityAndCriteria(): void
    {
        $this->connection->beginTransaction();
        try {
            $read = $this->items->forUpdate();
            self::assertNull($read->find(3));
            self::assertSame(3, $read->withVisibility(Visibility::Deleted)->find(3)?->id);
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testIterationChecksTheTransactionWhenItsStatementsRun(): void
    {
        $this->connection->beginTransaction();
        $batches = $this->items->forUpdate()->iterateById(batchSize: 1);
        $this->connection->rollBack();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Row locks require an active transaction.');
        iterator_to_array($batches);
    }

    #[DataProvider('lockClauses')]
    public function testServerLockClauseLocksOnlyTheReadTableWhereThePlatformCan(
        AbstractPlatform $platform,
        string $serverVersion,
        string $clause,
    ): void {
        [$connection, $statements] = $this->recordingConnection($platform);
        $connection->method('getServerVersion')->willReturn($serverVersion);

        (new Repository(Database::fromDbal($connection), $this->mapping()))->forUpdate()->find(5);

        $sql = array_column($statements->getArrayCopy(), 0);
        self::assertCount(1, $sql);
        self::assertStringEndsWith(' LIMIT 1 ' . $clause, $sql[0]);
        self::assertSame(1, substr_count($sql[0], 'FOR UPDATE'));
        self::assertSame([5], $statements->getArrayCopy()[0][1]);
    }

    public static function lockClauses(): iterable
    {
        // PostgreSQL cannot lock the nullable side of an outer join, so the lock names the read's table.
        yield 'PostgreSQL' => [new PostgreSQLPlatform(), '17.2', 'FOR UPDATE OF "br_base"'];
        // MySQL takes OF from 8.0.1, told by the server version on any MySQL platform class.
        yield 'MySQL 8.4' => [new MySQLPlatform(), '8.4.6', 'FOR UPDATE OF `br_base`'];
        yield 'MySQL 8.0' => [new MySQLPlatform(), '8.0.1', 'FOR UPDATE OF `br_base`'];
        // MariaDB and MySQL 5.7 have no OF: their lock also covers the rows the statement joins.
        yield 'MariaDB' => [new MariaDBPlatform(), '12.3.1-MariaDB', 'FOR UPDATE'];
        yield 'MySQL 5.7' => [new MySQLPlatform(), '5.7.44', 'FOR UPDATE'];
    }

    public function testTranslationAndOrderJoinsStayOutsideThePostgresLock(): void
    {
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform());

        (new Repository(Database::fromDbal($connection), $this->mapping()))->withLocale('uk', 'en')->forUpdate()
            ->where(['amount >' => 0])->all(['category.name' => 'ASC', 'name' => 'DESC']);

        $sql = $statements->getArrayCopy()[0][0];
        self::assertStringContainsString('LEFT JOIN "item_translations" br_base_translation', $sql);
        self::assertStringContainsString('LEFT JOIN "item_translations" br_base_fallback', $sql);
        self::assertStringContainsString('LEFT JOIN "categories" br_base_order1', $sql);
        self::assertStringEndsWith(' FOR UPDATE OF "br_base"', $sql);
        self::assertSame(1, substr_count($sql, 'FOR UPDATE'));
    }

    public function testExistsLocksTheRowItFindsAndRelationLoadsReadWithoutLocks(): void
    {
        $item = ['id' => 1, 'category_id' => 7, 'amount' => 10, 'deleted_at' => null, 'name' => null];
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform(), [[$item], [$item]]);
        $read = (new Repository(Database::fromDbal($connection), $this->mapping()))->forUpdate();

        self::assertTrue($read->where(['amount' => 10])->exists());
        self::assertSame([1], array_column($read->with(['category'])->where(['id' => 1])->all(), 'id'));

        $sql = array_column($statements->getArrayCopy(), 0);
        self::assertCount(3, $sql);
        self::assertStringStartsWith('SELECT 1 FROM "items" br_base', $sql[0]);
        self::assertStringEndsWith(' LIMIT 1 FOR UPDATE OF "br_base"', $sql[0]);
        self::assertStringEndsWith(' FOR UPDATE OF "br_base"', $sql[1]);
        self::assertStringContainsString(' FROM "categories" br_base', $sql[2]);
        self::assertStringNotContainsString('FOR UPDATE', $sql[2]);
    }

    private function mapping(): Mapping
    {
        $categories = new Mapping(
            table: 'categories',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
        );

        return new Mapping(
            table: 'items',
            columns: [
                'id' => Types::INTEGER,
                'category_id' => Types::INTEGER,
                'amount' => Types::INTEGER,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: static fn(array $row): object => (object) $row,
            softDeleteColumn: 'deleted_at',
            translations: new Translations('item_translations', 'item_id', ['name']),
            relations: [
                'category' => new BelongsTo(
                    static fn(): Mapping => $categories,
                    'category_id',
                    static function (object $item, ?object $category): object {
                        $item->category = $category;

                        return $item;
                    },
                ),
            ],
        );
    }
}
