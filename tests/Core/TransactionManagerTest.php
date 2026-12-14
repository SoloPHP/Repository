<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Types\Types;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Solo\Repository\Database;
use Solo\Repository\DatabaseException;
use Solo\Repository\Mapping;
use Solo\Repository\Relations\BelongsToMany;
use Solo\Repository\Repository;
use Solo\Repository\RetryableTransactionException;
use Solo\Repository\TransactionManager;
use Solo\Repository\Translations;
use stdClass;

final class TransactionManagerTest extends SqliteTestCase
{
    private TransactionManager $transactions;
    private Repository $products;
    private Repository $tags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transactions = $this->db;
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        $this->connection->executeStatement('CREATE TABLE products (id INTEGER PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE product_translations (
            product_id INTEGER NOT NULL REFERENCES products(id), locale TEXT NOT NULL, name TEXT,
            PRIMARY KEY (product_id, locale)
        )');
        $this->connection->executeStatement('CREATE TABLE product_tag (
            product_id INTEGER NOT NULL REFERENCES products(id), tag_id INTEGER NOT NULL REFERENCES tags(id),
            PRIMARY KEY (product_id, tag_id)
        )');

        $tags = new Mapping('tags', ['id' => Types::INTEGER]);
        $this->tags = new Repository($this->db, $tags);
        $this->products = new Repository($this->db, new Mapping(
            'products',
            ['id' => Types::INTEGER],
            translations: new Translations('product_translations', 'product_id', ['name']),
            relations: ['tags' => new BelongsToMany(static fn () => $tags, 'product_tag', 'product_id', 'tag_id')],
        ));
    }

    public function testConstructionIsLazyAndCallbackReceivesNoConnection(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            $transactions = Database::fromDbal($db);
            self::assertFalse($db->isConnected());
            self::assertSame(0, $transactions->transaction(static fn (): int => func_num_args()));
            self::assertTrue($db->isConnected());
            self::assertFalse($db->isTransactionActive());
            self::assertNull($transactions->transaction(static function (): void {
            }));
        } finally {
            $db->close();
        }
    }

    public function testCommitsRepositoriesTranslationsAndLinksAndReturnsTheResult(): void
    {
        $result = new stdClass();
        self::assertSame($result, $this->transactions->transaction(function () use ($result): stdClass {
            $this->writeProduct();

            return $result;
        }));

        self::assertSame(1, $this->products->count());
        self::assertSame(2, $this->tags->count());
        self::assertSame('Стіл', $this->connection->fetchOne('SELECT name FROM product_translations'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product_tag'));
        self::assertFalse($this->transactions->inTransaction());
    }

    public function testThrowableRollsBackAllParticipantsAndIsNotRetriedOrReplaced(): void
    {
        $failure = new Error('Abort the operation');
        $attempts = 0;
        try {
            $this->transactions->transaction(function () use ($failure, &$attempts): void {
                self::assertTrue($this->transactions->inTransaction());
                $attempts++;
                $this->writeProduct();
                throw $failure;
            });
            self::fail('The operation must fail.');
        } catch (Error $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertSame(1, $attempts);
        foreach (['products', 'tags', 'product_translations', 'product_tag'] as $table) {
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $table));
        }
        self::assertFalse($this->transactions->inTransaction());
    }

    public static function sqliteDrivers(): iterable
    {
        yield 'PDO' => ['sqlite'];
        if (extension_loaded('sqlite3')) {
            yield 'SQLite3' => ['sqlite3'];
        }
    }

    #[DataProvider('sqliteDrivers')]
    public function testDeferredConstraintRollsBackInsertAndFetchAtCommit(string $driver): void
    {
        $db = Database::connect(['driver' => $driver, 'memory' => true]);
        $db->execute('PRAGMA foreign_keys = ON');
        $db->execute('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $db->execute('CREATE TABLE children (
            id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parents(id) DEFERRABLE INITIALLY DEFERRED
        )');
        $children = new Repository($db, new Mapping(
            'children',
            ['id' => Types::INTEGER, 'parent_id' => Types::INTEGER],
            static fn (array $row) => (object) $row,
        ));

        try {
            $children->insertAndFetch(['parent_id' => 7]);
            self::fail('Expected a foreign key violation at commit.');
        } catch (DatabaseException $e) {
            self::assertInstanceOf(ForeignKeyConstraintViolationException::class, $e->getPrevious());
        }

        self::assertFalse($db->inTransaction());
        self::assertSame(0, $children->count());
        $db->execute('INSERT INTO parents VALUES (7)');
        self::assertSame(7, $children->insertAndFetch(['parent_id' => 7])->parent_id);
    }

    #[DataProvider('sqliteDrivers')]
    public function testBusyCommitRollsBackAndKeepsTheRetryableCause(string $driver): void
    {
        $path = tempnam(sys_get_temp_dir(), 'repo-busy-');
        $config = ['driver' => $driver, 'path' => $path];
        $writer = Database::connect($config);
        $reader = Database::connect($config);
        try {
            $writer->execute('PRAGMA busy_timeout = 0');
            $writer->execute('CREATE TABLE items (id INTEGER PRIMARY KEY)');
            $insert = fn () => $writer->execute('INSERT INTO items VALUES (1)');
            $reader->transaction(function () use ($reader, $writer, $insert): void {
                // A shared lock allows the write but prevents the writer's COMMIT.
                $reader->fetchValue('SELECT COUNT(*) FROM items');
                try {
                    $writer->transaction($insert);
                    self::fail('Expected a busy commit.');
                } catch (RetryableTransactionException $e) {
                    self::assertInstanceOf(LockWaitTimeoutException::class, $e->getPrevious());
                }
            });

            self::assertFalse($writer->inTransaction());
            self::assertSame(0, $writer->fetchValue('SELECT COUNT(*) FROM items'));
            self::assertSame(1, $writer->transaction($insert));
            self::assertSame(1, $reader->fetchValue('SELECT COUNT(*) FROM items'));
        } finally {
            $reader->dbal()->close();
            $writer->dbal()->close();
            unlink($path);
        }
    }

    public function testSuccessfulRunStillRollsBackWithAnOuterDbalTransaction(): void
    {
        $failure = new RuntimeException('Abort the outer transaction');
        try {
            $this->connection->transactional(function () use ($failure): void {
                self::assertTrue($this->transactions->inTransaction());
                $this->transactions->transaction(fn () => $this->writeProduct());
                self::assertTrue($this->transactions->inTransaction());
                self::assertSame(1, $this->products->count());
                throw $failure;
            });
            self::fail('The outer transaction must fail.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertSame(0, $this->products->count());
        self::assertSame(0, $this->tags->count());
        self::assertFalse($this->transactions->inTransaction());
    }

    public function testCaughtInnerFailureRollsBackOnlyItsSavepoint(): void
    {
        // Another manager on the same connection participates in the same transaction.
        $inner = Database::fromDbal($this->connection);
        $failure = new RuntimeException('Abort the inner operation');
        $this->transactions->transaction(function () use ($inner, $failure): void {
            $this->products->insert(['id' => 1]);
            try {
                $inner->transaction(function () use ($failure): void {
                    $this->products->insert(['id' => 2]);
                    throw $failure;
                });
                self::fail('The inner operation must fail.');
            } catch (RuntimeException $caught) {
                self::assertSame($failure, $caught);
            }
            self::assertTrue($this->transactions->inTransaction());
            $this->products->insert(['id' => 3]);
        });

        self::assertSame([['id' => 1], ['id' => 3]], $this->products->rows(['id'], orderBy: ['id' => 'ASC']));
        self::assertFalse($this->transactions->inTransaction());
    }

    public function testASeparateConnectionDoesNotParticipateInRollback(): void
    {
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            $other->executeStatement('CREATE TABLE products (id INTEGER PRIMARY KEY)');
            $otherProducts = new Repository(Database::fromDbal($other), new Mapping('products', ['id' => Types::INTEGER]));
            $failure = new RuntimeException('Abort one connection');
            try {
                $this->transactions->transaction(function () use ($otherProducts, $failure): void {
                    $this->products->insert(['id' => 1]);
                    $otherProducts->insert(['id' => 2]);
                    throw $failure;
                });
                self::fail('The operation must fail.');
            } catch (RuntimeException $caught) {
                self::assertSame($failure, $caught);
            }

            self::assertSame(0, $this->products->count());
            self::assertSame([['id' => 2]], $otherProducts->rows(['id']));
        } finally {
            $other->close();
        }
    }

    private function writeProduct(): void
    {
        $this->products->insert(['id' => 1]);
        $this->tags->insertMany([['id' => 2], ['id' => 5]], batchSize: 1);
        $this->products->translations()->save(1, 'uk', ['name' => 'Стіл']);
        $this->products->links('tags')->sync(1, [2, 5]);
    }
}
