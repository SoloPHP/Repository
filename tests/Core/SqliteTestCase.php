<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Database;
use Solo\Repository\Tests\Fixtures\QueryLog;

abstract class SqliteTestCase extends TestCase
{
    protected Connection $connection;
    protected Database $db;
    protected QueryLog $log;

    protected function setUp(): void
    {
        $this->log = new QueryLog();
        $this->connection = $this->log->sqlite();
        $this->db = Database::fromDbal($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    /**
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    protected function seedRows(string $table, array $columns, array $rows): void
    {
        foreach ($rows as $row) {
            $this->connection->insert($table, array_combine($columns, $row));
        }
    }
}
