<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Database;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Solo\Repository\Filter;
use Solo\Repository\Load;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\RecordNotFoundException;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Relations\Relation;
use Solo\Repository\Repository;
use Solo\Repository\TransactionManager;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;
use Throwable;

/**
 * The syntax added in 1.8 on the servers: backed enums as bound values, create(), updateOrFail(),
 * findMany(), pluck(), value(), purgeAll(), Filter::all() of nothing, the list form of
 * Translations and the read shortcuts of the repository.
 */
final class SyntaxDatabaseTest extends DatabaseTestCase
{
    private const string ORDERS = 'repo_syntax_orders';
    private const string NOT_FOUND = 'No visible row of "repo_syntax_orders" has the requested ID.';
    private const string NO_FILTER = 'A write requires a nonempty filter; purgeAll() deletes every row, '
        . 'and other all-row writes are SQL.';

    /** Orders with a soft-delete column and their customer. */
    private Repository $orders;
    private Repository $customers;

    /** @var array{int, int} The customers of seedOrders(): Acme and Globex. */
    private array $customerIds;

    protected function setUp(): void
    {
        parent::setUp();

        $schema = new Schema();
        $customers = $schema->createTable('repo_syntax_customers');
        $customers->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $customers->setPrimaryKey(['id']);
        $customers->addColumn('name', Types::STRING, ['length' => 100]);
        $customers->addColumn('tier', Types::INTEGER, ['default' => 1]);
        $orders = $schema->createTable(self::ORDERS);
        $orders->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $orders->setPrimaryKey(['id']);
        $orders->addColumn('customer_id', Types::INTEGER, ['notnull' => false]);
        $orders->addColumn('number', Types::STRING, ['length' => 100]);
        $orders->addUniqueIndex(['number'], 'repo_syntax_orders_number_unique');
        $orders->addColumn('status', Types::STRING, ['length' => 20, 'default' => 'new']);
        $orders->addColumn('priority', Types::INTEGER, ['default' => 1]);
        $orders->addColumn('vat', Types::SMALLINT, ['notnull' => false]);
        $orders->addColumn('paid', Types::BOOLEAN, ['default' => false]);
        $orders->addColumn('total', Types::DECIMAL, ['precision' => 12, 'scale' => 2, 'default' => '0.00']);
        $orders->addColumn('placed_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $orders->addColumn('deleted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $orders->addForeignKeyConstraint(
            'repo_syntax_customers',
            ['customer_id'],
            ['id'],
            [],
            'repo_syntax_orders_customer_fk',
        );
        $this->createSchema($schema);

        $this->customers = new Repository($this->connection, $this->customerMapping());
        $this->orders = new Repository($this->connection, $this->orderMapping());
        $this->log->reset();
    }

    public function testInsertsBindBackedEnumsAsTheirBackingValues(): void
    {
        self::assertSame(1, $this->orders->insert([
            'number' => 'a-insert',
            'status' => SyntaxStatus::Paid,
            'priority' => SyntaxPriority::High,
            'vat' => SyntaxNumber::Twenty,
            'paid' => SyntaxFlag::On,
            'total' => SyntaxNumber::Half,
        ]));
        $id = $this->orders->insertGetId([
            'number' => 'b-insert-get-id',
            'status' => SyntaxStatus::Shipped,
            'priority' => SyntaxPriority::Urgent,
            'vat' => SyntaxNumber::Seven,
            // A string-backed "1" in a boolean column and an int-backed 3 in a decimal one.
            'paid' => SyntaxNumber::One,
            'total' => SyntaxPriority::Urgent,
        ]);
        self::assertSame(2, $this->orders->insertMany([
            [
                'number' => 'c-insert-many',
                'status' => SyntaxStatus::New,
                'priority' => SyntaxPriority::Low,
                'vat' => SyntaxNumber::Seven,
                'paid' => SyntaxFlag::Off,
                'total' => SyntaxNumber::Twenty,
            ],
            // Cases and plain values share one statement.
            [
                'number' => 'd-insert-many',
                'status' => 'paid',
                'priority' => SyntaxPriority::High,
                'vat' => 20,
                'paid' => SyntaxNumber::Zero,
                'total' => SyntaxNumber::Seven,
            ],
        ]));
        $created = $this->orders->create([
            'number' => 'e-create',
            'status' => SyntaxStatus::Paid,
            'priority' => SyntaxPriority::Urgent,
            'vat' => SyntaxNumber::Twenty,
            'paid' => SyntaxFlag::On,
            'total' => SyntaxNumber::Half,
        ]);

        self::assertSame(
            ['number' => 'e-create', 'status' => 'paid', 'priority' => 3, 'vat' => 20, 'paid' => true, 'total' => '12.50'],
            self::fields($created, 'number', 'status', 'priority', 'vat', 'paid', 'total'),
        );
        self::assertSame('b-insert-get-id', $this->orders->find($id)->number);
        self::assertSame([
            ['number' => 'a-insert', 'status' => 'paid', 'priority' => 2, 'vat' => 20, 'paid' => true, 'total' => '12.50'],
            ['number' => 'b-insert-get-id', 'status' => 'shipped', 'priority' => 3, 'vat' => 7, 'paid' => true, 'total' => '3.00'],
            ['number' => 'c-insert-many', 'status' => 'new', 'priority' => 1, 'vat' => 7, 'paid' => false, 'total' => '20.00'],
            ['number' => 'd-insert-many', 'status' => 'paid', 'priority' => 2, 'vat' => 20, 'paid' => false, 'total' => '7.00'],
            ['number' => 'e-create', 'status' => 'paid', 'priority' => 3, 'vat' => 20, 'paid' => true, 'total' => '12.50'],
        ], $this->orders->rows(
            ['number', 'status', 'priority', 'vat', 'paid', 'total'],
            orderBy: ['number' => 'ASC'],
        ));
    }

    public function testUpdatesBindBackedEnumsAsTheirBackingValuesInThePatchAndTheCriteria(): void
    {
        $ids = $this->seedOrders();

        self::assertSame(1, $this->orders->update($ids['A-1'], [
            'status' => SyntaxStatus::Shipped,
            'priority' => SyntaxPriority::High,
            'vat' => SyntaxNumber::Twenty,
            'paid' => SyntaxFlag::On,
            'total' => SyntaxNumber::Half,
        ]));
        self::assertSame(1, $this->orders->updateBy(
            ['status' => SyntaxStatus::Paid, 'priority IN' => [SyntaxPriority::Low], 'paid' => SyntaxFlag::Off],
            ['status' => SyntaxStatus::New, 'paid' => SyntaxNumber::One, 'total' => SyntaxPriority::Urgent],
        ));
        // A-2 holds vat 20 and A-3 the total 3.00; both rows change.
        self::assertSame(2, $this->orders->updateBy(
            Filter::all(
                ['number IN' => ['A-2', 'A-3']],
                Filter::any(['vat' => SyntaxNumber::Twenty], ['total' => SyntaxPriority::Urgent]),
            ),
            ['vat' => SyntaxNumber::Zero],
        ));
        $updated = $this->orders->updateOrFail($ids['A-3'], [
            'status' => SyntaxStatus::Paid,
            'priority' => SyntaxPriority::Low,
            'paid' => SyntaxNumber::Zero,
            'total' => SyntaxNumber::Twenty,
        ]);

        self::assertSame(
            ['number' => 'A-3', 'status' => 'paid', 'priority' => 1, 'vat' => 0, 'paid' => false, 'total' => '20.00'],
            self::fields($updated, 'number', 'status', 'priority', 'vat', 'paid', 'total'),
        );
        self::assertSame([
            ['number' => 'A-1', 'status' => 'shipped', 'priority' => 2, 'vat' => 20, 'paid' => true, 'total' => '12.50'],
            ['number' => 'A-2', 'status' => 'paid', 'priority' => 2, 'vat' => 0, 'paid' => true, 'total' => '120.50'],
            ['number' => 'A-3', 'status' => 'paid', 'priority' => 1, 'vat' => 0, 'paid' => false, 'total' => '20.00'],
            ['number' => 'A-4', 'status' => 'new', 'priority' => 1, 'vat' => 20, 'paid' => true, 'total' => '3.00'],
        ], $this->orders->rows(
            ['number', 'status', 'priority', 'vat', 'paid', 'total'],
            orderBy: ['number' => 'ASC'],
        ));
    }

    public function testDeletesFilterByBackedEnums(): void
    {
        $ids = $this->seedOrders();

        // A-1 is the unpaid new order; it is soft-deleted.
        self::assertSame(1, $this->orders->deleteBy(['paid' => SyntaxFlag::Off, 'status' => SyntaxStatus::New]));
        self::assertNull($this->orders->find($ids['A-1']));
        // A purge sees the deleted row too: A-1 and A-4 have priority 1.
        self::assertSame(2, $this->orders->purgeBy(['priority NOT IN' => [SyntaxPriority::High, SyntaxPriority::Urgent]]));
        self::assertSame(1, $this->orders->purgeBy(Filter::not(['status' => SyntaxStatus::Shipped])));

        self::assertSame(['A-3'], $this->orders->withVisibility(Visibility::All)->pluck('number'));
    }

    /** @param array<string, mixed>|Filter $criteria @param list<string> $expected */
    #[DataProvider('enumCriteria')]
    public function testCriteriaCompareBackedEnumsAsTheirBackingValues(array|Filter $criteria, array $expected): void
    {
        $this->seedOrders();
        $this->log->reset();

        self::assertSame($expected, $this->orders->pluck('number', $criteria, ['number' => 'ASC']));
        self::assertSame(count($expected), $this->orders->count($criteria));
        self::assertSame($expected !== [], $this->orders->exists($criteria));
        self::assertSame($expected[0] ?? null, $this->orders->findOneBy($criteria, ['number' => 'ASC'])?->number);
        foreach ($this->log->queries as $query) {
            foreach ($query['params'] as $parameter) {
                self::assertIsNotObject($parameter);
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>|Filter, list<string>}> */
    public static function enumCriteria(): iterable
    {
        yield 'string column equals' => [['status' => SyntaxStatus::Paid], ['A-2', 'A-4']];
        yield 'string column differs' => [['status !=' => SyntaxStatus::Paid], ['A-1', 'A-3']];
        yield 'string column in a list' => [
            ['status IN' => [SyntaxStatus::New, SyntaxStatus::Shipped]],
            ['A-1', 'A-3'],
        ];
        yield 'string column not in a list' => [
            ['status NOT IN' => [SyntaxStatus::New, SyntaxStatus::Shipped]],
            ['A-2', 'A-4'],
        ];
        yield 'string column like' => [['status LIKE' => SyntaxStatus::Paid], ['A-2', 'A-4']];
        yield 'string column not like' => [['status NOT LIKE' => SyntaxStatus::Paid], ['A-1', 'A-3']];
        yield 'integer column equals' => [['priority' => SyntaxPriority::High], ['A-2']];
        yield 'integer column less than' => [['priority <' => SyntaxPriority::High], ['A-1', 'A-4']];
        yield 'integer column at least' => [['priority >=' => SyntaxPriority::High], ['A-2', 'A-3']];
        yield 'integer column in a list' => [
            ['priority IN' => [SyntaxPriority::Low, SyntaxPriority::Urgent]],
            ['A-1', 'A-3', 'A-4'],
        ];
        yield 'integer column not in a list of a case and a plain value' => [
            ['priority NOT IN' => [SyntaxPriority::Low, 3]],
            ['A-2'],
        ];
        yield 'smallint column equals a numeric string case' => [['vat' => SyntaxNumber::Twenty], ['A-2', 'A-4']];
        yield 'smallint column greater than a numeric string case' => [
            ['vat >' => SyntaxNumber::Seven],
            ['A-2', 'A-4'],
        ];
        yield 'smallint column in a list of numeric string cases' => [
            ['vat IN' => [SyntaxNumber::Seven, SyntaxNumber::Zero]],
            ['A-1'],
        ];
        yield 'smallint column not in a list leaves NULL out' => [['vat NOT IN' => [SyntaxNumber::Twenty]], ['A-1']];
        yield 'boolean column equals an int-backed case' => [['paid' => SyntaxFlag::On], ['A-2', 'A-3']];
        yield 'boolean column equals a string-backed case' => [['paid' => SyntaxNumber::Zero], ['A-1', 'A-4']];
        yield 'boolean column differs' => [['paid !=' => SyntaxFlag::On], ['A-1', 'A-4']];
        yield 'boolean column in a list' => [['paid IN' => [SyntaxFlag::On]], ['A-2', 'A-3']];
        yield 'boolean column in a list of both values' => [
            ['paid IN' => [SyntaxFlag::On, SyntaxNumber::Zero]],
            ['A-1', 'A-2', 'A-3', 'A-4'],
        ];
        yield 'boolean column not in a list' => [['paid NOT IN' => [SyntaxNumber::One]], ['A-1', 'A-4']];
        yield 'decimal column equals a fraction' => [['total' => SyntaxNumber::Half], ['A-4']];
        yield 'decimal column equals an int-backed case' => [['total' => SyntaxPriority::Urgent], ['A-3']];
        yield 'decimal column compares numerically' => [['total <' => SyntaxNumber::Twenty], ['A-1', 'A-3', 'A-4']];
        yield 'decimal column greater than' => [['total >' => SyntaxNumber::Seven], ['A-2', 'A-4']];
        yield 'decimal column in a list' => [
            ['total IN' => [SyntaxNumber::Seven, SyntaxNumber::Half, SyntaxPriority::Urgent]],
            ['A-1', 'A-3', 'A-4'],
        ];
        yield 'every column type at once' => [
            [
                'status' => SyntaxStatus::Paid,
                'priority' => SyntaxPriority::Low,
                'vat' => SyntaxNumber::Twenty,
                'paid' => SyntaxFlag::Off,
                'total' => SyntaxNumber::Half,
            ],
            ['A-4'],
        ];
        yield 'no row holds the case' => [['status' => SyntaxStatus::New, 'priority' => SyntaxPriority::Urgent], []];
        yield 'filter groups' => [
            Filter::any(
                ['status' => SyntaxStatus::New],
                Filter::all(['priority' => SyntaxPriority::High], ['paid' => SyntaxFlag::On]),
            ),
            ['A-1', 'A-2'],
        ];
        yield 'negated filter' => [Filter::not(['status IN' => [SyntaxStatus::Paid]]), ['A-1', 'A-3']];
        yield 'related filter' => [Filter::related('customer', ['tier' => SyntaxPriority::High]), ['A-2', 'A-4']];
        yield 'related filter with a list' => [
            Filter::related('customer', ['tier IN' => [SyntaxPriority::Low, SyntaxPriority::Urgent]]),
            ['A-1'],
        ];
        yield 'criteria path' => [['customer.tier' => SyntaxPriority::High], ['A-2', 'A-4']];
        yield 'criteria path with a comparison and a base field' => [
            ['customer.tier >' => SyntaxPriority::Low, 'status' => SyntaxStatus::Paid, 'paid' => SyntaxFlag::Off],
            ['A-4'],
        ];
    }

    public function testLoadCriteriaCompareBackedEnumsAsTheirBackingValues(): void
    {
        $this->seedOrders();
        $customers = new Repository($this->connection, $this->customerMapping([
            'orders' => new HasMany(fn(): Mapping => $this->orderMapping(), 'customer_id', self::assign('orders')),
        ]));

        $loaded = $customers->with([new Load(
            'orders',
            criteria: ['status' => SyntaxStatus::Paid, 'priority IN' => [SyntaxPriority::Low, SyntaxPriority::High]],
            orderBy: ['number' => 'DESC'],
        )])->findBy(orderBy: ['name' => 'ASC']);

        self::assertSame(['Acme', 'Globex'], array_column($loaded, 'name'));
        self::assertSame([], $loaded[0]->orders);
        self::assertSame(['A-4', 'A-2'], array_column($loaded[1]->orders, 'number'));
    }

    public function testBackingValueTheColumnTypeRejectsIsRefusedBeforeAnyStatement(): void
    {
        $integer = 'Field "vat" requires an integer or a canonical decimal string.';

        self::assertThrows(InvalidArgumentException::class, $integer, fn() => $this->orders->insert([
            'number' => 'fraction',
            'vat' => SyntaxNumber::Half,
        ]));
        self::assertThrows(
            InvalidArgumentException::class,
            $integer,
            fn() => $this->orders->count(['vat IN' => [SyntaxNumber::Seven, SyntaxNumber::Half]]),
        );
        self::assertThrows(
            InvalidArgumentException::class,
            'Field "priority" requires an integer or a canonical decimal string.',
            fn() => $this->orders->updateBy(['priority' => SyntaxStatus::Paid], ['status' => SyntaxStatus::Paid]),
        );
        self::assertThrows(
            InvalidArgumentException::class,
            'Field "paid" requires a boolean, 0 or 1.',
            fn() => $this->orders->upsert(['number' => 'flag'], ['paid' => SyntaxPriority::High]),
        );

        self::assertSame([], $this->log->queries);
    }

    public function testUpsertBindsBackedEnumsInTheKeyTheDataAndTheInsertOnlyValues(): void
    {
        $schema = new Schema();
        $rates = $schema->createTable('repo_syntax_rates');
        $rates->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $rates->setPrimaryKey(['id']);
        $rates->addColumn('status', Types::STRING, ['length' => 20]);
        $rates->addColumn('priority', Types::INTEGER);
        $rates->addUniqueIndex(['status', 'priority'], 'repo_syntax_rates_key_unique');
        $rates->addColumn('vat', Types::SMALLINT, ['notnull' => false]);
        $rates->addColumn('paid', Types::BOOLEAN, ['notnull' => false]);
        $rates->addColumn('total', Types::DECIMAL, ['precision' => 12, 'scale' => 2, 'notnull' => false]);
        $this->createSchema($schema);
        $repository = new Repository($this->connection, new Mapping(
            table: 'repo_syntax_rates',
            columns: [
                'id' => Types::INTEGER,
                'status' => Types::STRING,
                'priority' => Types::INTEGER,
                'vat' => Types::SMALLINT,
                'paid' => Types::BOOLEAN,
                'total' => Types::DECIMAL,
            ],
            hydrate: static fn(array $row): object => (object) $row,
        ));
        $key = ['status' => SyntaxStatus::Paid, 'priority' => SyntaxPriority::High];
        $columns = ['status', 'priority', 'vat', 'paid', 'total'];
        $this->log->reset();

        $repository->upsert($key, ['total' => SyntaxNumber::Half, 'paid' => SyntaxFlag::On], ['vat' => SyntaxNumber::Twenty]);
        self::assertSame(
            [['status' => 'paid', 'priority' => 2, 'vat' => 20, 'paid' => true, 'total' => '12.50']],
            $repository->rows($columns),
        );

        // The row of the key takes the data; the insert-only value stays as it was inserted.
        $repository->upsert(
            $key,
            ['total' => SyntaxPriority::Urgent, 'paid' => SyntaxNumber::Zero],
            ['vat' => SyntaxNumber::Seven],
        );
        self::assertSame(
            [['status' => 'paid', 'priority' => 2, 'vat' => 20, 'paid' => false, 'total' => '3.00']],
            $repository->rows($columns),
        );

        // Another case of the key is another row.
        $repository->upsert(
            ['status' => SyntaxStatus::New, 'priority' => SyntaxPriority::High],
            ['total' => SyntaxNumber::Seven],
            ['vat' => SyntaxNumber::Seven, 'paid' => SyntaxFlag::On],
        );
        self::assertSame([
            ['status' => 'new', 'priority' => 2, 'vat' => 7, 'paid' => true, 'total' => '7.00'],
            ['status' => 'paid', 'priority' => 2, 'vat' => 20, 'paid' => false, 'total' => '3.00'],
        ], $repository->rows($columns, orderBy: ['status' => 'ASC']));

        $upserts = array_values(array_filter(
            $this->log->queries,
            static fn(array $query): bool => str_starts_with($query['sql'], 'INSERT'),
        ));
        self::assertCount(3, $upserts);
        if ($this->isMySQL()) {
            // MySQL and MariaDB bind the data again for the update.
            self::assertStringContainsString(' ON DUPLICATE KEY UPDATE ', $upserts[0]['sql']);
            self::assertSame([7, 7, 6], array_map(static fn(array $query): int => count($query['params']), $upserts));
        } else {
            self::assertStringContainsString(' ON CONFLICT ("status", "priority") DO UPDATE SET ', $upserts[0]['sql']);
            self::assertSame([5, 5, 5], array_map(static fn(array $query): int => count($query['params']), $upserts));
        }
        foreach ($upserts as $upsert) {
            foreach ($upsert['params'] as $parameter) {
                self::assertIsNotObject($parameter);
            }
        }
    }

    public function testModelOfBackedEnumsWritesAndReadsItsCasesWithoutBackingValues(): void
    {
        $repository = new Repository($this->connection, Mapping::of(
            SyntaxOrder::class,
            self::ORDERS,
            types: [
                'vat' => Types::SMALLINT,
                'total' => Types::DECIMAL,
            ],
            softDeleteColumn: 'deleted_at',
        ));

        $created = $repository->create([
            'number' => 'M-1',
            'status' => SyntaxStatus::Paid,
            'priority' => SyntaxPriority::High,
            'vat' => SyntaxNumber::Twenty,
            'total' => SyntaxNumber::Half,
        ]);
        $default = $repository->create(['number' => 'M-2']);

        self::assertInstanceOf(SyntaxOrder::class, $created);
        self::assertSame(SyntaxStatus::Paid, $created->status);
        self::assertSame(SyntaxPriority::High, $created->priority);
        self::assertSame(SyntaxNumber::Twenty, $created->vat);
        self::assertSame('12.50', $created->total);
        self::assertFalse($created->paid);
        // The defaults of the columns are cases too.
        self::assertSame(SyntaxStatus::New, $default->status);
        self::assertSame(SyntaxPriority::Low, $default->priority);
        self::assertNull($default->vat);

        $updated = $repository->updateOrFail($default->id, [
            'status' => $created->status,
            'priority' => SyntaxPriority::Urgent,
            'vat' => SyntaxNumber::Seven,
        ]);
        self::assertSame(
            [SyntaxStatus::Paid, SyntaxPriority::Urgent, SyntaxNumber::Seven],
            [$updated->status, $updated->priority, $updated->vat],
        );
        self::assertSame($created->id, $repository->findOneBy([
            'status' => $created->status,
            'priority' => $created->priority,
            'vat' => $created->vat,
        ])?->id);
        $found = $repository->findMany([$default->id, $created->id]);
        self::assertSame([$created->id, $default->id], array_keys($found));
        self::assertSame(SyntaxPriority::Urgent, $found[$default->id]->priority);
        self::assertSame(
            ['M-1', 'M-2'],
            $repository->pluck('number', ['status IN' => SyntaxStatus::cases()], ['number' => 'ASC']),
        );
    }

    public function testCreateReturnsTheRowWithItsGeneratedIdAndTheDefaultsOfItsColumns(): void
    {
        $first = $this->orders->create(['number' => 'C-1']);

        self::assertIsInt($first->id);
        self::assertGreaterThan(0, $first->id);
        self::assertSame([
            'id' => $first->id,
            'customer_id' => null,
            'number' => 'C-1',
            'status' => 'new',
            'priority' => 1,
            'vat' => null,
            'paid' => false,
            'total' => '0.00',
            'placed_at' => null,
            'deleted_at' => null,
        ], get_object_vars($first));
        self::assertCount(2, $this->log->queries);
        self::assertStringStartsWith('INSERT', $this->log->queries[0]['sql']);
        // PostgreSQL returns the generated ID from the INSERT; MySQL and MariaDB report the last one.
        self::assertSame($this->isPostgreSQL(), str_contains($this->log->queries[0]['sql'], ' RETURNING '));
        self::assertStringStartsWith('SELECT', $this->log->queries[1]['sql']);

        $second = $this->orders->create(['number' => 'C-2', 'total' => '5.5', 'paid' => true]);
        self::assertSame($first->id + 1, $second->id);
        self::assertSame(['C-2', '5.50', true], [$second->number, $second->total, $second->paid]);
        self::assertSame([$first->id, $second->id], $this->orders->pluck('id', orderBy: ['id' => 'ASC']));
    }

    public function testCreateReturnsARowInsertedAsSoftDeleted(): void
    {
        $created = $this->orders->create([
            'number' => 'C-deleted',
            'deleted_at' => new DateTimeImmutable('2026-01-02 03:04:05'),
        ]);

        self::assertSame('C-deleted', $created->number);
        self::assertInstanceOf(DateTimeImmutable::class, $created->deleted_at);
        self::assertSame('2026-01-02 03:04:05', $created->deleted_at->format('Y-m-d H:i:s'));
        self::assertNull($this->orders->find($created->id));
        self::assertSame('C-deleted', $this->orders->withVisibility(Visibility::Deleted)->find($created->id)?->number);
    }

    public function testCreateWithAnExplicitIdInsertsWithoutAskingForAGeneratedOne(): void
    {
        $created = $this->orders->create(['id' => '500', 'number' => 'C-explicit']);

        self::assertSame(500, $created->id);
        self::assertSame('C-explicit', $created->number);
        self::assertCount(2, $this->log->queries);
        self::assertStringNotContainsString('RETURNING', $this->log->queries[0]['sql']);
        self::assertThrows(
            UniqueConstraintViolationException::class,
            null,
            fn() => $this->orders->create(['id' => 500, 'number' => 'C-again']),
        );
        self::assertSame(['C-explicit'], $this->orders->pluck('number'));
    }

    public function testCreateReportsARowRemovedBeforeItIsReadAsNotFound(): void
    {
        $other = $this->otherConnection();
        // Another session removes the committed row between the INSERT and the SELECT.
        $this->log->beforeStatement = static function (string $sql) use ($other): void {
            if (str_starts_with($sql, 'SELECT')) {
                $other->executeStatement('DELETE FROM repo_syntax_orders');
            }
        };

        try {
            $exception = self::assertThrows(
                RecordNotFoundException::class,
                self::NOT_FOUND,
                fn() => $this->orders->create(['number' => 'C-vanishing']),
            );
        } finally {
            $this->log->beforeStatement = null;
        }

        self::assertInstanceOf(RecordNotFoundException::class, $exception);
        self::assertSame(self::ORDERS, $exception->table);
        self::assertIsInt($exception->id);
        self::assertGreaterThan(0, $exception->id);
        self::assertCount(2, $this->log->queries);
        self::assertSame(0, $this->orders->withVisibility(Visibility::All)->count());
    }

    public function testCreateRefusesAMappingThatCannotReadTheRowBackBeforeInserting(): void
    {
        $columns = ['id' => Types::INTEGER, 'number' => Types::STRING];
        $rowsOnly = new Repository($this->connection, new Mapping(self::ORDERS, $columns));
        $keyless = new Repository($this->connection, new Mapping(
            self::ORDERS,
            $columns,
            static fn(array $row): object => (object) $row,
            primaryKey: null,
        ));

        self::assertThrows(
            LogicException::class,
            'create() requires a hydrator; mapping "repo_syntax_orders" has none.',
            static fn() => $rowsOnly->create(['number' => 'C-rows-only']),
        );
        self::assertThrows(
            LogicException::class,
            'create() requires a primary key; mapping "repo_syntax_orders" has none.',
            static fn() => $keyless->create(['number' => 'C-keyless']),
        );

        self::assertSame([], $this->log->queries);
        self::assertSame(0, $this->orders->withVisibility(Visibility::All)->count());
    }

    public function testCreateReadsStringKeyedRowsBackWithTheirDefaults(): void
    {
        $codes = $this->codes();
        $this->log->reset();

        $alpha = $codes->create(['code' => 'alpha']);
        // An integer ID of a string key is stored, and read back, as a string.
        $number = $codes->create(['code' => 42, 'label' => 'Number']);

        self::assertSame(['code' => 'alpha', 'label' => 'unnamed'], get_object_vars($alpha));
        self::assertSame(['code' => '42', 'label' => 'Number'], get_object_vars($number));
        self::assertCount(4, $this->log->queries);
        self::assertStringNotContainsString('RETURNING', $this->log->queries[0]['sql']);
        self::assertThrows(
            InvalidArgumentException::class,
            'An explicit primary key is required by this mapping.',
            static fn() => $codes->create(['label' => 'keyless']),
        );
        self::assertThrows(
            UniqueConstraintViolationException::class,
            null,
            static fn() => $codes->create(['code' => 'alpha', 'label' => 'again']),
        );
        self::assertSame(2, $codes->count());
    }

    public function testCreateOfARowTheServerRejectsInsertsNothingAndReadsNothing(): void
    {
        self::assertThrows(
            NotNullConstraintViolationException::class,
            null,
            fn() => $this->orders->create(['status' => SyntaxStatus::Paid]),
        );

        self::assertCount(1, $this->log->queries);
        self::assertSame(0, $this->orders->withVisibility(Visibility::All)->count());
    }

    public function testUpdateOrFailReturnsTheModelWhenThePatchChangesNothing(): void
    {
        $id = $this->orders->insertGetId(['number' => 'U-1', 'status' => 'paid', 'total' => '4.20']);
        $patch = ['status' => SyntaxStatus::Paid, 'total' => '4.20'];

        // MySQL and MariaDB count the rows a statement changes, PostgreSQL the rows it matches.
        self::assertSame($this->isMySQL() ? 0 : 1, $this->orders->update($id, $patch));
        $this->log->reset();

        $unchanged = $this->orders->updateOrFail($id, $patch);

        self::assertSame(
            ['id' => $id, 'number' => 'U-1', 'status' => 'paid', 'total' => '4.20'],
            self::fields($unchanged, 'id', 'number', 'status', 'total'),
        );
        self::assertCount(2, $this->log->queries);
        self::assertStringStartsWith('UPDATE', $this->log->queries[0]['sql']);
        self::assertStringStartsWith('SELECT', $this->log->queries[1]['sql']);

        // The ID may come as a string, and the model is read after the update.
        $changed = $this->orders->updateOrFail((string) $id, ['total' => '3.5', 'vat' => null, 'paid' => true]);
        self::assertSame(
            ['id' => $id, 'vat' => null, 'paid' => true, 'total' => '3.50'],
            self::fields($changed, 'id', 'vat', 'paid', 'total'),
        );

        $this->log->reset();
        $read = $this->orders->updateOrFail($id, []);
        self::assertSame('3.50', $read->total);
        self::assertCount(1, $this->log->queries);
        self::assertStringStartsWith('SELECT', $this->log->queries[0]['sql']);
    }

    public function testUpdateOrFailInsideATransactionReturnsTheRowItUpdated(): void
    {
        $id = $this->orders->insertGetId(['number' => 'U-tx', 'status' => 'new']);

        $this->connection->beginTransaction();
        try {
            $updated = $this->orders->updateOrFail($id, ['status' => SyntaxStatus::Shipped]);
            self::assertSame('shipped', $updated->status);
        } finally {
            $this->connection->rollBack();
        }

        self::assertSame('new', $this->orders->findOrFail($id)->status);
    }

    public function testUpdateOrFailReportsAMissingASoftDeletedAndARejectedIdAsNotFound(): void
    {
        $id = $this->orders->insertGetId(['number' => 'U-2']);
        $deletedId = $this->orders->insertGetId(['number' => 'U-deleted']);
        self::assertSame(1, $this->orders->delete($deletedId));
        $missingId = $deletedId + 1000;

        $missing = self::assertThrows(
            RecordNotFoundException::class,
            self::NOT_FOUND,
            fn() => $this->orders->updateOrFail($missingId, ['status' => 'paid']),
        );
        self::assertInstanceOf(RecordNotFoundException::class, $missing);
        self::assertSame([self::ORDERS, $missingId], [$missing->table, $missing->id]);

        $deleted = self::assertThrows(
            RecordNotFoundException::class,
            self::NOT_FOUND,
            fn() => $this->orders->updateOrFail($deletedId, ['status' => 'paid']),
        );
        self::assertInstanceOf(RecordNotFoundException::class, $deleted);
        self::assertSame($deletedId, $deleted->id);
        // The update runs over the active rows: the deleted one keeps its status.
        self::assertSame('new', $this->orders->withVisibility(Visibility::Deleted)->value('status', ['id' => $deletedId]));

        // Not found as well, when no active row has the ID and the patch is empty.
        self::assertThrows(
            RecordNotFoundException::class,
            self::NOT_FOUND,
            fn() => $this->orders->updateOrFail($missingId, []),
        );

        $this->log->reset();
        $rejected = self::assertThrows(
            RecordNotFoundException::class,
            self::NOT_FOUND,
            fn() => $this->orders->updateOrFail('007', ['status' => 'paid']),
        );
        self::assertInstanceOf(RecordNotFoundException::class, $rejected);
        self::assertSame('007', $rejected->id);
        self::assertSame([], $this->log->queries);

        // The patch is checked before the ID: a mistyped column is the caller's error, not a 404.
        self::assertThrows(
            InvalidArgumentException::class,
            'Unknown mapped column "numbre" of "repo_syntax_orders"; did you mean "number"?',
            fn() => $this->orders->updateOrFail($missingId, ['numbre' => 'U-3']),
        );
        self::assertThrows(
            InvalidArgumentException::class,
            'Field "priority" requires an integer or a canonical decimal string.',
            fn() => $this->orders->updateOrFail('007', ['priority' => 'high']),
        );
        self::assertSame([], $this->log->queries);
        self::assertSame('U-2', $this->orders->findOrFail($id)->number);
    }

    public function testFindManyReadsMoreIdsThanOneStatementHoldsInAscendingKeyOrder(): void
    {
        $limited = new Repository($this->connection, $this->orderMapping(), parameterLimit: 10);
        $rows = [];
        for ($index = 1; $index <= 25; $index++) {
            $rows[] = ['number' => sprintf('F-%02d', $index)];
        }
        self::assertSame(25, $this->orders->insertMany($rows));
        $ids = $this->orders->pluck('id', orderBy: ['id' => 'ASC']);
        self::assertCount(25, $ids);
        $deletedId = $ids[11];
        self::assertSame(1, $this->orders->delete($deletedId));
        $visible = array_values(array_diff($ids, [$deletedId]));
        // Descending, with two IDs no row has, one of them a string, and repeated IDs in both forms.
        $asked = [...array_reverse($ids), $ids[24] + 1000, (string) ($ids[24] + 2000), $ids[3], (string) $ids[4]];
        $this->log->reset();

        $found = $limited->findMany($asked);

        self::assertSame($visible, array_keys($found));
        foreach ($found as $id => $order) {
            self::assertSame($id, $order->id);
        }
        self::assertSame('F-01', $found[$ids[0]]->number);
        self::assertSame('F-25', $found[$ids[24]]->number);
        // 27 distinct IDs in statements of at most ten keys, each asking for ascending keys.
        $selects = $this->log->selects();
        self::assertCount(count($this->log->queries), $selects);
        self::assertSame([10, 10, 7], array_map(static fn(array $query): int => count($query['params']), $selects));
        self::assertSame($ids[0], array_values($selects[0]['params'])[0]);
        self::assertSame($ids[10], array_values($selects[1]['params'])[0]);

        self::assertSame($ids, array_keys($limited->withVisibility(Visibility::All)->findMany($asked)));
        self::assertSame([$deletedId], array_keys($limited->withVisibility(Visibility::Deleted)->findMany($asked)));
        self::assertSame([], $limited->findMany([$ids[24] + 1000, $deletedId]));
    }

    public function testFindManyReadsFiveThousandKeysPerStatement(): void
    {
        $rows = [];
        for ($index = 0; $index < 5003; $index++) {
            $rows[] = ['number' => 'bulk-' . $index];
        }
        self::assertSame(5003, $this->orders->insertMany($rows, batchSize: 5003));
        $ids = $this->orders->pluck('id', orderBy: ['id' => 'ASC']);
        $asked = $ids;
        // The order asked for is not the order answered.
        [$asked[0], $asked[5002]] = [$asked[5002], $asked[0]];
        $this->log->reset();

        $found = $this->orders->findMany($asked);

        self::assertCount(5003, $found);
        self::assertSame($ids, array_keys($found));
        self::assertSame('bulk-0', $found[$ids[0]]->number);
        self::assertSame('bulk-5002', $found[$ids[5002]]->number);
        self::assertSame(
            [5000, 3],
            array_map(static fn(array $query): int => count($query['params']), $this->log->queries),
        );
    }

    public function testFindManyLoadsARelationOnceForTheRecordsOfAllItsStatements(): void
    {
        $acme = $this->customers->insertGetId(['name' => 'Acme']);
        $globex = $this->customers->insertGetId(['name' => 'Globex', 'tier' => 2]);
        $rows = [];
        for ($index = 1; $index <= 25; $index++) {
            $rows[] = ['number' => sprintf('R-%02d', $index), 'customer_id' => $index % 2 === 1 ? $acme : $globex];
        }
        $rows[] = ['number' => 'R-26', 'customer_id' => null];
        $this->orders->insertMany($rows);
        $ids = $this->orders->pluck('id', orderBy: ['number' => 'ASC']);
        $limited = new Repository($this->connection, $this->orderMapping(), parameterLimit: 10);
        $this->log->reset();

        $found = $limited->with(['customer'])->findMany($ids);

        self::assertCount(26, $found);
        self::assertSame('Acme', $found[$ids[0]]->customer->name);
        self::assertSame('Globex', $found[$ids[1]]->customer->name);
        self::assertSame(2, $found[$ids[1]]->customer->tier);
        self::assertNull($found[$ids[25]]->customer);
        // Three statements of orders, and one of the two customers for all of them: orders read by
        // different statements share the customer they belong to.
        self::assertCount(4, $this->log->selects());
        self::assertSame($found[$ids[0]]->customer, $found[$ids[24]]->customer);
        self::assertSame($found[$ids[1]]->customer, $found[$ids[23]]->customer);

        // The relations are checked even when no ID is asked for, and nothing is read.
        $this->log->reset();
        self::assertSame([], $limited->with(['customer'])->findMany([]));
        self::assertThrows(
            InvalidArgumentException::class,
            'Unknown mapped relation "customers" of "repo_syntax_orders"; did you mean "customer"?',
            static fn() => $limited->with(['customers'])->findMany([]),
        );
        self::assertSame([], $this->log->queries);
    }

    public function testFindManyKeysBigintRowsByIntegersWithoutLosingDigits(): void
    {
        $schema = new Schema();
        $ledgers = $schema->createTable('repo_syntax_ledgers');
        $ledgers->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
        $ledgers->setPrimaryKey(['id']);
        $ledgers->addColumn('label', Types::STRING, ['length' => 40, 'default' => 'unnamed']);
        $this->createSchema($schema);
        $repository = new Repository($this->connection, new Mapping(
            table: 'repo_syntax_ledgers',
            columns: ['id' => Types::BIGINT, 'label' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
        ));

        $generated = $repository->create([]);
        self::assertIsInt($generated->id);
        self::assertSame('unnamed', $generated->label);
        // Neighbours beyond 2^53, which a float cannot tell apart, and the last ID of the column.
        $even = 9007199254740992;
        $odd = 9007199254740993;
        $beforeLast = PHP_INT_MAX - 1;
        self::assertSame($odd, $repository->create(['id' => $odd, 'label' => 'odd'])->id);
        self::assertSame($even, $repository->create(['id' => (string) $even, 'label' => 'even'])->id);
        self::assertSame($beforeLast, $repository->create(['id' => $beforeLast, 'label' => 'before last'])->id);
        self::assertSame(-5, $repository->create(['id' => -5, 'label' => 'negative'])->id);
        self::assertSame(PHP_INT_MAX, $repository->create(['id' => (string) PHP_INT_MAX, 'label' => 'last'])->id);

        $found = $repository->findMany([(string) PHP_INT_MAX, $odd, $generated->id, -5, '-5', PHP_INT_MAX]);
        self::assertSame([-5, $generated->id, $odd, PHP_INT_MAX], array_keys($found));
        self::assertSame(
            ['negative', 'unnamed', 'odd', 'last'],
            array_column(array_values($found), 'label'),
        );
        self::assertSame([$even], array_keys($repository->findMany([(string) $even])));
        self::assertSame('before last', $repository->findMany([$beforeLast])[$beforeLast]->label);
        self::assertSame('odd', $repository->updateOrFail($odd, ['label' => 'odd'])->label);
        self::assertSame('even', $repository->value('label', ['id' => $even]));

        $split = new Repository($this->connection, new Mapping(
            table: 'repo_syntax_ledgers',
            columns: ['id' => Types::BIGINT, 'label' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
        ), parameterLimit: 2);
        self::assertSame(
            [-5, $generated->id, $even, $odd, $beforeLast, PHP_INT_MAX],
            array_keys($split->findMany([PHP_INT_MAX, $odd, $beforeLast, $even, -5, $generated->id])),
        );
    }

    public function testFindManyKeysRowsBeyondThePhpIntegerRangeByStrings(): void
    {
        // PostgreSQL has no unsigned integers: the last ID of its bigint is the last PHP integer.
        if (!$this->isMySQL()) {
            $limit = $this->connection->fetchOne('SELECT CAST(9223372036854775807 AS BIGINT)');
            self::assertSame(PHP_INT_MAX, $limit);

            return;
        }
        $schema = new Schema();
        $counters = $schema->createTable('repo_syntax_counters');
        $counters->addColumn('id', Types::BIGINT, ['unsigned' => true]);
        $counters->setPrimaryKey(['id']);
        $counters->addColumn('label', Types::STRING, ['length' => 40]);
        $this->createSchema($schema);
        $mapping = new Mapping(
            table: 'repo_syntax_counters',
            columns: ['id' => Types::BIGINT, 'label' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
            generatedId: false,
        );
        $repository = new Repository($this->connection, $mapping);
        $last = '18446744073709551615';
        $beforeLast = '18446744073709551614';
        $firstBeyond = '9223372036854775808';

        self::assertSame($last, $repository->create(['id' => $last, 'label' => 'last'])->id);
        self::assertSame($beforeLast, $repository->create(['id' => $beforeLast, 'label' => 'before last'])->id);
        self::assertSame($firstBeyond, $repository->create(['id' => $firstBeyond, 'label' => 'first beyond'])->id);
        self::assertSame(5, $repository->create(['id' => '5', 'label' => 'five'])->id);

        // IDs a float cannot tell apart stay apart, in ascending order after the PHP integers.
        $asked = [$last, $firstBeyond, 5, $beforeLast, $last];
        self::assertSame([5, $firstBeyond, $beforeLast, $last], array_keys($repository->findMany($asked)));
        self::assertSame(['before last'], array_column($repository->findMany([$beforeLast]), 'label'));
        self::assertSame('last', $repository->updateOrFail($last, ['label' => 'last'])->label);
        $split = new Repository($this->connection, $mapping, parameterLimit: 1);
        $this->log->reset();
        self::assertSame([5, $firstBeyond, $beforeLast, $last], array_keys($split->findMany($asked)));
        self::assertCount(4, $this->log->queries);
    }

    public function testFindManyKeysStringRowsByTheirStoredIdsUnderTheCollationOfTheServer(): void
    {
        $codes = $this->codes();
        $codes->insertMany([
            ['code' => 'alpha', 'label' => 'Alpha'],
            ['code' => 'Beta', 'label' => 'Beta'],
            ['code' => '42', 'label' => 'Number'],
            ['code' => '007', 'label' => 'Agent'],
        ]);
        $this->log->reset();

        $found = $codes->findMany(['Beta', 'alpha', 42, '007', 'alpha', 'missing']);

        self::assertCount(1, $this->log->queries);
        self::assertCount(4, $found);
        // A canonical integer string is an integer array key, as PHP has it; the model keeps the string.
        self::assertContains(42, array_keys($found));
        self::assertContains('007', array_keys($found));
        self::assertSame('42', $found[42]->code);
        self::assertSame('Agent', $found['007']->label);
        self::assertSame('Alpha', $found['alpha']->label);
        self::assertSame('Beta', $found['Beta']->label);

        // MySQL and MariaDB compare the key without case by default, PostgreSQL with it. Whatever
        // ID the server matches, the entry is keyed by the ID of the row.
        $otherCase = $codes->findMany(['ALPHA', 'beta']);
        if ($this->isMySQL()) {
            self::assertEqualsCanonicalizing(['alpha', 'Beta'], array_keys($otherCase));
            self::assertSame('alpha', $otherCase['alpha']->code);
            self::assertSame('Beta', $otherCase['Beta']->code);
        } else {
            self::assertSame([], $otherCase);
        }

        // Two spellings of one stored ID are one entry, also when separate statements read them.
        $split = new Repository($this->connection, $this->codeMapping(), parameterLimit: 1);
        $this->log->reset();
        $both = $split->findMany(['alpha', 'ALPHA']);
        self::assertCount(2, $this->log->queries);
        self::assertSame(['alpha'], array_keys($both));
        self::assertSame('Alpha', $both['alpha']->label);

        if ($this->isMySQL()) {
            self::assertThrows(
                UniqueConstraintViolationException::class,
                null,
                static fn() => $codes->create(['code' => 'ALPHA']),
            );
        } else {
            self::assertSame('ALPHA', $codes->create(['code' => 'ALPHA'])->code);
            self::assertEqualsCanonicalizing(['alpha', 'ALPHA'], array_keys($codes->findMany(['alpha', 'ALPHA'])));
        }
    }

    public function testFindManyKeysGuidRowsByTheIdTheServerStores(): void
    {
        $schema = new Schema();
        $tokens = $schema->createTable('repo_syntax_tokens');
        $tokens->addColumn('id', Types::GUID);
        $tokens->setPrimaryKey(['id']);
        $tokens->addColumn('label', Types::STRING, ['length' => 40]);
        $this->createSchema($schema);
        $repository = new Repository($this->connection, new Mapping(
            table: 'repo_syntax_tokens',
            columns: ['id' => Types::GUID, 'label' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
            generatedId: false,
        ));
        $lower = 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11';
        $upper = 'B1FFCD00-AD1C-4F09-AC7E-7CC0CE491B22';

        $first = $repository->create(['id' => $lower, 'label' => 'lower']);
        $second = $repository->create(['id' => $upper, 'label' => 'upper']);

        // A native UUID column stores one spelling of the ID; a character column keeps the one given.
        $stored = $this->connection->fetchOne('SELECT id FROM repo_syntax_tokens WHERE label = ?', ['upper']);
        self::assertSame(strtolower($upper), strtolower($stored));
        self::assertSame($lower, $first->id);
        self::assertSame($stored, $second->id);

        // Every server matches a UUID in either case; the entry is keyed by the stored ID.
        $found = $repository->findMany([strtoupper($lower), strtolower($upper)]);
        self::assertEqualsCanonicalizing([$lower, $stored], array_keys($found));
        self::assertSame('lower', $found[$lower]->label);
        self::assertSame('upper', $found[$stored]->label);
        self::assertSame($stored, $found[$stored]->id);
        self::assertSame('upper', $repository->updateOrFail(strtolower($upper), ['label' => 'upper'])->label);
    }

    public function testLockingFindManyHoldsTheRowsItReadsUntilTheTransactionEnds(): void
    {
        $ids = [
            $this->orders->insertGetId(['number' => 'L-1']),
            $this->orders->insertGetId(['number' => 'L-2']),
            $this->orders->insertGetId(['number' => 'L-3']),
            $this->orders->insertGetId(['number' => 'L-4']),
        ];
        $limited = new Repository($this->connection, $this->orderMapping(), parameterLimit: 2);
        $other = $this->otherConnection();
        $probe = 'SELECT id FROM repo_syntax_orders WHERE id = ?';
        $this->log->reset();

        // Outside a transaction a locking read is refused before SQL, also for no IDs at all.
        self::assertThrows(
            LogicException::class,
            'Row locks require an active transaction.',
            static fn() => $limited->forUpdate()->findMany([$ids[0]]),
        );
        self::assertThrows(
            LogicException::class,
            'Row locks require an active transaction.',
            static fn() => $limited->forUpdate()->findMany([]),
        );
        self::assertSame([], $this->log->queries);

        $this->connection->beginTransaction();
        try {
            self::assertSame([], $limited->forUpdate()->findMany([]));
            self::assertSame([], $this->log->selects());

            $found = $limited->forUpdate()->findMany([$ids[2], $ids[0], $ids[1]]);

            self::assertSame([$ids[0], $ids[1], $ids[2]], array_keys($found));
            self::assertSame('L-3', $found[$ids[2]]->number);
            $selects = $this->log->selects();
            self::assertCount(2, $selects);
            foreach ($selects as $select) {
                self::assertStringContainsString('FOR UPDATE', $select['sql']);
            }
            self::assertTrue(self::isLocked($other, $probe, [$ids[0]]));
            self::assertTrue(self::isLocked($other, $probe, [$ids[1]]));
            self::assertTrue(self::isLocked($other, $probe, [$ids[2]]));
            self::assertFalse(self::isLocked($other, $probe, [$ids[3]]));
        } finally {
            $this->connection->rollBack();
        }

        self::assertFalse(self::isLocked($other, $probe, [$ids[0]]));
    }

    public function testLockingPluckAndValueHoldTheRowsTheyRead(): void
    {
        $ids = [
            $this->orders->insertGetId(['number' => 'L-1', 'total' => '1.00']),
            $this->orders->insertGetId(['number' => 'L-2', 'total' => '2.00']),
            $this->orders->insertGetId(['number' => 'L-3', 'total' => '3.00']),
        ];
        $other = $this->otherConnection();
        $probe = 'SELECT id FROM repo_syntax_orders WHERE id = ?';

        self::assertThrows(
            LogicException::class,
            'Row locks require an active transaction.',
            fn() => $this->orders->forUpdate()->pluck('number'),
        );
        self::assertThrows(
            LogicException::class,
            'Row locks require an active transaction.',
            fn() => $this->orders->forUpdate()->value('number'),
        );

        $this->connection->beginTransaction();
        try {
            self::assertSame(['L-1'], $this->orders->forUpdate()->pluck('number', ['id' => $ids[0]]));
            self::assertTrue(self::isLocked($other, $probe, [$ids[0]]));
            self::assertFalse(self::isLocked($other, $probe, [$ids[1]]));

            self::assertSame('2.00', $this->orders->forUpdate()->value('total', ['id' => $ids[1]]));
            self::assertTrue(self::isLocked($other, $probe, [$ids[1]]));
            self::assertFalse(self::isLocked($other, $probe, [$ids[2]]));
        } finally {
            $this->connection->rollBack();
        }

        self::assertFalse(self::isLocked($other, $probe, [$ids[0]]));
        self::assertFalse(self::isLocked($other, $probe, [$ids[1]]));
    }

    public function testPluckConvertsEachValueByTheTypeOfItsField(): void
    {
        $ids = $this->seedOrders();

        $order = ['number' => 'ASC'];
        self::assertSame(array_values($ids), $this->orders->pluck('id', orderBy: $order));
        self::assertSame(['A-1', 'A-2', 'A-3', 'A-4'], $this->orders->pluck('number', orderBy: $order));
        self::assertSame(['7.00', '120.50', '3.00', '12.50'], $this->orders->pluck('total', orderBy: $order));
        self::assertSame([false, true, true, false], $this->orders->pluck('paid', orderBy: $order));
        self::assertSame([1, 2, 3, 1], $this->orders->pluck('priority', orderBy: $order));
        // NULL values are kept in their place.
        self::assertSame([7, 20, null, 20], $this->orders->pluck('vat', orderBy: $order));
        [$acme, $globex] = $this->customerIds;
        self::assertSame([$acme, $globex, null, $globex], $this->orders->pluck('customer_id', orderBy: $order));
        $placed = $this->orders->pluck('placed_at', orderBy: $order);
        self::assertInstanceOf(DateTimeImmutable::class, $placed[0]);
        self::assertSame(
            ['2026-01-02 03:04:05', '2026-03-04 05:06:07', null, '2026-02-03 04:05:06'],
            array_map(static fn(?DateTimeImmutable $date): ?string => $date?->format('Y-m-d H:i:s'), $placed),
        );

        // The decimal column orders as a number, and the limit and offset apply to the values.
        self::assertSame(['120.50', '12.50', '7.00', '3.00'], $this->orders->pluck('total', orderBy: ['total' => 'DESC']));
        self::assertSame(['A-4', 'A-1'], $this->orders->pluck('number', [], ['total' => 'DESC'], 2, 1));
        self::assertSame(['A-3', 'A-2'], $this->orders->pluck('number', ['paid' => true], ['total' => 'ASC']));
        self::assertSame(['Globex', 'Globex'], array_map(
            fn(int $customerId): string => $this->customers->value('name', ['id' => $customerId]),
            $this->orders->pluck('customer_id', ['status' => 'paid']),
        ));
        self::assertSame([], $this->orders->pluck('total', ['number' => 'missing']));
        self::assertSame([], $this->orders->pluck('total', limit: 0));

        $this->log->reset();
        self::assertSame(['A-2', 'A-4'], $this->orders->pluck('number', ['customer.name' => 'Globex'], $order));
        self::assertCount(1, $this->log->queries);
    }

    public function testValueConvertsTheFieldOfTheFirstRowByItsType(): void
    {
        $ids = $this->seedOrders();
        $this->log->reset();

        self::assertSame('120.50', $this->orders->value('total', orderBy: ['total' => 'DESC']));
        self::assertCount(1, $this->log->queries);
        self::assertStringContainsString('LIMIT 1', $this->log->queries[0]['sql']);
        self::assertSame('3.00', $this->orders->value('total', orderBy: ['total' => 'ASC']));
        self::assertSame($ids['A-2'], $this->orders->value('id', ['status' => SyntaxStatus::Paid], ['number' => 'ASC']));
        self::assertTrue($this->orders->value('paid', ['number' => 'A-2']));
        // FALSE is a value; NULL is a NULL field or no row, which exists() tells apart.
        self::assertFalse($this->orders->value('paid', ['number' => 'A-1']));
        self::assertSame(20, $this->orders->value('vat', ['number' => 'A-4']));
        self::assertNull($this->orders->value('vat', ['number' => 'A-3']));
        self::assertTrue($this->orders->exists(['number' => 'A-3']));
        self::assertNull($this->orders->value('vat', ['number' => 'missing']));
        self::assertFalse($this->orders->exists(['number' => 'missing']));

        $placed = $this->orders->value('placed_at', ['placed_at !=' => null], ['placed_at' => 'DESC']);
        self::assertInstanceOf(DateTimeImmutable::class, $placed);
        self::assertSame('2026-03-04 05:06:07', $placed->format('Y-m-d H:i:s'));
        self::assertNull($this->orders->value('placed_at', ['number' => 'A-3']));

        // The read settings apply: a deleted row is seen only by a read that asks for it.
        self::assertSame(1, $this->orders->delete($ids['A-2']));
        self::assertSame('12.50', $this->orders->value('total', orderBy: ['total' => 'DESC']));
        self::assertSame('120.50', $this->orders->withVisibility(Visibility::Deleted)->value('total'));
        self::assertSame(['120.50'], $this->orders->withVisibility(Visibility::Deleted)->pluck('total'));
    }

    public function testPurgeAllTakesPartInATransactionAndLeavesTheIdSequenceAlone(): void
    {
        $ids = [
            $this->orders->insertGetId(['number' => 'P-1']),
            $this->orders->insertGetId(['number' => 'P-2']),
            $this->orders->insertGetId(['number' => 'P-3']),
        ];
        self::assertSame(1, $this->orders->delete($ids[1]));
        $all = $this->orders->withVisibility(Visibility::All);

        $this->connection->beginTransaction();
        try {
            self::assertSame(3, $this->orders->purgeAll());
            self::assertSame(0, $all->count());
        } finally {
            $this->connection->rollBack();
        }
        self::assertSame(['P-1', 'P-2', 'P-3'], $all->pluck('number', orderBy: ['id' => 'ASC']));

        $this->log->reset();
        // The soft-deleted row is counted and removed with the active ones.
        self::assertSame(3, $this->orders->purgeAll());
        self::assertCount(1, $this->log->queries);
        self::assertStringStartsWith('DELETE FROM ', $this->log->queries[0]['sql']);
        self::assertStringNotContainsString('WHERE', $this->log->queries[0]['sql']);
        self::assertSame([], $this->log->queries[0]['params']);
        self::assertSame(0, $all->count());
        self::assertSame(0, $this->orders->purgeAll());

        // DELETE, unlike TRUNCATE, does not restart AUTO_INCREMENT or the identity sequence.
        self::assertSame($ids[2] + 1, $this->orders->insertGetId(['number' => 'P-4']));
        self::assertSame($ids[2] + 2, $this->orders->create(['number' => 'P-5'])->id);
    }

    public function testPurgeAllIsStoppedByAForeignKeyAndDeletesNothing(): void
    {
        $this->seedOrders();

        // Orders reference two of the customers; the DELETE is one statement and fails as a whole.
        self::assertThrows(
            ForeignKeyConstraintViolationException::class,
            null,
            fn() => $this->customers->purgeAll(),
        );
        self::assertSame(2, $this->customers->count());

        self::assertSame(4, $this->orders->purgeAll());
        self::assertSame(2, $this->customers->purgeAll());
        self::assertSame(0, $this->customers->count());
    }

    public function testOnlyPurgeAllWritesWithoutAFilter(): void
    {
        $this->seedOrders();
        $this->log->reset();

        $writes = [
            'updateBy' => fn() => $this->orders->updateBy([], ['status' => SyntaxStatus::Paid]),
            'updateBy of nothing asked' => fn() => $this->orders->updateBy(Filter::all(), ['status' => 'paid']),
            'deleteBy' => fn() => $this->orders->deleteBy([]),
            'deleteBy of nothing asked' => fn() => $this->orders->deleteBy(Filter::all()),
            'deleteBy of nested nothing' => fn() => $this->orders->deleteBy(Filter::all([], Filter::all())),
            'purgeBy' => fn() => $this->orders->purgeBy([]),
            'purgeBy of nothing asked' => fn() => $this->orders->purgeBy(Filter::all()),
        ];
        foreach ($writes as $write) {
            self::assertThrows(InvalidArgumentException::class, self::NO_FILTER, $write);
        }

        self::assertSame([], $this->log->queries);
        self::assertSame(
            ['new', 'paid', 'shipped', 'paid'],
            $this->orders->withVisibility(Visibility::All)->pluck('status', orderBy: ['number' => 'ASC']),
        );
    }

    public function testTransactionManagerReportsATransactionWhoeverBeganIt(): void
    {
        $transactions = new TransactionManager($this->connection);
        $this->orders->insert(['number' => 'T-0']);

        self::assertFalse($transactions->isActive());
        self::assertTrue($transactions->run(static fn(): bool => $transactions->isActive()));
        self::assertFalse($transactions->isActive());

        // A transaction the connection's owner began, and a savepoint inside it.
        $this->connection->beginTransaction();
        try {
            self::assertTrue($transactions->isActive());
            self::assertTrue($transactions->run(static fn(): bool => $transactions->isActive()));
            $this->orders->insert(['number' => 'T-1']);
            self::assertTrue($transactions->isActive());
        } finally {
            $this->connection->rollBack();
        }
        self::assertFalse($transactions->isActive());

        try {
            $transactions->run(function () use ($transactions): never {
                $this->orders->purgeAll();
                throw new RuntimeException('abort ' . var_export($transactions->isActive(), true));
            });
            self::fail('Expected the operation to abort the transaction.');
        } catch (RuntimeException $exception) {
            self::assertSame('abort true', $exception->getMessage());
        }
        self::assertFalse($transactions->isActive());
        self::assertSame(['T-0'], $this->orders->pluck('number'));
    }

    public function testFilterAllWithoutPartsAsksNothingInARead(): void
    {
        $ids = $this->seedOrders();
        self::assertSame(1, $this->orders->delete($ids['A-4']));
        $this->log->reset();
        $order = ['number' => 'ASC'];

        self::assertSame(['A-1', 'A-2', 'A-3'], array_column($this->orders->findBy(Filter::all(), $order), 'number'));
        self::assertSame(3, $this->orders->count(Filter::all()));
        self::assertTrue($this->orders->exists(Filter::all()));
        self::assertSame('A-1', $this->orders->findOneBy(Filter::all(), $order)?->number);
        self::assertSame(['A-1', 'A-2', 'A-3'], $this->orders->pluck('number', Filter::all(), $order));
        self::assertSame('A-3', $this->orders->value('number', Filter::all(), ['number' => 'DESC']));
        self::assertSame([['number' => 'A-1']], $this->orders->rows(['number'], Filter::all(), $order, 1));
        $page = $this->orders->page(new PageRequest(2, 2, $order), Filter::all());
        self::assertSame([['A-3'], 3], [array_column($page->items, 'number'), $page->total]);
        // Visibility is a setting of the read, not a part of the filter.
        self::assertSame(4, $this->orders->withVisibility(Visibility::All)->count(Filter::all()));
        self::assertSame(['A-4'], $this->orders->withVisibility(Visibility::Deleted)->pluck('number', Filter::all()));

        // Inside other groups it stays the condition that always holds.
        self::assertSame(['A-2'], $this->orders->pluck('number', Filter::all(Filter::all(), ['status' => 'paid']), $order));
        self::assertSame(
            ['A-1', 'A-2', 'A-3'],
            $this->orders->pluck('number', Filter::any(Filter::all(), ['status' => 'paid']), $order),
        );
        self::assertSame([], $this->orders->pluck('number', Filter::not(Filter::all()), $order));
        self::assertSame(0, $this->orders->count(Filter::not(Filter::all())));
        self::assertFalse($this->orders->exists(Filter::not(Filter::all())));
        self::assertSame(
            ['A-1', 'A-2', 'A-3'],
            $this->orders->pluck('number', Filter::not(Filter::not(Filter::all())), $order),
        );
        // Related rows of which nothing is asked: the orders that have a customer.
        self::assertSame(['A-1', 'A-2'], $this->orders->pluck('number', Filter::related('customer', Filter::all()), $order));
        self::assertSame(
            ['A-3'],
            $this->orders->pluck('number', Filter::not(Filter::related('customer', Filter::all())), $order),
        );

        self::assertThrows(
            InvalidArgumentException::class,
            'Filter::any() requires at least one part.',
            static fn() => Filter::any(),
        );
    }

    public function testListFormOfTranslationsReadsWithLocaleAndFallback(): void
    {
        $schema = new Schema();
        $texts = $schema->createTable('repo_syntax_order_texts');
        $texts->addColumn('order_id', Types::INTEGER);
        $texts->addColumn('locale', Types::STRING, ['length' => 16]);
        $texts->addColumn('title', Types::STRING, ['length' => 120, 'notnull' => false]);
        $texts->addColumn('note', Types::TEXT, ['notnull' => false]);
        $texts->addUniqueIndex(['order_id', 'locale'], 'repo_syntax_order_texts_owner_locale');
        $texts->addForeignKeyConstraint(
            self::ORDERS,
            ['order_id'],
            ['id'],
            ['onDelete' => 'CASCADE'],
            'repo_syntax_order_texts_owner_fk',
        );
        $this->createSchema($schema);
        // A list entry is a string column; a typed entry may follow it in the same array.
        $translations = new Translations('repo_syntax_order_texts', 'order_id', ['title', 'note' => Types::TEXT], 'en');
        self::assertSame(['title' => Types::STRING, 'note' => Types::TEXT], $translations->columns);
        $repository = new Repository($this->connection, $this->orderMapping(translations: $translations));
        $store = $repository->translations();
        $first = $repository->insertGetId(['number' => 'T-1']);
        $second = $repository->insertGetId(['number' => 'T-2']);
        $third = $repository->insertGetId(['number' => 'T-3']);
        $store->save($first, 'en', ['title' => 'Chair', 'note' => 'English note']);
        $store->save($first, 'uk', ['title' => 'Стілець']);
        $store->save($second, 'en', ['title' => 'Table', 'note' => 'Second note']);
        $store->save($second, 'uk', ['title' => null, 'note' => 'Друга примітка']);
        $store->save($third, 'en', ['title' => 'Bench']);
        $localized = $repository->withLocale('uk', fallback: 'en');

        // Without a locale the read is in the default one of the mapping.
        self::assertSame(['Chair', 'English note'], [$repository->find($first)->title, $repository->find($first)->note]);
        self::assertSame(['Chair', 'Table', 'Bench'], $repository->pluck('title', orderBy: ['id' => 'ASC']));
        self::assertSame('Bench', $repository->value('title', orderBy: ['title' => 'ASC']));
        self::assertNull($repository->value('note', ['id' => $third]));
        // Each field falls back on its own.
        $read = $localized->find($first);
        self::assertSame(['Стілець', 'English note'], [$read->title, $read->note]);
        self::assertSame(['Стілець', 'Table', 'Bench'], $localized->pluck('title', orderBy: ['id' => 'ASC']));
        self::assertSame(
            ['English note', 'Друга примітка', null],
            $localized->pluck('note', orderBy: ['id' => 'ASC']),
        );
        self::assertSame('Друга примітка', $localized->value('note', ['title' => 'Table']));
        self::assertSame($first, $localized->value('id', ['title' => 'Стілець']));
        self::assertNull($localized->value('id', ['title' => 'Chair']));
        self::assertSame(['title' => null, 'note' => null], self::fields(
            $repository->withLocale('fr')->findOrFail($first),
            'title',
            'note',
        ));
        self::assertSame(['title' => 'Стілець', 'note' => null], $store->get($first, 'uk'));

        // The locales of the read are bound beside the keys of each statement.
        $limited = new Repository(
            $this->connection,
            $this->orderMapping(translations: $translations),
            parameterLimit: 4,
        );
        $this->log->reset();
        $found = $limited->withLocale('uk', fallback: 'en')->findMany([$third, $first, $second, $third + 1000]);
        self::assertSame([$first, $second, $third], array_keys($found));
        self::assertSame(
            ['Стілець', 'Table', 'Bench'],
            array_column(array_values($found), 'title'),
        );
        self::assertSame('Друга примітка', $found[$second]->note);
        // Two locales and two keys fill a statement of four parameters.
        self::assertSame(
            [['uk', 'en', $first, $second], ['uk', 'en', $third, $third + 1000]],
            array_map(static fn(array $query): array => array_values($query['params']), $this->log->queries),
        );

        self::assertThrows(
            InvalidArgumentException::class,
            'Unknown mapped field "titl" of "repo_syntax_orders"; did you mean "title"?',
            static fn() => $localized->pluck('titl'),
        );
    }

    /**
     * Two customers and four orders: A-3 has no customer, no VAT rate and no date.
     *
     * @return array{'A-1': int, 'A-2': int, 'A-3': int, 'A-4': int} The IDs of the orders by number.
     */
    private function seedOrders(): array
    {
        $acme = $this->customers->insertGetId(['name' => 'Acme', 'tier' => 1]);
        $globex = $this->customers->insertGetId(['name' => 'Globex', 'tier' => 2]);
        $rows = [
            'A-1' => [$acme, 'new', 1, 7, false, '7.00', '2026-01-02 03:04:05'],
            'A-2' => [$globex, 'paid', 2, 20, true, '120.50', '2026-03-04 05:06:07'],
            'A-3' => [null, 'shipped', 3, null, true, '3.00', null],
            'A-4' => [$globex, 'paid', 1, 20, false, '12.50', '2026-02-03 04:05:06'],
        ];
        $this->customerIds = [$acme, $globex];
        $ids = [];
        foreach ($rows as $number => [$customer, $status, $priority, $vat, $paid, $total, $placed]) {
            $ids[$number] = $this->orders->insertGetId([
                'customer_id' => $customer,
                'number' => $number,
                'status' => $status,
                'priority' => $priority,
                'vat' => $vat,
                'paid' => $paid,
                'total' => $total,
                'placed_at' => $placed === null ? null : new DateTimeImmutable($placed),
            ]);
        }

        return $ids;
    }

    /** A table with a string key and a column default. */
    private function codes(): Repository
    {
        $schema = new Schema();
        $codes = $schema->createTable('repo_syntax_codes');
        $codes->addColumn('code', Types::STRING, ['length' => 40]);
        $codes->setPrimaryKey(['code']);
        $codes->addColumn('label', Types::STRING, ['length' => 40, 'default' => 'unnamed']);
        $this->createSchema($schema);

        return new Repository($this->connection, $this->codeMapping());
    }

    private function codeMapping(): Mapping
    {
        return new Mapping(
            table: 'repo_syntax_codes',
            columns: ['code' => Types::STRING, 'label' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
            primaryKey: 'code',
            generatedId: false,
        );
    }

    /** @param array<string, Relation> $relations */
    private function customerMapping(array $relations = []): Mapping
    {
        return new Mapping(
            table: 'repo_syntax_customers',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING, 'tier' => Types::INTEGER],
            hydrate: static fn(array $row): object => (object) $row,
            relations: $relations,
        );
    }

    private function orderMapping(?Translations $translations = null): Mapping
    {
        return new Mapping(
            table: self::ORDERS,
            columns: [
                'id' => Types::INTEGER,
                'customer_id' => Types::INTEGER,
                'number' => Types::STRING,
                'status' => Types::STRING,
                'priority' => Types::INTEGER,
                'vat' => Types::SMALLINT,
                'paid' => Types::BOOLEAN,
                'total' => Types::DECIMAL,
                'placed_at' => Types::DATETIME_IMMUTABLE,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: static fn(array $row): object => (object) $row,
            softDeleteColumn: 'deleted_at',
            translations: $translations,
            relations: [
                'customer' => new BelongsTo(
                    fn(): Mapping => $this->customerMapping(),
                    'customer_id',
                    self::assign('customer'),
                ),
            ],
        );
    }

    private static function assign(string $name): Closure
    {
        return static function (object $owner, mixed $value) use ($name): object {
            $owner = clone $owner;
            $owner->{$name} = $value;

            return $owner;
        };
    }

    /** @return array<string, mixed> The named properties of a model, in the order asked for. */
    private static function fields(object $model, string ...$names): array
    {
        $fields = [];
        foreach ($names as $name) {
            $fields[$name] = $model->{$name};
        }

        return $fields;
    }

    /**
     * The exception an operation throws, which must be of the class and, when one is given, carry
     * exactly the message.
     *
     * @param class-string<Throwable> $class
     */
    private static function assertThrows(string $class, ?string $message, Closure $operation): Throwable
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

    private function isMySQL(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function isPostgreSQL(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }
}
