<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\ReadQuery;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\Tests\Fixtures\RecordsStatements;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;

final class PluckAndValueTest extends TestCase
{
    use RecordsStatements;

    private Connection $connection;
    private QueryLog $log;
    private Repository $products;

    protected function setUp(): void
    {
        $this->log = new QueryLog();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($this->log)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        foreach (
            [
                'CREATE TABLE brands (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
                // The price is kept as text so that SQLite returns a decimal with the digits it was given.
                'CREATE TABLE products (id INTEGER PRIMARY KEY, brand_id INTEGER, name TEXT NOT NULL, '
                    . 'stock INTEGER, price TEXT, enabled BOOLEAN NOT NULL, released_at DATETIME, meta TEXT, '
                    . 'deleted_at DATETIME, internal TEXT)',
                'CREATE TABLE product_translations (product_id INTEGER NOT NULL, locale TEXT NOT NULL, '
                    . 'title TEXT, PRIMARY KEY (product_id, locale))',
            ] as $sql
        ) {
            $this->connection->executeStatement($sql);
        }
        $this->seed('brands', ['id', 'name'], [[1, 'Zeta'], [2, 'Acme']]);
        // Product 4 is soft-deleted. The others hold a NULL, a zero, a FALSE and an empty string among them.
        $this->seed(
            'products',
            ['id', 'brand_id', 'name', 'stock', 'price', 'enabled', 'released_at', 'meta', 'deleted_at'],
            [
                [1, 1, 'chair', 5, '12.50', 1, '2026-01-02 03:04:05', '{"tags":["oak","new"]}', null],
                [2, 2, 'table', null, '0.05', 0, null, null, null],
                [3, null, 'lamp', 0, null, 1, '2025-12-31 23:59:59', '[]', null],
                [4, 2, 'shelf', 7, '100.00', 1, '2026-03-01 00:00:00', null, '2026-04-01 00:00:00'],
                [5, 1, 'desk', 5, '7', 0, null, null, null],
            ],
        );
        $this->seed('product_translations', ['product_id', 'locale', 'title'], [
            [1, 'en', 'Chair'], [1, 'uk', 'Stilets'], [2, 'en', 'Table'], [3, 'uk', 'Lampa'],
            [4, 'en', 'Shelf'], [5, 'en', ''],
        ]);
        $this->products = new Repository($this->connection, self::mapping());
        $this->log->reset();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    /** @param list<mixed> $expected The field of the active products 1, 2, 3 and 5. */
    #[DataProvider('fieldsByType')]
    public function testPluckReturnsTheValuesOfAFieldConvertedByItsType(string $field, array $expected): void
    {
        $read = $this->products->read();

        self::assertSame($expected, $read->pluck($field, [], ['id' => 'ASC']));
        self::assertCount(1, $this->log->queries);
        foreach ([1, 2, 3, 5] as $index => $id) {
            self::assertSame($expected[$index], $read->value($field, ['id' => $id]), 'Product ' . $id);
        }
    }

    public static function fieldsByType(): iterable
    {
        yield 'integer' => ['id', [1, 2, 3, 5]];
        yield 'integer with a NULL, a zero and a repeated value' => ['stock', [5, null, 0, 5]];
        yield 'decimal stays a string' => ['price', ['12.50', '0.05', null, '7']];
        yield 'boolean' => ['enabled', [true, false, true, false]];
        yield 'string' => ['name', ['chair', 'table', 'lamp', 'desk']];
        yield 'json' => ['meta', [['tags' => ['oak', 'new']], null, [], null]];
        yield 'translated string in the default locale' => ['title', ['Chair', 'Table', null, '']];
    }

    public function testADateTimeFieldIsPluckedAsImmutableDateTimes(): void
    {
        $read = $this->products->read();

        $released = $read->pluck('released_at', [], ['id' => 'ASC']);

        self::assertCount(4, $released);
        self::assertInstanceOf(DateTimeImmutable::class, $released[0]);
        self::assertSame('2026-01-02 03:04:05', $released[0]->format('Y-m-d H:i:s'));
        self::assertNull($released[1]);
        self::assertInstanceOf(DateTimeImmutable::class, $released[2]);
        self::assertSame('2025-12-31 23:59:59', $released[2]->format('Y-m-d H:i:s'));
        self::assertNull($released[3]);

        $first = $read->value('released_at', ['released_at !=' => null], ['released_at' => 'ASC']);
        self::assertInstanceOf(DateTimeImmutable::class, $first);
        self::assertEquals(new DateTimeImmutable('2025-12-31 23:59:59'), $first);
    }

    public function testPluckKeepsANullForEveryRowWithoutAValue(): void
    {
        $read = $this->products->read();

        // Every matching row has an entry, also when the field is NULL in all of them.
        self::assertSame([null, null], $read->pluck('released_at', ['released_at' => null]));
        self::assertSame([null], $read->pluck('price', ['price' => null]));
        // SQLite orders NULL last when descending.
        self::assertSame([5, 5, 0, null], $read->pluck('stock', [], ['stock' => 'DESC', 'id' => 'DESC']));
        self::assertCount($read->count(), $read->pluck('price'));
    }

    /** @param list<mixed> $expected */
    #[DataProvider('pluckedLists')]
    public function testPluckFollowsTheCriteriaOrderLimitAndOffsetOfRows(Closure $pluck, array $expected): void
    {
        $read = $this->products->read();

        self::assertSame($expected, $pluck($read));
        self::assertCount(1, $this->log->queries);
    }

    public static function pluckedLists(): iterable
    {
        yield 'descending' => [
            static fn(ReadQuery $read): array => $read->pluck('name', [], ['id' => 'DESC']),
            ['desk', 'lamp', 'table', 'chair'],
        ];
        yield 'ordered by another field' => [
            // SQLite orders NULL last when descending.
            static fn(ReadQuery $read): array => $read->pluck('id', [], ['stock' => 'DESC', 'id' => 'DESC']),
            [5, 1, 3, 2],
        ];
        yield 'limit' => [
            static fn(ReadQuery $read): array => $read->pluck('id', [], ['id' => 'ASC'], 2),
            [1, 2],
        ];
        yield 'limit and offset' => [
            static fn(ReadQuery $read): array => $read->pluck('id', [], ['id' => 'ASC'], 2, 1),
            [2, 3],
        ];
        yield 'offset without a limit' => [
            static fn(ReadQuery $read): array => $read->pluck('id', [], ['id' => 'ASC'], null, 3),
            [5],
        ];
        yield 'offset past the end' => [
            static fn(ReadQuery $read): array => $read->pluck('id', [], ['id' => 'ASC'], 2, 4),
            [],
        ];
        yield 'named arguments' => [
            static fn(ReadQuery $read): array => $read->pluck('name', orderBy: ['name' => 'ASC'], limit: 1, offset: 1),
            ['desk'],
        ];
        yield 'criteria' => [
            static fn(ReadQuery $read): array => $read->pluck('name', ['enabled' => true], ['id' => 'ASC']),
            ['chair', 'lamp'],
        ];
        yield 'criteria of the plucked field' => [
            static fn(ReadQuery $read): array => $read->pluck('stock', ['stock >' => 0], ['id' => 'ASC']),
            [5, 5],
        ];
        yield 'filter' => [
            static fn(ReadQuery $read): array => $read->pluck(
                'id',
                Filter::any(['stock' => null], ['stock' => 0]),
                ['id' => 'ASC'],
            ),
            [2, 3],
        ];
        yield 'criteria that match nothing' => [
            static fn(ReadQuery $read): array => $read->pluck('id', ['name' => 'sofa']),
            [],
        ];
    }

    public function testPluckSelectsOnlyItsFieldAndHydratesNothing(): void
    {
        $products = new Repository($this->connection, self::mapping(static function (): object {
            throw new RuntimeException('A plucked field must not hydrate a model.');
        }));

        self::assertSame(['chair', 'table', 'lamp', 'desk'], $products->read()->pluck('name', [], ['id' => 'ASC']));
        self::assertSame('desk', $products->read()->value('name', [], ['id' => 'DESC']));
        [$pluck, $value] = $this->log->statements();
        self::assertCount(2, $this->log->queries);
        self::assertStringStartsWith('SELECT "br_base"."name" FROM "products" br_base WHERE ', $pluck);
        self::assertStringEndsWith(' ORDER BY "br_base"."id" ASC', $pluck);
        self::assertStringStartsWith('SELECT "br_base"."name" FROM "products" br_base WHERE ', $value);
        self::assertStringEndsWith(' ORDER BY "br_base"."id" DESC LIMIT 1', $value);
    }

    public function testAMappingWithoutAHydratorPlucksAndReadsValues(): void
    {
        $products = new Repository($this->connection, self::mapping(false));

        self::assertSame([1, 2, 3, 5], $products->read()->pluck('id', [], ['id' => 'ASC']));
        self::assertSame('0.05', $products->read()->value('price', ['name' => 'table']));
    }

    public function testAZeroLimitPlucksNothingWithoutSqlButStillValidatesTheRead(): void
    {
        $read = $this->products->read();

        self::assertSame([], $read->pluck('name', [], ['id' => 'ASC'], 0));
        self::assertSame([], $read->pluck('name', ['enabled' => true], limit: 0, offset: 3));
        self::assertSame([], $this->log->queries);

        foreach (
            [
                static fn(): array => $read->pluck('internal', limit: 0),
                static fn(): array => $read->pluck('name', ['internal' => 'x'], limit: 0),
                static fn(): array => $read->pluck('name', [], ['internal' => 'ASC'], 0),
            ] as $pluck
        ) {
            try {
                $pluck();
                self::fail('A read of an unknown field must be rejected whatever its limit.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Unknown mapped field "internal" of "products".', $exception->getMessage());
            }
        }
        self::assertSame([], $this->log->queries);
    }

    #[DataProvider('negativeBounds')]
    public function testANegativeLimitOrOffsetIsRejectedBeforeSql(?int $limit, int $offset): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Limit and offset must not be negative.'));
        try {
            $this->products->read()->pluck('name', [], [], $limit, $offset);
        } finally {
            self::assertSame([], $this->log->queries);
        }
    }

    public static function negativeBounds(): iterable
    {
        yield 'negative limit' => [-1, 0];
        yield 'negative offset' => [null, -1];
        yield 'negative offset of a zero limit' => [0, -1];
    }

    public function testATranslatedFieldIsReadInTheLocaleOfTheRead(): void
    {
        self::assertSame(
            ['Stilets', null, 'Lampa', null],
            $this->products->withLocale('uk')->pluck('title', [], ['id' => 'ASC']),
        );
        self::assertSame(
            ['Stilets', 'Table', 'Lampa', ''],
            $this->products->withLocale('uk', 'en')->pluck('title', [], ['id' => 'ASC']),
        );
        self::assertSame('Stilets', $this->products->withLocale('uk')->value('title', ['id' => 1]));
        self::assertNull($this->products->withLocale('uk')->value('title', ['id' => 2]));
        self::assertSame('Table', $this->products->withLocale('uk', 'en')->value('title', ['id' => 2]));

        self::assertSame(
            [['uk'], ['uk', 'en'], ['uk', 1], ['uk', 2], ['uk', 'en', 2]],
            array_map(static fn(array $query): array => array_values($query['params']), $this->log->queries),
        );
    }

    public function testATranslatedFieldFiltersAndOrdersInTheLocaleOfTheRead(): void
    {
        $uk = $this->products->withLocale('uk');

        self::assertSame(3, $uk->value('id', ['title' => 'Lampa']));
        self::assertNull($uk->value('id', ['title' => 'Chair']));
        self::assertSame(['lamp', 'chair'], $uk->pluck('name', ['title !=' => null], ['title' => 'ASC']));
        self::assertSame('Stilets', $uk->value('title', [], ['title' => 'DESC']));
        // SQLite orders NULL first when ascending: products 3 and 5 have no English title or an empty one.
        self::assertSame([3, 5, 1, 2], $this->products->read()->pluck('id', [], ['title' => 'ASC', 'id' => 'ASC']));
    }

    public function testWithoutALocaleATranslatedFieldIsNullAndJoinsNoTranslation(): void
    {
        $products = new Repository($this->connection, self::mapping(defaultLocale: null));

        self::assertSame([null, null, null, null], $products->read()->pluck('title', [], ['id' => 'ASC']));
        self::assertNull($products->read()->value('title', ['id' => 1]));
        foreach ($this->log->statements() as $sql) {
            self::assertStringNotContainsString('product_translations', $sql);
        }
        self::assertSame('Chair', $products->withLocale('en')->value('title', ['id' => 1]));
    }

    public function testOrdersByAFieldOfABelongsToTarget(): void
    {
        $read = $this->products->read();

        // Zeta has products 1 and 5, Acme product 2; product 3 has no brand, which SQLite orders as NULL, first.
        self::assertSame(
            ['lamp', 'table', 'chair', 'desk'],
            $read->pluck('name', [], ['brand.name' => 'ASC', 'id' => 'ASC']),
        );
        self::assertSame([5, 1], $read->pluck('id', [], ['brand.name' => 'DESC', 'id' => 'DESC'], 2));
        self::assertSame(5, $read->value('id', [], ['brand.name' => 'DESC', 'id' => 'DESC']));
        self::assertSame('table', $read->value('name', ['brand_id !=' => null], ['brand.name' => 'ASC']));

        self::assertCount(4, $this->log->queries);
        foreach ($this->log->statements() as $sql) {
            self::assertStringContainsString(
                'LEFT JOIN "brands" br_base_order1 ON "br_base_order1"."id" = "br_base"."brand_id"',
                $sql,
            );
            self::assertStringStartsWith('SELECT "br_base".', $sql);
            self::assertSame(1, substr_count($sql, ' JOIN '));
        }
    }

    #[DataProvider('unknownFields')]
    public function testAnUnknownFieldIsRejectedBeforeSqlNamingTheTable(string $field, string $message): void
    {
        $read = $this->products->read();

        foreach (
            [
                static fn(): array => $read->pluck($field),
                static fn(): mixed => $read->value($field),
                static fn(): array => $read->pluck($field, ['id' => 1], ['id' => 'ASC'], 1),
                static fn(): mixed => $read->value($field, ['id' => 999]),
            ] as $call
        ) {
            try {
                $call();
                self::fail('A field the mapping does not have must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame(InvalidArgumentException::class, $exception::class);
                self::assertSame($message, $exception->getMessage());
            }
        }
        self::assertSame([], $this->log->queries);
    }

    public static function unknownFields(): iterable
    {
        yield 'a misspelt field' => ['nme', 'Unknown mapped field "nme" of "products"; did you mean "name"?'];
        yield 'a misspelt translated field' => [
            'titl',
            'Unknown mapped field "titl" of "products"; did you mean "title"?',
        ];
        yield 'a column the mapping leaves out' => ['internal', 'Unknown mapped field "internal" of "products".'];
        yield 'a relation' => ['brand', 'Unknown mapped field "brand" of "products".'];
    }

    public function testValueIsTheFieldOfTheFirstMatchingRowInTheOrderGiven(): void
    {
        $read = $this->products->read();

        self::assertSame('chair', $read->value('name', [], ['id' => 'ASC']));
        self::assertSame('desk', $read->value('name', [], ['id' => 'DESC']));
        self::assertSame('table', $read->value('name', ['enabled' => false], ['id' => 'ASC']));
        self::assertSame(3, $read->value('id', ['enabled' => true], ['stock' => 'ASC']));
        self::assertSame('0.05', $read->value('price', Filter::not(['price' => null]), ['name' => 'DESC']));

        self::assertCount(5, $this->log->queries);
        // One statement each, limited to the row it answers from.
        foreach ($this->log->statements() as $sql) {
            self::assertStringEndsWith(' LIMIT 1', $sql);
        }
        $byStock = $this->log->statements()[3];
        self::assertStringStartsWith('SELECT "br_base"."id" FROM "products" br_base WHERE ', $byStock);
        self::assertStringEndsWith(' ORDER BY "br_base"."stock" ASC LIMIT 1', $byStock);
    }

    public function testValueIsNullBothWithoutARowAndForANullFieldWhichExistsTellsApart(): void
    {
        $read = $this->products->read();

        // No row: no product has the ID, and product 4 is soft-deleted.
        self::assertNull($read->value('stock', ['id' => 999]));
        self::assertFalse($read->exists(['id' => 999]));
        self::assertNull($read->value('stock', ['id' => 4]));
        self::assertFalse($read->exists(['id' => 4]));

        // A row whose field is NULL.
        self::assertNull($read->value('stock', ['id' => 2]));
        self::assertTrue($read->exists(['id' => 2]));

        // The first row decides: its NULL is the answer, though the next row has a value.
        self::assertNull($read->value('stock', ['id >' => 1], ['id' => 'ASC']));
        self::assertSame(0, $read->value('stock', ['id >' => 2], ['id' => 'ASC']));
    }

    #[DataProvider('emptyLookingValues')]
    public function testValueKeepsAValueThatOnlyLooksEmpty(string $field, int $id, mixed $expected): void
    {
        self::assertSame($expected, $this->products->read()->value($field, ['id' => $id]));
        self::assertSame([$expected], $this->products->read()->pluck($field, ['id' => $id]));
    }

    public static function emptyLookingValues(): iterable
    {
        yield 'zero' => ['stock', 3, 0];
        yield 'false' => ['enabled', 2, false];
        yield 'empty string' => ['title', 5, ''];
        yield 'empty array' => ['meta', 3, []];
    }

    #[DataProvider('visibilities')]
    public function testPluckAndValueSeeTheRowsOfTheReadsVisibility(
        ?Visibility $visibility,
        array $ids,
        ?string $shelf,
    ): void {
        $read = $visibility === null ? $this->products->read() : $this->products->withVisibility($visibility);

        self::assertSame($ids, $read->pluck('id', [], ['id' => 'ASC']));
        self::assertSame($shelf, $read->value('name', ['id' => 4]));
    }

    public static function visibilities(): iterable
    {
        yield 'default' => [null, [1, 2, 3, 5], null];
        yield 'active' => [Visibility::Active, [1, 2, 3, 5], null];
        yield 'all' => [Visibility::All, [1, 2, 3, 4, 5], 'shelf'];
        yield 'deleted' => [Visibility::Deleted, [4], 'shelf'];
    }

    #[DataProvider('readsOfOneField')]
    public function testAReadThatLoadsRelationsCannotPluckOrReadAValue(Closure $call): void
    {
        $this->expectExceptionObject(
            new InvalidArgumentException('Rows cannot load relations; use with([]) for a partial projection.'),
        );
        try {
            $call($this->products->with(['brand']));
        } finally {
            self::assertSame([], $this->log->queries);
        }
    }

    public static function readsOfOneField(): iterable
    {
        yield 'pluck' => [static fn(ReadQuery $read): array => $read->pluck('name')];
        yield 'pluck with a zero limit' => [static fn(ReadQuery $read): array => $read->pluck('name', limit: 0)];
        yield 'pluck of an unknown field' => [static fn(ReadQuery $read): array => $read->pluck('internal')];
        yield 'value' => [static fn(ReadQuery $read): mixed => $read->value('name')];
        yield 'value with criteria' => [static fn(ReadQuery $read): mixed => $read->value('name', ['id' => 1])];
    }

    public function testAReadWhoseRelationsWereTakenBackPlucksAgain(): void
    {
        $read = $this->products->with(['brand'])->with([]);

        self::assertSame(['chair', 'table', 'lamp', 'desk'], $read->pluck('name', [], ['id' => 'ASC']));
        self::assertSame('chair', $read->value('name', [], ['id' => 'ASC']));
    }

    #[DataProvider('lockingReads')]
    public function testALockingReadNeedsATransactionAndThenReturnsTheSameValues(Closure $call, mixed $expected): void
    {
        $locking = $this->products->forUpdate();

        try {
            $call($locking);
            self::fail('A row lock outside a transaction would end with its statement.');
        } catch (LogicException $exception) {
            self::assertSame('Row locks require an active transaction.', $exception->getMessage());
            self::assertSame([], $this->log->queries);
        }

        $this->connection->beginTransaction();
        try {
            self::assertSame($expected, $call($locking));
        } finally {
            $this->connection->rollBack();
        }
        self::assertCount(1, $this->log->queries);
    }

    public static function lockingReads(): iterable
    {
        yield 'pluck' => [
            static fn(ReadQuery $read): array => $read->pluck('stock', ['enabled' => true], ['id' => 'ASC']),
            [5, 0],
        ];
        yield 'value' => [
            static fn(ReadQuery $read): mixed => $read->value('name', ['enabled' => false], ['id' => 'DESC']),
            'desk',
        ];
    }

    public function testALockingReadLocksTheRowsItPlucksWhereTheServerHasRowLocks(): void
    {
        [$connection, $statements] = $this->recordingConnection(
            new PostgreSQLPlatform(),
            [[['stock' => 5], ['stock' => null]], [['stock' => 7]], [['stock' => 9]]],
        );
        $products = new Repository($connection, self::mapping());

        self::assertSame([5, null], $products->forUpdate()->pluck('stock', ['enabled' => true], ['id' => 'ASC']));
        self::assertSame(7, $products->forUpdate()->value('stock', ['enabled' => true], ['id' => 'ASC']));
        self::assertSame(9, $products->read()->value('stock', ['enabled' => true], ['id' => 'ASC']));

        [$pluck, $lockedValue, $plainValue] = array_column($statements->getArrayCopy(), 0);
        self::assertStringStartsWith('SELECT "br_base"."stock" FROM "products" br_base WHERE ', $pluck);
        self::assertStringEndsWith(' ORDER BY "br_base"."id" ASC FOR UPDATE OF "br_base"', $pluck);
        self::assertStringNotContainsString('LIMIT', $pluck);
        self::assertSame($plainValue . ' FOR UPDATE OF "br_base"', $lockedValue);
        self::assertStringEndsWith(' ORDER BY "br_base"."id" ASC LIMIT 1', $plainValue);
    }

    /**
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    private function seed(string $table, array $columns, array $rows): void
    {
        foreach ($rows as $row) {
            $this->connection->insert($table, array_combine($columns, $row));
        }
    }

    /** @param Closure|false|null $hydrate FALSE for a mapping without a hydrator. */
    private static function mapping(Closure|false|null $hydrate = null, ?string $defaultLocale = 'en'): Mapping
    {
        $brands = new Mapping(
            table: 'brands',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
        );

        return new Mapping(
            table: 'products',
            columns: [
                'id' => Types::INTEGER,
                'brand_id' => Types::INTEGER,
                'name' => Types::STRING,
                'stock' => Types::INTEGER,
                'price' => Types::DECIMAL,
                'enabled' => Types::BOOLEAN,
                'released_at' => Types::DATETIME_IMMUTABLE,
                'meta' => Types::JSON,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: $hydrate === false ? null : ($hydrate ?? static fn(array $row): object => (object) $row),
            softDeleteColumn: 'deleted_at',
            translations: new Translations(
                'product_translations',
                'product_id',
                ['title' => Types::STRING],
                $defaultLocale,
            ),
            relations: [
                'brand' => new BelongsTo(
                    static fn(): Mapping => $brands,
                    'brand_id',
                    static function (object $product, ?object $brand): object {
                        $product->brand = $brand;

                        return $product;
                    },
                ),
            ],
        );
    }
}
