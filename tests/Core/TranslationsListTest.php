<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\Translations;
use stdClass;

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

    /**
     * @param array<array-key, string> $columns
     * @param array<string, string> $normalized
     */
    #[DataProvider('columnForms')]
    public function testColumnsAreAlwaysTheMapOfNamesToTypes(array $columns, array $normalized): void
    {
        $translations = new Translations('product_translations', 'product_id', $columns);

        self::assertSame($normalized, $translations->columns);
    }

    /** @return iterable<string, array{array<array-key, string>, array<string, string>}> */
    public static function columnForms(): iterable
    {
        yield 'list' => [
            ['name', 'description'],
            ['name' => 'string', 'description' => 'string'],
        ];
        yield 'list of one' => [['name'], ['name' => Types::STRING]];
        yield 'map of strings' => [
            ['name' => Types::STRING, 'description' => Types::STRING],
            ['name' => 'string', 'description' => 'string'],
        ];
        yield 'map with a text' => [
            ['name' => Types::STRING, 'description' => Types::TEXT],
            ['name' => 'string', 'description' => 'text'],
        ];
        yield 'mixed: a name, then a typed name' => [
            ['name', 'description' => Types::TEXT],
            ['name' => 'string', 'description' => 'text'],
        ];
        yield 'mixed: a typed name, then a name' => [
            ['description' => Types::TEXT, 'name'],
            ['description' => 'text', 'name' => 'string'],
        ];
        yield 'mixed: the order is the one written' => [
            ['summary' => Types::TEXT, 'name', 'description' => Types::TEXT, 'slug', 'title' => Types::STRING],
            ['summary' => 'text', 'name' => 'string', 'description' => 'text', 'slug' => 'string', 'title' => 'string'],
        ];
        yield 'list in reverse order' => [
            ['description', 'name'],
            ['description' => 'string', 'name' => 'string'],
        ];
        yield 'list whose keys are not consecutive' => [
            [3 => 'name', 7 => 'description'],
            ['name' => 'string', 'description' => 'string'],
        ];
        // A list entry is a column, whatever it is called: only a key names a type.
        yield 'list entry spelled as a type' => [['text'], ['text' => 'string']];
    }

    public function testTheThreeFormsOfTheSameColumnsAreTheSameTranslations(): void
    {
        $map = new Translations('product_translations', 'product_id', [
            'name' => Types::STRING,
            'description' => Types::STRING,
        ], 'en', 'language');
        $list = new Translations('product_translations', 'product_id', ['name', 'description'], 'en', 'language');
        $mixed = new Translations(
            'product_translations',
            'product_id',
            ['name', 'description' => Types::STRING],
            'en',
            'language',
        );

        self::assertEquals($map, $list);
        self::assertEquals($map, $mixed);
        self::assertSame($map->columns, $list->columns);
        self::assertSame($map->columns, $mixed->columns);
        self::assertSame('product_translations', $list->table);
        self::assertSame('product_id', $list->foreignKey);
        self::assertSame('en', $list->defaultLocale);
        self::assertSame('language', $list->localeColumn);
    }

    public function testAMappingReadsAListedColumnAsAString(): void
    {
        $listed = $this->mapping(['name', 'description']);
        $typed = $this->mapping(['name' => Types::STRING, 'description' => Types::STRING]);

        self::assertSame(Types::STRING, $listed->fieldType('name'));
        self::assertSame(Types::STRING, $listed->fieldType('description'));
        self::assertSame(
            ['id' => Types::INTEGER, 'sku' => Types::STRING, 'name' => Types::STRING, 'description' => Types::STRING],
            $listed->readColumns(),
        );
        self::assertSame($typed->readColumns(), $listed->readColumns());
        self::assertSame(['id' => Types::INTEGER, 'sku' => Types::STRING], $listed->columns);
    }

    /** @param array<string, mixed> $configuration */
    #[DataProvider('rejectedColumns')]
    public function testInvalidColumnsAreRejected(array $configuration, string $message): void
    {
        try {
            new Translations(...array_replace([
                'table' => 'product_translations',
                'foreignKey' => 'product_id',
                'columns' => ['name'],
            ], $configuration));
            self::fail('Expected the columns to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function rejectedColumns(): iterable
    {
        $names = 'Translation columns must be column names, or column names with their types.';
        $reserved = 'Translation key and locale columns cannot be translated fields.';
        $types = 'Translated columns must use the DBAL string or text type.';

        yield 'empty list' => [['columns' => []], 'Translations require at least one translated column.'];

        yield 'integer entry' => [['columns' => [5]], $names];
        yield 'NULL entry' => [['columns' => [null]], $names];
        yield 'array entry' => [['columns' => [['x']]], $names];
        yield 'boolean entry' => [['columns' => [true]], $names];
        yield 'float entry' => [['columns' => [1.5]], $names];
        yield 'type instance as an entry' => [['columns' => [new StringType()]], $names];
        yield 'entry that is not a name after one that is' => [['columns' => ['name', 5]], $names];
        yield 'entry that is not a name beside a typed name' => [['columns' => ['name' => Types::TEXT, null]], $names];

        yield 'dotted entry' => [['columns' => ['name.title']], 'Invalid SQL identifier "name.title".'];
        yield 'empty entry' => [['columns' => ['']], 'Invalid SQL identifier "".'];
        yield 'entry with a space' => [['columns' => ['na me']], 'Invalid SQL identifier "na me".'];
        yield 'entry starting with a digit' => [['columns' => ['1st']], 'Invalid SQL identifier "1st".'];
        yield 'quoted entry' => [['columns' => ['"name"']], 'Invalid SQL identifier ""name"".'];
        yield 'entry with SQL' => [
            ['columns' => ['name', 'name; DROP TABLE products']],
            'Invalid SQL identifier "name; DROP TABLE products".',
        ];

        yield 'foreign key in the list' => [['columns' => ['name', 'product_id']], $reserved];
        yield 'locale column in the list' => [['columns' => ['locale', 'name']], $reserved];
        yield 'custom locale column in the list' => [
            ['localeColumn' => 'language', 'columns' => ['name', 'language']],
            $reserved,
        ];
        yield 'custom foreign key in the list' => [
            ['foreignKey' => 'owner_id', 'columns' => ['owner_id']],
            $reserved,
        ];

        yield 'named in the list, then with a type' => [
            ['columns' => ['name', 'name' => Types::TEXT]],
            'Translated column "name" is named twice.',
        ];
        yield 'named with a type, then in the list' => [
            ['columns' => ['name' => Types::TEXT, 'name']],
            'Translated column "name" is named twice.',
        ];
        yield 'named with the same type in both forms' => [
            ['columns' => ['description', 'name' => Types::STRING, 'name']],
            'Translated column "name" is named twice.',
        ];
        yield 'named twice in the list' => [
            ['columns' => ['name', 'description', 'description']],
            'Translated column "description" is named twice.',
        ];

        yield 'integer type' => [['columns' => ['name' => Types::INTEGER]], $types];
        yield 'JSON type' => [['columns' => ['name' => Types::JSON]], $types];
        yield 'ASCII string type' => [['columns' => ['name' => Types::ASCII_STRING]], $types];
        yield 'unknown type' => [['columns' => ['name' => 'repo_unknown_translation_type']], $types];
        yield 'NULL type' => [['columns' => ['name' => null]], $types];
        yield 'type instance' => [['columns' => ['name' => new StringType()]], $types];
        yield 'type in another case' => [['columns' => ['name' => 'STRING']], $types];
        yield 'wrong type beside a listed column' => [['columns' => ['name', 'description' => Types::JSON]], $types];
    }

    public function testAColumnNamedAsTheDefaultLocaleColumnIsTranslatedUnderACustomOne(): void
    {
        $translations = new Translations(
            'product_translations',
            'product_id',
            ['locale', 'name'],
            localeColumn: 'language',
        );

        self::assertSame(['locale' => Types::STRING, 'name' => Types::STRING], $translations->columns);
    }

    /** @param array<array-key, string> $columns */
    #[DataProvider('overlappingColumns')]
    public function testAMappingStillRejectsATranslatedColumnOfItsOwnTable(array $columns): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Translated columns must not overlap with base columns.');

        $this->mapping($columns);
    }

    /** @return iterable<string, array{array<array-key, string>}> */
    public static function overlappingColumns(): iterable
    {
        yield 'list' => [['name', 'sku']];
        yield 'map' => [['name' => Types::STRING, 'sku' => Types::STRING]];
        yield 'mixed' => [['sku', 'name' => Types::TEXT]];
        yield 'the primary key in a list' => [['id']];
    }

    /** @param array<array-key, string> $columns */
    #[DataProvider('forms')]
    public function testTheStoreWritesAndReadsTheColumnsOfEveryForm(array $columns): void
    {
        [$products] = $this->products($columns);
        $store = $products->translations();

        $store->save(1, 'en', ['name' => 'Chair', 'description' => 'Four legs']);
        self::assertSame(['name' => 'Chair', 'description' => 'Four legs'], $store->get(1, 'en'));

        // Only locales without a row are seeded, and a field left out takes the column's default.
        self::assertSame(2, $store->seed(1, ['en', 'uk', 'de'], ['name' => 'Seeded']));
        self::assertSame(0, $store->seed(1, ['en', 'uk', 'de'], ['name' => 'Seeded again']));
        self::assertSame(['name' => 'Chair', 'description' => 'Four legs'], $store->get(1, 'en'));
        self::assertSame(['name' => 'Seeded', 'description' => 'none'], $store->get(1, 'uk'));

        // A patch keeps the fields it does not name.
        $store->save(1, 'uk', ['description' => 'Чотири ніжки']);
        $store->save(2, 'en', ['name' => 'Table', 'description' => null]);
        self::assertSame(['name' => 'Seeded', 'description' => 'Чотири ніжки'], $store->get(1, 'uk'));
        self::assertSame(['name' => 'Table', 'description' => null], $store->get(2, 'en'));
        self::assertNull($store->get(3, 'en'));

        self::assertSame([
            'de' => ['name' => 'Seeded', 'description' => 'none'],
            'en' => ['name' => 'Chair', 'description' => 'Four legs'],
            'uk' => ['name' => 'Seeded', 'description' => 'Чотири ніжки'],
        ], $store->all(1));
        self::assertSame([], $store->all(3));

        self::assertSame(1, $store->delete(1, 'de'));
        self::assertSame(0, $store->delete(1, 'de'));
        self::assertSame(['en', 'uk'], array_keys($store->all(1)));
    }

    /** @param array<array-key, string> $columns */
    #[DataProvider('forms')]
    public function testReadsResolveTheColumnsInTheLocaleOfTheRead(array $columns): void
    {
        [$products] = $this->products($columns);
        $this->translate($products);
        $fields = ['id', 'name', 'description'];
        $order = ['id' => 'ASC'];

        // The default locale of the mapping, "en".
        self::assertSame([
            ['id' => 1, 'name' => 'Chair', 'description' => 'Four legs'],
            ['id' => 2, 'name' => 'Table', 'description' => null],
            ['id' => 3, 'name' => null, 'description' => null],
        ], $products->rows($fields, [], $order));
        self::assertSame([
            ['id' => 1, 'name' => 'Стілець', 'description' => null],
            ['id' => 2, 'name' => null, 'description' => null],
            ['id' => 3, 'name' => 'Лампа', 'description' => 'Світить'],
        ], $products->withLocale('uk')->rows($fields, [], $order));
        // Each field falls back on its own.
        self::assertSame([
            ['id' => 1, 'name' => 'Стілець', 'description' => 'Four legs'],
            ['id' => 2, 'name' => 'Table', 'description' => null],
            ['id' => 3, 'name' => 'Лампа', 'description' => 'Світить'],
        ], $products->withLocale('uk', 'en')->rows($fields, [], $order));
        self::assertSame([
            ['id' => 1, 'name' => null, 'description' => null],
            ['id' => 2, 'name' => null, 'description' => null],
            ['id' => 3, 'name' => null, 'description' => null],
        ], $products->withLocale('de')->rows($fields, [], $order));

        $chair = $products->find(1);
        self::assertInstanceOf(stdClass::class, $chair);
        self::assertSame(
            ['id' => 1, 'sku' => 'chair', 'name' => 'Chair', 'description' => 'Four legs'],
            (array) $chair,
        );
        self::assertSame(
            ['id' => 3, 'sku' => 'lamp', 'name' => 'Лампа', 'description' => 'Світить'],
            (array) $products->withLocale('uk', 'en')->findOrFail(3),
        );
        self::assertSame(
            [1 => 'Стілець', 3 => 'Лампа'],
            array_map(
                static fn(object $product): ?string => $product->name,
                $products->withLocale('uk')->findMany([3, 1]),
            ),
        );
    }

    /** @param array<array-key, string> $columns */
    #[DataProvider('forms')]
    public function testTheColumnsFilterSortAndAggregate(array $columns): void
    {
        [$products] = $this->products($columns);
        $this->translate($products);

        self::assertSame([2], $products->pluck('id', ['name' => 'Table']));
        self::assertSame([1, 2], $products->pluck('id', ['name LIKE' => '%a%'], ['id' => 'ASC']));
        self::assertSame([2, 3], $products->pluck('id', ['description' => null], ['id' => 'ASC']));
        self::assertSame([1], $products->pluck('id', ['description !=' => null]));
        self::assertSame([], $products->pluck('id', ['name' => 'Стілець']));

        $ukrainian = $products->withLocale('uk');
        self::assertSame([1], $ukrainian->pluck('id', ['name' => 'Стілець']));
        self::assertSame([1, 3], $ukrainian->pluck('id', ['name IN' => ['Стілець', 'Лампа']], ['id' => 'ASC']));
        self::assertSame([3], $ukrainian->pluck('id', ['description LIKE' => 'Світ%']));
        self::assertSame(1, $ukrainian->count(['name' => null]));
        // "en" names are not seen without a fallback, and are with one.
        self::assertSame([], $ukrainian->pluck('id', ['name' => 'Table']));
        self::assertSame([2], $products->withLocale('uk', 'en')->pluck('id', ['name' => 'Table']));

        // SQLite orders NULL first when ascending.
        self::assertSame([null, 'Chair', 'Table'], $products->pluck('name', [], ['name' => 'ASC']));
        self::assertSame(['Table', 'Chair', null], $products->pluck('name', [], ['name' => 'DESC']));
        self::assertSame(
            ['Table', 'Лампа', 'Стілець'],
            $products->withLocale('uk', 'en')->pluck('name', [], ['name' => 'ASC']),
        );
        self::assertSame([3, 1, 2], $ukrainian->pluck('id', [], ['description' => 'DESC', 'id' => 'ASC']));

        self::assertSame('Chair', $products->read()->min('name'));
        self::assertSame('Стілець', $products->withLocale('uk', 'en')->max('name'));
        self::assertSame('Four legs', $products->value('description', ['id' => 1]));
        self::assertNull($products->value('description', ['id' => 2]));
        self::assertTrue($products->exists(['name' => 'Chair', 'description' => 'Four legs']));
        self::assertFalse($ukrainian->exists(['name' => 'Chair']));
    }

    /** @param array<array-key, string> $columns */
    #[DataProvider('forms')]
    public function testTheColumnsAreWrittenThroughTheStoreOnly(array $columns): void
    {
        [$products, $log] = $this->products($columns);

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

    /** @return iterable<string, array{array<array-key, string>}> */
    public static function forms(): iterable
    {
        yield 'list' => [['name', 'description']];
        yield 'map of strings' => [['name' => Types::STRING, 'description' => Types::STRING]];
        yield 'mixed' => [['name', 'description' => Types::TEXT]];
        yield 'map with a text' => [['name' => Types::STRING, 'description' => Types::TEXT]];
    }

    /**
     * @param array<array-key, string> $listed
     * @param array<string, string> $typed
     */
    #[DataProvider('equivalentForms')]
    public function testAListRunsTheStatementsOfItsMap(array $listed, array $typed): void
    {
        [$fromList, $listLog] = $this->products($listed);
        [$fromMap, $mapLog] = $this->products($typed);

        $results = $this->scenario($fromList);
        self::assertSame($this->scenario($fromMap), $results);
        self::assertSame([
            'seeded' => 1,
            'deleted' => 0,
            'get' => ['description' => 'none', 'name' => 'Стілець'],
            'all' => [
                'en' => ['description' => 'Four legs', 'name' => 'Chair'],
                'uk' => ['description' => 'none', 'name' => 'Стілець'],
            ],
            'find' => ['description' => 'Four legs', 'id' => 1, 'name' => 'Chair', 'sku' => 'chair'],
            'findBy' => [
                ['description' => 'none', 'id' => 1, 'name' => 'Стілець', 'sku' => 'chair'],
                ['description' => null, 'id' => 2, 'name' => 'Table', 'sku' => 'table'],
            ],
            'findMany' => [
                1 => ['description' => 'none', 'id' => 1, 'name' => 'Стілець', 'sku' => 'chair'],
                2 => ['description' => null, 'id' => 2, 'name' => null, 'sku' => 'table'],
            ],
            'rows' => [['description' => 'none', 'id' => 1]],
            'pluck' => ['Chair', 'Table'],
            'value' => 'Four legs',
            'count' => 2,
            'exists' => true,
            'max' => 'Стілець',
        ], $results);
        self::assertSame($mapLog->queries, $listLog->queries);
        // Four writes and eleven reads, each one statement: none is retried or read twice.
        self::assertCount(15, $listLog->queries);
        self::assertStringStartsWith('INSERT INTO "product_translations"', $listLog->queries[0]['sql']);
    }

    /** @return iterable<string, array{array<array-key, string>, array<string, string>}> */
    public static function equivalentForms(): iterable
    {
        yield 'list' => [
            ['name', 'description'],
            ['name' => Types::STRING, 'description' => Types::STRING],
        ];
        yield 'mixed' => [
            ['name', 'description' => Types::TEXT],
            ['name' => Types::STRING, 'description' => Types::TEXT],
        ];
        yield 'mixed, the typed name first' => [
            ['description' => Types::TEXT, 'name'],
            ['description' => Types::TEXT, 'name' => Types::STRING],
        ];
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
            ['id' => Types::INTEGER, 'sku' => Types::STRING, 'name' => Types::STRING, 'description' => Types::STRING],
            $mapping->readColumns(),
        );

        $products = new Repository($this->connection(), $mapping);
        $created = $products->create(['id' => 7, 'sku' => 'stool']);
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
            array_column($products->withLocale('en')->findBy(['name LIKE' => 'Sto%']), 'name'),
        );
    }

    public function testAModelBuiltFromAListIsTheOneBuiltFromTheMap(): void
    {
        $model = self::model();
        $translations = static fn(array $columns): Translations => new Translations(
            'product_translations',
            'product_id',
            $columns,
            'en',
        );
        $fromList = Mapping::of($model, 'products', translations: $translations(['name', 'description']));
        $fromMap = Mapping::of($model, 'products', translations: $translations([
            'name' => Types::STRING,
            'description' => Types::STRING,
        ]));

        self::assertSame($fromMap->columns, $fromList->columns);
        self::assertSame($fromMap->readColumns(), $fromList->readColumns());
        self::assertEquals($fromMap->translations, $fromList->translations);
        self::assertSame(['id' => Types::BIGINT, 'sku' => Types::STRING], $fromList->columns);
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
     * Every store and read operation once, for comparing the statements of two forms.
     *
     * @param Repository<object> $products
     * @return array<string, mixed>
     */
    private function scenario(Repository $products): array
    {
        $store = $products->translations();
        $store->save(1, 'en', ['name' => 'Chair', 'description' => 'Four legs']);
        $seeded = $store->seed(1, ['en', 'uk'], ['name' => 'Стілець']);
        $store->save(2, 'en', ['name' => 'Table', 'description' => null]);
        $deleted = $store->delete(2, 'uk');
        $fallback = $products->withLocale('uk', 'en');

        // Fields by name: the forms of one pair name them in one order, and the pairs in different ones.
        $sorted = static function (array|object|null $row): ?array {
            if ($row === null) {
                return null;
            }
            $row = (array) $row;
            ksort($row);

            return $row;
        };

        return [
            'seeded' => $seeded,
            'deleted' => $deleted,
            'get' => $sorted($store->get(1, 'uk')),
            'all' => array_map($sorted, $store->all(1)),
            'find' => $sorted($products->find(1)),
            'findBy' => array_map($sorted, $fallback->findBy(['name !=' => null], ['name' => 'DESC'])),
            'findMany' => array_map($sorted, $products->withLocale('uk')->findMany([1, 2])),
            'rows' => array_map(
                $sorted,
                $fallback->rows(['id', 'description'], ['description LIKE' => 'no%'], ['description' => 'ASC']),
            ),
            'pluck' => $products->pluck('name', ['name IN' => ['Chair', 'Table']], ['name' => 'ASC']),
            'value' => $products->value('description', ['name' => 'Chair']),
            'count' => $products->count(['description' => null]),
            'exists' => $products->exists(['name LIKE' => 'Tab%']),
            'max' => $fallback->max('name'),
        ];
    }

    /**
     * Translations of three products: the first in both locales, the second in "en" and the third in "uk".
     *
     * @param Repository<object> $products
     */
    private function translate(Repository $products): void
    {
        $store = $products->translations();
        $store->save(1, 'en', ['name' => 'Chair', 'description' => 'Four legs']);
        $store->save(1, 'uk', ['name' => 'Стілець', 'description' => null]);
        $store->save(2, 'en', ['name' => 'Table', 'description' => null]);
        $store->save(3, 'uk', ['name' => 'Лампа', 'description' => 'Світить']);
    }

    /**
     * A repository of three products on a database of its own, and the log of its statements.
     *
     * @param array<array-key, string> $columns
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

        return [new Repository($connection, $this->mapping($columns)), $log];
    }

    /**
     * @param array<array-key, string> $columns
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
        $configuration = new Configuration();
        if ($log !== null) {
            $configuration->setMiddlewares([new Middleware($log)]);
        }
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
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
