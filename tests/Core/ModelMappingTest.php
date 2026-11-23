<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use DateTime;
use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\TypeRegistry;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Mapping;
use Solo\Repository\Relations\Relation;
use Solo\Repository\Tests\Core\Fixtures\MappingValue;
use Solo\Repository\Tests\Core\Fixtures\MappingValueType;
use Solo\Repository\Tests\Core\Fixtures\ModelLabeled;
use Solo\Repository\Tests\Core\Fixtures\ModelOrder;
use Solo\Repository\Tests\Core\Fixtures\ModelOrderPriority;
use Solo\Repository\Tests\Core\Fixtures\ModelOrderStatus;
use Solo\Repository\Tests\Core\Fixtures\ModelVatRate;
use Solo\Repository\Tests\Core\Fixtures\SqliteRowMapper;
use Solo\Repository\Tests\Fixtures\CounterScenario;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;
use stdClass;
use Stringable;
use ValueError;

final class ModelMappingTest extends TestCase
{
    public function testColumnsFollowTheConstructorTypesInTheirOrder(): void
    {
        $mapping = $this->orders();

        self::assertSame(ModelOrder::class, $mapping->model);
        self::assertSame('orders', $mapping->table);
        self::assertSame([
            'id' => Types::BIGINT,
            'number' => Types::STRING,
            'paid' => Types::BOOLEAN,
            'weight' => Types::FLOAT,
            'tags' => Types::JSON,
            'placed_at' => 'datetime',
            'shipped_at' => Types::DATETIME_IMMUTABLE,
            'status' => Types::STRING,
            'priority' => Types::BIGINT,
            'total' => Types::DECIMAL,
        ], $mapping->columns);
        self::assertSame(Types::STRING, $mapping->fieldType('note'));
    }

    public function testTheHydratorBuildsTheModelFromTheConvertedRow(): void
    {
        $mapper = SqliteRowMapper::for($this->orders());

        $order = $mapper->hydrate($mapper->convert($this->row()));

        self::assertInstanceOf(ModelOrder::class, $order);
        self::assertSame(7, $order->id);
        self::assertTrue($order->paid);
        self::assertSame(1.5, $order->weight);
        self::assertSame(['gift'], $order->tags);
        self::assertInstanceOf(DateTime::class, $order->placed_at);
        self::assertSame('2026-11-20 10:00:00', $order->placed_at->format('Y-m-d H:i:s'));
        self::assertNull($order->shipped_at);
        self::assertSame(ModelOrderStatus::Paid, $order->status);
        self::assertSame(ModelOrderPriority::High, $order->priority);
        self::assertSame('19.90', $order->total);
        self::assertNull($order->note);
        self::assertSame('none', $order->legacy);
    }

    public function testANullableEnumReadsNullAndAnImmutableDateItsClass(): void
    {
        $mapper = SqliteRowMapper::for($this->orders());

        $order = $mapper->hydrate($mapper->convert($this->row([
            'shipped_at' => '2026-11-21 08:30:00',
            'status' => 'new',
            'priority' => null,
            'note' => 'fragile',
        ])));

        self::assertNull($order->priority);
        self::assertSame(ModelOrderStatus::New, $order->status);
        self::assertInstanceOf(DateTimeImmutable::class, $order->shipped_at);
        self::assertSame('fragile', $order->note);
    }

    public function testAnUnknownEnumValueFailsTheRead(): void
    {
        $mapper = SqliteRowMapper::for($this->orders());

        $this->expectException(ValueError::class);
        $mapper->hydrate($mapper->convert($this->row(['status' => 'lost'])));
    }

    public function testSmallintIntegerAndTextColumnsNeedNoTypesOnSqlite(): void
    {
        $run = static function (Mapping $mapping): array {
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $connection->createSchemaManager()->createSchemaObjects(CounterScenario::schema());

            return CounterScenario::run($connection, $mapping);
        };

        $exact = $run(CounterScenario::exactMapping());

        self::assertSame($exact, $run(CounterScenario::derivedMapping()));
        self::assertSame(CounterScenario::first(), $exact['find']);
    }

    public function testAnEnumIsBuiltFromItsBackingValueReadAsTheOtherScalar(): void
    {
        $model = new class (ModelOrderPriority::Low, ModelVatRate::Standard) {
            public function __construct(public ModelOrderPriority $priority, public ModelVatRate $vat)
            {
            }
        };
        $mapping = Mapping::of(
            $model::class,
            table: 'rates',
            types: ['priority' => Types::STRING, 'vat' => Types::SMALLINT],
            primaryKey: null,
        );
        $mapper = SqliteRowMapper::for($mapping);

        $row = $mapper->hydrate($mapper->convert(['priority' => '2', 'vat' => '20']));

        self::assertSame(ModelOrderPriority::High, $row->priority);
        self::assertSame(ModelVatRate::Standard, $row->vat);
    }

    public function testTypesMapAParameterWhoseTypeImpliesNone(): void
    {
        $model = new class (1, null) {
            public function __construct(public int|string $id, public mixed $extra)
            {
            }
        };

        $mapping = Mapping::of($model::class, table: 'rows', types: ['id' => Types::BIGINT, 'extra' => Types::JSON]);
        $mapper = SqliteRowMapper::for($mapping);
        $row = $mapper->hydrate($mapper->convert(['id' => '5', 'extra' => '{"a":1}']));

        self::assertSame(['id' => Types::BIGINT, 'extra' => Types::JSON], $mapping->columns);
        self::assertSame(5, $row->id);
        self::assertSame(['a' => 1], $row->extra);
    }

    public function testTypesNameTheColumnOfAParameterWithoutADefaultType(): void
    {
        $model = new class (1, new MappingValue('x')) {
            public function __construct(public int $id, public MappingValue $code)
            {
            }
        };
        $mapping = Mapping::of($model::class, table: 'codes', types: ['code' => 'repo_model_value']);
        $types = new TypeRegistry(['repo_model_value' => MappingValueType::class]);
        $mapper = SqliteRowMapper::for($mapping, (new Configuration())->setTypeProvider($types));

        $row = $mapper->hydrate($mapper->convert(['id' => '1', 'code' => 'SKU-1']));

        self::assertInstanceOf($model::class, $row);
        self::assertInstanceOf(MappingValue::class, $row->code);
        self::assertSame('SKU-1', $row->code->value);
    }

    public function testTheRestOfTheMappingIsPassedOn(): void
    {
        $model = new class ('a', null) {
            public function __construct(public string $code, public ?DateTimeImmutable $deleted_at)
            {
            }
        };

        $mapping = Mapping::of(
            $model::class,
            table: 'codes',
            primaryKey: 'code',
            generatedId: false,
            softDeleteColumn: 'deleted_at',
        );

        self::assertSame('code', $mapping->primaryKey);
        self::assertFalse($mapping->generatedId);
        self::assertSame('deleted_at', $mapping->softDeleteColumn);
    }

    public function testAHandWrittenMappingNamesItsModelOnlyWhenAsked(): void
    {
        $hydrate = static fn (array $row): stdClass => (object) $row;

        self::assertNull((new Mapping('notes', ['id' => Types::BIGINT], $hydrate))->model);
        self::assertSame(
            stdClass::class,
            (new Mapping('notes', ['id' => Types::BIGINT], $hydrate, model: stdClass::class))->model,
        );
    }

    #[DataProvider('modelsWithoutAMappableConstructor')]
    public function testAModelWithoutAMappableConstructorIsRejected(string $model): void
    {
        $this->expectException(InvalidArgumentException::class);

        /** @var class-string $model */
        Mapping::of($model, table: 'rows');
    }

    /** @return iterable<string, array{string}> */
    public static function modelsWithoutAMappableConstructor(): iterable
    {
        yield 'no class' => ['Solo\Repository\Tests\Core\Fixtures\NoSuchModel'];
        yield 'abstract class' => [Relation::class];
        yield 'interface' => [Stringable::class];
        yield 'enum' => [ModelOrderStatus::class];
        yield 'variadic parameter' => [(new class (1) {
            public function __construct(int ...$id)
            {
            }
        })::class];
        yield 'union type' => [(new class (1) {
            public function __construct(public int|string $id)
            {
            }
        })::class];
        yield 'no type' => [(new class (1) {
            /** @param mixed $id */
            public function __construct(public $id)
            {
            }
        })::class];
        yield 'mixed' => [(new class (1) {
            public function __construct(public mixed $id)
            {
            }
        })::class];
        yield 'class without a default type' => [(new class (new MappingValue('x')) {
            public function __construct(public MappingValue $id)
            {
            }
        })::class];
        yield 'interface of backed enums' => [(new class (ModelVatRate::Standard) {
            public function __construct(public ModelLabeled $id)
            {
            }
        })::class];
        yield 'enum without a backing type' => [(new class (Visibility::All) {
            public function __construct(public Visibility $id)
            {
            }
        })::class];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsAreRejected(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->orders(...$arguments);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidSettings(): iterable
    {
        yield 'type of no parameter' => [['types' => ['total' => Types::DECIMAL, 'missing' => Types::STRING]]];
        yield 'type of a translated field' => [['types' => ['total' => Types::DECIMAL, 'note' => Types::TEXT]]];
        yield 'type that is not a name' => [['types' => ['total' => 1]]];
        yield 'except as a map' => [['except' => ['legacy' => true]]];
        yield 'except of no parameter' => [['except' => ['legacy', 'missing']]];
        yield 'except without a default' => [['except' => ['legacy', 'number']]];
        yield 'except with a type' => [['types' => ['total' => Types::DECIMAL, 'legacy' => Types::TEXT]]];
        yield 'except of a translated field' => [['except' => ['legacy', 'note']]];
        yield 'translated field of no parameter' => [['translated' => ['note' => Types::STRING, 'missing' => Types::STRING]]];
        yield 'translated field that cannot be NULL' => [['translated' => ['number' => Types::STRING]]];
        yield 'translated field that is not a string' => [['translated' => ['priority' => Types::STRING]]];
        yield 'invalid column of the mapping' => [['primaryKey' => 'missing']];
    }

    /**
     * The database row of a paid high-priority order, with these values in its place.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function row(array $values = []): array
    {
        return [
            'id' => '7',
            'number' => 'A-7',
            'paid' => 1,
            'weight' => '1.5',
            'tags' => '["gift"]',
            'placed_at' => '2026-11-20 10:00:00',
            'shipped_at' => null,
            'status' => 'paid',
            'priority' => '2',
            'total' => '19.90',
            'note' => null,
            ...$values,
        ];
    }

    /**
     * @param array<mixed> $types
     * @param array<mixed> $except
     * @param array<string, string> $translated
     * @return Mapping<ModelOrder>
     */
    private function orders(
        array $types = ['total' => Types::DECIMAL],
        array $except = ['legacy'],
        array $translated = ['note' => Types::STRING],
        ?string $primaryKey = 'id',
    ): Mapping {
        /** @var array<string, string> $types */
        /** @var list<string> $except */
        return Mapping::of(
            ModelOrder::class,
            table: 'orders',
            types: $types,
            except: $except,
            primaryKey: $primaryKey,
            translations: new Translations('order_translations', 'order_id', $translated),
        );
    }
}
