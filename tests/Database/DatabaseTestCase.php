<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Database;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Solo\Repository\Database;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Throwable;

abstract class DatabaseTestCase extends TestCase
{
    protected Connection $connection;
    protected Database $db;
    protected QueryLog $log;

    /** @var list<string> */
    private array $createdTables = [];

    /** @var array<string, mixed> */
    private array $parameters = [];

    /** @var list<Connection> */
    private array $otherConnections = [];

    protected function setUp(): void
    {
        $url = getenv('REPOSITORY_DATABASE_URL');
        if ($url === false || $url === '') {
            throw new RuntimeException(
                'Set REPOSITORY_DATABASE_URL to a dedicated MySQL, MariaDB or PostgreSQL test database.',
            );
        }
        $parameters = (new DsnParser(['mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql']))->parse($url);
        if (!in_array($parameters['driver'] ?? null, ['pdo_mysql', 'pdo_pgsql'], true)) {
            throw new RuntimeException('REPOSITORY_DATABASE_URL must use mysql:// or postgresql://.');
        }
        if (!str_ends_with($parameters['dbname'] ?? '', '_test')) {
            throw new RuntimeException('The integration database name must end in _test.');
        }
        // Exercise real server parameter inference instead of PDO SQL interpolation.
        $parameters['driverOptions'] = [PDO::ATTR_EMULATE_PREPARES => false];
        if ($parameters['driver'] === 'pdo_mysql') {
            $parameters['charset'] = 'utf8mb4';
        }
        $this->parameters = $parameters;
        $this->log = new QueryLog();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($this->log)]);
        $this->connection = DriverManager::getConnection($parameters, $configuration);
        $this->db = Database::fromDbal($this->connection);
        $this->db->fetchValue('SELECT 1');
    }

    protected function createSchema(Schema $schema): void
    {
        $manager = $this->connection->createSchemaManager();
        foreach ($schema->getTables() as $table) {
            if (!str_starts_with($table->getName(), 'repo_')) {
                throw new RuntimeException('Integration fixture tables must use the repo_ prefix.');
            }
            // Never remove pre-existing tables if a database was accidentally reused.
            $manager->createTable($table);
            $this->createdTables[] = $table->getName();
        }
    }

    /** Whether another session finds the rows of a SELECT locked: it asks for them without waiting. */
    protected static function isLocked(Connection $other, string $select, array $parameters = []): bool
    {
        try {
            $other->fetchOne($select . ' FOR UPDATE NOWAIT', $parameters);

            return false;
        } catch (\Doctrine\DBAL\Exception) {
            return true;
        }
    }

    /**
     * Another session on the same database, for observing locks held by the main connection.
     *
     * @param class-string<Connection> $wrapperClass
     */
    protected function otherConnection(string $wrapperClass = Connection::class): Connection
    {
        $connection = DriverManager::getConnection(['wrapperClass' => $wrapperClass] + $this->parameters);
        $this->otherConnections[] = $connection;

        return $connection;
    }

    /**
     * The exception an operation throws, which must be of the class and, when one is given, carry
     * exactly the message.
     *
     * @param class-string<Throwable> $class
     */
    protected static function assertThrows(string $class, ?string $message, Closure $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            self::assertInstanceOf($class, $exception, $exception->getMessage());
            if ($message !== null) {
                self::assertSame($message, $exception->getMessage());
            }

            return $exception;
        }

        self::fail(sprintf('Expected %s.', $class));
    }

    protected function isMySQL(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    protected function isPostgreSQL(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    protected function tearDown(): void
    {
        foreach ($this->otherConnections as $connection) {
            $connection->close();
        }
        if (!isset($this->connection)) {
            return;
        }
        try {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $manager = $this->connection->createSchemaManager();
            foreach (array_reverse($this->createdTables) as $table) {
                $manager->dropTable($table);
            }
        } finally {
            $this->connection->close();
        }
    }
}
