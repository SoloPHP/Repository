<?php

declare(strict_types=1);

// Analysed by PHPStan at the highest level as consumer code (phpstan.neon); never executed.
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses, PSR1.Files.SideEffects.FoundWithSymbols

namespace Solo\Repository\Tests\Types;

use Solo\Repository\Database;
use Solo\Repository\Filter;
use Solo\Repository\Load;
use Solo\Repository\MappedRepository;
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
use Solo\Repository\Type;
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
        columns: ['id' => Type::Integer, 'product_id' => Type::Integer],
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
    assertType('Solo\Repository\Tests\Types\Product', $transactions->transaction(static fn (): Product => new Product()));
    assertType('Solo\Repository\Tests\Types\Product|null', $transactions->transaction(static fn () => $products->find(1)));
    assertType('int', $transactions->transaction(static fn (): int => $products->update(1, ['category_id' => 2])));
    assertType('bool', $transactions->inTransaction());
    assertType(
        'array<Solo\Repository\Tests\Types\Product>',
        $transactions->transaction(static fn () => $products->forUpdate()->findMany([1, 2])),
    );
    assertType(
        'Solo\Repository\Page<Solo\Repository\Tests\Types\Product>',
        $transactions->transaction(static fn () => $products->page(new PageRequest(1, 20))),
    );
    $transactions->transaction(static function () use ($products): void {
        $products->insert(['id' => 1]);
    });
}

/**
 * @param Repository<Product> $products
 * @param list<string> $names
 */
function pagesKeepTheTypeOfTheirItems(Repository $products, array $names): void
{
    $page = $products->where(['category_id' => 2])->page(new PageRequest(1, 20, ['id' => 'DESC']));
    assertType('Solo\Repository\Page<Solo\Repository\Tests\Types\Product>', $page);
    assertType('list<Solo\Repository\Tests\Types\Product>', $page->items);
    assertType('Solo\Repository\Page<int>', $page->map(static fn (Product $product): int => 1));
    assertType('Solo\Repository\Page<string>', Page::of($names, new PageRequest(2, 20), static fn (): int => 21));
    assertType("array<string, 'ASC'|'DESC'>", (new PageRequest(1, 20))->orderEndingWith('id'));
    assertType("array<string, 'ASC'|'DESC'>", (new PageRequest(1, 20))->orderEndingWith('product_id', 'category_id'));
}

function relationsAcceptTypedAssignCallbacks(Database $db): void
{
    $categories = categoryMapping();
    $products = new Mapping(
        table: 'products',
        columns: ['id' => Type::Integer, 'category_id' => Type::Integer],
        hydrate: static fn (array $row): Product => new Product(),
        relations: [
            'category' => new BelongsTo(
                target: $categories,
                foreignKey: 'category_id',
                assign: static fn (Product $product, ?Category $category): Product => $product->withCategory($category),
            ),
            'primary' => new HasOne(
                target: $categories,
                foreignKey: 'product_id',
                assign: static fn (Product $product, ?Category $category): Product => $product->withCategory($category),
            ),
            'children' => new HasMany(
                target: $categories,
                foreignKey: 'product_id',
                /** @param list<Category> $children */
                assign: static fn (Product $product, array $children): Product => $product->withCategories($children),
                orderBy: ['id' => 'ASC'],
            ),
            'linked' => new BelongsToMany(
                target: $categories,
                pivotTable: 'product_categories',
                foreignPivotKey: 'product_id',
                relatedPivotKey: 'category_id',
                /** @param list<Category> $linked */
                assign: static fn (Product $product, array $linked): Product => $product->withCategories($linked),
            ),
        ],
    );
    assertType('Solo\Repository\Mapping<Solo\Repository\Tests\Types\Product>', $products);

    $repository = new Repository($db, $products);
    assertType('Solo\Repository\Repository<Solo\Repository\Tests\Types\Product>', $repository);
    assertType('Solo\Repository\Tests\Types\Product|null', $repository->find(1));
    assertType('list<Solo\Repository\Tests\Types\Product>', $repository->with(['category'])->all());
    assertType('iterable<Solo\Repository\Tests\Types\Product>', $repository->withLocale('en')->iterateById());
    assertType(
        'Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>',
        $repository->withVisibility(Visibility::All),
    );

    assertType('float|null', $repository->avg('id'));
    assertType('array<int|string, mixed>', $repository->pairs('id', 'category_id'));
    assertType('Solo\Repository\Tests\Types\Product|null', $repository->first());
    $scoped = $repository->where(['id >' => 1])->where(Filter::any());
    assertType('Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>', $scoped);
    assertType('Solo\Repository\Tests\Types\Product|null', $scoped->find(2));
    assertType('iterable<Solo\Repository\Tests\Types\Product>', $scoped->iterateById());
    $repository->lockForUpdate([1, '2']);
    assertType(
        'Solo\Repository\ReadQuery<Solo\Repository\Tests\Types\Product>',
        $repository->with(['category'])->forUpdate(),
    );
    assertType('Solo\Repository\Tests\Types\Product|null', $repository->forUpdate()->find(1));
    assertType('Solo\Repository\Tests\Types\Product', $repository->findOrFail('1'));
    assertType('Solo\Repository\Tests\Types\Product', $repository->with(['category'])->forUpdate()->findOrFail(1));
    $repository->upsert(['category_id' => 1], [], ['id' => 2]);

    acceptsAnyRepository($repository);
}

function mappingsWithoutAHydratorReadRows(Database $db): void
{
    $links = new Mapping(
        table: 'product_categories',
        columns: ['product_id' => Type::Integer, 'category_id' => Type::Integer],
        primaryKey: null,
        pageOrderKey: ['product_id', 'category_id'],
    );
    assertType('Solo\Repository\Mapping<object>', $links);
    assertType('list<string>', $links->pageOrderKey);

    $repository = new Repository($db, $links);
    assertType('list<array<string, mixed>>', $repository->where(['product_id IN' => [1, 2]])->rows(['category_id']));

    acceptsAnyRepository($repository);
}

/** @extends MappedRepository<Product> */
final readonly class ProductRepository extends MappedRepository
{
    /** @return Mapping<Product> */
    public static function mapping(): Mapping
    {
        return new Mapping(
            table: 'products',
            columns: ['id' => Type::Integer, 'category_id' => Type::Integer],
            hydrate: static fn (array $row): Product => new Product(),
        );
    }
}

function databaseResults(Database $db): void
{
    assertType('Solo\Repository\Database', Database::connect(['driver' => 'sqlite', 'memory' => true]));
    assertType('bool', $db->inTransaction());
    assertType('Solo\Repository\Tests\Types\Product', $db->transaction(static fn () => new Product()));
    assertType('array<string, mixed>|null', $db->fetchOne('SELECT 1'));
    assertType('list<array<string, mixed>>', $db->fetchAll('SELECT :id', ['id' => 1], ['id' => Type::Integer]));
    assertType('list<mixed>', $db->fetchColumn('SELECT ?', [1], [Type::Integer]));
    assertType('mixed', $db->fetchValue('SELECT 1'));
    assertType('int', $db->execute('DELETE FROM products WHERE id = ?', [2]));
}

function typedRepositoriesKeepTheirModel(Database $db): void
{
    $repository = new ProductRepository($db);
    assertType('Solo\Repository\Tests\Types\Product|null', $repository->find(1));
    assertType('list<Solo\Repository\Tests\Types\Product>', $repository->all());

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
    assertType(
        'Solo\Repository\Relations\BelongsTo<Solo\Repository\Tests\Types\Product, Solo\Repository\Tests\Types\Category>',
        new BelongsTo($categories, 'category_id', $assign),
    );
}

function modelMappingsKnowTheirModel(Database $db): void
{
    $categories = Mapping::of(Category::class, table: 'categories');
    assertType('Solo\Repository\Mapping<Solo\Repository\Tests\Types\Category>', $categories);
    assertType('Solo\Repository\Tests\Types\Category|null', (new Repository($db, $categories))->find(1));
}

/** @param Repository<Product> $products */
function directReadsKeepTheModel(Repository $products): void
{
    assertType('Solo\Repository\Tests\Types\Product|null', $products->find(1));
    assertType('Solo\Repository\Tests\Types\Product', $products->findOrFail('1'));
    assertType('Solo\Repository\Tests\Types\Product|null', $products->where(['category_id' => 2])->first());
    assertType('Solo\Repository\Tests\Types\Product|null', $products->where(Filter::all())->first(['id' => 'DESC']));
    assertType('list<Solo\Repository\Tests\Types\Product>', $products->all());
    assertType(
        'list<Solo\Repository\Tests\Types\Product>',
        $products->where(['category_id' => 2])->all(['id' => 'ASC'], 10, 20),
    );

    $byId = $products->findMany([1, '2']);
    assertType('array<Solo\Repository\Tests\Types\Product>', $byId);
    foreach ($byId as $id => $product) {
        assertType('(int|string)', $id);
        assertType('Solo\Repository\Tests\Types\Product', $product);
    }

    $page = $products->where(['category_id' => 2])->page(new PageRequest(1, 20, ['id' => 'DESC']));
    assertType('Solo\Repository\Page<Solo\Repository\Tests\Types\Product>', $page);
    assertType('list<Solo\Repository\Tests\Types\Product>', $page->items);
    assertType('Solo\Repository\Page<Solo\Repository\Tests\Types\Product>', $products->page(new PageRequest(1, 20)));

    assertType('bool', $products->exists());
    assertType('bool', $products->where(['category_id' => 2])->exists());
    assertType('int', $products->count());
    assertType('int', $products->where(Filter::not(['category_id' => 2]))->count());

    assertType('list<array<string, mixed>>', $products->rows(['id']));
    assertType(
        'list<array<string, mixed>>',
        $products->where(['category_id IN' => [1, 2]])->rows(['id', 'category_id'], ['id' => 'ASC'], 10, 20),
    );
    assertType('list<mixed>', $products->pluck('id'));
    assertType('list<mixed>', $products->where(['category_id' => 2])->pluck('id', ['id' => 'ASC'], 10, 20));
    assertType('mixed', $products->value('category_id'));
    assertType('mixed', $products->where(['id >' => 1])->value('category_id', ['id' => 'DESC']));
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
    assertType('mixed', $products->forUpdate()->where(['id' => 1])->value('category_id'));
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
    assertType('list<mixed>', $query->where(Filter::any(['id' => 1], ['id' => 2]))->pluck('id', ['id' => 'DESC'], 5, 10));
    assertType('mixed', $query->value('category_id'));
    assertType('mixed', $query->where(['id' => 1])->value('category_id', ['id' => 'ASC']));
}

/** @param Repository<Product> $products */
function writesThatReadBackKeepTheModel(Repository $products): void
{
    assertType('Solo\Repository\Tests\Types\Product', $products->insertAndFetch(['category_id' => 2]));
    assertType('Solo\Repository\Tests\Types\Product', $products->insertAndFetch([]));
    assertType('Solo\Repository\Tests\Types\Product', $products->updateAndFetch(1, ['category_id' => 3]));
    assertType('Solo\Repository\Tests\Types\Product', $products->updateAndFetch('1', []));
}

function typedRepositoriesKeepTheirModelInDirectReads(Database $db): void
{
    $repository = new ProductRepository($db);

    assertType('Solo\Repository\Tests\Types\Product|null', $repository->find(1));
    assertType('Solo\Repository\Tests\Types\Product', $repository->findOrFail(1));
    assertType('array<Solo\Repository\Tests\Types\Product>', $repository->findMany([1, 2]));
    assertType('Solo\Repository\Tests\Types\Product|null', $repository->where(['category_id' => 2])->first());
    assertType('list<Solo\Repository\Tests\Types\Product>', $repository->all());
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
    assertType('array<Solo\Repository\Tests\Types\Product>', $repository->findMany([1, 2]));
    assertType('list<mixed>', $repository->pluck('id'));
    assertType('mixed', $repository->value('id'));

    assertType('Solo\Repository\Tests\Types\Product', $repository->insertAndFetch(['category_id' => 2]));
    assertType('Solo\Repository\Tests\Types\Product', $repository->updateAndFetch(1, ['category_id' => 3]));

    acceptsAnyRepository($repository);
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

    assertType('list<Solo\Repository\Tests\Types\Product>', $products->where($criteria)->all());
    assertType('Solo\Repository\Tests\Types\Product|null', $products->where($filter)->first());
    assertType('bool', $products->where(Filter::related('category', ['status' => Status::Published]))->exists());
    assertType('int', $products->where($filter)->count());
    assertType('list<mixed>', $products->where(['priority' => Priority::High])->pluck('id'));
    assertType('mixed', $products->where(['status' => Status::Draft])->value('id'));
    assertType(
        'list<Solo\Repository\Tests\Types\Product>',
        $products->with([new Load('category', ['status' => Status::Published])])->all(),
    );

    $data = ['status' => Status::Draft, 'priority' => Priority::Low];
    assertType('int', $products->insert($data));
    assertType('int|string', $products->insertAndGetId($data));
    assertType('int', $products->insertMany([$data, ['status' => Status::Published, 'priority' => Priority::High]]));
    assertType('Solo\Repository\Tests\Types\Product', $products->insertAndFetch($data));
    assertType('int', $products->update(1, ['status' => Status::Published]));
    assertType('int', $products->updateBy(['status' => Status::Draft], ['priority' => Priority::High]));
    assertType('Solo\Repository\Tests\Types\Product', $products->updateAndFetch(1, ['status' => Status::Published]));
    $products->upsert(['status' => Status::Draft], ['priority' => Priority::High], ['category_id' => 1]);
    assertType('int', $products->deleteBy(['status' => Status::Draft]));
    assertType('int', $products->purgeBy(['priority NOT IN' => [Priority::Low]]));
}

function translationsNameTheirColumnsAsAList(Database $db): void
{
    $list = new Translations('product_translations', 'product_id', ['name', 'description']);
    assertType('list<string>', $list->columns);

    $products = new Mapping(
        table: 'products',
        columns: ['id' => Type::Integer, 'category_id' => Type::Integer],
        hydrate: static fn (array $row): Product => new Product(),
        translations: $list,
    );
    assertType('Solo\Repository\Mapping<Solo\Repository\Tests\Types\Product>', $products);
    assertType('Solo\Repository\Translations|null', $products->translations);
    assertType(
        'array<Solo\Repository\Tests\Types\Product>',
        (new Repository($db, $products))->withLocale('en')->findMany([1, 2]),
    );
}

/**
 * @param Repository<Product> $products
 * @param list<array<string, mixed>|Filter> $conditions
 */
function filtersOfNoPartsAreFilters(Repository $products, array $conditions): void
{
    assertType('Solo\Repository\Filter', Filter::fromArray(['q' => Filter::any(), 'id >' => 0]));
    assertType('Solo\Repository\Filter', Filter::all());
    assertType('Solo\Repository\Filter', Filter::all(...$conditions));
    assertType('Solo\Repository\Filter', Filter::not(Filter::all()));
    assertType('Solo\Repository\Filter', Filter::related('category', Filter::all()));

    assertType('list<Solo\Repository\Tests\Types\Product>', $products->where(Filter::all())->all());
    assertType('int', $products->where(Filter::all(...$conditions))->count());
    assertType('bool', $products->where(Filter::not(Filter::all()))->exists());
}

/** @param Repository<Product> $products */
function repositoriesOfAnyModelAcceptATypedOne(Repository $products, ProductRepository $typed): void
{
    acceptsAnyRepository($products);
    acceptsAnyRepository($typed);
}
