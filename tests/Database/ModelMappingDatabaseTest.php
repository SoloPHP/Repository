<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Database;

use Doctrine\DBAL\Types\Types;
use Solo\Repository\Tests\Fixtures\CounterScenario;

/**
 * Mapping::of() reads smallint and integer columns as bigint and text as string: on the server,
 * every operation over values within the columns' range gives what the exact types give.
 */
final class ModelMappingDatabaseTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema(CounterScenario::schema());
    }

    public function testDerivedTypesActAsTheExactTypesWithinTheColumnsRange(): void
    {
        $derived = CounterScenario::derivedMapping();
        self::assertSame(Types::BIGINT, $derived->columnType('medium'));
        self::assertSame(Types::STRING, $derived->columnType('body'));

        $exact = CounterScenario::run($this->connection, CounterScenario::exactMapping());
        $this->connection->executeStatement('DELETE FROM ' . CounterScenario::TABLE);

        self::assertSame($exact, CounterScenario::run($this->connection, $derived));
        self::assertSame(CounterScenario::first(), $exact['find']);
    }
}
