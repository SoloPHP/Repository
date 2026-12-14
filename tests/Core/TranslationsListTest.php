<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Database;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\Translations;

final class TranslationsListTest extends TestCase
{
    /** @var list<Connection> */
    private array $connections = [];

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->connections = [];
    }

    public function testAColumnNamedAsTheDefaultLocaleColumnIsTranslatedUnderACustomOne(): void
    {
        $translations = new Translations(
            'product_translations',
            'product_id',
            ['locale', 'name'],
            localeColumn: 'language',
        );

        self::assertSame(['locale', 'name'], $translations->columns);
    }

    public function testListedColumnsAreWrittenThroughTheStoreOnly(): void
    {
        [$products, $log] = $this->products(['name', 'description']);

        $name = 'Unknown mapped column "name" of "products".';
        $description = 'Unknown mapped column "description" of "products".';
        foreach (
            [
                [$name, static fn(): int => $products->insert(['id' => 4, 'sku' => 'sofa', 'name' => 'Sofa'])],
                [$description, static fn(): int => $products->update(1, ['description' => 'Four legs'])],
                [$name, static fn(): int => $products->updateBy(['name' => 'Chair'], ['sku' => 'stool'])],
                [$description, static fn(): int => $products->deleteBy(['description' => null])],
            ] as [$message, $write]
        ) {
            try {
                $write();
                self::fail('A translated field is not a column of the base table.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        $store = $products->translations();
        foreach (
            [
                'A translation patch may contain only configured translated fields.' => ['title' => 'Chair'],
                'Translated values must be strings or NULL.' => ['name' => 5],
            ] as $message => $patch
        ) {
            try {
                $store->save(1, 'en', $patch);
                self::fail('Expected the translation patch to be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        self::assertSame([], $log->statements());
        self::assertSame(3, $products->count());
        self::assertSame([], $store->all(1));
    }

    public function testAModelOfNullableStringsTakesItsTranslatedFieldsFromAList(): void
    {
        $model = self::model();
        $mapping = Mapping::of(
            $model,
            table: 'products',
            types: ['id' => Types::INTEGER],
            translations: new Translations('product_translations', 'product_id', ['name', 'description']),
        );

        self::assertSame($model, $mapping->model);
        self::assertSame(['id' => Types::INTEGER, 'sku' => Types::STRING], $mapping->columns);
        self::assertSame(
            ['id' => Types::INTEGER, 'sku' => Types::STRING, 'name' => Types::TEXT, 'description' => Types::TEXT],
            $mapping->readColumns(),
        );

        $products = new Repository(Database::fromDbal($this->connection()), $mapping);
        $created = $products->insertAndFetch(['id' => 7, 'sku' => 'stool']);
        self::assertInstanceOf($model, $created);
        self::assertSame(
            ['id' => 7, 'sku' => 'stool', 'name' => null, 'description' => null],
            get_object_vars($created),
        );

        $products->translations()->save(7, 'en', ['name' => 'Stool', 'description' => 'Three legs']);
        $products->translations()->save(7, 'uk', ['name' => 'Табурет', 'description' => null]);

        // The mapping has no default locale: a read that names none reads no translation.
        self::assertSame(
            ['id' => 7, 'sku' => 'stool', 'name' => null, 'description' => null],
            get_object_vars($products->findOrFail(7)),
        );
        $english = $products->withLocale('en')->find(7);
        self::assertInstanceOf($model, $english);
        self::assertSame(
            ['id' => 7, 'sku' => 'stool', 'name' => 'Stool', 'description' => 'Three legs'],
            get_object_vars($english),
        );
        self::assertSame(
            ['id' => 7, 'sku' => 'stool', 'name' => 'Табурет', 'description' => null],
            get_object_vars($products->withLocale('uk')->findOrFail(7)),
        );
        self::assertSame(
            ['id' => 7, 'sku' => 'stool', 'name' => 'Табурет', 'description' => 'Three legs'],
            get_object_vars($products->withLocale('uk', 'en')->findOrFail(7)),
        );
        self::assertSame(
            [7],
            array_keys($products->withLocale('uk', 'en')->findMany([7, 8])),
        );
        self::assertSame(
            ['Stool'],
            array_column($products->withLocale('en')->where(['name LIKE' => 'Sto%'])->all(), 'name'),
        );
    }

    /**
     * @param class-string $model
     * @param list<mixed> $columns
     */
    #[DataProvider('unreadableModels')]
    public function testAListedFieldMustBeANullableStringParameterOfTheModel(
        string $model,
        array $columns,
        string $field,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'Translated field "%s" must be a nullable string parameter of %s::__construct(): '
                . 'it reads a string, or NULL where a locale has no translation.',
            $field,
            $model,
        ));

        Mapping::of($model, 'products', translations: new Translations(
            'product_translations',
            'product_id',
            $columns,
        ));
    }

    /** @return iterable<string, array{class-string, list<string>, string}> */
    public static function unreadableModels(): iterable
    {
        yield 'a string that takes no NULL' => [
            (new class (1, 'x') {
                public function __construct(public int $id, public string $name)
                {
                }
            })::class,
            ['name'],
            'name',
        ];
        yield 'a nullable integer' => [
            (new class (1) {
                public function __construct(public int $id, public ?int $name = null)
                {
                }
            })::class,
            ['name'],
            'name',
        ];
        yield 'no such parameter' => [self::model(), ['name', 'summary'], 'summary'];
    }

    public function testTypesCannotNameAListedField(): void
    {
        $model = self::model();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            sprintf('Types must name base columns, which are parameters of %s::__construct().', $model),
        );

        Mapping::of(
            $model,
            'products',
            types: ['description' => Types::TEXT],
            translations: new Translations('product_translations', 'product_id', ['name', 'description']),
        );
    }

    /**
     * A repository of three products on a database of its own, and the log of its statements.
     *
     * @param list<string> $columns
     * @return array{Repository<object>, QueryLog}
     */
    private function products(array $columns): array
    {
        $log = new QueryLog();
        $connection = $this->connection($log);
        foreach ([1 => 'chair', 2 => 'table', 3 => 'lamp'] as $id => $sku) {
            $connection->insert('products', ['id' => $id, 'sku' => $sku]);
        }
        $log->reset();

        return [new Repository(Database::fromDbal($connection), $this->mapping($columns)), $log];
    }

    /**
     * @param list<string> $columns
     * @return Mapping<object>
     */
    private function mapping(array $columns): Mapping
    {
        return new Mapping(
            table: 'products',
            columns: ['id' => Types::INTEGER, 'sku' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
            translations: new Translations('product_translations', 'product_id', $columns, 'en'),
        );
    }

    private function connection(?QueryLog $log = null): Connection
    {
        $connection = $log?->sqlite() ?? DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE products (id INTEGER PRIMARY KEY, sku TEXT NOT NULL)');
        $connection->executeStatement(
            'CREATE TABLE product_translations ('
            . 'product_id INTEGER NOT NULL REFERENCES products (id), locale TEXT NOT NULL, '
            . 'name TEXT, description TEXT DEFAULT \'none\', UNIQUE (product_id, locale))',
        );
        $this->connections[] = $connection;

        return $connection;
    }

    /**
     * A model whose translated constructor parameters are nullable strings.
     *
     * @return class-string
     */
    private static function model(): string
    {
        return (new class (1, 'x') {
            public function __construct(
                public int $id,
                public string $sku,
                public ?string $name = null,
                public ?string $description = null,
            ) {
            }
        })::class;
    }
}
