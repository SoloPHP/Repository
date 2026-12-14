<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Database;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\DBAL\Types\Types;
use DomainException;
use PHPUnit\Framework\Attributes\TestWith;
use Solo\Repository\Database;
use Solo\Repository\DatabaseException;
use Solo\Repository\Like;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\Repository;
use Solo\Repository\RetryableTransactionException;
use Solo\Repository\Tests\Fixtures\NamedSavepointConnection;
use Solo\Repository\Tests\Fixtures\RollbackOnlyConnection;
use Solo\Repository\UniqueConstraintViolationException;
use Solo\Repository\Visibility;

final class RepositoryDatabaseTest extends DatabaseTestCase
{
    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $schema = new Schema();
        $items = $schema->createTable('repo_repository_items');
        $items->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $items->setPrimaryKey(['id']);
        $items->addColumn('sku', Types::STRING, ['length' => 100, 'default' => 'from-default']);
        $items->addUniqueIndex(['sku'], 'repo_repository_items_sku_unique');
        $items->addColumn('amount', Types::DECIMAL, ['precision' => 12, 'scale' => 2, 'notnull' => false]);
        $items->addColumn('active', Types::BOOLEAN, ['notnull' => false]);
        $items->addColumn('occurred_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $items->addColumn('metadata', Types::JSON, ['notnull' => false]);
        $items->addColumn('deleted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $this->createSchema($schema);

        $this->repository = new Repository($this->db, $this->mapping());
        $this->log->reset();
    }

    public function testPublicSqlAndRepositoryUseOneTransactionAndTypedPairs(): void
    {
        $this->db->transaction(function (): void {
            $id = $this->repository->insertAndGetId(['sku' => 'one', 'active' => false]);
            self::assertSame('one', $this->db->fetchValue(
                'SELECT sku FROM repo_repository_items WHERE id = :id',
                ['id' => $id],
                ['id' => \Solo\Repository\Type::Integer],
            ));
            self::assertSame([$id => false], $this->repository->forUpdate()->pairs('id', 'active'));
            try {
                $this->db->transaction(fn () => $this->db->execute(
                    'INSERT INTO repo_repository_items (sku) VALUES (?)',
                    ['one'],
                ));
                self::fail('Expected a duplicate SKU.');
            } catch (UniqueConstraintViolationException $error) {
                self::assertInstanceOf(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class, $error->getPrevious());
            }
            self::assertTrue($this->db->inTransaction());
            self::assertSame(1, $this->repository->count());
        });

        self::assertFalse($this->db->inTransaction());
        self::assertSame('one', $this->repository->first()->sku);
    }

    public function testCrudReturnsTypedGeneratedAndExplicitIdsWithoutHiddenReads(): void
    {
        $id = $this->repository->insertAndGetId(['sku' => 'generated']);
        self::assertIsInt($id);
        self::assertGreaterThan(0, $id);
        $explicitId = $id + 1000;
        self::assertSame($explicitId, $this->repository->insertAndGetId([
            'id' => (string) $explicitId,
            'sku' => 'explicit',
        ]));
        self::assertSame(1, $this->repository->insert(['sku' => 'affected']));
        self::assertSame(1, $this->repository->update($id, ['sku' => 'updated']));
        self::assertSame(1, $this->repository->delete($explicitId));
        self::assertSame([], $this->log->selects());

        self::assertSame('updated', $this->repository->find((string) $id)->sku);
        self::assertNull($this->repository->find($explicitId));
        self::assertSame(2, $this->repository->count());
    }

    public function testEmptyInsertUsesDatabaseDefaultAndReturnsGeneratedId(): void
    {
        $id = $this->repository->insertAndGetId([]);

        self::assertIsInt($id);
        self::assertGreaterThan(0, $id);
        self::assertCount(1, $this->log->queries);
        self::assertStringStartsWith('INSERT', $this->log->queries[0]['sql']);
        self::assertSame('from-default', $this->repository->find($id)->sku);
    }

    public function testDecimalBooleanDateAndJsonRoundTripAndPatchKeepsOmittedFields(): void
    {
        $date = new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('UTC'));
        $id = $this->repository->insertAndGetId([
            'sku' => 'typed',
            'amount' => '12.30',
            'active' => false,
            'occurred_at' => $date,
            'metadata' => ['enabled' => true, 'tags' => ['a', 'b'], 'label' => 'Стіл'],
        ]);
        $item = $this->repository->find($id);

        self::assertSame('12.30', $item->amount);
        self::assertFalse($item->active);
        self::assertInstanceOf(DateTimeImmutable::class, $item->occurred_at);
        self::assertSame('2026-01-02 03:04:05', $item->occurred_at->format('Y-m-d H:i:s'));
        self::assertTrue($item->metadata['enabled']);
        self::assertSame(['a', 'b'], $item->metadata['tags']);
        self::assertSame('Стіл', $item->metadata['label']);

        self::assertSame(1, $this->repository->update($id, ['amount' => null, 'active' => true]));
        $updated = $this->repository->find($id);
        self::assertNull($updated->amount);
        self::assertTrue($updated->active);
        self::assertSame('typed', $updated->sku);
        self::assertSame($item->metadata, $updated->metadata);
        self::assertEquals($item->occurred_at, $updated->occurred_at);
    }

    public function testTypedInListsMatchOnTheServer(): void
    {
        $utc = new DateTimeZone('UTC');
        $dates = [
            new DateTimeImmutable('2026-01-02 03:04:05', $utc),
            new DateTimeImmutable('2026-01-03 03:04:05', $utc),
            new DateTimeImmutable('2026-01-04 03:04:05', $utc),
        ];
        $this->repository->insertMany([
            ['sku' => 'a', 'amount' => '1.50', 'active' => true, 'occurred_at' => $dates[0]],
            ['sku' => 'b', 'amount' => '2.00', 'active' => false, 'occurred_at' => $dates[1]],
            ['sku' => 'c', 'amount' => '3.25', 'active' => true, 'occurred_at' => $dates[2]],
        ]);
        $read = $this->repository;
        $skus = static fn (array $criteria): array => array_column(
            $read->where($criteria)->rows(['sku'], ['sku' => 'ASC']),
            'sku',
        );

        self::assertSame(['a', 'c'], $skus(['occurred_at IN' => [$dates[0], $dates[2]]]));
        self::assertSame(['b'], $skus(['amount IN' => ['2.00', '9.99']]));
        self::assertSame(['a', 'c'], $skus(['sku NOT IN' => ['b', 'z'], 'active IN' => [true]]));
    }

    public function testLikePatternsEscapeWithABackslashOnTheServer(): void
    {
        $schema = new Schema();
        $patterns = $schema->createTable('repo_repository_patterns');
        $patterns->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $patterns->setPrimaryKey(['id']);
        $patterns->addColumn('code', Types::STRING, ['length' => 20]);
        // A single-byte character set on MySQL and MariaDB; PostgreSQL ignores the option.
        $patterns->addColumn('latin', Types::STRING, ['length' => 20, 'platformOptions' => ['charset' => 'latin1']]);
        $this->createSchema($schema);
        $repository = new Repository($this->db, new Mapping(
            table: 'repo_repository_patterns',
            columns: ['id' => Types::INTEGER, 'code' => Types::STRING, 'latin' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
        ));
        $repository->insertMany(array_map(
            static fn (string $value): array => ['code' => $value, 'latin' => $value],
            ['50%', '50x', 'a_b', 'axb', 'C:\\dir', 'C:dir', 'end\\'],
        ));
        $read = $repository;
        $assertMatches = static function () use ($read): void {
            foreach (['code', 'latin'] as $field) {
                $values = static fn (string $operator, string $pattern): array => array_column(
                    $read->where([$field . ' ' . $operator => $pattern])->rows([$field], ['id' => 'ASC']),
                    $field,
                );
                self::assertSame(['50%', '50x'], $values('LIKE', '50%'));
                self::assertSame(['50%'], $values('LIKE', Like::startsWith('50%')));
                self::assertSame(['a_b'], $values('LIKE', Like::escape('a_b')));
                self::assertSame(['C:\\dir'], $values('LIKE', 'C:\\\\dir'));
                self::assertSame(['C:dir'], $values('LIKE', 'C:\\dir'));
                self::assertSame(['C:\\dir', 'end\\'], $values('LIKE', Like::contains('\\')));
                self::assertSame(['end\\'], $values('LIKE', Like::endsWith('\\')));
                self::assertSame(['50%', '50x', 'a_b', 'axb', 'C:dir'], $values('NOT LIKE', Like::contains('\\')));
            }
        };

        $assertMatches();
        if ($this->isMySQL()) {
            // In this mode MySQL has no default LIKE escape, MariaDB none for single-byte character
            // sets, and both read the string '\\' as two characters.
            $mode = $this->connection->fetchOne('SELECT @@SESSION.sql_mode');
            $this->connection->executeStatement(
                "SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_BACKSLASH_ESCAPES')",
            );
            try {
                $assertMatches();
            } finally {
                $this->connection->executeStatement('SET SESSION sql_mode = ?', [$mode]);
            }
        }
    }

    public function testLikeMatchesBinaryFieldsOnTheServer(): void
    {
        $schema = new Schema();
        $files = $schema->createTable('repo_repository_files');
        $files->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $files->setPrimaryKey(['id']);
        $files->addColumn('payload', Types::BINARY, ['length' => 20]);
        $this->createSchema($schema);
        $repository = new Repository($this->db, new Mapping(
            table: 'repo_repository_files',
            columns: ['id' => Types::INTEGER, 'payload' => Types::BINARY],
            hydrate: static fn(array $row): object => (object) $row,
        ));
        $repository->insertMany([['payload' => '50%'], ['payload' => '50x']]);

        // PostgreSQL escapes with "\" without an ESCAPE clause, which would make it compare bytea with text.
        self::assertSame(2, $repository->where(['payload LIKE' => '50%'])->count());
        self::assertSame(1, $repository->where(['payload LIKE' => Like::startsWith('50%')])->count());
    }

    public function testSoftDeleteVisibilityRestorePurgeAndFilteredKeyset(): void
    {
        $repository = new Repository($this->db, $this->mapping(true));
        self::assertSame(4, $repository->insertMany([
            ['sku' => 'first', 'active' => true],
            ['sku' => 'deleted', 'active' => true],
            ['sku' => 'inactive', 'active' => false],
            ['sku' => 'last', 'active' => true],
        ]));
        $ids = array_column($repository->rows(['id'], orderBy: ['id' => 'ASC']), 'id');

        self::assertSame(1, $repository->delete($ids[1]));
        self::assertNull($repository->find($ids[1]));
        $deleted = $repository->withVisibility(Visibility::Deleted)->find($ids[1]);
        self::assertInstanceOf(DateTimeImmutable::class, $deleted->deleted_at);
        self::assertSame(0, $repository->delete($ids[1]));
        self::assertEquals(
            $deleted->deleted_at,
            $repository->withVisibility(Visibility::All)->find($ids[1])->deleted_at,
        );
        self::assertSame(0, $repository->update($ids[1], ['sku' => 'hidden']));

        $items = iterator_to_array($repository->where(['active' => true])->iterateById(batchSize: 1));
        self::assertSame([$ids[0], $ids[3]], array_column($items, 'id'));
        self::assertSame(1, $repository->restore($ids[1]));
        self::assertSame(0, $repository->restore($ids[1]));
        self::assertNull($repository->find($ids[1])->deleted_at);
        self::assertSame(1, $repository->delete($ids[1]));
        self::assertSame(1, $repository->purge($ids[1]));
        self::assertNull($repository->withVisibility(Visibility::All)->find($ids[1]));
    }

    public function testParameterBudgetSplitsBulkAndLateFailureRollsBackEarlierChunk(): void
    {
        $rows = [];
        for ($index = 0; $index < 450; $index++) {
            $rows[] = ['sku' => 'item-' . $index, 'active' => true];
        }
        $rows[] = ['sku' => 'item-0', 'active' => false];
        $repository = new Repository(Database::fromDbal($this->connection, parameterLimit: 900), $this->mapping());

        try {
            $repository->insertMany($rows, batchSize: 1000);
            self::fail('Expected a unique violation in the second SQL chunk.');
        } catch (UniqueConstraintViolationException) {
            $inserts = array_values(array_filter(
                $this->log->queries,
                static fn(array $query): bool => str_starts_with($query['sql'], 'INSERT'),
            ));
            self::assertCount(2, $inserts);
            self::assertCount(900, $inserts[0]['params']);
            self::assertCount(2, $inserts[1]['params']);
            self::assertFalse($this->connection->isTransactionActive());
            self::assertSame(0, $this->repository->count());
        }
    }

    public function testAServerRollbackInsideNestedTransactionsKeepsTheOriginalFailure(): void
    {
        if (!$this->isMySQL()) {
            self::assertTrue($this->isPostgreSQL());

            return;
        }
        $fail = function (): never {
            $this->repository->insert(['sku' => 'inner']);
            $this->deadlock();
        };
        $nested = function () use ($fail): void {
            $this->repository->insert(['sku' => 'outer']);
            $this->db->transaction($fail);
        };
        $dbalNested = fn () => $this->connection->transactional($fail);

        foreach ([
            fn () => $this->db->transaction($nested),
            fn () => $this->db->transaction(fn () => $this->db->transaction($nested)),
            fn () => $this->connection->transactional($nested),
            fn () => $this->db->transaction($dbalNested),
            fn () => $this->db->transaction(fn () => $this->db->transaction($dbalNested)),
            fn () => $this->connection->transactional(fn () => $this->db->transaction($dbalNested)),
        ] as $operation) {
            $error = self::assertThrows(RetryableTransactionException::class, null, $operation);
            self::assertInstanceOf(DeadlockException::class, $error->getPrevious());
            self::assertFalse($this->db->inTransaction());
            self::assertFalse($this->connection->getNativeConnection()->inTransaction());

            // The connection stays usable for a retry.
            $this->db->transaction(fn () => $this->db->transaction(
                fn () => $this->repository->insert(['sku' => 'retried']),
            ));
            self::assertSame(['retried'], $this->repository->pluck('sku'));
            $this->repository->purgeBy(['sku' => 'retried']);
        }
    }

    #[TestWith([Connection::class])]
    #[TestWith([RollbackOnlyConnection::class])]
    public function testAnOuterTransactionCannotCommitAfterAServerRollbackInsideANestedOne(
        string $wrapperClass,
    ): void {
        if (!$this->isMySQL()) {
            self::assertTrue($this->isPostgreSQL());

            return;
        }
        $db = Database::fromDbal($this->otherConnection($wrapperClass));
        $items = new Repository($db, $this->mapping());
        try {
            $db->transaction(function () use ($db, $items): void {
                $items->insert(['sku' => 'lost']);
                try {
                    $db->transaction(fn () => $this->deadlock($db));
                } catch (RetryableTransactionException) {
                    $items->insert(['sku' => 'partial']);
                }
            });
            self::fail('A transaction that lost its first writes must not commit.');
        } catch (DatabaseException $error) {
            self::assertSame(0, $this->repository->count());
            self::assertInstanceOf(CommitFailedRollbackOnly::class, $error->getPrevious());
        }

        self::assertFalse($db->inTransaction());
    }

    public function testAFailedNestedTransactionKeepsTheOuterOneWithCustomSavepointNames(): void
    {
        $connection = $this->otherConnection(NamedSavepointConnection::class);
        $db = Database::fromDbal($connection);
        $items = new Repository($db, $this->mapping());

        $db->transaction(static function () use ($db, $items): void {
            $items->insert(['sku' => 'before']);
            try {
                $db->transaction(static function () use ($items): never {
                    $items->insert(['sku' => 'inner']);
                    throw new DomainException('Cancelled');
                });
            } catch (DomainException) {
                $items->insert(['sku' => 'after']);
            }
        });

        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertSame(['before', 'after'], $this->repository->pluck('sku', orderBy: ['id' => 'ASC']));
    }

    public function testALostConnectionAfterAServerRollbackDoesNotBlockTheNextTransaction(): void
    {
        if (!$this->isMySQL()) {
            self::assertTrue($this->isPostgreSQL());

            return;
        }
        try {
            $this->db->transaction(function (): void {
                try {
                    $this->db->transaction($this->deadlock(...));
                } catch (RetryableTransactionException) {
                    $session = $this->db->fetchValue('SELECT CONNECTION_ID()');
                    self::assertIsInt($session);
                    $this->otherConnection()->executeStatement('KILL ' . $session);
                    $this->repository->count();
                }
            });
            self::fail('Expected the connection loss.');
        } catch (DatabaseException $error) {
            self::assertInstanceOf(ConnectionLost::class, $error->getPrevious());
        }

        $this->db->transaction(fn () => $this->repository->insert(['sku' => 'next']));
        self::assertFalse($this->db->inTransaction());
        self::assertSame(['next'], $this->repository->pluck('sku'));
    }

    /** InnoDB ends a deadlocked transaction on the server, savepoints included, unknown to DBAL. */
    private function deadlock(?Database $db = null): never
    {
        ($db ?? $this->db)->execute('ROLLBACK');
        throw new DeadlockException($this->createStub(\Doctrine\DBAL\Driver\Exception::class), null);
    }

    public function testBulkFailureRollsBackSavepointAndCallerCanContinueAndCommit(): void
    {
        $this->connection->transactional(function (): void {
            $this->repository->insert(['sku' => 'outer-before']);
            try {
                $this->repository->insertMany([
                    ['sku' => 'inner'],
                    ['sku' => 'outer-before'],
                ], batchSize: 1);
                self::fail('Expected a unique violation inside the savepoint.');
            } catch (UniqueConstraintViolationException) {
                self::assertTrue($this->connection->isTransactionActive());
                self::assertFalse($this->repository->where(['sku' => 'inner'])->exists());
            }
            $this->repository->insert(['sku' => 'outer-after']);
        });

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame(
            ['outer-before', 'outer-after'],
            array_column($this->repository->rows(['sku'], orderBy: ['id' => 'ASC']), 'sku'),
        );
    }

    public function testLockForUpdateHoldsRowsUntilTheTransactionEnds(): void
    {
        $id = $this->repository->insertAndGetId(['sku' => 'locked']);
        $other = $this->otherConnection();
        $probe = 'SELECT id FROM repo_repository_items WHERE id = ?';

        $this->connection->beginTransaction();
        try {
            $this->repository->lockForUpdate([$id, (string) $id]);
            self::assertTrue(self::isLocked($other, $probe, [$id]));
        } finally {
            $this->connection->rollBack();
        }

        self::assertFalse(self::isLocked($other, $probe, [$id]));
    }

    public function testLockingReadHoldsTheRowsItReadsUntilTheTransactionEnds(): void
    {
        $ids = [
            $this->repository->insertAndGetId(['sku' => 'read']),
            $this->repository->insertAndGetId(['sku' => 'existing']),
            $this->repository->insertAndGetId(['sku' => 'untouched']),
        ];
        $other = $this->otherConnection();
        $probe = 'SELECT id FROM repo_repository_items WHERE id = ?';

        $this->connection->beginTransaction();
        try {
            $read = $this->repository->forUpdate();
            self::assertSame('read', $read->find($ids[0])->sku);
            self::assertTrue($read->where(['sku' => 'existing'])->exists());
            self::assertTrue(self::isLocked($other, $probe, [$ids[0]]));
            self::assertTrue(self::isLocked($other, $probe, [$ids[1]]));
            self::assertFalse(self::isLocked($other, $probe, [$ids[2]]));
            self::assertStringContainsString('FOR UPDATE', $this->log->selects()[0]['sql']);
        } finally {
            $this->connection->rollBack();
        }

        self::assertFalse(self::isLocked($other, $probe, [$ids[0]]));
    }

    public function testLockingReadNeverAnswersWithTheSnapshotOfAPlainRead(): void
    {
        $id = $this->repository->insertAndGetId(['sku' => 'snapshot', 'amount' => '1.00']);
        $other = $this->otherConnection();
        $platform = $this->connection->getDatabasePlatform();
        // PostgreSQL, and MariaDB with snapshot isolation (its default since 11.6), refuse to lock
        // a row changed since the snapshot; MySQL reads the committed row.
        $postgres = $platform instanceof PostgreSQLPlatform;
        $refuses = $postgres || (
            $platform instanceof MariaDBPlatform
            && (int) $this->connection->fetchOne('SELECT @@innodb_snapshot_isolation') === 1
        );

        $this->connection->setTransactionIsolation(TransactionIsolationLevel::REPEATABLE_READ);
        $this->connection->beginTransaction();
        try {
            // The first plain read takes the snapshot the transaction then reads.
            self::assertSame('1.00', $this->repository->find($id)->amount);
            $other->executeStatement('UPDATE repo_repository_items SET amount = ? WHERE id = ?', ['2.00', $id]);
            self::assertSame('1.00', $this->repository->find($id)->amount);

            try {
                $locked = $this->repository->forUpdate()->find($id);
                self::assertFalse($refuses, 'Expected a serialization failure.');
                self::assertSame('2.00', $locked->amount);
            } catch (DatabaseException $error) {
                $exception = $error->getPrevious();
                // The transaction has to start over; a READ COMMITTED one reads the new row instead.
                self::assertTrue($refuses, $exception->getMessage());
                self::assertTrue($postgres ? $exception instanceof DeadlockException : $exception->getCode() === 1020);
            }
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testUpsertInsertsOrUpdatesTheRowOfAUniqueKeyOnTheServer(): void
    {
        $repository = new Repository($this->db, $this->mapping(true));

        $repository->upsert(['sku' => 'setting'], ['amount' => '1.00'], ['active' => true]);
        $id = $repository->where(['sku' => 'setting'])->first()->id;
        $repository->upsert(['sku' => 'setting'], ['amount' => '2.50'], ['active' => false]);
        $repository->upsert(['sku' => 'setting'], [], ['amount' => '9.00']);
        $row = $repository->find($id);
        self::assertSame('2.50', $row->amount);
        self::assertTrue($row->active);
        self::assertSame(1, $repository->count());

        // By primary key; a soft-deleted row is still the one holding its key.
        $repository->upsert(['id' => $id], ['metadata' => ['by' => 'id']]);
        $repository->delete($id);
        $repository->upsert(['sku' => 'setting'], ['amount' => '3.00']);
        self::assertNull($repository->find($id));
        $deleted = $repository->withVisibility(Visibility::Deleted)->find($id);
        self::assertSame('3.00', $deleted->amount);
        self::assertSame(['by' => 'id'], $deleted->metadata);

        $upserts = array_values(array_filter(
            $this->log->statements(),
            static fn(string $sql): bool => str_starts_with($sql, 'INSERT'),
        ));
        self::assertCount(5, $upserts);
        self::assertSame(1, $repository->withVisibility(Visibility::All)->count());
    }

    public function testAggregatesAreTypedByTheFieldOnTheServer(): void
    {
        $repository = new Repository($this->db, $this->mapping(true));
        $repository->insertMany([
            ['sku' => 'a', 'amount' => '12.30', 'occurred_at' => new DateTimeImmutable('2026-01-02 03:04:05')],
            ['sku' => 'b', 'amount' => '0.70', 'occurred_at' => new DateTimeImmutable('2026-03-04 05:06:07')],
            ['sku' => 'c', 'amount' => '5.00', 'occurred_at' => null],
        ]);
        $repository->deleteBy(['sku' => 'c']);
        $query = $repository;

        self::assertSame('13.00', $query->sum('amount'));
        self::assertSame('0.70', $query->min('amount'));
        self::assertSame(6.5, $query->avg('amount'));
        self::assertSame('2026-03-04 05:06:07', $query->max('occurred_at')?->format('Y-m-d H:i:s'));
        self::assertSame('18.00', $query->withVisibility(Visibility::All)->sum('amount'));
        self::assertSame('0', $query->where(['sku' => 'missing'])->sum('amount'));
        self::assertNull($query->where(['sku' => 'missing'])->max('occurred_at'));
        self::assertNull($query->where(['sku' => 'missing'])->avg('amount'));
    }

    public function testPagesBreakTiesByTheKeyAndCountOnTheServer(): void
    {
        $repository = new Repository($this->db, $this->mapping(true));
        $tied = new DateTimeImmutable('2026-01-02 03:04:05');
        // One statement each, so the generated keys follow the order of the rows.
        foreach (['a', 'b', 'c', 'd'] as $sku) {
            $repository->insertAndGetId(['sku' => $sku, 'occurred_at' => $tied]);
        }
        $repository->insertAndGetId(['sku' => 'e', 'occurred_at' => new DateTimeImmutable('2026-01-03 03:04:05')]);
        $repository->deleteBy(['sku' => 'b']);
        $read = $repository;
        $request = static fn(int $page): PageRequest => new PageRequest($page, 2, ['occurred_at' => 'DESC']);

        $pages = array_map(static fn(int $page) => $read->page($request($page)), [1, 2, 3]);

        self::assertSame(
            [['e', 'd'], ['c', 'a'], []],
            array_map(static fn($page): array => array_column($page->items, 'sku'), $pages),
        );
        self::assertSame([4, 4, 4], array_column($pages, 'total'));
        $all = $read->withVisibility(Visibility::All)->page($request(3));
        self::assertSame([['a'], 5], [array_column($all->items, 'sku'), $all->total]);
    }

    public function testPagesOfATableWithoutAPrimaryKeyBreakTiesByItsPageOrderKeyOnTheServer(): void
    {
        $schema = new Schema();
        $stocks = $schema->createTable('repo_repository_stocks');
        $stocks->addColumn('product_id', Types::INTEGER);
        $stocks->addColumn('store_code', Types::STRING, ['length' => 8]);
        $stocks->addColumn('quantity', Types::INTEGER);
        $stocks->setPrimaryKey(['product_id', 'store_code']);
        $this->createSchema($schema);
        $repository = new Repository($this->db, new Mapping(
            table: 'repo_repository_stocks',
            columns: ['product_id' => Types::INTEGER, 'store_code' => Types::STRING, 'quantity' => Types::INTEGER],
            hydrate: static fn(array $row): object => (object) $row,
            primaryKey: null,
            pageOrderKey: ['product_id', 'store_code'],
        ));
        $repository->insertMany([
            ['product_id' => 1, 'store_code' => 'north', 'quantity' => 5],
            ['product_id' => 1, 'store_code' => 'south', 'quantity' => 5],
            ['product_id' => 2, 'store_code' => 'north', 'quantity' => 5],
            ['product_id' => 2, 'store_code' => 'south', 'quantity' => 3],
            ['product_id' => 3, 'store_code' => 'north', 'quantity' => 8],
        ]);
        $read = $repository;
        $keys = static fn($page): array => array_map(
            static fn(object $stock): string => $stock->product_id . ':' . $stock->store_code,
            $page->items,
        );

        $pages = array_map(
            static fn(int $page) => $read->page(new PageRequest($page, 2, ['quantity' => 'DESC'])),
            [1, 2, 3],
        );

        self::assertSame([['3:north', '2:north'], ['1:south', '1:north'], ['2:south']], array_map($keys, $pages));
        self::assertSame([5, 5, 5], array_column($pages, 'total'));
        self::assertSame(['2:north', '2:south'], $keys($read->page(new PageRequest(2, 2))));
    }

    public function testQueryBuilderMatchesUnquotedAliasReferencesOnTheServer(): void
    {
        $repository = new Repository($this->db, $this->mapping(true));
        $repository->insertMany([
            ['sku' => 'a', 'amount' => '12.30', 'active' => true],
            ['sku' => 'b', 'amount' => '0.70', 'active' => true],
            ['sku' => 'c', 'amount' => '5.00', 'active' => false],
            ['sku' => 'd', 'amount' => '9.00', 'active' => true],
        ]);
        $repository->deleteBy(['sku' => 'd']);

        $query = $repository->where(['active' => true])->dbalQuery('i');
        $row = $query->select('COUNT(*) AS items', 'SUM(i.amount) AS total')
            ->andWhere('i.sku <> ' . $query->createNamedParameter('b'))
            ->fetchAssociative();

        self::assertSame(1, (int) $row['items']);
        self::assertSame('12.30', number_format((float) $row['total'], 2, '.', ''));
    }

    private function mapping(bool $softDelete = false): Mapping
    {
        return new Mapping(
            table: 'repo_repository_items',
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
}
