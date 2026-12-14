<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameters\Exception\MissingNamedParameter;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverError;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException as DbalUniqueViolation;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Database;
use Solo\Repository\DatabaseException;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;
use Solo\Repository\RetryableTransactionException;
use Solo\Repository\Tests\Core\Fixtures\Note;
use Solo\Repository\Tests\Core\Fixtures\NoteRepository;
use Solo\Repository\Type;
use Solo\Repository\UniqueConstraintViolationException;
use UnexpectedValueException;

final class PublicDatabaseTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::connect(['driver' => 'sqlite', 'memory' => true]);
        $this->db->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY, title TEXT UNIQUE, done INTEGER DEFAULT 0)');
    }

    public function testShortDriverNamesConfigurePdoWithoutOpeningAConnection(): void
    {
        foreach (['mysql', 'pgsql', 'sqlite'] as $driver) {
            $connection = Database::connect(['driver' => $driver])->dbal();
            self::assertSame('pdo_' . $driver, $connection->getParams()['driver']);
            self::assertFalse($connection->isConnected());
        }
    }

    public function testNormalizationLeavesReferencedConfigAndBindingTypesUntouched(): void
    {
        $driver = 'sqlite';
        $db = Database::connect(['driver' => &$driver, 'memory' => true]);
        self::assertSame('sqlite', $driver);

        $type = Type::Integer;
        self::assertSame(7, $db->fetchValue('SELECT :id', ['id' => 7], ['id' => &$type]));
        self::assertSame(Type::Integer, $type);
    }

    public function testSqlBindsNamedAndPositionalParametersAndKeepsResultShapes(): void
    {
        $db = $this->db;
        self::assertSame(1, $db->execute(
            'INSERT INTO notes (id, title) VALUES (:id, :title)',
            ['title' => new DateTimeImmutable('2026-05-06'), 'id' => 7],
            ['title' => Type::Date, 'id' => Type::Integer],
        ));
        $db->execute('INSERT INTO notes VALUES (?, ?, ?)', [8, null, true], ['integer', Type::Text, Type::Boolean]);
        $row = ['id' => 7, 'title' => '2026-05-06'];
        self::assertSame([$row], $db->fetchAll('SELECT id, title FROM notes WHERE id = ?', [7]));
        self::assertSame($row, $db->fetchOne('SELECT id, title FROM notes ORDER BY id'));
        self::assertSame(['2026-05-06', null], $db->fetchColumn('SELECT title FROM notes ORDER BY id'));
        self::assertSame(0, $db->fetchValue('SELECT done FROM notes WHERE id = :id', ['id' => 7]));
        self::assertNull($db->fetchValue('SELECT title FROM notes WHERE id = 8'));
        self::assertNull($db->fetchValue('SELECT id FROM notes WHERE 1 = 0'));
        self::assertNull($db->fetchOne('SELECT id FROM notes WHERE 1 = 0'));
        self::assertSame([], $db->fetchColumn('SELECT id FROM notes WHERE 1 = 0'));
        self::assertSame([], $db->fetchAll('SELECT id FROM notes WHERE 1 = 0'));
    }

    public function testAMissingNamedParameterIsADatabaseException(): void
    {
        $read = fn (): array => $this->db->fetchAll('SELECT :a, :b', ['a' => 1]);
        $write = fn (): int => $this->db->execute('INSERT INTO notes (id, title) VALUES (:a, :b)', ['a' => 1]);
        foreach ([$read, $write, fn (): mixed => $this->db->transaction($write)] as $operation) {
            try {
                $operation();
                self::fail('Expected the unbound parameter to be reported.');
            } catch (DatabaseException $e) {
                self::assertInstanceOf(MissingNamedParameter::class, $e->getPrevious());
                self::assertStringContainsString('"b"', $e->getMessage());
                self::assertFalse($this->db->inTransaction());
            }
        }
    }

    public function testDbalBindingEnumsAreRejectedAsParameterTypes(): void
    {
        foreach ([[[1, 2], ArrayParameterType::INTEGER], [1, ParameterType::INTEGER], [null, ParameterType::NULL]] as [$value, $type]) {
            try {
                $this->db->fetchAll('SELECT id FROM notes WHERE id IN (?)', [$value], [$type]);
                self::fail('Expected the binding type to be rejected.');
            } catch (InvalidArgumentException $e) {
                self::assertSame(
                    'The type of parameter "0" must be a Type or a DBAL type name; use dbal() for other bindings.',
                    $e->getMessage(),
                );
            }
        }
    }

    public function testFalseScalarIsDistinctFromNoRecordAndReleasesItsResult(): void
    {
        $result = $this->createMock(Result::class);
        $result->expects(self::once())->method('fetchNumeric')->willReturn([false]);
        $result->expects(self::once())->method('free');
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturn($result);
        self::assertFalse(Database::fromDbal($connection)->fetchValue('SELECT FALSE'));
    }

    public function testSqlAndRepositoriesShareTransactionsAndSavepoints(): void
    {
        $db = $this->db;
        $shared = Database::fromDbal($db->dbal());
        self::assertSame($db->dbal(), $shared->dbal());
        $notes = new NoteRepository($shared);

        $id = $db->transaction(static function () use ($db, $shared, $notes): int {
            self::assertTrue($shared->inTransaction());
            $db->execute("INSERT INTO notes (title) VALUES ('first')");
            try {
                $shared->transaction(static function () use ($notes): void {
                    $notes->insert(['title' => 'second']);
                    $notes->insert(['title' => 'first']);
                });
                self::fail('Expected a duplicate title.');
            } catch (UniqueConstraintViolationException $e) {
                self::assertInstanceOf(DbalUniqueViolation::class, $e->getPrevious());
            }
            self::assertTrue($db->inTransaction());
            self::assertSame(['first'], $notes->pluck('title'));

            return $notes->insertAndFetch(['title' => 'third'])->id;
        });

        self::assertFalse($shared->inTransaction());
        self::assertSame('third', $notes->findOrFail($id)->title);
        $error = new DomainException('Cancelled');
        try {
            $db->transaction(static function () use ($error, $notes, $db): void {
                $notes->insert(['title' => 'fourth']);
                $db->execute('DELETE FROM notes');
                throw $error;
            });
            self::fail('Expected the callback to fail.');
        } catch (DomainException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame(['first', 'third'], $notes->pluck('title', orderBy: ['id' => 'ASC']));
    }

    public function testLosingAnotherConnectionRollsBackTheLocalTransaction(): void
    {
        $lost = new ConnectionLost($this->createStub(DriverError::class), null);
        $other = $this->createStub(Connection::class);
        $other->method('executeQuery')->willThrowException($lost);
        $remote = Database::fromDbal($other);

        foreach ([$remote->fetchValue(...), $other->executeQuery(...)] as $read) {
            try {
                $this->db->transaction(function () use ($read): void {
                    $this->db->execute("INSERT INTO notes (title) VALUES ('pending')");
                    $read('SELECT 1');
                });
                self::fail('Expected the remote connection to fail.');
            } catch (DatabaseException $error) {
                self::assertSame($lost, $error->getPrevious());
            }
            self::assertFalse($this->db->inTransaction());
            self::assertSame([], $this->db->fetchAll('SELECT * FROM notes'));
        }
    }

    public function testConnectionLossReachesTheOutermostTransaction(): void
    {
        $connection = $this->getMockBuilder(Connection::class)
            ->setConstructorArgs([['memory' => true], new \Doctrine\DBAL\Driver\PDO\SQLite\Driver()])
            ->onlyMethods(['executeQuery', 'executeStatement'])
            ->getMock();
        $db = Database::fromDbal($connection);
        $notes = new NoteRepository($db);
        $lost = new ConnectionLost($this->createStub(DriverError::class), null);
        $disconnect = static function () use ($connection, $lost): never {
            // DBAL clears its transaction level before reporting a lost connection.
            $connection->close();
            throw $lost;
        };
        $connection->expects(self::atLeastOnce())->method('executeQuery')->willReturnCallback($disconnect);
        $connection->expects(self::atLeastOnce())->method('executeStatement')->willReturnCallback(
            static fn(string $sql) => str_starts_with($sql, 'SAVEPOINT') ? 0 : $disconnect(),
        );

        foreach ([
            static fn() => $notes->all(),
            static fn() => $db->execute('UPDATE notes SET done = 1'),
            static fn() => $db->transaction(static fn() => $db->fetchValue('SELECT 1')),
        ] as $operation) {
            try {
                $connection->transactional($operation);
                self::fail('Expected the DBAL transaction to fail.');
            } catch (ConnectionLost $error) {
                self::assertSame($lost, $error);
            }
            self::assertFalse($db->inTransaction());

            try {
                $db->transaction($operation);
                self::fail('Expected the package transaction to fail.');
            } catch (DatabaseException $error) {
                self::assertSame($lost, $error->getPrevious());
            }
            self::assertFalse($db->inTransaction());
        }
    }

    public function testLocalConnectionLossDoesNotTriggerRollbackAfterDbalClosesIt(): void
    {
        $lost = new ConnectionLost($this->createStub(DriverError::class), null);
        try {
            $this->db->transaction(function () use ($lost): void {
                // DBAL resets its transaction level before reporting a lost connection.
                $this->db->dbal()->close();
                throw new DatabaseException('Disconnected', previous: $lost);
            });
            self::fail('Expected the connection loss.');
        } catch (DatabaseException $error) {
            self::assertSame($lost, $error->getPrevious());
        }
        self::assertFalse($this->db->inTransaction());
    }

    public function testSqlFailureKeepsItsCause(): void
    {
        try {
            $this->db->fetchAll('SELECT * FROM missing_table');
            self::fail('Expected SQL to fail.');
        } catch (DatabaseException $error) {
            self::assertInstanceOf(\Doctrine\DBAL\Exception::class, $error->getPrevious());
        }
    }

    public function testRetryableFailureIsReportedWithoutRetrying(): void
    {
        $connection = $this->createMock(Connection::class);
        $failure = new DeadlockException($this->createStub(DriverError::class), null);
        $connection->expects(self::once())->method('executeStatement')->willThrowException($failure);
        try {
            Database::fromDbal($connection)->execute('UPDATE notes SET done = 1');
            self::fail('Expected a deadlock.');
        } catch (RetryableTransactionException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
    }

    public function testParameterLimitAppliesToRawSqlAndRepositoriesOnTheSameDatabase(): void
    {
        $db = Database::connect(['driver' => 'sqlite', 'memory' => true], parameterLimit: 1);
        $db->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY, title TEXT, done INTEGER)');
        $notes = new NoteRepository($db);
        $db->execute('INSERT INTO notes (title) VALUES (?)', ['one']);
        self::assertSame(1, $notes->where(['title' => 'one'])->count());

        foreach ([
            fn () => $db->fetchValue('SELECT ? + ?', [1, 2]),
            fn () => $db->execute('DELETE FROM notes WHERE id IN (?, ?)', [1, 2]),
            fn () => $notes->where(['id IN' => [1, 2]])->count(),
            fn () => $notes->insert(['title' => 'two', 'done' => false]),
        ] as $operation) {
            try {
                $operation();
                self::fail('Expected the database parameter limit to apply.');
            } catch (InvalidArgumentException) {
                self::assertSame(1, $notes->count());
            }
        }
    }

    public function testTypeOverridesWorkWithInferredColumns(): void
    {
        $mapping = Mapping::of(Note::class, 'notes', types: ['done' => Type::SmallInt, 'id' => 'integer']);
        self::assertSame(['id' => 'integer', 'title' => 'string', 'done' => 'smallint'], $mapping->columns);
        $notes = new Repository($this->db, $mapping);
        self::assertNull($notes->first());
        $notes->insertMany([['title' => 'a'], ['title' => 'b']]);
        self::assertSame('b', $notes->first(orderBy: ['id' => 'DESC'])->title);
        self::assertSame('a', $notes->where(['id' => 1])->first()->title);
    }

    public function testPairsProjectConvertedRowsWithoutHydration(): void
    {
        $rows = new Repository($this->db, new Mapping('notes', [
            'id' => Type::Integer, 'title' => Type::String, 'done' => Type::Boolean,
        ]));
        $this->db->execute("INSERT INTO notes VALUES (1, 'a', 1), (2, 'b', 0), (3, NULL, 1)");
        $query = $rows->where(['id >' => 1]);
        self::assertSame([3 => null, 2 => 'b'], $query->pairs('id', 'title', orderBy: ['id' => 'DESC']));
        self::assertSame([3 => true], $query->pairs('id', 'done', ['id' => 'ASC'], 1, 1));
        self::assertSame([2 => 2], $query->where(['done' => false])->pairs('id', 'id'));
        self::assertSame([], $query->pairs('id', 'title', limit: 0));
        $notes = new NoteRepository($this->db);
        self::assertSame([1 => null, 0 => 'b'], $notes->pairs('done', 'title', orderBy: ['id' => 'ASC']));
        $this->expectException(UnexpectedValueException::class);
        $rows->pairs('title', 'id');
    }
}
