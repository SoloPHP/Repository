<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Solo\Repository\Load;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Repository;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;

final class RelationOrderTest extends SqliteTestCase
{
    private Repository $products;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (
            [
                'CREATE TABLE brands (id INTEGER PRIMARY KEY, name TEXT NOT NULL, deleted_at DATETIME)',
                'CREATE TABLE brand_translations (brand_id INTEGER NOT NULL, locale TEXT NOT NULL, title TEXT, '
                    . 'PRIMARY KEY (brand_id, locale))',
                'CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL, brand_id INTEGER)',
                'CREATE TABLE products (id INTEGER PRIMARY KEY, sku TEXT NOT NULL, category_id INTEGER, '
                    . 'brand_id INTEGER)',
                'CREATE TABLE variants (id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL, sku TEXT NOT NULL)',
            ] as $sql
        ) {
            $this->connection->executeStatement($sql);
        }
        $this->seedRows('brands', ['id', 'name', 'deleted_at'], [
            [1, 'Acme', null], [2, 'Zeta', null], [3, 'Bolt', '2026-01-01 00:00:00'],
        ]);
        $this->seedRows('brand_translations', ['brand_id', 'locale', 'title'], [
            [1, 'uk', 'Yankee UK'], [1, 'en', 'Alpha EN'], [2, 'en', 'Bravo EN'], [3, 'en', 'Aardvark EN'],
        ]);
        $this->seedRows('categories', ['id', 'name', 'brand_id'], [[10, 'Tables', 2], [20, 'Chairs', 1], [30, 'Lamps', null]]);
        $this->seedRows('products', ['id', 'sku', 'category_id', 'brand_id'], [
            [1, 'p1', 10, 1], [2, 'p2', 20, 2], [3, 'p3', null, null], [4, 'p4', 30, 3], [5, 'p5', 20, 1],
        ]);
        $this->products = new Repository($this->db, $this->productMapping());
        $this->log->reset();
    }

    public function testOrdersByAFieldOfABelongsToTarget(): void
    {
        $read = $this->products;

        // SQLite orders NULL first; a product without a category orders as one with a NULL name.
        self::assertSame([3, 2, 5, 4, 1], self::ids($read->all(['category.name' => 'ASC', 'id' => 'ASC'])));
        self::assertSame([1, 4, 2, 5, 3], self::ids($read->all(['category.name' => 'DESC', 'id' => 'ASC'])));
        self::assertStringContainsString(
            'LEFT JOIN "categories" br_base_order1 ON "br_base_order1"."id" = "br_base"."category_id"'
            . ' WHERE 1 = 1 ORDER BY "br_base_order1"."name" ASC, "br_base"."id" ASC',
            $this->log->statements()[0],
        );
    }

    public function testFieldsOfOnePathShareOneJoinAndPathsNest(): void
    {
        $rows = $this->products->where(['sku !=' => 'none'])->rows(
            ['id'], ['category.brand.name' => 'ASC', 'category.name' => 'DESC', 'brand.name' => 'ASC', 'id' => 'ASC'],
        );

        // p4's category has no brand and p3 has no category; NULL orders last when descending.
        self::assertSame([4, 3, 5, 2, 1], array_column($rows, 'id'));
        $sql = $this->log->statements()[0];
        self::assertSame(1, substr_count($sql, 'JOIN "categories"'));
        self::assertSame(2, substr_count($sql, 'JOIN "brands"'));
        self::assertStringContainsString(
            'LEFT JOIN "brands" br_base_order2 ON "br_base_order2"."id" = "br_base_order1"."brand_id"',
            $sql,
        );
        self::assertStringContainsString(
            'LEFT JOIN "brands" br_base_order3 ON "br_base_order3"."id" = "br_base"."brand_id"',
            $sql,
        );
        self::assertStringContainsString(
            'ORDER BY "br_base_order2"."name" ASC, "br_base_order1"."name" DESC, "br_base_order3"."name" ASC',
            $sql,
        );
    }

    public function testSoftDeletedTargetsOrderAsMissingOnes(): void
    {
        // Bolt is deleted: p4 orders with p3, which has no brand, instead of between Acme and Zeta.
        self::assertSame(
            [3, 4, 1, 5, 2],
            self::ids($this->products->all(['brand.name' => 'ASC', 'id' => 'ASC'])),
        );
        self::assertStringContainsString(
            'ON "br_base_order1"."id" = "br_base"."brand_id" AND "br_base_order1"."deleted_at" IS NULL',
            $this->log->statements()[0],
        );
    }

    public function testTranslatedTargetFieldsFollowTheLocaleOfTheRead(): void
    {
        $order = ['brand.title' => 'ASC', 'id' => 'ASC'];

        self::assertSame([3, 4, 2, 1, 5], self::ids($this->products->withLocale('uk', 'en')->all($order)));
        self::assertSame([3, 4, 1, 5, 2], self::ids($this->products->withLocale('en')->all($order)));
        self::assertStringContainsString(
            'COALESCE("br_base_order1_translation"."title", "br_base_order1_fallback"."title") ASC',
            $this->log->statements()[0],
        );

        $this->log->reset();
        try {
            $this->products->all($order);
            self::fail('A translated order field needs a locale.');
        } catch (LogicException $exception) {
            self::assertStringStartsWith('Translated field "title" needs a locale', $exception->getMessage());
            self::assertSame([], $this->log->statements());
        }
    }

    public function testNestedOrderInheritsTheIntermediateLocale(): void
    {
        $this->connection->executeStatement('CREATE TABLE category_t (category_id INTEGER, locale TEXT, title TEXT)');
        $this->seedRows('brand_translations', ['brand_id', 'locale', 'title'], [[2, 'uk', 'Alpha UK']]);
        $products = new Repository($this->db, $this->productMapping('uk', 'en'));

        $rows = $products->with(['category.brand'])->where(['id IN' => [1, 2]])->all(['category.brand.title' => 'ASC']);
        self::assertSame(['Alpha UK', 'Yankee UK'], array_map(fn ($p) => $p->category->brand->title, $rows));
    }

    public function testLoadsCannotReorderRootRowsOrChangePageMembership(): void
    {
        $page = new PageRequest(2, 2, ['brand.name' => 'ASC']);
        $order = ['category.brand.name' => 'ASC', 'brand.name' => 'ASC', 'id' => 'ASC'];
        $ids = self::ids($this->products->all($order));
        $pageIds = self::ids($this->products->page($page)->items);
        foreach ([Visibility::All, Visibility::Deleted] as $visibility) {
            $read = $this->products->with([
                new Load('category.brand', visibility: $visibility),
                new Load('brand', visibility: $visibility),
            ]);
            self::assertSame($ids, self::ids($read->all($order)));
            self::assertSame($pageIds, self::ids($read->page($page)->items));
            self::assertSame('Bolt', $read->find(4)->brand->name);
        }
    }

    public function testNestedLoadCannotReorderAnOrderedCollection(): void
    {
        $this->db->execute('UPDATE products SET category_id = 20 WHERE id = 4');
        $read = $this->categoryRepository();
        $plain = $read->with(['products'])->find(20);
        $loaded = $read->with(['products', new Load('products.brand', visibility: Visibility::All)])->find(20);

        self::assertSame([4, 5, 2], self::ids($plain->products));
        self::assertSame('Bolt', $loaded->products[0]->brand->name);
        self::assertSame(self::ids($plain->products), self::ids($loaded->products));
    }

    public function testLoadingRejectsDeletedVisibilityWithoutSoftDeleteEvenWhenOrderingByTheRelation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Deleted visibility requires a soft-delete column.');
        try {
            $this->products->with([new Load('category', visibility: Visibility::Deleted)])
                ->all(['category.name' => 'ASC']);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public function testPathOrderCombinesWithCriteriaPagesAndRelationLoads(): void
    {
        $page = $this->products->with(['category'])->where(['sku IN' => ['p1', 'p2', 'p4', 'p5']])->all(
            ['category.name' => 'ASC', 'id' => 'DESC'],
            2,
            1,
        );

        self::assertSame([2, 4], self::ids($page));
        self::assertSame(['Chairs', 'Lamps'], array_map(static fn(object $product): string => $product->category->name, $page));
        self::assertSame(2, $this->products->first(['brand.name' => 'DESC', 'id' => 'ASC'])?->id);
    }

    public function testPagesEndAPathOrderWithTheKey(): void
    {
        $page = $this->products->with(['category'])->page(new PageRequest(1, 3, ['category.name' => 'ASC']));

        // SQLite orders NULL first; the two chairs tie on the name and fall to the key.
        self::assertSame([3, 2, 5], self::ids($page->items));
        self::assertSame(
            [null, 'Chairs', 'Chairs'],
            array_map(static fn(object $product): ?string => $product->category?->name, $page->items),
        );
        self::assertSame(5, $page->total);
        self::assertStringContainsString(
            'ORDER BY "br_base_order1"."name" ASC, "br_base"."id" ASC LIMIT 3',
            $this->log->statements()[0],
        );
    }

    public function testCollectionOrdersFollowPathsOfTheirTarget(): void
    {
        $categories = $this->categoryRepository();

        self::assertSame([5, 2], self::ids($categories->with(['products'])->find(20)?->products ?? []));
        self::assertSame([2, 5], self::ids($categories->with([
            new Load('products', orderBy: ['brand.name' => 'DESC', 'id' => 'ASC']),
        ])->find(20)?->products ?? []));

        $this->log->reset();
        try {
            $categories->with([new Load('products', orderBy: ['maker.name' => 'ASC'])])->find(20);
            self::fail('An unknown relation in a collection order is rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Unknown mapped relation "maker" of "products".', $exception->getMessage());
            self::assertSame([], $this->log->statements());
        }
    }

    #[DataProvider('invalidOrders')]
    public function testOrderPathsAreValidatedBeforeSql(array $orderBy, string $message): void
    {
        try {
            $this->products->all($orderBy);
            self::fail('Expected the order to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame($message, $exception->getMessage());
            self::assertSame([], $this->log->statements());
        }
    }

    public static function invalidOrders(): iterable
    {
        $syntax = 'Order must use field names or relation paths to fields.';

        yield 'unknown relation' => [['maker.name' => 'ASC'], 'Unknown mapped relation "maker" of "products".'];
        yield 'collection relation' => [
            ['variants.sku' => 'ASC'],
            'An order path follows BelongsTo relations only; "variants" is not one.',
        ];
        yield 'unknown target field' => [['category.missing' => 'ASC'], 'Unknown mapped field "missing" of "categories".'];
        yield 'relation without a field' => [['category' => 'ASC'], 'Unknown mapped field "category" of "products".'];
        yield 'empty segment' => [['category..name' => 'ASC'], $syntax];
        yield 'trailing dot' => [['category.' => 'ASC'], $syntax];
        yield 'quoted segment' => [['category."name"' => 'ASC'], $syntax];
        yield 'direction' => [['category.name' => 'ASC NULLS LAST'], 'Order direction must be ASC or DESC.'];
    }

    private static function assign(string $name): \Closure
    {
        return static function (object $owner, ?object $target) use ($name): object {
            $owner->{$name} = $target;

            return $owner;
        };
    }

    /** @param list<object> $entities */
    private static function ids(array $entities): array
    {
        return array_map(static fn(object $entity): int => $entity->id, $entities);
    }

    /** Categories whose products are ordered by the name of their brand unless a load says otherwise. */
    private function categoryRepository(): Repository
    {
        $model = static fn(array $row): object => (object) $row;
        $brands = new Mapping(
            table: 'brands',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING, 'deleted_at' => Types::DATETIME_IMMUTABLE],
            hydrate: $model,
            softDeleteColumn: 'deleted_at',
        );
        $products = new Mapping(
            table: 'products',
            columns: [
                'id' => Types::INTEGER,
                'sku' => Types::STRING,
                'category_id' => Types::INTEGER,
                'brand_id' => Types::INTEGER,
            ],
            hydrate: $model,
            relations: ['brand' => new BelongsTo(static fn(): Mapping => $brands, 'brand_id', self::assign('brand'))],
        );

        return new Repository($this->db, new Mapping(
            table: 'categories',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING, 'brand_id' => Types::INTEGER],
            hydrate: $model,
            relations: [
                'products' => new HasMany(
                    static fn(): Mapping => $products,
                    'category_id',
                    static function (object $category, array $products): object {
                        $category->products = $products;

                        return $category;
                    },
                    ['brand.name' => 'ASC', 'id' => 'ASC'],
                ),
            ],
        ));
    }

    private function productMapping(?string $categoryLocale = null, ?string $brandLocale = null): Mapping
    {
        $model = static fn(array $row): object => (object) $row;
        $brands = new Mapping(
            table: 'brands',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING, 'deleted_at' => Types::DATETIME_IMMUTABLE],
            hydrate: $model,
            softDeleteColumn: 'deleted_at',
            translations: new Translations('brand_translations', 'brand_id', ['title'], $brandLocale),
        );
        $categories = new Mapping(
            table: 'categories',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING, 'brand_id' => Types::INTEGER],
            hydrate: $model,
            translations: $categoryLocale === null ? null : new Translations(
                'category_t', 'category_id', ['title'], $categoryLocale,
            ),
            relations: ['brand' => new BelongsTo(static fn(): Mapping => $brands, 'brand_id', self::assign('brand'))],
        );
        $variants = new Mapping(
            table: 'variants',
            columns: ['id' => Types::INTEGER, 'product_id' => Types::INTEGER, 'sku' => Types::STRING],
            hydrate: $model,
        );

        return new Mapping(
            table: 'products',
            columns: [
                'id' => Types::INTEGER,
                'sku' => Types::STRING,
                'category_id' => Types::INTEGER,
                'brand_id' => Types::INTEGER,
            ],
            hydrate: $model,
            relations: [
                'category' => new BelongsTo(
                    static fn(): Mapping => $categories,
                    'category_id',
                    static function (object $product, ?object $category): object {
                        $product->category = $category;

                        return $product;
                    },
                ),
                'brand' => new BelongsTo(static fn(): Mapping => $brands, 'brand_id', self::assign('brand')),
                'variants' => new HasMany(static fn(): Mapping => $variants, 'product_id'),
            ],
        );
    }
}
