<?php

declare(strict_types=1);

// Analysed by PHPStan at the highest level as consumer code (phpstan.neon); never executed.
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses, PSR1.Files.SideEffects.FoundWithSymbols

namespace Solo\Repository\Tests\Types;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Solo\Repository\Filter;
use Solo\Repository\Load;
use Solo\Repository\Mapping;
use Solo\Repository\Page;
use Solo\Repository\PageRequest;
use Solo\Repository\ReadQuery;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\BelongsToMany;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Relations\HasOne;
use Solo\Repository\Repository;
use Solo\Repository\TransactionManager;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;

use function PHPStan\Testing\assertType;

final class Category
{
}

enum Status: string
{
    case Draft = 'draft';
    case Published = 'published';
}

enum Priority: int
{
    case Low = 1;
    case High = 2;
}

final class Product
{
    public ?Category $category = null;

    /** @var list<Category> */
    public array $categories = [];

    public function withCategory(?Category $category): self
    {
        $copy = clone $this;
        $copy->category = $category;

        return $copy;
    }

    /** @param list<Category> $categories */
    public function withCategories(array $categories): self
    {
        $copy = clone $this;
        $copy->categories = $categories;

        return $copy;
    }
}

/** @return Mapping<Category> */
function categoryMapping(): Mapping
{
    return new Mapping(
        table: 'categories',
        columns: ['id' => Types::INTEGER, 'product_id' => Types::INTEGER],
        hydrate: static fn (array $row): Category => new Category(),
    );
}

/** @param Repository<object> $repository */
function acceptsAnyRepository(Repository $repository): void
{
}

/** @param Repository<Product> $products */
function transactionResultsKeepTheirTypes(TransactionManager $transactions, Repository $products): void
{
    assertType('Solo\Repository\Tests\Types\Product', $transactions->run(static fn (): Product => new Product()));
    assertType('Solo\Repository\Tests\Types\Product|null', $transactions->run(static fn () => $products->read()->find(1)));
    assertType('int', $transactions->run(static fn (): int => $products->update(1, ['category_id' => 2])));
    $transactions->run(static function () use ($products): void {
        $products->insert(['id' => 1]);
    });
}

/**
 * @param Repository<Product> $products
 * @param list<string> $names
 */
function pagesKeepTheTypeOfTheirItems(Repository $products, array $names): void
{
    $page = $products->read()->page(new PageRequest(1, 20, ['id' => 'DESC']), ['category_id' => 2]);
    assertType('Solo\Repository\Page<Solo\Repository\Tests\Types\Product>', $page);
    assertType('list<Solo\Repository\Tests\Types\Product>', $page->items);
    assertType('Solo\Repository\Page<int>', $page->map(static fn (Product $product): int => 1));
    assertType('Solo\Repository\Page<string>', Page::of($names, new PageRequest(2, 20), static fn (): int => 21));
    assertType("array<string, 'ASC'|'DESC'>", (new PageRequest(1, 20))->orderEndingWith('id'));
    assertType("array<string, 'ASC'|'DESC'>", (new PageRequest(1, 20))->orderEndingWith('product_id', 'category_id'));
}

function relationsAcceptTypedAssignCallbacks(Connection $connection): void
{
    $categories = categoryMapping();
    $products = new Mapping(
        table: 'products',
        columns: ['id' => Types::INTEGER, 'category_id' => Types::INTEGER],
        hydrate: static fn (array $row): Product => new Product(),
        relations: [
            'category' => new BelongsTo(
                target: static fn (): Mapping => $categories,
                foreignKey: 'category_id',
                assign: static fn (Product $product, ?Category $category): Product => $product->withCategory($category),
            ),
            'primary' => new HasOne(
                target: static fn (): Mapping => $categories,
                foreignKey: 'product_id',
                assign: static fn (Product $product, ?Category $category): Product => $product->withCategory($category),
            ),
            'children' => new HasMany(
                target: static fn (): Mapping => $categories,
                foreignKey: 'product_id',
                /** @param list<Category> $children */
                assign: static fn (Product $product, array $children): Product => $product->withCategories($children),
                orderBy: ['id' => 'ASC'],
            ),
            'linked' => new BelongsToMany(
                target: static fn (): Mapping => $categories,
                pivotTable: 'product_categories',
                foreignPivotKey: 'product_id',
                relatedPivotKey: 'category_id',
                /** @param list<Category> $linked */
                assign: static fn (Product $product, array $linked): Product => $product->withCategories($linked),
            ),
        ],
    );
    assertType('Solo\Repository\Mapping<Solo\Repository\Tests\Types\Product>', $products);

    $repository = new Repository($connection, $products);
    assertType('Solo\Repository\Repository<Solo\Repository\Tests\Types\Product>', $repository);
    assertType('Solo\Repository\Tests\Types\Product|null', $repository->read()->find(1));
    assertType('list<Solo\Repository\Tests\Types\Product>', $repository->with(['category'])->findBy());
    assertType('iterable<Solo\Repository\Tests\Types\Product>', $repository->withLocale('en')->iterateById());
    assertType(
        'Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>',
        $repository->read()->withVisibility(Visibility::All),
    );

    assertType('float|null', $repository->read()->avg('id'));
    $repository->lockForUpdate([1, '2']);
    assertType(
        'Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>',
        $repository->with(['category'])->forUpdate(),
    );
    assertType('Solo\Repository\Tests\Types\Product|null', $repository->read()->forUpdate()->find(1));
    assertType('Solo\Repository\Tests\Types\Product', $repository->read()->findOrFail('1'));
    assertType('Solo\Repository\Tests\Types\Product', $repository->with(['category'])->forUpdate()->findOrFail(1));
    $repository->upsert(['category_id' => 1], [], ['id' => 2]);

    acceptsAnyRepository($repository);
}

function mappingsWithoutAHydratorReadRows(Connection $connection): void
{
    $links = new Mapping(
        table: 'product_categories',
        columns: ['product_id' => Types::INTEGER, 'category_id' => Types::INTEGER],
        primaryKey: null,
        pageOrderKey: ['product_id', 'category_id'],
    );
    assertType('Solo\Repository\Mapping<object>', $links);
    assertType('list<string>', $links->pageOrderKey);

    $repository = new Repository($connection, $links);
    assertType('list<array<string, mixed>>', $repository->read()->rows(['category_id'], ['product_id IN' => [1, 2]]));

    acceptsAnyRepository($repository);
}

/** @extends Repository<Product> */
final readonly class ProductRepository extends Repository
{
    public function __construct(Connection $connection)
    {
        parent::__construct($connection, new Mapping(
            table: 'products',
            columns: ['id' => Types::INTEGER, 'category_id' => Types::INTEGER],
            hydrate: static fn (array $row): Product => new Product(),
        ));
    }
}

function typedRepositoriesKeepTheirModel(Connection $connection): void
{
    $repository = new ProductRepository($connection);
    assertType('Solo\Repository\Tests\Types\Product|null', $repository->read()->find(1));
    assertType('list<Solo\Repository\Tests\Types\Product>', $repository->read()->findBy());

    acceptsAnyRepository($repository);
}

function relationsInferTheirOwnerAndTarget(): void
{
    $categories = categoryMapping();
    $target = static fn (): Mapping => $categories;
    $assign = static fn (Product $product, ?Category $category): Product => $product->withCategory($category);

    assertType(
        'Solo\Repository\Relations\BelongsTo<Solo\Repository\Tests\Types\Product, Solo\Repository\Tests\Types\Category>',
        new BelongsTo($target, 'category_id', $assign),
    );
}

function modelMappingsKnowTheirModel(Connection $connection): void
{
    $categories = Mapping::of(Category::class, table: 'categories');
    assertType('Solo\Repository\Mapping<Solo\Repository\Tests\Types\Category>', $categories);
    assertType('Solo\Repository\Tests\Types\Category|null', (new Repository($connection, $categories))->read()->find(1));
}

/** @param Repository<Product> $products */
function readShortcutsKeepTheModel(Repository $products): void
{
    assertType('Solo\Repository\Tests\Types\Product|null', $products->find(1));
    assertType('Solo\Repository\Tests\Types\Product', $products->findOrFail('1'));
    assertType('Solo\Repository\Tests\Types\Product|null', $products->findOneBy(['category_id' => 2]));
    assertType('Solo\Repository\Tests\Types\Product|null', $products->findOneBy(Filter::all(), ['id' => 'DESC']));
    assertType('list<Solo\Repository\Tests\Types\Product>', $products->findBy());
    assertType(
        'list<Solo\Repository\Tests\Types\Product>',
        $products->findBy(['category_id' => 2], ['id' => 'ASC'], 10, 20),
    );

    $byId = $products->findMany([1, '2']);
    assertType('array<Solo\Repository\Tests\Types\Product>', $byId);
    foreach ($byId as $id => $product) {
        assertType('(int|string)', $id);
        assertType('Solo\Repository\Tests\Types\Product', $product);
    }

    $page = $products->page(new PageRequest(1, 20, ['id' => 'DESC']), ['category_id' => 2]);
    assertType('Solo\Repository\Page<Solo\Repository\Tests\Types\Product>', $page);
    assertType('list<Solo\Repository\Tests\Types\Product>', $page->items);
    assertType('Solo\Repository\Page<Solo\Repository\Tests\Types\Product>', $products->page(new PageRequest(1, 20)));

    assertType('bool', $products->exists());
    assertType('bool', $products->exists(['category_id' => 2]));
    assertType('int', $products->count());
    assertType('int', $products->count(Filter::not(['category_id' => 2])));

    assertType('list<array<string, mixed>>', $products->rows(['id']));
    assertType(
        'list<array<string, mixed>>',
        $products->rows(['id', 'category_id'], ['category_id IN' => [1, 2]], ['id' => 'ASC'], 10, 20),
    );
    assertType('list<mixed>', $products->pluck('id'));
    assertType('list<mixed>', $products->pluck('id', ['category_id' => 2], ['id' => 'ASC'], 10, 20));
    assertType('mixed', $products->value('category_id'));
    assertType('mixed', $products->value('category_id', ['id >' => 1], ['id' => 'DESC']));
}

/** @param Repository<Product> $products */
function readModifiersOfARepositoryKeepTheModel(Repository $products): void
{
    assertType(
        'Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>',
        $products->withVisibility(Visibility::Deleted),
    );
    assertType('Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>', $products->forUpdate());
    assertType(
        'Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>',
        $products->withVisibility(Visibility::All)->forUpdate(),
    );
    assertType(
        'Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>',
        $products->forUpdate()->with(['category'])->withLocale('en'),
    );

    assertType('Solo\Repository\Tests\Types\Product|null', $products->withVisibility(Visibility::All)->find(1));
    assertType('Solo\Repository\Tests\Types\Product', $products->forUpdate()->findOrFail(1));
    assertType('array<Solo\Repository\Tests\Types\Product>', $products->forUpdate()->findMany([1, 2]));
    assertType('list<mixed>', $products->withVisibility(Visibility::Deleted)->pluck('id'));
    assertType('mixed', $products->forUpdate()->value('category_id', ['id' => 1]));
}

/** @param ReadQuery<Product> $query */
function readQueriesKeepTheModel(ReadQuery $query): void
{
    $byId = $query->findMany(['1', 2]);
    assertType('array<Solo\Repository\Tests\Types\Product>', $byId);
    foreach ($byId as $id => $product) {
        assertType('(int|string)', $id);
        assertType('Solo\Repository\Tests\Types\Product', $product);
    }
    assertType('array<Solo\Repository\Tests\Types\Product>', $query->findMany([]));
    assertType(
        'array<Solo\Repository\Tests\Types\Product>',
        $query->withVisibility(Visibility::All)->withLocale('en', 'de')->with([new Load('category')])->findMany([1]),
    );

    assertType('list<mixed>', $query->pluck('id'));
    assertType('list<mixed>', $query->pluck('id', Filter::any(['id' => 1], ['id' => 2]), ['id' => 'DESC'], 5, 10));
    assertType('mixed', $query->value('category_id'));
    assertType('mixed', $query->value('category_id', ['id' => 1], ['id' => 'ASC']));
}

/** @param Repository<Product> $products */
function writesThatReadBackKeepTheModel(Repository $products): void
{
    assertType('Solo\Repository\Tests\Types\Product', $products->create(['category_id' => 2]));
    assertType('Solo\Repository\Tests\Types\Product', $products->create([]));
    assertType('Solo\Repository\Tests\Types\Product', $products->updateOrFail(1, ['category_id' => 3]));
    assertType('Solo\Repository\Tests\Types\Product', $products->updateOrFail('1', []));
    assertType('int', $products->purgeAll());
}

function typedRepositoriesKeepTheirModelInShortcuts(Connection $connection): void
{
    $repository = new ProductRepository($connection);

    assertType('Solo\Repository\Tests\Types\Product|null', $repository->find(1));
    assertType('Solo\Repository\Tests\Types\Product', $repository->findOrFail(1));
    assertType('array<Solo\Repository\Tests\Types\Product>', $repository->findMany([1, 2]));
    assertType('Solo\Repository\Tests\Types\Product|null', $repository->findOneBy(['category_id' => 2]));
    assertType('list<Solo\Repository\Tests\Types\Product>', $repository->findBy());
    assertType('Solo\Repository\Page<Solo\Repository\Tests\Types\Product>', $repository->page(new PageRequest(1, 20)));
    assertType('bool', $repository->exists());
    assertType('int', $repository->count());
    assertType('list<array<string, mixed>>', $repository->rows(['id']));
    assertType('list<mixed>', $repository->pluck('id'));
    assertType('mixed', $repository->value('id'));

    assertType(
        'Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>',
        $repository->withVisibility(Visibility::All),
    );
    assertType('Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>', $repository->forUpdate());
    assertType('array<Solo\Repository\Tests\Types\Product>', $repository->read()->findMany([1, 2]));
    assertType('list<mixed>', $repository->read()->pluck('id'));
    assertType('mixed', $repository->read()->value('id'));

    assertType('Solo\Repository\Tests\Types\Product', $repository->create(['category_id' => 2]));
    assertType('Solo\Repository\Tests\Types\Product', $repository->updateOrFail(1, ['category_id' => 3]));
    assertType('int', $repository->purgeAll());

    acceptsAnyRepository($repository);
}

/** @param Repository<Product> $products */
function transactionsKeepTheTypesOfShortcuts(TransactionManager $transactions, Repository $products): void
{
    assertType('bool', $transactions->isActive());

    assertType('Solo\Repository\Tests\Types\Product|null', $transactions->run(static fn () => $products->find(1)));
    assertType('Solo\Repository\Tests\Types\Product', $transactions->run(static fn () => $products->findOrFail(1)));
    assertType(
        'array<Solo\Repository\Tests\Types\Product>',
        $transactions->run(static fn () => $products->findMany([1, 2])),
    );
    assertType(
        'Solo\Repository\Tests\Types\Product|null',
        $transactions->run(static fn () => $products->findOneBy(['category_id' => 2])),
    );
    assertType('list<Solo\Repository\Tests\Types\Product>', $transactions->run(static fn () => $products->findBy()));
    assertType(
        'Solo\Repository\Page<Solo\Repository\Tests\Types\Product>',
        $transactions->run(static fn () => $products->page(new PageRequest(1, 20))),
    );
    assertType('bool', $transactions->run(static fn () => $products->exists()));
    assertType('int', $transactions->run(static fn () => $products->count()));
    assertType('list<array<string, mixed>>', $transactions->run(static fn () => $products->rows(['id'])));
    assertType('list<mixed>', $transactions->run(static fn () => $products->pluck('id')));
    assertType('mixed', $transactions->run(static fn () => $products->value('id')));

    assertType(
        'Solo\Repository\Tests\Types\Product',
        $transactions->run(static fn () => $products->forUpdate()->findOrFail(1)),
    );
    assertType(
        'array<Solo\Repository\Tests\Types\Product>',
        $transactions->run(static fn () => $products->forUpdate()->findMany([1, 2])),
    );
    assertType(
        'Solo\Repository\Tests\Types\Product',
        $transactions->run(static fn () => $products->create(['category_id' => 2])),
    );
    assertType(
        'Solo\Repository\Tests\Types\Product',
        $transactions->run(static fn () => $products->updateOrFail(1, ['category_id' => 3])),
    );
    assertType('int', $transactions->run(static fn () => $products->purgeAll()));

    $updated = $transactions->run(static function () use ($transactions, $products): Product {
        assertType('bool', $transactions->isActive());

        return $products->updateOrFail(1, ['category_id' => 3]);
    });
    assertType('Solo\Repository\Tests\Types\Product', $updated);
}

/** @param Repository<Product> $products */
function backedEnumsAreValuesOfCriteriaAndOfWrittenData(Repository $products): void
{
    $criteria = ['status' => Status::Published, 'priority IN' => [Priority::Low, Priority::High]];
    $filter = Filter::all(
        $criteria,
        Filter::any(['status !=' => Status::Draft], ['priority >' => Priority::Low]),
        Filter::not(['status NOT IN' => [Status::Draft]]),
        Filter::related('category', ['status' => Status::Published]),
    );
    assertType('Solo\Repository\Filter', $filter);

    assertType('list<Solo\Repository\Tests\Types\Product>', $products->findBy($criteria));
    assertType('Solo\Repository\Tests\Types\Product|null', $products->findOneBy($filter));
    assertType('bool', $products->exists(['category.status' => Status::Published]));
    assertType('int', $products->count($filter));
    assertType('list<mixed>', $products->pluck('id', ['priority' => Priority::High]));
    assertType('mixed', $products->value('id', ['status' => Status::Draft]));
    assertType(
        'list<Solo\Repository\Tests\Types\Product>',
        $products->with([new Load('category', ['status' => Status::Published])])->findBy(),
    );

    $data = ['status' => Status::Draft, 'priority' => Priority::Low];
    assertType('int', $products->insert($data));
    assertType('int|string', $products->insertGetId($data));
    assertType('int', $products->insertMany([$data, ['status' => Status::Published, 'priority' => Priority::High]]));
    assertType('Solo\Repository\Tests\Types\Product', $products->create($data));
    assertType('int', $products->update(1, ['status' => Status::Published]));
    assertType('int', $products->updateBy(['status' => Status::Draft], ['priority' => Priority::High]));
    assertType('Solo\Repository\Tests\Types\Product', $products->updateOrFail(1, ['status' => Status::Published]));
    $products->upsert(['status' => Status::Draft], ['priority' => Priority::High], ['category_id' => 1]);
    assertType('int', $products->deleteBy(['status' => Status::Draft]));
    assertType('int', $products->purgeBy(['priority NOT IN' => [Priority::Low]]));
}

function translationsNameTheirColumnsAsAListOrAMap(Connection $connection): void
{
    $list = new Translations('product_translations', 'product_id', ['name', 'description']);
    $map = new Translations(
        'product_translations',
        'product_id',
        ['name' => Types::STRING, 'description' => Types::TEXT],
    );
    $mixed = new Translations(
        table: 'product_translations',
        foreignKey: 'product_id',
        columns: ['name', 'description' => Types::TEXT],
        defaultLocale: 'en',
    );
    assertType('array<string, string>', $list->columns);
    assertType('array<string, string>', $map->columns);
    assertType('array<string, string>', $mixed->columns);

    $products = new Mapping(
        table: 'products',
        columns: ['id' => Types::INTEGER, 'category_id' => Types::INTEGER],
        hydrate: static fn (array $row): Product => new Product(),
        translations: $list,
    );
    assertType('Solo\Repository\Mapping<Solo\Repository\Tests\Types\Product>', $products);
    assertType('Solo\Repository\Translations|null', $products->translations);
    assertType(
        'array<Solo\Repository\Tests\Types\Product>',
        (new Repository($connection, $products))->withLocale('en')->findMany([1, 2]),
    );
}

/**
 * @param Repository<Product> $products
 * @param list<array<string, mixed>|Filter> $conditions
 */
function filtersOfNoPartsAreFilters(Repository $products, array $conditions): void
{
    assertType('Solo\Repository\Filter', Filter::all());
    assertType('Solo\Repository\Filter', Filter::all(...$conditions));
    assertType('Solo\Repository\Filter', Filter::not(Filter::all()));
    assertType('Solo\Repository\Filter', Filter::related('category', Filter::all()));

    assertType('list<Solo\Repository\Tests\Types\Product>', $products->findBy(Filter::all()));
    assertType('int', $products->count(Filter::all(...$conditions)));
    assertType('bool', $products->exists(Filter::not(Filter::all())));
}

/** @param Repository<Product> $products */
function repositoriesOfAnyModelAcceptATypedOne(Repository $products, ProductRepository $typed): void
{
    acceptsAnyRepository($products);
    acceptsAnyRepository($typed);
}
