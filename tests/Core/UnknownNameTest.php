<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Filter;
use Solo\Repository\Internal\UnknownName;
use Solo\Repository\Load;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\BelongsToMany;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\Translations;

final class UnknownNameTest extends TestCase
{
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
                'CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL, parent_id INTEGER)',
                'CREATE TABLE products (id INTEGER PRIMARY KEY, sku TEXT NOT NULL UNIQUE, name TEXT NOT NULL, '
                    . 'quantity INTEGER NOT NULL DEFAULT 0, category_id INTEGER, deleted_at DATETIME)',
                'CREATE TABLE product_translations (product_id INTEGER NOT NULL, locale TEXT NOT NULL, title TEXT, '
                    . 'UNIQUE (product_id, locale))',
                'CREATE TABLE variants (id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL, code TEXT NOT NULL)',
                'CREATE TABLE tags (id INTEGER PRIMARY KEY, slug TEXT NOT NULL)',
                'CREATE TABLE product_tags (product_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, '
                    . 'UNIQUE (product_id, tag_id))',
                "INSERT INTO categories VALUES (1, 'Furniture', NULL), (2, 'Chairs', 1)",
                "INSERT INTO products VALUES (1, 'chair', 'Chair', 3, 2, NULL), (2, 'desk', 'Desk', 1, 1, NULL)",
                "INSERT INTO product_translations VALUES (1, 'en', 'A chair')",
                "INSERT INTO variants VALUES (1, 1, 'chair-red')",
                "INSERT INTO tags VALUES (1, 'sale')",
                'INSERT INTO product_tags VALUES (1, 1)',
            ] as $sql
        ) {
            $this->connection->executeStatement($sql);
        }
        $this->products = new Repository($this->connection, self::productMapping());
        $this->log->reset();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testTheMessageNamesTheKindTheNameAndTheTable(): void
    {
        self::assertSame(
            'Unknown mapped column "color" of "products".',
            UnknownName::message('column', 'color', 'products', ['id', 'sku']),
        );
        self::assertSame(
            'Unknown mapped field "color" of "items".',
            UnknownName::message('field', 'color', 'items', ['id', 'sku']),
        );
        self::assertSame(
            'Unknown mapped relation "color" of "order_lines".',
            UnknownName::message('relation', 'color', 'order_lines', ['id', 'sku']),
        );
    }

    public function testALikelyMisspellingIsSuggestedAfterTheTable(): void
    {
        self::assertSame(
            'Unknown mapped column "quantty" of "products"; did you mean "quantity"?',
            UnknownName::message('column', 'quantty', 'products', ['id', 'sku', 'quantity']),
        );
        self::assertSame(
            'Unknown mapped relation "categry" of "products"; did you mean "category"?',
            UnknownName::message('relation', 'categry', 'products', ['tags', 'category']),
        );
    }

    /**
     * The example of the 1.8 contract, word for word: two neighbouring letters swapped, the most
     * common slip there is.
     */
    public function testTheTransposedNameOfTheContractExampleIsSuggested(): void
    {
        self::assertSame(
            'Unknown mapped column "nmae" of "products"; did you mean "name"?',
            UnknownName::message('column', 'nmae', 'products', ['id', 'sku', 'name']),
        );
    }

    /**
     * A name is suggested when it is within max(1, intdiv(strlen(name), 3)) edits.
     *
     * @param int $edits The Levenshtein distance between the two names, which the test checks.
     */
    #[DataProvider('thresholds')]
    public function testANameWithinAThirdOfTheLengthInEditsIsSuggested(
        string $name,
        string $known,
        int $edits,
        bool $suggested,
    ): void {
        self::assertSame($edits, levenshtein($name, $known), 'The case states its distance.');

        self::assertSame(
            $suggested
                ? sprintf('Unknown mapped column "%s" of "products"; did you mean "%s"?', $name, $known)
                : sprintf('Unknown mapped column "%s" of "products".', $name),
            UnknownName::message('column', $name, 'products', [$known]),
        );
    }

    /** @return iterable<string, array{string, string, int, bool}> */
    public static function thresholds(): iterable
    {
        yield 'length 1: one edit of one allowed' => ['x', 'y', 1, true];
        yield 'length 1: two edits of one allowed' => ['x', 'yz', 2, false];
        yield 'length 2: one edit of one allowed' => ['id', 'uid', 1, true];
        yield 'length 2: two edits of one allowed' => ['id', 'uuid', 2, false];
        yield 'length 3: one edit of one allowed' => ['sku', 'skus', 1, true];
        yield 'length 3: two edits of one allowed' => ['sku', 'slug', 2, false];
        yield 'length 5: one edit of one allowed' => ['price', 'prize', 1, true];
        yield 'length 5: two edits of one allowed' => ['pirce', 'price', 2, false];
        yield 'length 6: two edits of two allowed' => ['statsu', 'status', 2, true];
        yield 'length 6: two insertions of two allowed' => ['active', 'inactive', 2, true];
        yield 'length 6: three edits of two allowed' => ['active', 'archived', 3, false];
        yield 'length 8: two edits of two allowed' => ['quantity', 'quality', 2, true];
        yield 'length 8: three edits of two allowed' => ['quantity', 'quantities', 3, false];
        yield 'length 9: three edits of three allowed' => ['createdat', 'created_on', 3, true];
        yield 'length 9: four edits of three allowed' => ['createdat', 'updated_at', 4, false];
    }

    public function testNamesAreComparedWithoutCaseAndSuggestedAsTheMappingSpellsThem(): void
    {
        self::assertSame(
            'Unknown mapped field "createdat" of "posts"; did you mean "createdAt"?',
            UnknownName::message('field', 'createdat', 'posts', ['id', 'createdAt']),
        );
        self::assertSame(
            'Unknown mapped field "SKU" of "posts"; did you mean "sku"?',
            UnknownName::message('field', 'SKU', 'posts', ['id', 'sku']),
        );
        // Three letters differ in case and one is missing: one edit, not four.
        self::assertSame(
            'Unknown mapped field "NAM" of "posts"; did you mean "Name"?',
            UnknownName::message('field', 'NAM', 'posts', ['Name']),
        );
    }

    public function testTheClosestNameWinsWhereverItStands(): void
    {
        // "creator" is two edits away and "create" one; both are within the two allowed.
        self::assertSame(2, levenshtein('created', 'creator'));
        self::assertSame(1, levenshtein('created', 'create'));

        $expected = 'Unknown mapped column "created" of "posts"; did you mean "create"?';
        self::assertSame($expected, UnknownName::message('column', 'created', 'posts', ['creator', 'create']));
        self::assertSame($expected, UnknownName::message('column', 'created', 'posts', ['create', 'creator']));
        self::assertSame(
            $expected,
            UnknownName::message('column', 'created', 'posts', ['id', 'creator', 'title', 'create', 'creators']),
        );
    }

    public function testOfEquallyCloseNamesTheFirstWins(): void
    {
        self::assertSame(
            'Unknown mapped column "rat" of "pets"; did you mean "cat"?',
            UnknownName::message('column', 'rat', 'pets', ['cat', 'bat', 'hat']),
        );
        self::assertSame(
            'Unknown mapped column "rat" of "pets"; did you mean "bat"?',
            UnknownName::message('column', 'rat', 'pets', ['dog', 'bat', 'cat']),
        );
        // Equal after folding the case as well.
        self::assertSame(
            'Unknown mapped column "NAME" of "pets"; did you mean "Name"?',
            UnknownName::message('column', 'NAME', 'pets', ['Name', 'name']),
        );
    }

    public function testANameOfSixtyFourBytesIsComparedAndALongerOneIsNot(): void
    {
        $name = str_repeat('a', 64);
        $near = str_repeat('a', 63) . 'b';
        self::assertSame(
            sprintf('Unknown mapped column "%s" of "items"; did you mean "%s"?', $name, $near),
            UnknownName::message('column', $name, 'items', [$near]),
        );

        // One edit away, with twenty-one allowed by its length: only the length keeps it from a suggestion.
        $long = str_repeat('a', 65);
        self::assertSame(
            sprintf('Unknown mapped column "%s" of "items".', $long),
            UnknownName::message('column', $long, 'items', [$name, $near]),
        );
    }

    public function testAKnownNameLongerThanSixtyFourBytesIsNotSuggested(): void
    {
        $name = str_repeat('a', 64);
        $long = str_repeat('a', 65);
        $near = str_repeat('a', 62) . 'bc';

        self::assertSame(
            sprintf('Unknown mapped column "%s" of "items".', $name),
            UnknownName::message('column', $name, 'items', [$long]),
        );
        // The long name is closer, and is passed over for the one that is compared.
        self::assertSame(
            sprintf('Unknown mapped column "%s" of "items"; did you mean "%s"?', $name, $near),
            UnknownName::message('column', $name, 'items', [$long, $near]),
        );
    }

    public function testTheLengthIsCountedInBytes(): void
    {
        // 33 two-byte letters: 66 bytes, and two byte edits from a known name of 64.
        $name = str_repeat('я', 33);
        $known = str_repeat('я', 32);
        self::assertSame(66, strlen($name));
        self::assertSame(2, levenshtein($name, $known));

        self::assertSame(
            sprintf('Unknown mapped field "%s" of "items".', $name),
            UnknownName::message('field', $name, 'items', [$known]),
        );
    }

    public function testAnEmptyNameGetsNoSuggestion(): void
    {
        // A one-letter name is one edit from nothing, and nothing is not a misspelling of it.
        self::assertSame(
            'Unknown mapped column "" of "items".',
            UnknownName::message('column', '', 'items', ['a', 'id']),
        );
        self::assertSame('Unknown mapped relation "" of "items".', UnknownName::message('relation', '', 'items', []));
    }

    public function testAMappingWithoutNamesOfTheKindSuggestsNone(): void
    {
        self::assertSame(
            'Unknown mapped relation "category" of "products".',
            UnknownName::message('relation', 'category', 'products', []),
        );
    }

    public function testTheNameIsQuotedAsGivenWhateverItHolds(): void
    {
        self::assertSame(
            'Unknown mapped field "100%s %d" of "items".',
            UnknownName::message('field', '100%s %d', 'items', ['id']),
        );
        self::assertSame(
            'Unknown mapped field "id; DROP TABLE items" of "items".',
            UnknownName::message('field', 'id; DROP TABLE items', 'items', ['id']),
        );
        self::assertSame(
            'Unknown mapped field "%d" of "items"; did you mean "%s"?',
            UnknownName::message('field', '%d', 'items', ['%s']),
        );
    }

    public function testAMappingAnswersItsUnknownNamesByKind(): void
    {
        $mapping = self::productMapping();

        self::assertSame(
            'Unknown mapped column "nme" of "products"; did you mean "name"?',
            self::message(static fn(): string => $mapping->columnType('nme')),
        );
        self::assertSame(
            'Unknown mapped field "nme" of "products"; did you mean "name"?',
            self::message(static fn(): string => $mapping->fieldType('nme')),
        );
        self::assertSame(
            'Unknown mapped relation "categry" of "products"; did you mean "category"?',
            self::message(static fn(): object => $mapping->relation('categry')),
        );
        self::assertSame(
            'Unknown mapped relation "categry" of "products"; did you mean "category"?',
            self::message(static fn(): object => $mapping->requireBelongsTo('categry', 'A criteria path')),
        );
    }

    public function testATranslatedFieldIsSuggestedToAReadAndNotToAWrite(): void
    {
        $mapping = self::productMapping();

        // A field: the columns and the translated fields.
        self::assertSame(
            'Unknown mapped field "titl" of "products"; did you mean "title"?',
            self::message(static fn(): string => $mapping->fieldType('titl')),
        );
        // A column: "title" is none, and no column is near it.
        self::assertSame(
            'Unknown mapped column "titl" of "products".',
            self::message(static fn(): string => $mapping->columnType('titl')),
        );
        self::assertSame(
            'Unknown mapped column "title" of "products".',
            self::message(static fn(): string => $mapping->columnType('title')),
        );
    }

    /** @param Closure(): mixed $define */
    #[DataProvider('mappingDefinitions')]
    public function testAMappingNamesItsTableForAColumnItsDefinitionMisspells(Closure $define, string $message): void
    {
        self::assertSame($message, self::message($define));
    }

    /** @return iterable<string, array{Closure(): mixed, string}> */
    public static function mappingDefinitions(): iterable
    {
        $columns = ['id' => Types::INTEGER, 'category_id' => Types::INTEGER, 'deleted_at' => Types::DATETIME_IMMUTABLE];
        $hydrate = static fn(array $row): object => (object) $row;

        yield 'primary key' => [
            static fn(): Mapping => new Mapping('products', $columns, $hydrate, primaryKey: 'idd'),
            'Unknown mapped column "idd" of "products"; did you mean "id"?',
        ];
        yield 'soft-delete column' => [
            static fn(): Mapping => new Mapping('products', $columns, $hydrate, softDeleteColumn: 'deleted_att'),
            'Unknown mapped column "deleted_att" of "products"; did you mean "deleted_at"?',
        ];
        yield 'foreign key of a BelongsTo relation' => [
            static fn(): Mapping => new Mapping('products', $columns, $hydrate, relations: [
                'category' => new BelongsTo(static fn(): Mapping => self::categoryMapping(), 'categry_id'),
            ]),
            'Unknown mapped column "categry_id" of "products"; did you mean "category_id"?',
        ];
        yield 'page order key' => [
            static fn(): Mapping => new Mapping(
                'product_tags',
                ['product_id' => Types::INTEGER, 'tag_id' => Types::INTEGER],
                primaryKey: null,
                pageOrderKey: ['product_id', 'tag_idd'],
            ),
            'Unknown mapped column "tag_idd" of "product_tags"; did you mean "tag_id"?',
        ];
        yield 'page order key far from every column' => [
            static fn(): Mapping => new Mapping(
                'product_tags',
                ['product_id' => Types::INTEGER, 'tag_id' => Types::INTEGER],
                primaryKey: null,
                pageOrderKey: ['shelf'],
            ),
            'Unknown mapped column "shelf" of "product_tags".',
        ];
    }

    /** @param Closure(Repository<object>): mixed $call */
    #[DataProvider('repositoryCalls')]
    public function testTheMessageReachesTheCallerBeforeAnySql(Closure $call, string $message): void
    {
        $before = $this->snapshot();

        try {
            $call($this->products);
            self::fail('Expected the unknown name to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertSame([], $this->log->statements());
        self::assertSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{Closure(Repository<object>): mixed, string}> */
    public static function repositoryCalls(): iterable
    {
        $field = 'Unknown mapped field "nme" of "products"; did you mean "name"?';
        $column = 'Unknown mapped column "nme" of "products"; did you mean "name"?';
        $relation = 'Unknown mapped relation "categry" of "products"; did you mean "category"?';
        $targetField = 'Unknown mapped field "nme" of "categories"; did you mean "name"?';
        $targetRelation = 'Unknown mapped relation "parnt" of "categories"; did you mean "parent"?';

        // Read criteria name fields.
        yield 'findBy criteria' => [static fn(Repository $r): mixed => $r->findBy(['nme' => 'Chair']), $field];
        yield 'findOneBy criteria' => [static fn(Repository $r): mixed => $r->findOneBy(['nme' => 'Chair']), $field];
        yield 'criteria with an operator' => [
            static fn(Repository $r): mixed => $r->findBy(['nme LIKE' => 'Cha%']),
            $field,
        ];
        yield 'criteria in a group' => [
            static fn(Repository $r): mixed => $r->findBy(Filter::any(['id' => 1], Filter::not(['nme' => 'Chair']))),
            $field,
        ];
        yield 'criteria folded away by an empty IN' => [
            static fn(Repository $r): mixed => $r->findBy(Filter::all(['id IN' => []], ['nme' => 'Chair'])),
            $field,
        ];
        yield 'count criteria' => [static fn(Repository $r): mixed => $r->count(['nme' => 'Chair']), $field];
        yield 'exists criteria' => [static fn(Repository $r): mixed => $r->exists(['nme' => 'Chair']), $field];
        yield 'page criteria' => [
            static fn(Repository $r): mixed => $r->page(new PageRequest(1, 10), ['nme' => 'Chair']),
            $field,
        ];
        yield 'iterateById criteria' => [
            static fn(Repository $r): mixed => $r->read()->iterateById(['nme' => 'Chair']),
            $field,
        ];
        yield 'queryBuilder criteria' => [
            static fn(Repository $r): mixed => $r->read()->queryBuilder('p', ['nme' => 'Chair']),
            $field,
        ];
        yield 'a translated field of a read' => [
            static fn(Repository $r): mixed => $r->withLocale('en')->findBy(['titl' => 'A chair']),
            'Unknown mapped field "titl" of "products"; did you mean "title"?',
        ];
        yield 'a name near none' => [
            static fn(Repository $r): mixed => $r->findBy(['weight' => 1]),
            'Unknown mapped field "weight" of "products".',
        ];

        // Orders, projections and aggregates name fields.
        yield 'findBy order' => [static fn(Repository $r): mixed => $r->findBy([], ['nme' => 'ASC']), $field];
        yield 'page order' => [
            static fn(Repository $r): mixed => $r->page(new PageRequest(1, 10, ['nme' => 'DESC'])),
            $field,
        ];
        yield 'rows columns' => [static fn(Repository $r): mixed => $r->rows(['id', 'nme']), $field];
        yield 'rows criteria' => [static fn(Repository $r): mixed => $r->rows(['id'], ['nme' => 'Chair']), $field];
        yield 'rows order' => [static fn(Repository $r): mixed => $r->rows(['id'], [], ['nme' => 'ASC']), $field];
        yield 'pluck field' => [static fn(Repository $r): mixed => $r->pluck('nme'), $field];
        yield 'value field' => [static fn(Repository $r): mixed => $r->value('nme'), $field];
        yield 'sum field' => [
            static fn(Repository $r): mixed => $r->read()->sum('quantty'),
            'Unknown mapped field "quantty" of "products"; did you mean "quantity"?',
        ];
        yield 'max field' => [static fn(Repository $r): mixed => $r->read()->max('nme'), $field];

        // Writes name base columns, in their criteria and in their data.
        yield 'updateBy criteria' => [
            static fn(Repository $r): mixed => $r->updateBy(['nme' => 'Chair'], ['quantity' => 9]),
            $column,
        ];
        yield 'deleteBy criteria' => [static fn(Repository $r): mixed => $r->deleteBy(['nme' => 'Chair']), $column];
        yield 'purgeBy criteria' => [static fn(Repository $r): mixed => $r->purgeBy(['nme' => 'Chair']), $column];
        yield 'write criteria in a group' => [
            static fn(Repository $r): mixed => $r->deleteBy(Filter::all(['id' => 1], ['nme !=' => 'Chair'])),
            $column,
        ];
        yield 'insert data' => [
            static fn(Repository $r): mixed => $r->insert(['sku' => 'lamp', 'nme' => 'Lamp']),
            $column,
        ];
        yield 'insertGetId data' => [
            static fn(Repository $r): mixed => $r->insertGetId(['sku' => 'lamp', 'nme' => 'Lamp']),
            $column,
        ];
        yield 'insertMany data' => [
            static fn(Repository $r): mixed => $r->insertMany([
                ['sku' => 'lamp', 'name' => 'Lamp'],
                ['sku' => 'sofa', 'nme' => 'Sofa'],
            ]),
            $column,
        ];
        yield 'create data' => [
            static fn(Repository $r): mixed => $r->create(['sku' => 'lamp', 'nme' => 'Lamp']),
            $column,
        ];
        yield 'update patch' => [static fn(Repository $r): mixed => $r->update(1, ['nme' => 'Stool']), $column];
        yield 'updateBy patch' => [
            static fn(Repository $r): mixed => $r->updateBy(['id' => 1], ['nme' => 'Stool']),
            $column,
        ];
        yield 'updateOrFail patch' => [
            static fn(Repository $r): mixed => $r->updateOrFail(1, ['nme' => 'Stool']),
            $column,
        ];
        yield 'updateOrFail patch for an ID no row has' => [
            static fn(Repository $r): mixed => $r->updateOrFail(999, ['nme' => 'Stool']),
            $column,
        ];
        yield 'upsert key' => [
            static fn(Repository $r): mixed => $r->upsert(['skuu' => 'chair'], ['name' => 'Stool']),
            'Unknown mapped column "skuu" of "products"; did you mean "sku"?',
        ];
        yield 'upsert data' => [
            static fn(Repository $r): mixed => $r->upsert(['sku' => 'chair'], ['nme' => 'Stool']),
            $column,
        ];
        yield 'upsert insert-only values' => [
            static fn(Repository $r): mixed => $r->upsert(['sku' => 'chair'], [], ['nme' => 'Stool']),
            $column,
        ];
        yield 'a translated field in a patch' => [
            static fn(Repository $r): mixed => $r->update(1, ['title' => 'A stool']),
            'Unknown mapped column "title" of "products".',
        ];
        yield 'a translated field in write criteria' => [
            static fn(Repository $r): mixed => $r->deleteBy(['title' => 'A chair']),
            'Unknown mapped column "title" of "products".',
        ];

        // Relations are named by loads, related filters, paths and link sets.
        yield 'with() of findBy' => [static fn(Repository $r): mixed => $r->with(['categry'])->findBy(), $relation];
        yield 'with() of find' => [static fn(Repository $r): mixed => $r->with(['categry'])->find(1), $relation];
        yield 'with() of findMany without IDs' => [
            static fn(Repository $r): mixed => $r->with(['categry'])->findMany([]),
            $relation,
        ];
        yield 'with() of iterateById' => [
            static fn(Repository $r): mixed => $r->with(['categry'])->iterateById(),
            $relation,
        ];
        yield 'Load' => [static fn(Repository $r): mixed => $r->with([new Load('categry')])->findBy(), $relation];
        yield 'with() path: its first relation' => [
            static fn(Repository $r): mixed => $r->with(['categry.parent'])->findBy(),
            $relation,
        ];
        yield 'with() path: a relation of the target' => [
            static fn(Repository $r): mixed => $r->with(['category.parnt'])->findBy(),
            $targetRelation,
        ];
        yield 'Load criteria' => [
            static fn(Repository $r): mixed => $r->with([new Load('category', ['nme' => 'Chairs'])])->findBy(),
            $targetField,
        ];
        yield 'Load order' => [
            static fn(Repository $r): mixed => $r->with([new Load('variants', orderBy: ['cod' => 'ASC'])])->findBy(),
            'Unknown mapped field "cod" of "variants"; did you mean "code"?',
        ];
        yield 'Filter::related relation' => [
            static fn(Repository $r): mixed => $r->findBy(Filter::related('categry')),
            $relation,
        ];
        yield 'Filter::related path: a relation of the target' => [
            static fn(Repository $r): mixed => $r->count(Filter::related('category.parnt')),
            $targetRelation,
        ];
        yield 'Filter::related criteria' => [
            static fn(Repository $r): mixed => $r->findBy(Filter::related('category', ['nme' => 'Chairs'])),
            $targetField,
        ];
        yield 'Filter::related criteria of a collection' => [
            static fn(Repository $r): mixed => $r->exists(Filter::related('variants', ['cod' => 'chair-red'])),
            'Unknown mapped field "cod" of "variants"; did you mean "code"?',
        ];
        yield 'Filter::related criteria through a pivot' => [
            static fn(Repository $r): mixed => $r->exists(Filter::related('tags', ['slg' => 'sale'])),
            'Unknown mapped field "slg" of "tags"; did you mean "slug"?',
        ];
        yield 'criteria path: the target field' => [
            static fn(Repository $r): mixed => $r->findBy(['category.nme' => 'Chairs']),
            $targetField,
        ];
        yield 'criteria path: the relation' => [
            static fn(Repository $r): mixed => $r->findBy(['categry.name' => 'Chairs']),
            $relation,
        ];
        yield 'criteria path: a field two relations away' => [
            static fn(Repository $r): mixed => $r->findBy(['category.parent.nme' => 'Furniture']),
            $targetField,
        ];
        yield 'criteria path: a relation of the target' => [
            static fn(Repository $r): mixed => $r->findBy(['category.parnt.name' => 'Furniture']),
            $targetRelation,
        ];
        yield 'order path: the target field' => [
            static fn(Repository $r): mixed => $r->findBy([], ['category.nme' => 'ASC']),
            $targetField,
        ];
        yield 'order path: the relation' => [
            static fn(Repository $r): mixed => $r->findBy([], ['categry.name' => 'ASC']),
            $relation,
        ];
        yield 'order path: a field two relations away' => [
            static fn(Repository $r): mixed => $r->rows(['id'], [], ['category.parent.nme' => 'ASC']),
            $targetField,
        ];
        yield 'links()' => [
            static fn(Repository $r): mixed => $r->links('tgs'),
            'Unknown mapped relation "tgs" of "products"; did you mean "tags"?',
        ];
    }

    public function testARelationKeyTheTargetLacksNamesTheTargetTable(): void
    {
        $variants = new Mapping('variants', ['id' => Types::INTEGER, 'product_id' => Types::INTEGER]);
        $products = new Repository($this->connection, new Mapping(
            table: 'products',
            columns: ['id' => Types::INTEGER],
            hydrate: static fn(array $row): object => (object) $row,
            relations: ['variants' => new HasMany(static fn(): Mapping => $variants, 'product_idd')],
        ));
        $this->log->reset();

        self::assertSame(
            'Unknown mapped column "product_idd" of "variants"; did you mean "product_id"?',
            self::message(static fn(): bool => $products->exists(Filter::related('variants'))),
        );
        self::assertSame([], $this->log->statements());
    }

    public function testACorrectedNameIsAccepted(): void
    {
        // The names the messages suggest are the ones the same calls take.
        self::assertSame([1], $this->products->pluck('id', ['name' => 'Chair']));
        self::assertSame([1], $this->products->pluck('id', ['category.name' => 'Chairs']));
        self::assertSame([1], $this->products->pluck('id', Filter::related('category.parent')));
        self::assertSame([1], $this->products->withLocale('en')->pluck('id', ['title' => 'A chair']));
        self::assertSame(1, $this->products->updateBy(['name' => 'Chair'], ['quantity' => 9]));
        self::assertSame(9, $this->products->value('quantity', ['id' => 1]));
    }

    /** @param Closure(): mixed $call */
    private static function message(Closure $call): string
    {
        try {
            $call();
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        self::fail('Expected the unknown name to be rejected.');
    }

    /** @return array<string, list<array<string, mixed>>> Every row the calls could have changed. */
    private function snapshot(): array
    {
        $rows = [];
        foreach (['products', 'product_translations', 'product_tags'] as $table) {
            $rows[$table] = $this->connection->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY 1, 2');
        }
        $this->log->reset();

        return $rows;
    }

    /** @return Mapping<object> */
    private static function categoryMapping(): Mapping
    {
        static $categories = null;

        return $categories ??= new Mapping(
            table: 'categories',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING, 'parent_id' => Types::INTEGER],
            hydrate: static fn(array $row): object => (object) $row,
            relations: [
                'parent' => new BelongsTo(
                    static fn(): Mapping => self::categoryMapping(),
                    'parent_id',
                    self::assign('parent'),
                ),
            ],
        );
    }

    /** @return Mapping<object> */
    private static function productMapping(): Mapping
    {
        $hydrate = static fn(array $row): object => (object) $row;
        $variants = new Mapping(
            table: 'variants',
            columns: ['id' => Types::INTEGER, 'product_id' => Types::INTEGER, 'code' => Types::STRING],
            hydrate: $hydrate,
        );
        $tags = new Mapping('tags', ['id' => Types::INTEGER, 'slug' => Types::STRING], $hydrate);

        return new Mapping(
            table: 'products',
            columns: [
                'id' => Types::INTEGER,
                'sku' => Types::STRING,
                'name' => Types::STRING,
                'quantity' => Types::INTEGER,
                'category_id' => Types::INTEGER,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: $hydrate,
            softDeleteColumn: 'deleted_at',
            translations: new Translations('product_translations', 'product_id', ['title']),
            relations: [
                'category' => new BelongsTo(
                    static fn(): Mapping => self::categoryMapping(),
                    'category_id',
                    self::assign('category'),
                ),
                'variants' => new HasMany(static fn(): Mapping => $variants, 'product_id', self::assign('variants')),
                'tags' => new BelongsToMany(
                    static fn(): Mapping => $tags,
                    'product_tags',
                    'product_id',
                    'tag_id',
                    self::assign('tags'),
                ),
            ],
        );
    }

    private static function assign(string $name): Closure
    {
        return static function (object $owner, mixed $related) use ($name): object {
            $owner->{$name} = $related;

            return $owner;
        };
    }
}
