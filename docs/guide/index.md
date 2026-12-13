# Getting started

Solo Repository maps tables to ordinary PHP objects and provides reusable reads,
explicit writes, translations, and batch-loaded relations. Define a `Mapping`,
compose a `Repository` with a DBAL `Connection`, and read through it, or through
a `ReadQuery` when a read needs other settings. Models can be mutable or immutable.

## Install

PHP 8.3+, Doctrine DBAL ^4.6, and the matching PDO driver are required. The test
matrix covers SQLite, MySQL 8.4, MariaDB 12.3, and PostgreSQL 17.

```sh
composer require solophp/repository
```

## Map an existing table

Assume the application has injected `$db`, a `Doctrine\DBAL\Connection`, and
created a `products` table with an integer generated primary key, `sku`, and
`price`:

```php
use Doctrine\DBAL\Types\Types;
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
    types: ['price' => Types::DECIMAL],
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
    columns: ['id' => Types::INTEGER, 'sku' => Types::STRING, 'price' => Types::DECIMAL],
    hydrate: static fn(array $row): Product => new Product($row['id'], $row['sku'], $row['price']),
));
```

## Write explicitly

```php
$id = $products->insertGetId(['sku' => 'CHAIR', 'price' => '49.90']);
$affected = $products->update($id, ['price' => '59.90']);
$product = $products->find($id); // Read explicitly when you need a model.
```

`insert`, `insertMany`, `update`, and deletion methods return affected rows.
`insertGetId` returns the primary key. Missing records return `null` from `find`
and `findOneBy`; `update` does not throw solely because no record matched.

Two writes are named for returning the model, each a write and a read of the row
by its ID:

```php
$product = $products->create(['sku' => 'TABLE', 'price' => '199.90']);
$product = $products->updateOrFail($product->id, ['price' => '179.90']);
```

`create()` returns the new row as the table stores it, with its generated ID and
column defaults. `updateOrFail()` returns the active row after the update and
throws `RecordNotFoundException` when no active row has the ID.

For an ID from outside, such as a route parameter, `findOrFail()` throws
`RecordNotFoundException` instead, also for an ID the type of the key rejects, such as
`"007"` for an integer key.

## Read, filter, and paginate

```php
use Solo\Repository\Filter;
use Solo\Repository\Like;
use Solo\Repository\PageRequest;

$page = $products->page(
    new PageRequest(page: 3, perPage: 20, orderBy: ['price' => 'ASC']),
    Filter::any(['price >=' => '100.00'], ['sku IN' => ['CHAIR', 'TABLE']]),
);
$found = $products->findBy(['sku LIKE' => Like::contains($search)], ['sku' => 'ASC'], limit: 20);
$byId = $products->findMany([1, 2, 3]); // Product by ID; an ID without a row has no entry
$rows = $products->rows(['id', 'sku'], orderBy: ['id' => 'ASC']);
$skus = $products->pluck('sku', orderBy: ['sku' => 'ASC']);

foreach ($products->read()->iterateById(batchSize: 500) as $product) {
    // Export one model at a time; completed owner batches are released.
}
```

The repository's own read methods use the default settings: the active rows,
the mapping's default locale, no relations and no lock. `read()` returns the
same reads as a `ReadQuery`, and `withLocale()`, `with()`, `withVisibility()`
and `forUpdate()` return one with that setting changed; a query keeps its
settings and can be reused.

`page()` returns the items of one page and the number of matching rows on all
pages. It ends the order with the primary key, so rows with equal prices keep
their pages, and counts only when the page cannot tell the total. `findBy()`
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
$page = $query->findBy(
    Filter::related('tags', ['slug' => 'sale']),
    orderBy: ['id' => 'ASC'],
    limit: 20,
);
```

Locale and fallback flow into loaded relations and related predicates. Only
`null` or a missing translation triggers fallback; an empty string is a real
translation. `Load::criteria` limits the loaded collection; `Filter::related`
selects owners. One does not implicitly change the other.

Criteria can also name a field of a `BelongsTo` target by its path, as an order
does: `['category.name LIKE' => Like::contains($search)]`.

The [public API reference](api.md) defines mappings, translation storage, all four
relation types, visibility, and transaction behavior. In the source checkout,
`examples/definitions.php` configures a complete catalog; run
`php examples/relations.php` after `composer install` to check its four-query budget.

## Further reading

- [Public API and constraints](api.md)
- [Behavior in detail and database tests](details.md)
