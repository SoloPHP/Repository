<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\TypeRegistry;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Filter;
use Solo\Repository\Load;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Core\Fixtures\EnumValueCodeType;
use Solo\Repository\Tests\Core\Fixtures\EnumValueLevel;
use Solo\Repository\Tests\Core\Fixtures\EnumValueNumeral;
use Solo\Repository\Tests\Core\Fixtures\EnumValuePattern;
use Solo\Repository\Tests\Core\Fixtures\EnumValueTicket;
use Solo\Repository\Tests\Core\Fixtures\ModelOrderPriority;
use Solo\Repository\Tests\Core\Fixtures\ModelOrderStatus;
use Solo\Repository\Tests\Core\Fixtures\ModelVatRate;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\Tests\Fixtures\RecordsStatements;
use Solo\Repository\Visibility;

/**
 * Backed enum cases as values of written data and of criteria. The tickets are read through a
 * mapping derived from EnumValueTicket, whose columns have the rules of string, bigint and integer;
 * the labels have a boolean, an enum and a decimal column, and the columns without a rule: one of
 * a custom type, a JSON and a date one.
 */
final class EnumValueTest extends TestCase
{
    use RecordsStatements;

    private const string INTEGER = 'an integer or a canonical decimal string';
    private const string STRING = 'a string, an integer or a Stringable';

    private Connection $connection;
    private QueryLog $log;
    /** @var Repository<EnumValueTicket> */
    private Repository $tickets;
    private Repository $labels;
    private Mapping $categories;
    private Mapping $comments;

    protected function setUp(): void
    {
        EnumValueCodeType::$received = [];
        $this->log = new QueryLog();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($this->log)]);
        $configuration->setTypeProvider(new TypeRegistry([EnumValueCodeType::NAME => EnumValueCodeType::class]));
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $schema = [
            'CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL, status TEXT NOT NULL, '
                . 'rank INTEGER NOT NULL)',
            'CREATE TABLE tickets (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER, title TEXT NOT NULL, '
                . "status TEXT NOT NULL DEFAULT 'new', priority INTEGER, vat INTEGER NOT NULL DEFAULT 20, "
                . 'UNIQUE (title, status))',
            'CREATE TABLE comments (id INTEGER PRIMARY KEY, ticket_id INTEGER NOT NULL, status TEXT NOT NULL, '
                . 'priority INTEGER NOT NULL)',
            'CREATE TABLE labels (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, meta TEXT, urgent BOOLEAN, '
                . 'kind TEXT, amount DECIMAL(10, 2), placed_at DATETIME)',
        ];
        foreach ($schema as $sql) {
            $this->connection->executeStatement($sql);
        }

        $hydrate = static fn (array $row): object => (object) $row;
        $this->categories = new Mapping(
            table: 'categories',
            columns: [
                'id' => Types::INTEGER,
                'name' => Types::STRING,
                'status' => Types::STRING,
                'rank' => Types::SMALLINT,
            ],
            hydrate: $hydrate,
        );
        $this->comments = new Mapping(
            table: 'comments',
            columns: [
                'id' => Types::INTEGER,
                'ticket_id' => Types::INTEGER,
                'status' => Types::STRING,
                'priority' => Types::INTEGER,
            ],
            hydrate: $hydrate,
        );
        $this->tickets = new Repository($this->connection, $this->ticketMapping());
        $this->labels = new Repository($this->connection, new Mapping(
            table: 'labels',
            columns: [
                'id' => Types::INTEGER,
                'code' => EnumValueCodeType::NAME,
                'meta' => Types::JSON,
                'urgent' => Types::BOOLEAN,
                'kind' => Types::ENUM,
                'amount' => Types::DECIMAL,
                'placed_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: $hydrate,
        ));
        $this->log->reset();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testTheDerivedMappingGivesTheEnumColumnsTypesWithARule(): void
    {
        self::assertSame([
            'id' => Types::BIGINT,
            'category_id' => Types::BIGINT,
            'title' => Types::STRING,
            'status' => Types::STRING,
            'priority' => Types::BIGINT,
            'vat' => Types::INTEGER,
        ], $this->ticketMapping()->columns);
    }

    public function testInsertBindsAndStoresEachCaseAsItsBackingValue(): void
    {
        self::assertSame(1, $this->tickets->insert([
            'title' => 'alpha',
            'status' => ModelOrderStatus::Paid,
            'priority' => ModelOrderPriority::High,
            'vat' => ModelVatRate::Reduced,
        ]));

        self::assertSame(
            ['INSERT INTO "tickets" ("title", "status", "priority", "vat") VALUES (?, ?, ?, ?)'],
            $this->log->statements(),
        );
        // The numeric string of a string-backed case is bound as it is, under the integer type.
        self::assertSame(['alpha', 'paid', 2, '7'], array_values($this->log->queries[0]['params']));
        self::assertSame(
            [[
                'title' => 'alpha',
                'status' => 'paid',
                'priority' => 2,
                'vat' => 7,
                'status_type' => 'text',
                'priority_type' => 'integer',
                'vat_type' => 'integer',
            ]],
            $this->raw(
                'SELECT title, status, priority, vat, typeof(status) AS status_type, '
                . 'typeof(priority) AS priority_type, typeof(vat) AS vat_type FROM tickets',
            ),
        );
    }

    public function testAnIntBackedCaseInAStringColumnIsStoredAsText(): void
    {
        $this->tickets->insert(['title' => ModelOrderPriority::High]);

        self::assertSame(
            [['title' => '2', 'type' => 'text']],
            $this->raw('SELECT title, typeof(title) AS type FROM tickets'),
        );
        self::assertSame(1, $this->tickets->count(['title' => ModelOrderPriority::High]));
        self::assertSame(0, $this->tickets->count(['title' => ModelOrderPriority::Low]));
    }

    public function testInsertGetIdStoresTheCasesAndReturnsTheGeneratedId(): void
    {
        self::assertSame(1, $this->tickets->insertGetId([
            'title' => 'alpha',
            'status' => ModelOrderStatus::New,
            'priority' => ModelOrderPriority::Low,
            'vat' => ModelVatRate::Standard,
        ]));
        self::assertSame(2, $this->tickets->insertGetId([
            'title' => 'beta',
            'status' => ModelOrderStatus::Paid,
            'priority' => null,
            'vat' => ModelVatRate::Reduced,
        ]));

        self::assertCount(2, $this->log->statements());
        self::assertSame([
            ['id' => 1, 'title' => 'alpha', 'status' => 'new', 'priority' => 1, 'vat' => 20],
            ['id' => 2, 'title' => 'beta', 'status' => 'paid', 'priority' => null, 'vat' => 7],
        ], $this->stored());
    }

    public function testAnExplicitKeyGivenAsACaseIsStoredAndReturnedAsItsBackingValue(): void
    {
        self::assertSame(2, $this->tickets->insertGetId(['id' => ModelOrderPriority::High, 'title' => 'int-backed']));
        // The key is normalized as a numeric string given for it is.
        self::assertSame(20, $this->tickets->insertGetId(['id' => ModelVatRate::Standard, 'title' => 'string-backed']));

        self::assertSame(
            [['id' => 2, 'title' => 'int-backed'], ['id' => 20, 'title' => 'string-backed']],
            $this->raw('SELECT id, title FROM tickets ORDER BY id'),
        );
    }

    public function testInsertManyStoresTheCasesOfEveryRowBesideScalarsAndNull(): void
    {
        self::assertSame(3, $this->tickets->insertMany([
            [
                'title' => 'alpha',
                'status' => ModelOrderStatus::Paid,
                'priority' => ModelOrderPriority::High,
                'vat' => ModelVatRate::Reduced,
            ],
            ['title' => 'beta', 'status' => 'new', 'priority' => 1, 'vat' => 20],
            [
                'title' => 'gamma',
                'status' => ModelOrderStatus::New,
                'priority' => null,
                'vat' => ModelVatRate::Standard,
            ],
        ]));

        self::assertCount(1, $this->log->statements());
        self::assertSame(
            ['alpha', 'paid', 2, '7', 'beta', 'new', 1, 20, 'gamma', 'new', null, '20'],
            array_values($this->log->queries[0]['params']),
        );
        self::assertSame([
            ['id' => 1, 'title' => 'alpha', 'status' => 'paid', 'priority' => 2, 'vat' => 7],
            ['id' => 2, 'title' => 'beta', 'status' => 'new', 'priority' => 1, 'vat' => 20],
            ['id' => 3, 'title' => 'gamma', 'status' => 'new', 'priority' => null, 'vat' => 20],
        ], $this->stored());
    }

    public function testInsertManySplitIntoStatementsStoresTheCasesOfEveryChunk(): void
    {
        self::assertSame(2, $this->tickets->insertMany([
            ['title' => 'alpha', 'status' => ModelOrderStatus::Paid, 'priority' => ModelOrderPriority::High],
            ['title' => 'beta', 'status' => ModelOrderStatus::New, 'priority' => ModelOrderPriority::Low],
        ], 1));

        self::assertSame([
            ['id' => 1, 'title' => 'alpha', 'status' => 'paid', 'priority' => 2, 'vat' => 20],
            ['id' => 2, 'title' => 'beta', 'status' => 'new', 'priority' => 1, 'vat' => 20],
        ], $this->stored());
    }

    public function testCreateStoresTheCasesAndReturnsTheModelHoldingThem(): void
    {
        $ticket = $this->tickets->create([
            'title' => 'alpha',
            'status' => ModelOrderStatus::Paid,
            'priority' => ModelOrderPriority::High,
            'vat' => ModelVatRate::Reduced,
        ]);

        self::assertInstanceOf(EnumValueTicket::class, $ticket);
        self::assertSame(1, $ticket->id);
        self::assertSame(ModelOrderStatus::Paid, $ticket->status);
        self::assertSame(ModelOrderPriority::High, $ticket->priority);
        self::assertSame(ModelVatRate::Reduced, $ticket->vat);
        self::assertCount(2, $this->log->statements());
        self::assertStringStartsWith('INSERT INTO "tickets" ', $this->log->statements()[0]);
        self::assertStringStartsWith('SELECT ', $this->log->statements()[1]);
        self::assertSame(
            [['id' => 1, 'title' => 'alpha', 'status' => 'paid', 'priority' => 2, 'vat' => 7]],
            $this->stored(),
        );
    }

    public function testUpdateStoresTheCasesOfThePatchInTheRowOfTheId(): void
    {
        $this->seed();

        self::assertSame(1, $this->tickets->update(1, [
            'status' => ModelOrderStatus::Paid,
            'priority' => ModelOrderPriority::High,
            'vat' => ModelVatRate::Reduced,
        ]));

        self::assertCount(1, $this->log->statements());
        // The patch is bound before the ID.
        self::assertSame(['paid', 2, '7', 1], array_values($this->log->queries[0]['params']));
        self::assertSame([
            ['id' => 1, 'title' => 'alpha', 'status' => 'paid', 'priority' => 2, 'vat' => 7],
            ['id' => 2, 'title' => 'beta', 'status' => 'paid', 'priority' => 2, 'vat' => 7],
            ['id' => 3, 'title' => 'gamma', 'status' => 'paid', 'priority' => null, 'vat' => 20],
            ['id' => 4, 'title' => 'delta', 'status' => 'new', 'priority' => 2, 'vat' => 7],
        ], $this->stored());
    }

    public function testAPatchSetsAnEnumColumnToNullBesideACase(): void
    {
        $this->seed();

        self::assertSame(1, $this->tickets->update(2, ['priority' => null, 'status' => ModelOrderStatus::New]));

        self::assertSame(
            ['id' => 2, 'title' => 'beta', 'status' => 'new', 'priority' => null, 'vat' => 7],
            $this->stored()[1],
        );
    }

    public function testUpdateByTakesCasesInTheCriteriaAndInThePatch(): void
    {
        $this->seed();

        self::assertSame(1, $this->tickets->updateBy(
            ['status' => ModelOrderStatus::New, 'priority' => ModelOrderPriority::High],
            [
                'status' => ModelOrderStatus::Paid,
                'priority' => ModelOrderPriority::Low,
                'vat' => ModelVatRate::Standard,
            ],
        ));

        self::assertCount(1, $this->log->statements());
        self::assertSame(['paid', 1, '20', 'new', 2], array_values($this->log->queries[0]['params']));
        self::assertSame([
            ['id' => 1, 'title' => 'alpha', 'status' => 'new', 'priority' => 1, 'vat' => 20],
            ['id' => 2, 'title' => 'beta', 'status' => 'paid', 'priority' => 2, 'vat' => 7],
            ['id' => 3, 'title' => 'gamma', 'status' => 'paid', 'priority' => null, 'vat' => 20],
            ['id' => 4, 'title' => 'delta', 'status' => 'paid', 'priority' => 1, 'vat' => 20],
        ], $this->stored());
    }

    public function testUpdateByTakesCasesInAFilterAndInAnInList(): void
    {
        $this->seed();

        self::assertSame(3, $this->tickets->updateBy(
            Filter::any(['priority' => ModelOrderPriority::Low], ['vat IN' => [ModelVatRate::Reduced]]),
            ['priority' => ModelOrderPriority::High],
        ));
        self::assertSame(2, $this->tickets->updateBy(
            ['status NOT IN' => [ModelOrderStatus::New, 'lost']],
            ['vat' => ModelVatRate::Standard],
        ));

        self::assertSame([
            ['id' => 1, 'title' => 'alpha', 'status' => 'new', 'priority' => 2, 'vat' => 20],
            ['id' => 2, 'title' => 'beta', 'status' => 'paid', 'priority' => 2, 'vat' => 20],
            ['id' => 3, 'title' => 'gamma', 'status' => 'paid', 'priority' => null, 'vat' => 20],
            ['id' => 4, 'title' => 'delta', 'status' => 'new', 'priority' => 2, 'vat' => 7],
        ], $this->stored());
    }

    public function testUpdateOrFailStoresTheCasesAndReturnsTheModelHoldingThem(): void
    {
        $this->seed();

        $ticket = $this->tickets->updateOrFail(3, [
            'status' => ModelOrderStatus::New,
            'priority' => ModelOrderPriority::High,
            'vat' => ModelVatRate::Reduced,
        ]);

        self::assertInstanceOf(EnumValueTicket::class, $ticket);
        self::assertSame(3, $ticket->id);
        self::assertSame(ModelOrderStatus::New, $ticket->status);
        self::assertSame(ModelOrderPriority::High, $ticket->priority);
        self::assertSame(ModelVatRate::Reduced, $ticket->vat);
        self::assertCount(2, $this->log->statements());
        self::assertStringStartsWith('UPDATE "tickets" SET ', $this->log->statements()[0]);
        self::assertSame(['new', 2, '7', 3], array_values($this->log->queries[0]['params']));
        self::assertSame(
            ['id' => 3, 'title' => 'gamma', 'status' => 'new', 'priority' => 2, 'vat' => 7],
            $this->stored()[2],
        );
    }

    public function testDeleteByAndPurgeByTakeCasesInTheirCriteria(): void
    {
        $this->seed();

        self::assertSame(1, $this->tickets->deleteBy(
            Filter::all(['status' => ModelOrderStatus::New], ['priority' => ModelOrderPriority::High]),
        ));
        self::assertSame([1, 2, 3], array_column($this->stored(), 'id'));

        self::assertSame(1, $this->tickets->purgeBy(['priority IN' => [ModelOrderPriority::Low, 7]]));
        self::assertSame([2, 3], array_column($this->stored(), 'id'));

        self::assertSame(1, $this->tickets->deleteBy(['vat >' => ModelVatRate::Reduced]));
        self::assertSame([2], array_column($this->stored(), 'id'));
        self::assertSame(0, $this->tickets->purgeBy(['status !=' => ModelOrderStatus::Paid]));
        self::assertSame(1, $this->tickets->purgeBy(['status' => ModelOrderStatus::Paid]));
        self::assertSame([], $this->stored());
    }

    public function testUpsertStoresTheCasesOfTheKeyTheDataAndTheInsertOnlyValues(): void
    {
        $key = ['title' => 'alpha', 'status' => ModelOrderStatus::New];

        $this->tickets->upsert($key, ['priority' => ModelOrderPriority::Low], ['vat' => ModelVatRate::Reduced]);

        self::assertSame([
            'INSERT INTO "tickets" AS "br_target" ("title", "status", "priority", "vat") VALUES (?, ?, ?, ?)'
            . ' ON CONFLICT ("title", "status") DO UPDATE SET "priority" = excluded."priority"',
        ], $this->log->statements());
        self::assertSame(['alpha', 'new', 1, '7'], array_values($this->log->queries[0]['params']));
        self::assertSame(
            [['id' => 1, 'title' => 'alpha', 'status' => 'new', 'priority' => 1, 'vat' => 7]],
            $this->stored(),
        );

        // The same key, given by the same case, finds the row: the data is written, the insert-only value is not.
        $this->tickets->upsert($key, ['priority' => ModelOrderPriority::High], ['vat' => ModelVatRate::Standard]);

        self::assertSame(
            [['id' => 1, 'title' => 'alpha', 'status' => 'new', 'priority' => 2, 'vat' => 7]],
            $this->stored(),
        );

        // Another case in the key is another row.
        $this->tickets->upsert(
            ['title' => 'alpha', 'status' => ModelOrderStatus::Paid],
            ['vat' => ModelVatRate::Standard],
            ['priority' => ModelOrderPriority::Low],
        );
        // The key as the scalar the case stands for is the row the case made.
        $this->tickets->upsert(['title' => 'alpha', 'status' => 'paid'], ['vat' => ModelVatRate::Reduced]);

        self::assertSame([
            ['title' => 'alpha', 'status' => 'new', 'priority' => 2, 'vat' => 7],
            ['title' => 'alpha', 'status' => 'paid', 'priority' => 1, 'vat' => 7],
        ], $this->raw('SELECT title, status, priority, vat FROM tickets ORDER BY id'));
    }

    public function testMysqlBindsTheBackingValuesAgainForTheUpdateOfAnUpsert(): void
    {
        [$connection, $statements] = $this->recordingConnection(new MySQLPlatform());
        $tickets = new Repository($connection, $this->ticketMapping());

        $tickets->upsert(
            ['title' => 'alpha', 'status' => ModelOrderStatus::New],
            ['priority' => ModelOrderPriority::High, 'vat' => ModelVatRate::Reduced],
            ['category_id' => ModelOrderPriority::Low],
        );

        self::assertSame([[
            'INSERT INTO `tickets` (`title`, `status`, `priority`, `vat`, `category_id`) VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE `priority` = ?, `vat` = ?',
            ['alpha', 'new', 2, '7', 1, 2, '7'],
            [Types::STRING, Types::STRING, Types::BIGINT, Types::INTEGER, Types::BIGINT, Types::BIGINT, Types::INTEGER],
        ]], $statements->getArrayCopy());
    }

    public function testPostgresBindsTheBackingValuesOfAnInsertThatReturnsItsId(): void
    {
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform(), [[['id' => 1]]]);
        $tickets = new Repository($connection, $this->ticketMapping());

        $tickets->insertGetId([
            'title' => 'alpha',
            'status' => ModelOrderStatus::Paid,
            'vat' => ModelVatRate::Standard,
        ]);
        $tickets->updateBy(['status' => ModelOrderStatus::Paid], ['priority' => ModelOrderPriority::High]);

        self::assertSame(
            [
                'INSERT INTO "tickets" ("title", "status", "vat") VALUES (?, ?, ?) RETURNING "id"',
                ['alpha', 'paid', '20'],
                [Types::STRING, Types::STRING, Types::INTEGER],
            ],
            $statements[0],
        );
        self::assertSame([2, 'paid'], $statements[1][1]);
    }

    #[DataProvider('writtenCases')]
    public function testAModelReadsBackTheCasesItWasWrittenWith(
        ModelOrderStatus $status,
        ?ModelOrderPriority $priority,
        ModelVatRate $vat,
    ): void {
        $created = $this->tickets->create([
            'title' => 'alpha',
            'status' => $status,
            'priority' => $priority,
            'vat' => $vat,
        ]);
        $found = $this->tickets->find($created->id);

        self::assertSame($status, $created->status);
        self::assertSame($priority, $created->priority);
        self::assertSame($vat, $created->vat);
        self::assertEquals($created, $found);
        self::assertSame($status, $found?->status);
        self::assertSame($priority, $found->priority);
        self::assertSame($vat, $found->vat);

        // What a model holds is what the next write takes: a copy of the row, and a search by its cases.
        $copy = $this->tickets->create([
            'title' => 'copy',
            'status' => $found->status,
            'priority' => $found->priority,
            'vat' => $found->vat,
        ]);
        self::assertSame(2, $copy->id);
        self::assertSame([$status, $priority, $vat], [$copy->status, $copy->priority, $copy->vat]);
        self::assertSame(
            [1, 2],
            $this->ids(['status' => $found->status, 'priority' => $found->priority, 'vat' => $found->vat]),
        );
        self::assertSame([1, 2], array_keys($this->tickets->findMany([2, 1])));
    }

    /** @return iterable<string, array{ModelOrderStatus, ModelOrderPriority|null, ModelVatRate}> */
    public static function writtenCases(): iterable
    {
        yield 'first cases' => [ModelOrderStatus::New, ModelOrderPriority::Low, ModelVatRate::Standard];
        yield 'other cases' => [ModelOrderStatus::Paid, ModelOrderPriority::High, ModelVatRate::Reduced];
        yield 'NULL for the nullable enum' => [ModelOrderStatus::Paid, null, ModelVatRate::Standard];
    }

    public function testAModelReadsTheDefaultsOfItsEnumColumnsAsCasesAndAnUpdateChangesThem(): void
    {
        $created = $this->tickets->create(['title' => 'alpha']);

        self::assertSame(ModelOrderStatus::New, $created->status);
        self::assertNull($created->priority);
        self::assertSame(ModelVatRate::Standard, $created->vat);

        $updated = $this->tickets->updateOrFail($created->id, [
            'status' => ModelOrderStatus::Paid,
            'priority' => ModelOrderPriority::Low,
            'vat' => ModelVatRate::Reduced,
        ]);

        self::assertSame(ModelOrderStatus::Paid, $updated->status);
        self::assertSame(ModelOrderPriority::Low, $updated->priority);
        self::assertSame(ModelVatRate::Reduced, $updated->vat);
        self::assertEquals($updated, $this->tickets->findOrFail($created->id));
    }

    /**
     * @param array<string, mixed>|Filter $criteria
     * @param list<int> $ids
     */
    #[DataProvider('criteriaWithCases')]
    public function testAReadMatchesACaseAsItsBackingValue(array|Filter $criteria, array $ids): void
    {
        $this->seed();

        self::assertSame($ids, $this->ids($criteria));
        self::assertCount(1, $this->log->statements());
    }

    /** @return iterable<string, array{array<string, mixed>|Filter, list<int>}> */
    public static function criteriaWithCases(): iterable
    {
        yield 'equality, string-backed' => [['status' => ModelOrderStatus::Paid], [2, 3]];
        yield 'equality, int-backed' => [['priority' => ModelOrderPriority::High], [2, 4]];
        yield 'equality, string-backed number in an integer column' => [['vat' => ModelVatRate::Reduced], [2, 4]];
        yield 'explicit =' => [['status =' => ModelOrderStatus::New], [1, 4]];
        yield '!=, string-backed' => [['status !=' => ModelOrderStatus::Paid], [1, 4]];
        yield '!=, int-backed, never a NULL' => [['priority !=' => ModelOrderPriority::High], [1]];
        yield '>' => [['priority >' => ModelOrderPriority::Low], [2, 4]];
        yield '>=' => [['priority >=' => ModelOrderPriority::Low], [1, 2, 4]];
        yield '<' => [['priority <' => ModelOrderPriority::High], [1]];
        yield '<=' => [['priority <=' => ModelOrderPriority::High], [1, 2, 4]];
        // As strings "20" would sort before "7".
        yield '>, string-backed number compared as a number' => [['vat >' => ModelVatRate::Reduced], [1, 3]];
        yield '<, string-backed number compared as a number' => [['vat <' => ModelVatRate::Standard], [2, 4]];
        yield 'IN of one case' => [['status IN' => [ModelOrderStatus::Paid]], [2, 3]];
        yield 'IN of every case' => [['status IN' => [ModelOrderStatus::Paid, ModelOrderStatus::New]], [1, 2, 3, 4]];
        yield 'IN of a case and a string' => [['status IN' => ['new', ModelOrderStatus::Paid]], [1, 2, 3, 4]];
        yield 'IN of a case and a string no row has' => [['status IN' => [ModelOrderStatus::New, 'lost']], [1, 4]];
        yield 'IN of a case and an integer' => [['priority IN' => [ModelOrderPriority::Low, 2]], [1, 2, 4]];
        yield 'IN of a case and a numeric string' => [['priority IN' => ['1', ModelOrderPriority::High]], [1, 2, 4]];
        yield 'IN of string-backed numbers and an integer' => [['vat IN' => [ModelVatRate::Reduced, 21]], [2, 4]];
        yield 'IN of the same case twice' => [
            ['priority IN' => [ModelOrderPriority::Low, ModelOrderPriority::Low]],
            [1],
        ];
        yield 'IN keyed by names' => [['priority IN' => ['low' => ModelOrderPriority::Low]], [1]];
        yield 'NOT IN of a case' => [['status NOT IN' => [ModelOrderStatus::Paid]], [1, 4]];
        yield 'NOT IN of an int-backed case, never a NULL' => [
            ['priority NOT IN' => [ModelOrderPriority::Low]],
            [2, 4],
        ];
        yield 'NOT IN of a case and a string' => [['status NOT IN' => ['lost', ModelOrderStatus::New]], [2, 3]];
        yield 'NOT IN of every case' => [['status NOT IN' => [ModelOrderStatus::Paid, ModelOrderStatus::New]], []];
        yield 'LIKE' => [['status LIKE' => ModelOrderStatus::Paid], [2, 3]];
        yield 'NOT LIKE' => [['status NOT LIKE' => ModelOrderStatus::Paid], [1, 4]];
        yield 'LIKE with the wildcard of the backing value' => [['title LIKE' => EnumValuePattern::StartsWithAl], [1]];
        yield 'NOT LIKE with the wildcard of the backing value' => [
            ['title NOT LIKE' => EnumValuePattern::StartsWithAl],
            [2, 3, 4],
        ];
        yield 'several conditions' => [
            ['status' => ModelOrderStatus::New, 'priority' => ModelOrderPriority::High, 'vat' => ModelVatRate::Reduced],
            [4],
        ];
        yield 'a case beside NULL' => [['status' => ModelOrderStatus::Paid, 'priority' => null], [3]];
        yield 'Filter::all()' => [
            Filter::all(['status' => ModelOrderStatus::Paid], ['priority' => ModelOrderPriority::High]),
            [2],
        ];
        yield 'Filter::any()' => [
            Filter::any(['status' => ModelOrderStatus::Paid], ['priority' => ModelOrderPriority::Low]),
            [1, 2, 3],
        ];
        yield 'Filter::not()' => [Filter::not(['status' => ModelOrderStatus::Paid]), [1, 4]];
        yield 'nested filters' => [
            Filter::all(
                Filter::any(['priority' => ModelOrderPriority::Low], ['vat' => ModelVatRate::Reduced]),
                Filter::not(['status IN' => [ModelOrderStatus::Paid]]),
            ),
            [1, 4],
        ];
        yield 'a filter among conditions' => [
            [
                'status' => ModelOrderStatus::New,
                'either' => Filter::any(['priority' => ModelOrderPriority::High], ['vat' => ModelVatRate::Standard]),
            ],
            [1, 4],
        ];
        yield 'related HasMany target' => [Filter::related('comments', ['status' => ModelOrderStatus::Paid]), [1, 3]];
        yield 'related HasMany target, several conditions' => [
            Filter::related('comments', ['status' => ModelOrderStatus::New, 'priority >=' => ModelOrderPriority::High]),
            [2],
        ];
        yield 'related HasMany target, IN of a case and an integer' => [
            Filter::related('comments', ['priority IN' => [ModelOrderPriority::High, 9], 'status' => 'paid']),
            [1],
        ];
        yield 'related HasMany target, a filter of cases' => [
            Filter::related('comments', Filter::all(
                ['status' => ModelOrderStatus::Paid],
                Filter::not(['priority' => ModelOrderPriority::High]),
            )),
            [3],
        ];
        yield 'related BelongsTo target' => [Filter::related('category', ['status' => ModelOrderStatus::Paid]), [1, 2]];
        yield 'no related row' => [
            Filter::not(Filter::related('comments', ['status' => ModelOrderStatus::Paid])),
            [2, 4],
        ];
        yield 'a related filter beside a condition' => [
            Filter::all(
                ['status' => ModelOrderStatus::Paid],
                Filter::related('comments', ['priority' => ModelOrderPriority::Low]),
            ),
            [3],
        ];
        yield 'BelongsTo path' => [['category.status' => ModelOrderStatus::Paid], [1, 2]];
        yield 'BelongsTo path, !=' => [['category.status !=' => ModelOrderStatus::Paid], [3]];
        yield 'BelongsTo path, comparison with an int-backed case' => [
            ['category.rank >' => ModelOrderPriority::Low],
            [3],
        ];
        yield 'BelongsTo path, IN of a case and a string' => [
            ['category.status IN' => [ModelOrderStatus::New, 'lost']],
            [3],
        ];
        yield 'BelongsTo path, NOT IN' => [['category.status NOT IN' => [ModelOrderStatus::New]], [1, 2]];
        yield 'BelongsTo path beside conditions of the ticket' => [
            ['category.status' => ModelOrderStatus::Paid, 'status' => ModelOrderStatus::Paid],
            [2],
        ];
        yield 'two conditions on one BelongsTo target' => [
            ['category.status' => ModelOrderStatus::Paid, 'category.rank' => ModelOrderPriority::High],
            [],
        ];
    }

    public function testACriteriaReadBindsTheBackingValues(): void
    {
        $this->seed();

        self::assertSame([2], $this->ids([
            'status IN' => [ModelOrderStatus::Paid, 'lost'],
            'priority >=' => ModelOrderPriority::Low,
            'vat' => ModelVatRate::Reduced,
            'category.status' => ModelOrderStatus::Paid,
        ]));

        self::assertCount(1, $this->log->statements());
        self::assertSame(['paid', 'lost', 1, '7', 'paid'], array_values($this->log->queries[0]['params']));
    }

    /** @param Closure(Repository<EnumValueTicket>): mixed $read */
    #[DataProvider('readsWithCases')]
    public function testEveryReadTakesCasesInItsCriteria(Closure $read, mixed $expected): void
    {
        $this->seed();

        self::assertSame($expected, $read($this->tickets));
    }

    /** @return iterable<string, array{Closure(Repository<EnumValueTicket>): mixed, mixed}> */
    public static function readsWithCases(): iterable
    {
        $paid = ['status' => ModelOrderStatus::Paid];
        $high = ['priority' => ModelOrderPriority::High];

        yield 'count()' => [static fn (Repository $tickets): int => $tickets->count($paid), 2];
        yield 'count() of a filter' => [
            static fn (Repository $tickets): int => $tickets->count(Filter::any($paid, $high)),
            3,
        ];
        yield 'exists()' => [static fn (Repository $tickets): bool => $tickets->exists($paid + $high), true];
        yield 'exists() of no row' => [
            static fn (Repository $tickets): bool => $tickets->exists($paid + ['priority' => ModelOrderPriority::Low]),
            false,
        ];
        // rows() converts by the column type and builds no model: it answers the backing values.
        yield 'rows()' => [
            static fn (Repository $tickets): array => $tickets->rows(
                ['id', 'status', 'priority', 'vat'],
                $paid,
                ['id' => 'ASC'],
            ),
            [
                ['id' => 2, 'status' => 'paid', 'priority' => 2, 'vat' => 7],
                ['id' => 3, 'status' => 'paid', 'priority' => null, 'vat' => 20],
            ],
        ];
        yield 'pluck()' => [
            static fn (Repository $tickets): array => $tickets->pluck('title', $high, ['id' => 'DESC']),
            ['delta', 'beta'],
        ];
        yield 'pluck() of the enum column' => [
            static fn (Repository $tickets): array => $tickets->pluck('status', $high, ['id' => 'ASC']),
            ['paid', 'new'],
        ];
        yield 'value()' => [
            static fn (Repository $tickets): mixed => $tickets->value('title', $paid, ['id' => 'DESC']),
            'gamma',
        ];
        yield 'value() of no row' => [
            static fn (Repository $tickets): mixed => $tickets->value(
                'title',
                ['status' => ModelOrderStatus::New, 'vat' => ModelVatRate::Standard] + $high,
            ),
            null,
        ];
        yield 'findOneBy()' => [
            static fn (Repository $tickets): ?int => $tickets->findOneBy(
                ['vat' => ModelVatRate::Standard],
                ['id' => 'DESC'],
            )?->id,
            3,
        ];
        yield 'findBy() with a limit and an offset' => [
            static fn (Repository $tickets): array => array_column(
                $tickets->findBy(['priority >=' => ModelOrderPriority::Low], ['id' => 'ASC'], 2, 1),
                'title',
            ),
            ['beta', 'delta'],
        ];
        yield 'page()' => [
            static function (Repository $tickets): array {
                $page = $tickets->page(new PageRequest(2, 1, ['id' => 'ASC']), ['status' => ModelOrderStatus::Paid]);

                return [array_column($page->items, 'id'), $page->total];
            },
            [[3], 2],
        ];
        yield 'max()' => [static fn (Repository $tickets): mixed => $tickets->read()->max('priority', $paid), 2];
        yield 'sum()' => [
            static fn (Repository $tickets): mixed => $tickets->read()->sum('vat', ['status' => ModelOrderStatus::New]),
            27,
        ];
        yield 'iterateById()' => [
            static fn (Repository $tickets): array => array_column(
                iterator_to_array($tickets->read()->iterateById(['vat' => ModelVatRate::Reduced], 1), false),
                'id',
            ),
            [2, 4],
        ];
        yield 'queryBuilder()' => [
            static fn (Repository $tickets): array => $tickets->read()
                ->queryBuilder('t', ['status NOT IN' => [ModelOrderStatus::Paid]])
                ->select('t.id')
                ->orderBy('t.id')
                ->fetchFirstColumn(),
            [1, 4],
        ];
        yield 'a read of every visibility' => [
            static fn (Repository $tickets): int => $tickets->withVisibility(Visibility::All)->count($high),
            2,
        ];
    }

    public function testALoadTakesCasesInItsCriteria(): void
    {
        $this->seed();

        $tickets = $this->tickets->with([
            new Load('comments', ['status' => ModelOrderStatus::Paid, 'priority IN' => [ModelOrderPriority::High, 1]]),
            new Load('category', ['status' => ModelOrderStatus::Paid]),
        ])->findBy([], ['id' => 'ASC']);

        self::assertCount(3, $this->log->statements());
        self::assertSame([1, 2, 3, 4], array_column($tickets, 'id'));
        self::assertSame(
            [[1], [], [4], []],
            array_map(static fn (EnumValueTicket $ticket): array => array_column($ticket->comments, 'id'), $tickets),
        );
        self::assertSame(
            ['Bugs', 'Bugs', null, null],
            array_map(static fn (EnumValueTicket $ticket): ?string => $ticket->category?->name, $tickets),
        );
    }

    public function testFindManyLoadsRelationsNarrowedByCases(): void
    {
        $this->seed();

        $tickets = $this->tickets
            ->with([new Load('comments', ['priority' => ModelOrderPriority::High], ['id' => 'DESC'])])
            ->findMany([3, 2, 1]);

        self::assertCount(2, $this->log->statements());
        self::assertSame([1, 2, 3], array_keys($tickets));
        self::assertSame([1], array_column($tickets[1]->comments, 'id'));
        self::assertSame([3], array_column($tickets[2]->comments, 'id'));
        self::assertSame([], $tickets[3]->comments);
        // A hand-written mapping builds no enum: its entities hold what the column type reads.
        self::assertSame('paid', $tickets[1]->comments[0]->status);
        self::assertSame(2, $tickets[1]->comments[0]->priority);
    }

    public function testACustomTypeColumnIsGivenTheEnumInstanceOfWrittenData(): void
    {
        self::assertSame(1, $this->labels->insert(['code' => ModelOrderStatus::Paid]));
        self::assertSame([ModelOrderStatus::Paid], EnumValueCodeType::$received);

        self::assertSame(2, $this->labels->insertGetId(['code' => ModelOrderPriority::High]));
        self::assertSame(2, $this->labels->insertMany([['code' => Visibility::All], ['code' => 'plain']]));
        // What the type made of each instance, which is no backing value.
        self::assertSame(
            ['case:Paid', 'case:High', 'case:All', 'plain'],
            array_column($this->raw('SELECT code FROM labels ORDER BY id'), 'code'),
        );
        self::assertSame(
            [ModelOrderStatus::Paid, ModelOrderPriority::High, Visibility::All, 'plain'],
            EnumValueCodeType::$received,
        );

        EnumValueCodeType::$received = [];
        self::assertSame(1, $this->labels->update(1, ['code' => ModelOrderStatus::New]));
        self::assertSame(1, $this->labels->updateBy(['id' => 2], ['code' => ModelOrderPriority::Low]));
        self::assertSame('case:Deleted', $this->labels->updateOrFail(3, ['code' => Visibility::Deleted])->code);
        $this->labels->upsert(['id' => 4], ['code' => ModelOrderStatus::Paid]);
        $this->labels->upsert(['id' => 5], [], ['code' => ModelVatRate::Reduced]);

        self::assertSame(
            [
                ModelOrderStatus::New,
                ModelOrderPriority::Low,
                Visibility::Deleted,
                ModelOrderStatus::Paid,
                ModelVatRate::Reduced,
            ],
            EnumValueCodeType::$received,
        );
        self::assertSame(
            ['case:New', 'case:Low', 'case:Deleted', 'case:Paid', 'case:Reduced'],
            array_column($this->raw('SELECT code FROM labels ORDER BY id'), 'code'),
        );
    }

    public function testACustomTypeColumnIsGivenTheEnumInstanceOfCriteria(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO labels (id, code) VALUES (1, 'case:Paid'), (2, 'case:High'), (3, 'case:All'), (4, 'paid')",
        );
        $this->log->reset();

        self::assertSame(1, $this->labels->count(['code' => ModelOrderStatus::Paid]));
        self::assertSame([ModelOrderStatus::Paid], EnumValueCodeType::$received);
        self::assertSame(['case:Paid'], array_values($this->log->queries[0]['params']));

        EnumValueCodeType::$received = [];
        self::assertSame(
            [1, 2, 3],
            $this->labels->pluck(
                'id',
                ['code IN' => [ModelOrderStatus::Paid, ModelOrderPriority::High, Visibility::All, 'case:None']],
                ['id' => 'ASC'],
            ),
        );
        self::assertSame(
            [ModelOrderStatus::Paid, ModelOrderPriority::High, Visibility::All, 'case:None'],
            EnumValueCodeType::$received,
        );

        EnumValueCodeType::$received = [];
        self::assertSame(1, $this->labels->deleteBy(['code !=' => ModelOrderStatus::Paid, 'id <' => 3]));
        self::assertSame(1, $this->labels->purgeBy(
            Filter::any(['code' => Visibility::All], ['code' => Visibility::Deleted]),
        ));
        self::assertSame([ModelOrderStatus::Paid, Visibility::All, Visibility::Deleted], EnumValueCodeType::$received);
        self::assertSame([1, 4], array_column($this->raw('SELECT id FROM labels ORDER BY id'), 'id'));
    }

    public function testAJsonColumnLeavesTheCaseToDbalWhichEncodesIt(): void
    {
        $this->labels->insertMany([
            ['meta' => ModelOrderStatus::Paid],
            ['meta' => ModelOrderPriority::High],
            ['meta' => ['status' => ModelOrderStatus::New, 'priority' => ModelOrderPriority::Low]],
        ]);

        self::assertSame(
            ['"paid"', '2', '{"status":"new","priority":1}'],
            array_column($this->raw('SELECT meta FROM labels ORDER BY id'), 'meta'),
        );
        self::assertSame(
            ['paid', 2, ['status' => 'new', 'priority' => 1]],
            $this->labels->pluck('meta', [], ['id' => 'ASC']),
        );
        // A condition leaves the case to DBAL too, which compares the document it encodes.
        self::assertSame([1], $this->labels->pluck('id', ['meta' => ModelOrderStatus::Paid]));
        self::assertSame(
            [1, 2],
            $this->labels->pluck(
                'id',
                ['meta IN' => [ModelOrderStatus::Paid, ModelOrderPriority::High]],
                ['id' => 'ASC'],
            ),
        );
    }

    public function testADateColumnLeavesTheCaseToDbalWhichRefusesTheEnumItself(): void
    {
        try {
            $this->labels->insert(['placed_at' => ModelOrderStatus::Paid]);
            self::fail('Expected DBAL to refuse the case.');
        } catch (ConversionException $exception) {
            // DBAL names the enum: it was not given the string "paid".
            self::assertStringContainsString(ModelOrderStatus::class, $exception->getMessage());
        }

        try {
            $this->labels->count(['placed_at >' => ModelOrderPriority::High]);
            self::fail('Expected DBAL to refuse the case.');
        } catch (ConversionException $exception) {
            self::assertStringContainsString(ModelOrderPriority::class, $exception->getMessage());
        }

        self::assertSame([], $this->raw('SELECT id FROM labels'));
    }

    public function testBooleanEnumAndDecimalColumnsTakeCasesInTheirForm(): void
    {
        $this->labels->insertMany([
            ['urgent' => EnumValueLevel::One, 'kind' => ModelOrderStatus::Paid, 'amount' => EnumValueNumeral::Half],
            ['urgent' => EnumValueLevel::Zero, 'kind' => ModelVatRate::Standard, 'amount' => EnumValueLevel::Two],
            ['urgent' => EnumValueNumeral::One, 'kind' => 'plain', 'amount' => EnumValueNumeral::Padded],
        ]);

        self::assertSame([
            ['id' => 1, 'urgent' => 1, 'kind' => 'paid', 'amount' => 0.5],
            ['id' => 2, 'urgent' => 0, 'kind' => '20', 'amount' => 2],
            ['id' => 3, 'urgent' => 1, 'kind' => 'plain', 'amount' => 7],
        ], $this->raw('SELECT id, urgent, kind, amount FROM labels ORDER BY id'));

        $ids = fn (array $criteria): array => $this->labels->pluck('id', $criteria, ['id' => 'ASC']);
        self::assertSame([1, 3], $ids(['urgent' => EnumValueLevel::One]));
        self::assertSame([2], $ids(['urgent !=' => EnumValueNumeral::One]));
        // A boolean has no list parameter: each value of the list is bound on its own.
        self::assertSame([1, 2, 3], $ids(['urgent IN' => [EnumValueLevel::Zero, true]]));
        self::assertSame([2], $ids(['urgent NOT IN' => [EnumValueLevel::One]]));
        self::assertSame([1, 2], $ids(['kind IN' => [ModelOrderStatus::Paid, ModelVatRate::Standard]]));
        self::assertSame([1], $ids(['amount <' => EnumValueLevel::One]));
        self::assertSame([2, 3], $ids(['amount >' => EnumValueNumeral::Half]));
        self::assertSame([2], $ids(['amount IN' => [EnumValueLevel::Two, '0.75']]));
    }

    /** @param Closure(Repository): mixed $write */
    #[DataProvider('casesTheLabelColumnsRefuse')]
    public function testBooleanEnumAndDecimalColumnsRefuseCasesOutsideTheirForm(Closure $write, string $message): void
    {
        try {
            $write($this->labels);
            self::fail('Expected the case to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(InvalidArgumentException::class, $exception::class);
            self::assertSame($message, $exception->getMessage());
        }

        self::assertSame([], $this->log->statements());
        self::assertSame([], $this->raw('SELECT id FROM labels'));
    }

    /** @return iterable<string, array{Closure(Repository): mixed, string}> */
    public static function casesTheLabelColumnsRefuse(): iterable
    {
        yield 'boolean, int-backed two' => [
            static fn (Repository $labels): int => $labels->insert(['urgent' => EnumValueLevel::Two]),
            'Field "urgent" requires a boolean, 0 or 1.',
        ];
        yield 'boolean, word in criteria' => [
            static fn (Repository $labels): int => $labels->count(['urgent' => ModelOrderStatus::Paid]),
            'Field "urgent" requires a boolean, 0 or 1.',
        ];
        // MySQL would read the integer as a member index.
        yield 'enum, int-backed' => [
            static fn (Repository $labels): int => $labels->insert(['kind' => ModelOrderPriority::High]),
            'Field "kind" requires a string or a Stringable.',
        ];
        yield 'enum, int-backed in an IN list' => [
            static fn (Repository $labels): bool => $labels->exists(['kind IN' => ['paid', ModelOrderPriority::High]]),
            'Field "kind" requires a string or a Stringable.',
        ];
        yield 'enum, pure' => [
            static fn (Repository $labels): int => $labels->insert(['kind' => Visibility::All]),
            'Field "kind" requires a string or a Stringable.',
        ];
        yield 'decimal, exponent' => [
            static fn (Repository $labels): int => $labels->insert(['amount' => EnumValueNumeral::Exponent]),
            'Field "amount" requires a finite number or a decimal string.',
        ];
        yield 'decimal, word in criteria' => [
            static fn (Repository $labels): int => $labels->count(['amount >=' => EnumValueNumeral::Word]),
            'Field "amount" requires a finite number or a decimal string.',
        ];
        yield 'decimal, pure' => [
            static fn (Repository $labels): int => $labels->updateBy(['id' => 1], ['amount' => Visibility::Active]),
            'Field "amount" requires a finite number or a decimal string.',
        ];
    }

    /** @param Closure(Repository<EnumValueTicket>): mixed $operation */
    #[DataProvider('rejectedCases')]
    public function testACaseOutsideTheFormOfTheColumnIsRejectedBeforeSql(Closure $operation, string $message): void
    {
        $this->seed();
        $stored = $this->stored();

        try {
            $operation($this->tickets);
            self::fail('Expected the case to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(InvalidArgumentException::class, $exception::class);
            self::assertSame($message, $exception->getMessage());
        }

        self::assertSame([], $this->log->statements());
        self::assertSame($stored, $this->stored());
    }

    /** @return iterable<string, array{Closure(Repository<EnumValueTicket>): mixed, string}> */
    public static function rejectedCases(): iterable
    {
        $priority = 'Field "priority" requires ' . self::INTEGER . '.';
        $vat = 'Field "vat" requires ' . self::INTEGER . '.';
        $title = 'Field "title" requires ' . self::STRING . '.';
        $status = 'Field "status" requires ' . self::STRING . '.';

        // A string-backed case for an integer column.
        yield 'insert(), string-backed case for an integer column' => [
            static fn (Repository $tickets): int =>
                $tickets->insert(['title' => 'x', 'priority' => ModelOrderStatus::Paid]),
            $priority,
        ];
        yield 'insert(), string-backed number that is not canonical' => [
            static fn (Repository $tickets): int =>
                $tickets->insert(['title' => 'x', 'vat' => EnumValueNumeral::Padded]),
            $vat,
        ];
        yield 'insert(), string-backed number beyond the integer range' => [
            static fn (Repository $tickets): int =>
                $tickets->insert(['title' => 'x', 'vat' => EnumValueNumeral::Beyond]),
            $vat,
        ];
        yield 'insertGetId(), string-backed case for an integer column' => [
            static fn (Repository $tickets): int|string => $tickets->insertGetId([
                'title' => 'x',
                'priority' => ModelOrderStatus::New,
            ]),
            $priority,
        ];
        yield 'insertMany(), string-backed case for an integer column in a later row' => [
            static fn (Repository $tickets): int => $tickets->insertMany([
                ['title' => 'x', 'priority' => ModelOrderPriority::Low],
                ['title' => 'y', 'priority' => ModelOrderStatus::Paid],
            ]),
            $priority,
        ];
        yield 'create(), string-backed case for an integer column' => [
            static fn (Repository $tickets): object =>
                $tickets->create(['title' => 'x', 'priority' => ModelOrderStatus::Paid]),
            $priority,
        ];
        yield 'update(), string-backed case for an integer column' => [
            static fn (Repository $tickets): int => $tickets->update(1, ['priority' => ModelOrderStatus::Paid]),
            $priority,
        ];
        yield 'updateBy(), string-backed case for an integer column in the patch' => [
            static fn (Repository $tickets): int => $tickets->updateBy(['id' => 1], ['vat' => ModelOrderStatus::Paid]),
            $vat,
        ];
        yield 'updateOrFail(), string-backed case for an integer column' => [
            static fn (Repository $tickets): object =>
                $tickets->updateOrFail(1, ['priority' => ModelOrderStatus::Paid]),
            $priority,
        ];
        yield 'upsert(), string-backed case for an integer column in the key' => [
            static fn (Repository $tickets) => $tickets->upsert(['id' => ModelOrderStatus::Paid], ['title' => 'x']),
            'Field "id" requires ' . self::INTEGER . '.',
        ];
        yield 'upsert(), string-backed case for an integer column in the data' => [
            static fn (Repository $tickets) => $tickets->upsert(
                ['title' => 'alpha', 'status' => ModelOrderStatus::New],
                ['priority' => ModelOrderStatus::Paid],
            ),
            $priority,
        ];
        yield 'upsert(), string-backed case for an integer column in the insert-only values' => [
            static fn (Repository $tickets) => $tickets->upsert(
                ['title' => 'alpha', 'status' => ModelOrderStatus::New],
                ['priority' => ModelOrderPriority::High],
                ['vat' => ModelOrderStatus::Paid],
            ),
            $vat,
        ];

        // A pure enum for a string column.
        yield 'insert(), pure enum for a string column' => [
            static fn (Repository $tickets): int => $tickets->insert(['title' => Visibility::All]),
            $title,
        ];
        yield 'insertMany(), pure enum for a string column' => [
            static fn (Repository $tickets): int =>
                $tickets->insertMany([['title' => 'x'], ['title' => Visibility::All]]),
            $title,
        ];
        yield 'create(), pure enum for a string column' => [
            static fn (Repository $tickets): object =>
                $tickets->create(['title' => 'x', 'status' => Visibility::Deleted]),
            $status,
        ];
        yield 'update(), pure enum for a string column' => [
            static fn (Repository $tickets): int => $tickets->update(1, ['status' => Visibility::Active]),
            $status,
        ];
        yield 'updateOrFail(), pure enum for a string column' => [
            static fn (Repository $tickets): object => $tickets->updateOrFail(1, ['title' => Visibility::All]),
            $title,
        ];
        yield 'upsert(), pure enum for a string column in the key' => [
            static fn (Repository $tickets) => $tickets->upsert(['title' => 'alpha', 'status' => Visibility::All], []),
            $status,
        ];
        yield 'insert(), pure enum for an integer column' => [
            static fn (Repository $tickets): int => $tickets->insert(['title' => 'x', 'priority' => Visibility::All]),
            $priority,
        ];

        // Criteria of reads.
        yield 'criteria, string-backed case for an integer column' => [
            static fn (Repository $tickets): array => $tickets->findBy(['priority' => ModelOrderStatus::Paid]),
            $priority,
        ];
        yield 'criteria, string-backed case compared with an integer column' => [
            static fn (Repository $tickets): int => $tickets->count(['priority >' => ModelOrderStatus::Paid]),
            $priority,
        ];
        yield 'criteria, pure enum for a string column' => [
            static fn (Repository $tickets): bool => $tickets->exists(['status' => Visibility::All]),
            $status,
        ];
        yield 'criteria, pure enum in a LIKE' => [
            static fn (Repository $tickets): array => $tickets->rows(['id'], ['title LIKE' => Visibility::All]),
            $title,
        ];
        // The pattern checked is the backing value: the case itself has no last character.
        yield 'LIKE, a case whose backing value ends in an unpaired escape' => [
            static fn (Repository $tickets): array => $tickets->findBy(['title LIKE' => EnumValuePattern::Dangling]),
            'The LIKE pattern of field "title" ends in an unpaired escape character "\\"; '
            . 'write "\\\\" for a literal backslash.',
        ];
        yield 'NOT LIKE in write criteria, a case whose backing value ends in an unpaired escape' => [
            static fn (Repository $tickets): int =>
                $tickets->deleteBy(['title NOT LIKE' => EnumValuePattern::Dangling]),
            'The LIKE pattern of field "title" ends in an unpaired escape character "\\"; '
            . 'write "\\\\" for a literal backslash.',
        ];
        yield 'IN list, a case that breaks the rule after one that keeps it' => [
            static fn (Repository $tickets): array => $tickets->findBy([
                'priority IN' => [ModelOrderPriority::Low, ModelOrderStatus::Paid],
            ]),
            $priority,
        ];
        yield 'IN list, a case that breaks the rule beside scalars' => [
            static fn (Repository $tickets): array =>
                $tickets->pluck('id', ['vat IN' => [20, EnumValueNumeral::Half, '7']]),
            $vat,
        ];
        yield 'NOT IN list, a case that breaks the rule' => [
            static fn (Repository $tickets): mixed =>
                $tickets->value('id', ['priority NOT IN' => [ModelOrderStatus::New]]),
            $priority,
        ];
        yield 'IN list, a pure enum' => [
            static fn (Repository $tickets): int => $tickets->count(['status IN' => ['new', Visibility::All]]),
            $status,
        ];
        yield 'Filter::any(), a case that breaks the rule in a later part' => [
            static fn (Repository $tickets): array => $tickets->findBy(Filter::any(
                ['status' => ModelOrderStatus::Paid],
                ['priority' => ModelOrderStatus::Paid],
            )),
            $priority,
        ];
        yield 'Filter::not(), a pure enum' => [
            static fn (Repository $tickets): array => $tickets->findBy(Filter::not(['title' => Visibility::All])),
            $title,
        ];
        yield 'Filter::related(), a case that breaks the rule of the target column' => [
            static fn (Repository $tickets): array => $tickets->findBy(
                Filter::related('comments', ['priority' => ModelOrderStatus::Paid]),
            ),
            $priority,
        ];
        yield 'Filter::related(), a pure enum in an IN list of the target' => [
            static fn (Repository $tickets): int => $tickets->count(
                Filter::related('category', ['status IN' => [ModelOrderStatus::Paid, Visibility::All]]),
            ),
            $status,
        ];
        yield 'BelongsTo path, a case that breaks the rule of the target column' => [
            static fn (Repository $tickets): array => $tickets->findBy(['category.rank' => ModelOrderStatus::Paid]),
            'Field "rank" requires ' . self::INTEGER . '.',
        ];
        yield 'BelongsTo path, a pure enum' => [
            static fn (Repository $tickets): bool => $tickets->exists(['category.status !=' => Visibility::All]),
            $status,
        ];
        yield 'Load criteria, a case that breaks the rule' => [
            static fn (Repository $tickets): array => $tickets
                ->with([new Load('comments', ['priority IN' => [ModelOrderStatus::Paid]])])
                ->findBy([]),
            $priority,
        ];
        yield 'Load criteria of findMany(), a pure enum' => [
            static fn (Repository $tickets): array => $tickets
                ->with([new Load('category', ['status' => Visibility::All])])
                ->findMany([1, 2]),
            $status,
        ];
        yield 'page(), a case that breaks the rule' => [
            static fn (Repository $tickets): object => $tickets->page(
                new PageRequest(1, 10),
                ['vat' => ModelOrderStatus::New],
            ),
            $vat,
        ];
        yield 'iterateById(), a case that breaks the rule' => [
            static fn (Repository $tickets): iterable =>
                $tickets->read()->iterateById(['vat' => ModelOrderStatus::New]),
            $vat,
        ];

        // Criteria of writes.
        yield 'updateBy(), a case that breaks the rule in the criteria' => [
            static fn (Repository $tickets): int => $tickets->updateBy(
                ['priority' => ModelOrderStatus::Paid],
                ['title' => 'x'],
            ),
            $priority,
        ];
        yield 'deleteBy(), a case that breaks the rule in an IN list' => [
            static fn (Repository $tickets): int => $tickets->deleteBy([
                'priority IN' => [ModelOrderPriority::High, ModelOrderStatus::Paid],
            ]),
            $priority,
        ];
        yield 'purgeBy(), a pure enum' => [
            static fn (Repository $tickets): int => $tickets->purgeBy(['status' => Visibility::All]),
            $status,
        ];
        yield 'deleteBy(), a pure enum in a filter' => [
            static fn (Repository $tickets): int => $tickets->deleteBy(Filter::all(
                ['status' => ModelOrderStatus::Paid],
                ['title !=' => Visibility::All],
            )),
            $title,
        ];
    }

    public function testTheArraysOfTheCallerKeepTheirCases(): void
    {
        $data = [
            'title' => 'alpha',
            'status' => ModelOrderStatus::Paid,
            'priority' => ModelOrderPriority::High,
            'vat' => ModelVatRate::Reduced,
        ];
        $rows = [
            ['title' => 'beta', 'status' => ModelOrderStatus::New, 'priority' => ModelOrderPriority::Low],
            ['title' => 'gamma', 'status' => ModelOrderStatus::Paid, 'priority' => ModelOrderPriority::High],
        ];
        $created = ['title' => 'delta', 'status' => ModelOrderStatus::New, 'vat' => ModelVatRate::Standard];
        $patch = ['status' => ModelOrderStatus::New, 'priority' => ModelOrderPriority::Low];
        $key = ['title' => 'epsilon', 'status' => ModelOrderStatus::Paid];
        $upserted = ['priority' => ModelOrderPriority::High];
        $onInsert = ['vat' => ModelVatRate::Reduced];
        $criteria = [
            'status IN' => [ModelOrderStatus::Paid, ModelOrderStatus::New],
            'priority' => ModelOrderPriority::Low,
            'category.status !=' => ModelOrderStatus::Paid,
        ];
        $write = ['status NOT IN' => [ModelOrderStatus::Paid], 'vat' => ModelVatRate::Reduced];
        $load = ['status' => ModelOrderStatus::Paid, 'priority IN' => [ModelOrderPriority::High]];

        $this->tickets->insert($data);
        $this->tickets->insertGetId(['title' => 'alpha-2'] + $data);
        $this->tickets->insertMany($rows);
        $this->tickets->create($created);
        $this->tickets->update(1, $patch);
        $this->tickets->updateBy($write, $patch);
        $this->tickets->updateOrFail(2, $patch);
        $this->tickets->upsert($key, $upserted, $onInsert);
        $this->tickets->upsert($key, $upserted, $onInsert);
        $this->tickets->findBy($criteria);
        $this->tickets->count(Filter::any($criteria, $write));
        $this->tickets->with([new Load('comments', $load)])->findBy(Filter::related('comments', $load));
        $this->tickets->deleteBy($write);

        self::assertSame([
            'title' => 'alpha',
            'status' => ModelOrderStatus::Paid,
            'priority' => ModelOrderPriority::High,
            'vat' => ModelVatRate::Reduced,
        ], $data);
        self::assertSame([
            ['title' => 'beta', 'status' => ModelOrderStatus::New, 'priority' => ModelOrderPriority::Low],
            ['title' => 'gamma', 'status' => ModelOrderStatus::Paid, 'priority' => ModelOrderPriority::High],
        ], $rows);
        self::assertSame(
            ['title' => 'delta', 'status' => ModelOrderStatus::New, 'vat' => ModelVatRate::Standard],
            $created,
        );
        self::assertSame(['status' => ModelOrderStatus::New, 'priority' => ModelOrderPriority::Low], $patch);
        self::assertSame(['title' => 'epsilon', 'status' => ModelOrderStatus::Paid], $key);
        self::assertSame(['priority' => ModelOrderPriority::High], $upserted);
        self::assertSame(['vat' => ModelVatRate::Reduced], $onInsert);
        self::assertSame([
            'status IN' => [ModelOrderStatus::Paid, ModelOrderStatus::New],
            'priority' => ModelOrderPriority::Low,
            'category.status !=' => ModelOrderStatus::Paid,
        ], $criteria);
        self::assertSame(['status NOT IN' => [ModelOrderStatus::Paid], 'vat' => ModelVatRate::Reduced], $write);
        self::assertSame(['status' => ModelOrderStatus::Paid, 'priority IN' => [ModelOrderPriority::High]], $load);
    }

    public function testAFilterOfCasesGivesTheSameAnswerEveryTimeItIsUsed(): void
    {
        $this->seed();
        $filter = Filter::all(
            ['status IN' => [ModelOrderStatus::New, ModelOrderStatus::Paid]],
            Filter::any(['priority' => ModelOrderPriority::Low], ['vat' => ModelVatRate::Reduced]),
        );

        self::assertSame([1, 2, 4], $this->ids($filter));
        self::assertSame(3, $this->tickets->count($filter));
        self::assertSame([1, 2, 4], $this->ids($filter));
        self::assertSame(3, $this->tickets->deleteBy($filter));
        self::assertSame([], $this->ids($filter));
        self::assertSame([3], array_column($this->stored(), 'id'));
    }

    /** @return Mapping<EnumValueTicket> */
    private function ticketMapping(): Mapping
    {
        return Mapping::of(
            EnumValueTicket::class,
            table: 'tickets',
            types: ['vat' => Types::INTEGER],
            relations: [
                'category' => new BelongsTo(
                    fn (): Mapping => $this->categories,
                    'category_id',
                    static function (EnumValueTicket $ticket, ?object $category): EnumValueTicket {
                        $ticket->category = $category;

                        return $ticket;
                    },
                ),
                'comments' => new HasMany(
                    fn (): Mapping => $this->comments,
                    'ticket_id',
                    static function (EnumValueTicket $ticket, array $comments): EnumValueTicket {
                        $ticket->comments = $comments;

                        return $ticket;
                    },
                    ['id' => 'ASC'],
                ),
            ],
        );
    }

    /**
     * Four tickets, written as the scalars the cases stand for:
     *
     *     id  title  category        status  priority  vat  comments (status, priority)
     *     1   alpha  1 (paid, rank 1)  new     1         20   1 (paid, 2), 2 (new, 1)
     *     2   beta   1 (paid, rank 1)  paid    2         7    3 (new, 2)
     *     3   gamma  2 (new, rank 2)   paid    NULL      20   4 (paid, 1)
     *     4   delta  none              new     2         7    none
     */
    private function seed(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO categories (id, name, status, rank) VALUES (1, 'Bugs', 'paid', 1), (2, 'Ideas', 'new', 2)",
        );
        $this->connection->executeStatement(
            'INSERT INTO tickets (id, category_id, title, status, priority, vat) VALUES '
            . "(1, 1, 'alpha', 'new', 1, 20), (2, 1, 'beta', 'paid', 2, 7), "
            . "(3, 2, 'gamma', 'paid', NULL, 20), (4, NULL, 'delta', 'new', 2, 7)",
        );
        $this->connection->executeStatement(
            'INSERT INTO comments (id, ticket_id, status, priority) VALUES '
            . "(1, 1, 'paid', 2), (2, 1, 'new', 1), (3, 2, 'new', 2), (4, 3, 'paid', 1)",
        );
        $this->log->reset();
    }

    /**
     * The IDs of the tickets a read with the criteria finds, in their order.
     *
     * @param array<string, mixed>|Filter $criteria
     * @return list<int>
     */
    private function ids(array|Filter $criteria): array
    {
        return array_column($this->tickets->findBy($criteria, ['id' => 'ASC']), 'id');
    }

    /**
     * The tickets as the table stores them, read by SQL of the connection and not through the repository.
     *
     * @return list<array<string, mixed>>
     */
    private function stored(): array
    {
        return $this->raw('SELECT id, title, status, priority, vat FROM tickets ORDER BY id');
    }

    /**
     * The rows of a statement of the connection itself, which is kept out of the log.
     *
     * @return list<array<string, mixed>>
     */
    private function raw(string $sql): array
    {
        $logged = $this->log->queries;
        try {
            return $this->connection->fetchAllAssociative($sql);
        } finally {
            $this->log->queries = $logged;
        }
    }
}
