# Getting started

Solo Repository maps tables to ordinary PHP objects and provides reusable reads,
explicit writes, translations, and batch-loaded relations. Define a `Mapping`,
compose a `Repository` with a `Solo\Repository\Database`, and read through it, or through
a `ReadQuery` when a read needs other settings. Models can be mutable or immutable.

## Install

PHP 8.3+, Doctrine DBAL ^4.6, and the matching PDO driver are required. The test
matrix covers SQLite, MySQL 8.4, MariaDB 12.3, and PostgreSQL 17.

```sh
composer require solophp/repository
```

## Connect once

```php
use Solo\Repository\Database;

$db = Database::connect(['driver' => 'sqlite', 'path' => __DIR__ . '/catalog.sqlite']);
```

Use the same `Database` for every repository that participates in a transaction.
If your framework supplies a connection, use `Database::fromDbal($connection)`.
See [connection options and SQL](./api.md#database).

## Map an existing table

Assume the application has injected `$db`, a `Solo\Repository\Database`, and
created a `products` table with an integer generated primary key, `sku`, and
`price`:

```php
use Solo\Repository\Type;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;

final readonly class Product
{
    public function __construct(public int $id, public string $sku, public string $price)
    {
    }
}

/** @var Repository<Product> $products */
$products = new Repository($db, Mapping::of(
    Product::class,
    table: 'products',
    types: ['price' => Type::Decimal],
));
```

The model's constructor gives the mapping its columns and hydrator: each
parameter is the column of its name, read as the DBAL type its PHP type
implies, and the model is built from DBAL-converted values. Only a column
whose type the default misreads is named, here the `decimal` price, which
stays a string. Column names form an allowlist. The package does not create
or inspect your schema automatically.

A model built another way gets a hand-written mapping, with the columns and a
hydrator of its own:

```php
$products = new Repository($db, new Mapping(
    table: 'products',
    columns: ['id' => Type::Integer, 'sku' => Type::String, 'price' => Type::Decimal],
    hydrate: static fn(array $row): Product => new Product($row['id'], $row['sku'], $row['price']),
));
```

## Write explicitly

```php
$id = $products->insertAndGetId(['sku' => 'CHAIR', 'price' => '49.90']);
$affected = $products->update($id, ['price' => '59.90']);
$product = $products->find($id); // Read explicitly when you need a model.
```

`insert`, `insertMany`, `update`, and deletion methods return affected rows.
`insertAndGetId` returns the primary key. Missing records return `null` from `find`
and `first`; `update` does not throw solely because no record matched.

When you need the stored model, use one of these transactional operations.

```php
$product = $products->insertAndFetch(['sku' => 'TABLE', 'price' => '199.90']);
$product = $products->updateAndFetch($product->id, ['price' => '179.90']);
```

`insertAndFetch()` returns the new row as the table stores it, with its generated ID and
column defaults. `updateAndFetch()` returns the active row after the update and
throws `RecordNotFoundException` when no active row has the ID.

`findOrFail()` throws `RecordNotFoundException` when no visible row matches.
An invalid ID such as `"007"` for an integer key raises `InvalidArgumentException`
in `find()`, `findOrFail()` and `updateAndFetch()`.

## Read, filter, and paginate

```php
use Solo\Repository\Filter;
use Solo\Repository\Like;
use Solo\Repository\PageRequest;

$page = $products->where(Filter::any(['price >=' => '100.00'], ['sku IN' => ['CHAIR', 'TABLE']]))->page(
    new PageRequest(page: 3, perPage: 20, orderBy: ['price' => 'ASC']),
);
$found = $products->where(['sku LIKE' => Like::contains($search)])->all(['sku' => 'ASC'], limit: 20);
$byId = $products->findMany([1, 2, 3]); // Product by ID; an ID without a row has no entry
$rows = $products->rows(['id', 'sku'], orderBy: ['id' => 'ASC']);
$skus = $products->pluck('sku', orderBy: ['sku' => 'ASC']);

foreach ($products->iterateById(batchSize: 500) as $product) {
    // Export one model at a time; completed owner batches are released.
}
```

Call any read directly on the repository. Use `where()` to share conditions between reads.

```php
$budget = $products->where(['price <' => '100.00']);
$chairs = $budget->where(['sku LIKE' => 'CHAIR%']);

$total = $budget->count();
$cheapest = $chairs->first(orderBy: ['price' => 'ASC']);
$labels = $chairs->pairs('id', 'sku');
```

Each `where()` adds an AND condition. It returns a new `ReadQuery` with the full read
API and no writes. You can combine it with `withLocale()`, `with()`, `withVisibility()`
and `forUpdate()` in any order. The original repository keeps its default settings.

`page()` returns the items of one page and the number of matching rows on all
pages. It ends the order with the primary key, so rows with equal prices keep
their pages, and counts only when the page cannot tell the total. `all()`
takes a row **offset** instead of a page number; give it an explicit order with
a unique final key for stable pages. `iterateById` supports
integer primary keys and does not provide a snapshot across concurrent changes.
`Like::contains()`, `startsWith()` and `endsWith()` turn a search term into a
LIKE pattern that matches it literally, so a `%` or `_` in the term stays a
character on every database.

## Add translations and relations

Configure `Mapping::translations` and `Mapping::relations` before using them:

```php
use Solo\Repository\Load;

$query = $products->withLocale('uk', fallback: 'en')->with([
    'category',
    new Load('tags', criteria: ['enabled' => true], orderBy: ['name' => 'ASC']),
]);
$page = $query->where(Filter::related('tags', ['slug' => 'sale']))->all(
    orderBy: ['id' => 'ASC'],
    limit: 20,
);
```

Locale and fallback flow into loaded relations and related predicates. Only
`null` or a missing translation triggers fallback; an empty string is a real
translation. `Load::criteria` limits the loaded collection; `Filter::related`
selects owners. One does not implicitly change the other.

Filter by category with `Filter::related('category', ['name LIKE' => Like::contains($search)])`.
Order by `['category.name' => 'ASC']`. Loading a category with `with()` leaves that order unchanged.

The [public API reference](api.md) defines mappings, translation storage, all four
relation types, visibility, and transaction behavior. In the source checkout,
`examples/definitions.php` configures a complete catalog; run
`php examples/relations.php` after `composer install` to try locale fallback and
batch loading. The catalog read takes four queries (products, categories, tag links
and tags) instead of extra queries for each product; the integration tests check
that count.

## Further reading

- [Public API and constraints](api.md)
- [Behavior in detail and database tests](details.md)
