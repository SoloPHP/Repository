# Public API reference

This reference describes Solo Repository 1.8: PHP 8.3+, Doctrine DBAL `^4.6`, and the `Solo\Repository` namespace. Relation definitions live in `Solo\Repository\Relations`. See the [design and integration guide](details.md) and `examples/definitions.php` in the source checkout.

`Repository<T>`, `Mapping<T>` and `ReadQuery<T>` use PHPDoc generics, where `T` is an object. `T` is covariant, so `Repository<Product>` is accepted where `Repository<object>` is expected. Relation definitions are generic over their owner and target models, so static analysis checks every `assign` callback against the target mapping. The runtime checks that hydration and relation assignment return objects; it does not enforce their concrete class. `Mapping`, `ReadQuery`, `TransactionManager`, the configuration objects and the write helpers are `final readonly`; `Repository` is `readonly` and may be extended into a [typed repository](#typed-repositories). Readonly configuration does not make the shared DBAL connection, returned models or objects captured by callbacks immutable.

The public API consists of the types and methods documented below. The `Internal` namespace and members marked `@internal` are implementation details without a semantic-versioning compatibility promise: the constructors of `ReadQuery`, `LinkSet` and `TranslationStore` (obtain them from a `Repository`), the properties of `Filter`, and `Relations\Relation::resolve()`. The abstract `Relation` base is not an extension point: use the four supplied final definitions. `Repository` may be extended under the compatibility rules of [typed repositories](#typed-repositories).

## A minimal repository

The application supplies a DBAL connection and owns its schema and migrations. For a `products` table with an integer identity primary key, `sku` string and `price` decimal:

```php
use Doctrine\DBAL\Types\Types;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;

final readonly class Product
{
    public function __construct(
        public int $id,
        public string $sku,
        public string $price,
    ) {
    }
}

// $db is the application's Doctrine\DBAL\Connection.
$products = new Repository(
    connection: $db,
    mapping: new Mapping(
        table: 'products',
        columns: [
            'id' => Types::INTEGER,
            'sku' => Types::STRING,
            'price' => Types::DECIMAL,
        ],
        hydrate: static fn(array $row): Product => new Product(
            $row['id'],
            $row['sku'],
            $row['price'],
        ),
    ),
);

$id = $products->insertGetId(['sku' => 'TABLE-01', 'price' => '199.90']);
$product = $products->find($id); // Product|null
$products->update($id, ['price' => '179.90']); // affected rows; no model reread
$product = $products->updateOrFail($id, ['price' => '169.90']); // Product, read after the update
```

## Typed repositories

An application may extend `Repository` with a `readonly` class that fixes the mapping in its own constructor. Each table then has a class of its own: a container can inject it by type, static analysis knows its model from `@extends`, and queries about that table can live beside it. The public methods of `Repository` are final, so a subclass adds a constructor and methods of its own and cannot change what the inherited ones do; the repository's state stays private to it.

```php
use Doctrine\DBAL\Connection;

/** @extends Repository<Product> */
final readonly class ProductRepository extends Repository
{
    public function __construct(Connection $connection)
    {
        parent::__construct($connection, self::mapping());
    }

    /** @return Mapping<Product> */
    public static function mapping(): Mapping
    {
        return new Mapping(table: 'products', columns: [/* … */], hydrate: static fn(array $row): Product => /* … */);
    }

    /** @return list<Product> */
    public function cheaperThan(string $price): array
    {
        return $this->findBy(['price <' => $price], ['price' => 'ASC']);
    }
}

$product = (new ProductRepository($db))->find($id); // Product|null
```

A `readonly` class can only be extended by a `readonly` class. A static `mapping()` also gives relations a target factory: `target: ProductRepository::mapping(...)`.

Subclasses can rely on these rules throughout 1.x:

- `Repository` stays a non-final `readonly` class. Its public methods, except the constructor, stay final, and its state stays private, so a subclass depends only on the public API.
- A minor release may add public methods to `Repository`, final like the others. PHP refuses to load a subclass that declares a method of the same name, so name a subclass's methods after its table's domain, such as `cheaperThan()`, and read the [changelog](https://github.com/SoloPHP/Repository/blob/main/CHANGELOG.md) before upgrading: it lists the method names each release adds. 1.8 added sixteen, the read shortcuts among them.
- The constructor keeps the names, order and meaning of its parameters. A parameter added in a minor release is optional and comes last.

## Mapping and types

```php
Mapping::__construct(
    string $table,
    array $columns,                 // array<string, string>: column => DBAL type name
    ?callable $hydrate = null,     // callable(array<string, mixed>): T; NULL reads rows only
    ?string $primaryKey = 'id',    // NULL for a table without a single-column key
    bool $generatedId = true,
    ?string $softDeleteColumn = null,
    ?Translations $translations = null,
    array $relations = [],         // array<string, Relations\Relation>
    array $pageOrderKey = [],      // list<string>: what ends page orders without a primary key
    ?string $model = null,         // class-string<T>: the class the hydrator builds, if named
);

Mapping::of(
    string $model,                 // class-string<M>: the columns and hydrator come from its constructor
    string $table,
    array $types = [],             // array<string, string>: column => DBAL type, where the default differs
    array $except = [],            // list<string>: parameters with defaults that the table lacks
    ?string $primaryKey = 'id',
    bool $generatedId = true,
    ?string $softDeleteColumn = null,
    ?Translations $translations = null,
    array $relations = [],
    array $pageOrderKey = [],
): Mapping;                        // Mapping<M>

Mapping::columnType(string $column): string;
Mapping::fieldType(string $field): string;
Mapping::readColumns(): array;      // array<string, string>
Mapping::relation(string $name): Relations\Relation;
```

All constructor settings are public readonly properties; `hydrate` is stored as a `Closure`, or NULL. `model` names the class the hydrator builds, for tools and tests; nothing in the package reads it. A mapping without a hydrator, such as one for a link table that no model represents, is read as rows: `rows()`, `pluck()`, `value()`, `count()`, `exists()`, aggregates, `queryBuilder()`, related filters and the writes that return no model work, while `find()`, `findOrFail()`, `findMany()`, `findOneBy()`, `findBy()`, `page()`, `iterateById()`, `create()`, `updateOrFail()` and loading it as a relation target throw `LogicException` before SQL. `columnType()` accepts only base columns. `fieldType()` accepts base or translated fields. `readColumns()` returns their combined type map, and `relation()` looks up a configured relation. Unknown names throw `InvalidArgumentException`, with a message that names the mapping and a likely misspelled name of it (see [Errors and supported boundaries](#errors-and-supported-boundaries)).

`Mapping::of()` builds the mapping of a model whose constructor takes the row. Each constructor parameter is the column of the same name, read as the DBAL type its PHP type implies, and the hydrator passes the converted row to the constructor by name:

| Parameter type | Column type |
|---|---|
| `int`, int-backed enum | `bigint` |
| `string`, string-backed enum | `string` |
| `bool` | `boolean` |
| `float` | `float` |
| `array` | `json` |
| `DateTime` | `datetime` |
| `DateTimeImmutable` | `datetime_immutable` |

A backed enum is built with `from()` from its backing value, which the column may hold as the other scalar, such as a numeric string-backed case in an integer column; a value the enum does not have fails the read with a `ValueError`. Criteria and written data take the case itself for such a column and bind its backing value (see [Criteria and Filter](#criteria-and-filter)), so what a model holds can be written and compared as it is. NULL is passed on as NULL, so a column that can hold NULL needs a nullable parameter. `types` names the type of every other column: one the default misreads, such as `date`, `decimal` or `binary`, and one of a parameter whose type is not in the table, such as a value object of a custom DBAL type, which the hydrator then passes on as the type converts it. A `smallint`, `integer` or `text` column needs no entry: within its range, read as `bigint` or `string` it reads, compares and writes as under its own type. Beyond the PHP integer range, `integer` and `smallint` reject a value before SQL while `bigint` leaves it to the server, where PostgreSQL raises an error: `findOrFail()` of such an ID on an `integer` key then fails instead of finding nothing, so name `Types::INTEGER` in `types` where that matters. `except` lists parameters with default values that the table has no column for; they keep their defaults. A parameter with a default is still a column otherwise, such as an `array` of related models the constructor takes: name it in `except`, or the first read fails on the missing column. Translated fields are named by `Translations`, not by the constructor's types: they are not columns, and their parameters must be nullable strings, which read NULL where a locale has no translation. The rest of the settings are those of the constructor.

```php
final readonly class Product
{
    public function __construct(
        public int $id,
        public string $sku,
        public string $price,
        public ProductStatus $status,
        public ?string $name,
    ) {
    }
}

$mapping = Mapping::of(
    Product::class,
    table: 'products',
    types: ['price' => Types::DECIMAL],
    translations: new Translations('product_translations', 'product_id', ['name']),
); // Mapping<Product>
```

The rule is closed: there is no name conversion, no attribute and no nested object. A parameter whose type is a union, `mixed`, undeclared or a class outside the table needs an entry in `types`, a variadic parameter is rejected, and a model whose hydration needs more, such as reading NULL as zero, keeps a hand-written `hydrate`. DBAL 4.6 deprecates its mutable date types, `datetime` and `date` among them, in favour of the immutable ones; a `DateTime` parameter is read as `datetime` while the connection has the type, and new models are better off with `DateTimeImmutable`. The constructor is read once, when the mapping is built.

Names in `columns`, criteria, projections, sorting and write data are database column names. A hydrator can convert them to camelCase properties or invoke any application constructor. Names form an allowlist, not SQL expressions. Table names, column names and relation names must match `[A-Za-z_][A-Za-z0-9_]*`; schema-qualified tables are not supported. Identifiers are quoted through DBAL and values are bound separately.

Every base type must be a type of the connection: one of its type provider, which holds the built-in DBAL types and those registered globally unless the application set its own with `Configuration::setTypeProvider()`. A mapping is built without a connection, so it only checks that each type is a name; a `Repository` resolves the names when it is constructed and throws `InvalidArgumentException` for one its connection does not have. Read values are converted through the mapped DBAL type before hydration; `rows()` applies the same conversion. For example, decimal values remain strings, JSON becomes a PHP value, and `datetime_immutable` becomes `DateTimeImmutable`. On writes and comparisons, pass values accepted by that DBAL type. Register custom types in DBAL; types requiring custom SQL conversion wrappers are outside this API.

The single primary key must be present in `columns` and use one of:

| PK types | `generatedId: true` | ID handling |
|---|---|---|
| `smallint`, `integer`, `bigint` | Allowed | `int` or canonical decimal string |
| `string`, `ascii_string`, `guid` | Rejected; set `false` | Nonempty string; an integer ID becomes a string |

Methods with a separate ID argument and explicit primary keys in insert data normalize that ID before SQL. Integer strings must match `0` or an optionally negative decimal integer without leading zeros: `12` and `-12` are valid; `01`, `+1`, `-0`, `1.5`, whitespace and `12x` are invalid. `integer`/`smallint` IDs outside the PHP integer range are rejected. `bigint` conversion follows DBAL and may return a string outside that range. Database column ranges and UUID syntax remain database/type concerns.

Set `primaryKey: null` for a table without a single-column key, such as one with a composite key. Its rows are read, inserted and changed through criteria: `findBy()`, `rows()`, `pluck()`, `value()`, `count()`, the aggregates, `queryBuilder()`, `insert()`, `insertMany()`, `updateBy()`, `deleteBy()`, `purgeBy()` and `purgeAll()`. Operations that address rows by ID (`find()`, `findOrFail()`, `findMany()`, `insertGetId()`, `create()`, `update()`, `updateOrFail()`, `delete()`, `restore()`, `purge()` and `lockForUpdate()`) throw `LogicException` before SQL, and `iterateById()` throws `InvalidArgumentException`. Such a mapping has no generated ID, and every inserted row needs at least one column.

A mapping without a primary key cannot have translations, and its only relations are `BelongsTo`: `HasOne`, `HasMany` and `BelongsToMany` match their owner by its primary key. It can be the target of `HasOne` and `HasMany`, but not of `BelongsTo` or `BelongsToMany`, which reference the target's primary key. Its `BelongsTo` relations can be filtered by with any key type; loading one needs an integer target key, because string keys follow the database collation and are matched in SQL through the owner's primary key. Loading a string-key `BelongsTo` from such an owner throws `LogicException` before SQL.

`pageOrderKey` names the columns that identify a row of such a table, such as those of its composite key: `primaryKey: null, pageOrderKey: ['product_id', 'store_id']`. `page()` ends its orders with them as it ends a keyed mapping's with the primary key, so its ties keep their pages too (see [Pages](#pages)). That is all they do: rows are still not found, changed or iterated by them, and no relation references them. They must be base columns of the mapping, each named once, and a mapping with a primary key rejects a page order key. That no two rows share their values is the schema's guarantee, as it is for a primary key: a composite primary key or a unique index over NOT NULL columns.

Criteria values of integer fields follow the same rule without being converted: `findBy(['id' => '12x'])` throws instead of matching 12. See [Criteria and Filter](#criteria-and-filter) for the other field types.

`softDeleteColumn`, when configured, must be a base column using `datetime`, `datetime_immutable`, `datetimetz` or `datetimetz_immutable`. The physical column must allow NULL. Translated fields must not overlap with base columns. A `BelongsTo` owner FK must already be a base column; target-side relation metadata is checked when the relation is resolved.

## Repository and read queries

```php
Repository::__construct(Connection $connection, Mapping $mapping, ?int $parameterLimit = null);
Repository::read(): ReadQuery;                          // ReadQuery<T>
Repository::withLocale(string $locale, ?string $fallback = null): ReadQuery;
Repository::with(array $relations): ReadQuery;          // list<string|Load>
Repository::withVisibility(Visibility $visibility): ReadQuery;
Repository::forUpdate(): ReadQuery;
Repository::translations(): TranslationStore;
Repository::links(string $relation): LinkSet;
```

`read()` returns a query with the default settings: the active rows, the mapping's default locale if it has one, no relations and no lock. `withLocale()`, `with()`, `withVisibility()` and `forUpdate()` are shorthands for the same methods of `read()`, each a query with that one setting changed. `translations()` requires translation metadata; `links()` requires a `BelongsToMany` definition and resolves its target mapping immediately. `parameterLimit` overrides the [parameter budget](#criteria-and-filter).

A read that changes no setting needs no query. `Repository` has `find()`, `findOrFail()`, `findMany()`, `findOneBy()`, `findBy()`, `page()`, `exists()`, `count()`, `rows()`, `pluck()` and `value()` with the signatures of `ReadQuery` below, and each is the same method of `read()`: `$products->find($id)` is `$products->read()->find($id)`. They take no settings of their own. A read over other rows, in another locale, with relations or with a lock starts from `read()`, `withLocale()`, `with()`, `withVisibility()` or `forUpdate()` and chains the rest on the `ReadQuery`. The aggregates, `iterateById()` and `queryBuilder()` have no shortcut and are called on a `ReadQuery`.

Constructing repositories, queries, link sets and translation stores never opens a connection: the platform is resolved when the first statement is built. Queries are obtained from a repository:

```php
ReadQuery::withLocale(string $locale, ?string $fallback = null): self;
ReadQuery::with(array $relations): self;
ReadQuery::withVisibility(Visibility $visibility): self;
ReadQuery::forUpdate(): self;

ReadQuery::find(int|string $id): ?object;               // T|null
ReadQuery::findOrFail(int|string $id): object;          // T
ReadQuery::findMany(array $ids): array;                 // list<int|string> to array<T> by ID
ReadQuery::findOneBy(array|Filter $criteria, array $orderBy = []): ?object;
ReadQuery::findBy(
    array|Filter $criteria = [],
    array $orderBy = [],
    ?int $limit = null,
    int $offset = 0,
): array;                                             // list<T>
ReadQuery::page(PageRequest $request, array|Filter $criteria = []): Page;   // Page<T>
ReadQuery::count(array|Filter $criteria = []): int;
ReadQuery::exists(array|Filter $criteria = []): bool;
ReadQuery::sum(string $field, array|Filter $criteria = []): mixed;
ReadQuery::min(string $field, array|Filter $criteria = []): mixed;
ReadQuery::max(string $field, array|Filter $criteria = []): mixed;
ReadQuery::avg(string $field, array|Filter $criteria = []): ?float;
ReadQuery::rows(
    array $columns,                                   // nonempty list<string>
    array|Filter $criteria = [],
    array $orderBy = [],
    ?int $limit = null,
    int $offset = 0,
): array;                                             // list<array<string, mixed>>
ReadQuery::pluck(
    string $field,
    array|Filter $criteria = [],
    array $orderBy = [],
    ?int $limit = null,
    int $offset = 0,
): array;                                             // list<mixed>
ReadQuery::value(string $field, array|Filter $criteria = [], array $orderBy = []): mixed;
ReadQuery::iterateById(array|Filter $criteria = [], int $batchSize = 500): iterable;
ReadQuery::queryBuilder(string $alias, array|Filter $criteria = []): QueryBuilder;
```

`criteria` is an associative array or `Filter`. `orderBy` maps readable fields to `ASC`/`DESC`, case-insensitively. All `with*()` methods and `forUpdate()` return a new query; executing a query does not consume its settings. `with()` replaces the complete include list, and `with([])` clears it.

In `findBy()`, `findOneBy()`, `rows()`, `pluck()` and `value()`, an `orderBy` key may also be a dotted path through `BelongsTo` relations to a readable field of their target, such as `category.name` or `category.parent.name`. Each target on a path is LEFT JOINed once per statement on its primary key, over the rows that a load of the same relation path in the read sees: its active rows, unless the read loads that relation with another visibility. A list that shows soft-deleted categories through `with([new Load('category', visibility: Visibility::All)])` thus also orders by their names; only the load's visibility applies, not its criteria. A row whose reference is NULL, dangling or not visible orders as one with NULL there; where NULL sorts follows the database (first in ascending order on MySQL, MariaDB and SQLite, last on PostgreSQL). A translated target field is read in the query locale and fallback, which the target inherits as relation loads do. Paths through `HasOne`, `HasMany` or `BelongsToMany`, which could match several rows, are rejected before SQL. The default order of a to-many relation and the order of a `Load` take the same paths, resolved from the target.

- `find()` and `findOneBy()` return NULL when no visible row matches. They limit the root SELECT to one row.
- `findOrFail()` is `find()` for an ID from outside, such as a route parameter. It throws `RecordNotFoundException`, with the mapping's `table` and the `id` as given, when no visible row has the ID, and also, without SQL, for an ID the type of the key rejects, which `find()` rejects as invalid. An ID that only the server rejects stays the driver's exception: on PostgreSQL, a number beyond the column's range, or a string that is not a UUID for a `uuid` column; where a route can carry one, constrain its parameter. A mapping without a primary key or hydrator, or a locking read outside a transaction, still throws `LogicException`, whatever the ID.
- `findMany()` returns the entities with the given IDs that the read sees, keyed by ID: the primary key of each row as the table holds it. An ID without a visible row has no entry, and an ID given twice has one. An integer key, and a string key that is a canonical integer such as `"7"`, is an integer array key, as PHP has it. Integer keys come in ascending order, whatever the order of the list; string keys in the order of the database within a statement. Each ID is normalized as in `find()`, which rejects one the type of the key rejects with `InvalidArgumentException`. The list may hold any number of IDs: it is read in statements of at most 5,000 keys, each within the [parameter budget](#criteria-and-filter), and the relations of `with()` are then loaded for all the entities together, in the loader's batches, not once per statement. An empty list returns an empty array without SQL, after the includes are checked. Visibility, locale and includes apply as in `findBy()`. A locking read locks the rows it returns, integer keys in ascending order across its statements, and outside a transaction throws `LogicException`, also for an empty list. A mapping without a primary key or hydrator throws `LogicException`.
- `findBy()` materializes the requested models and their includes. No automatic pagination count is performed; [`page()`](#pages) reads a page with its total.
- `rows()` returns only the selected, DBAL-converted fields and never calls the hydrator. It rejects nonempty includes; use `with([])` on that branch.
- `pluck()` returns the values of one readable field over the rows `rows()` would return, converted by the field type: a list without the row around each value, in which a NULL field stays a NULL entry. `value()` returns that field of the first matching row in the given order and limits the SELECT to one row. It returns NULL both when no row matches and when the field of that row is NULL; `exists()` tells them apart. Both are `rows()` of one column: they never call the hydrator, reject nonempty includes with `InvalidArgumentException`, and lock the rows they read in a locking read.
- `count()` and `exists()` do not hydrate models or resolve/load includes. Relation predicates in their criteria still apply. `exists()` selects a constant with a one-row limit.
- `sum()`, `min()`, `max()` and `avg()` aggregate one readable field, including a translated field under the query locale, over the rows `count()` would count. `sum()`, `min()` and `max()` convert the result through the field's DBAL type, so a decimal sum is an exact string and `max('created_at')` a `DateTimeImmutable`. `sum()` returns zero of that type when nothing matches; `min()`, `max()` and `avg()` return NULL. `avg()` returns a float. `sum()` and `avg()` require a smallint, integer, bigint, decimal, float or smallfloat field and reject other fields before SQL.
- `queryBuilder()` returns a new DBAL `QueryBuilder` over the rows `count()` would count, for SQL the other methods cannot express; see [the DBAL escape hatch](#transactions-and-the-dbal-escape-hatch). It rejects nonempty includes.
- `forUpdate()` returns the same read as a locking one: `find()`, `findOrFail()`, `findMany()`, `findOneBy()`, `findBy()`, `rows()`, `pluck()`, `value()`, `exists()` and every batch of `iterateById()` run `SELECT ... FOR UPDATE` and lock the rows they read until the surrounding transaction ends; outside a transaction they throw `LogicException`. Unlike a plain read in a REPEATABLE READ transaction, which answers from the transaction's snapshot, a locking read never returns an older version of a row: MySQL reads the latest committed row, while PostgreSQL and MariaDB (with `innodb_snapshot_isolation`, its default since 11.6) reject a row changed since the snapshot with a serialization failure, after which the transaction must start over. The lock covers rows of the read's own table: PostgreSQL and MySQL from 8.0.1, which is told by the server version, lock with `FOR UPDATE OF`, while MariaDB and MySQL 5.7, which lack it, also lock the translation and order rows the statement joins. Relation loads read without locks. Aggregates, `page()` and `queryBuilder()` of a locking read throw `LogicException`. SQLite has no row locks and runs the plain SELECT. Rows lock in the order the database reads them; where transactions lock overlapping sets of rows, read them in key order or take `lockForUpdate()` first. MySQL and MariaDB lock every row they read to answer the statement, so with an order no index serves, such as a relation path, a limited locking read locks all matching rows, not just the page.
- Without `orderBy`, ordering is unspecified. Add the primary key as a final tie-breaker for stable pages, or read them with `page()`, which adds it. Negative limit/offset values are rejected. `limit: 0` validates query settings and returns an empty list without executing the read.

```php
$page = $products->findBy(
    criteria: ['price >=' => '50.00'],
    orderBy: ['price' => 'ASC', 'id' => 'ASC'],
    limit: 20,
    offset: 40,
);
$rows = $products->rows(['id', 'sku'], orderBy: ['id' => 'ASC']);
$byId = $products->findMany([3, 1, 2]);                        // [1 => Product, 2 => Product, 3 => Product]
$skus = $products->pluck('sku', orderBy: ['sku' => 'ASC']);    // list<string>
$price = $products->value('price', ['sku' => 'TABLE-01']);     // a decimal string, or NULL when no row matches

// Another setting starts a query, and the read chains on it.
$localized = $products->withLocale('uk', fallback: 'en')->with(['category'])->findMany($ids);
$locked = $products->forUpdate()->findOrFail($id);             // inside a transaction
```

`iterateById()` yields `T` in ascending primary-key order using bounded queries with `id > lastId`. It requires an integer-family PK and a positive batch size. Validation happens when the method is called; read SQL begins when iteration starts. Locale, visibility, filters and includes apply to every batch. Continuation uses database row keys, so models need not expose an ID property.

This is neither a server cursor nor a snapshot. Use application transaction/isolation rules for a consistent export. Memory holds the current batch and its related records; a large relation collection can still be large. The library releases completed batches, but a consumer can retain objects itself. Arbitrary ordering, composite cursors and streaming raw projections require DBAL.

### Pages

```php
PageRequest::__construct(int $page, int $perPage, array $orderBy = []);
PageRequest::offset(): int;                           // rows on the pages before this one
PageRequest::orderEndingWith(string $key, string ...$keys): array;  // the order ended by the key

Page::__construct(array $items, int $total, PageRequest $request);   // Page<T>, items list<T>
Page::of(array $items, PageRequest $request, Closure $count): Page;  // Page<U>
Page::map(callable $map): Page;                                       // Page<U>
```

A `PageRequest` names a page by its number, counted from 1, its size and the order that divides the rows into pages; `orderBy` takes the fields and relation paths of `findBy()`. Numbers and sizes below 1, a page whose offset would exceed `PHP_INT_MAX` and orders with malformed field names or directions are rejected when the request is constructed; fields the mapping does not know, when the page is read.

`page()` reads one page of entities with `findBy()` and the number of matching rows on all pages:

- The order is the request's, ended by the primary key in the direction of its last field (`orderEndingWith()`), so rows that tie on every requested field fall on the same pages on every read: `['created_at' => 'DESC']` reads `created_at DESC, id DESC`, and a request without an order reads in key order. An order that already names the key is read as requested. A mapping without a primary key ends it with its `pageOrderKey` the same way, column by column: `['quantity' => 'DESC']` reads `quantity DESC, product_id DESC, store_id DESC`, and a column the order already names keeps its place and direction. Without a page order key it is read in the request's order alone, which must then be unique, and a request without an order is rejected for it before SQL. MySQL and MariaDB keep the primary key in every secondary index, so the appended key costs nothing there; on PostgreSQL an index on `(created_at, id)` rather than `(created_at)` alone keeps such pages index-ordered when many rows share a value.
- The rows tell the total when they end before the page does, so a short page runs no count. A full page, or an empty one past the end, runs `count()` over the same criteria, visibility and locale. The two statements share no snapshot: a write between them can make the total disagree with the rows; where that matters, read the page in a transaction at REPEATABLE READ or above.
- Visibility, locale and includes apply as in `findBy()`, and unknown fields and invalid criteria are rejected before SQL. A locking read throws `LogicException`, since the count would not lock what it counts.

A page keeps the request it was read for in `$request`, so `$page->request->page` and `$page->request->perPage` describe its position. `Page::of()` builds the same result for rows read with the request's offset and size by other means, such as custom SQL, and calls `$count` on the same rule; such a read takes its order from `orderEndingWith()` with the names of its own key, one or several columns, so its ties fall the way `page()` breaks them. Pass the rows exactly as the read returned them: a row dropped afterwards shortens the page, which then reports a total below the real one. `map()` replaces the items, for example with what a response shows, and keeps the total and the request. A page rejects items that are not a list, more items than its size and a negative total.

```php
use Solo\Repository\PageRequest;

$page = $products->with(['category'])->page(
    new PageRequest(page: 3, perPage: 20, orderBy: ['created_at' => 'DESC']),
    ['price >=' => '50.00'],
);
$page->items;   // list<Product>, read by created_at DESC, id DESC
$page->total;   // every matching product, counted only when the page cannot tell
```

## Criteria and Filter

An array combines its entries with AND. A bare field name means equality:

```php
['status' => 'active', 'price >=' => '50.00', 'id IN' => [1, 2, 3]]
```

Supported operators are `=`, `!=`, `>`, `>=`, `<`, `<=`, `IN`, `NOT IN`, `LIKE`, `NOT LIKE`. Operator spelling is case-insensitive. `= null` and `!= null` become `IS NULL` and `IS NOT NULL`. NULL with other operators is rejected. Arrays require explicit `IN`/`NOT IN`; their elements cannot be NULL or arrays. `IN []` is false, `NOT IN []` is true, and an empty criteria array is true. A list is bound as one DBAL list parameter of values converted through the field type, which DBAL expands into one placeholder per value when the statement runs; a type without a DBAL list binding, such as boolean, binds each value separately.

A key holds both the field and the operator, so build criteria keys only from fixed strings in your code, never from request parameters or other external input. Whoever controls a key chooses its operator: `filter[price >=]=0` would turn an equality into a comparison. When users choose the fields to filter by, map each allowed name to a fixed key:

```php
$keys = ['category' => 'category_id', 'min_price' => 'price >=', 'max_price' => 'price <='];
$criteria = [];
foreach (array_intersect_key($request, $keys) as $name => $value) {
    $criteria[$keys[$name]] = $value;
}
```

Every value, including each IN element, must have a form of its field type before SQL; a driver would otherwise reinterpret it silently, turning `'12x'` into 12 or, on MySQL, `'false'` into TRUE. Integer fields take `int` or a canonical decimal string. Decimal fields take finite numbers or plain decimal strings such as `'-12.50'`, without an exponent. Float fields take finite numbers or numeric strings with a finite value. Boolean fields take `bool`, `0`, `1`, `'0'` or `'1'`. String, text and GUID fields take strings, integers or `Stringable` objects; enum fields take strings or `Stringable` objects, because MySQL reads an integer as a member index. `simple_array` fields take arrays. A LIKE pattern therefore needs a string field. DBAL itself rejects mistyped dates, intervals and bcmath numbers; JSON, binary and custom types receive their values unchanged. The check covers the form of a value, not the column's range, precision or scale, which stay database constraints: SQLite keeps decimals as REAL, so a decimal beyond that range becomes infinity there.

A case of a backed enum is a value wherever one is given: in criteria and their IN lists, in `Filter`, `Filter::related()` and `Load` criteria, and in [written data](#repository-writes). For a field type with a form above, the case is bound as its backing value, and that value must have the form: a string-backed case suits a string, text, GUID or enum field, an int-backed case an integer, decimal or float field, and either suits a field whose form takes its scalar, such as a case backed by `'7'` in an integer field or an int-backed case in a string field. A case backed by `'draft'` in an integer field is rejected like the string itself, and so is any case in a `simple_array` field. The types without a form here, which are those DBAL checks itself and JSON, binary and custom types, receive the case unchanged, so a custom type may be the one that converts the enum. An enum without backing values has nothing to bind and is rejected for every type with a form.

```php
enum ProductStatus: string
{
    case Active = 'active';
    case Archived = 'archived';
}

$products->findBy(['status' => ProductStatus::Active]);
$products->count(['status IN' => [ProductStatus::Active, ProductStatus::Archived]]);
$products->update($id, ['status' => ProductStatus::Archived]);
```

```php
Filter::all(array|Filter ...$parts): Filter;
Filter::any(array|Filter ...$parts): Filter;
Filter::not(array|Filter $part): Filter;
Filter::related(
    string $relation,
    array|Filter $criteria = [],
    Visibility $visibility = Visibility::Active,
): Filter;
```

`any()` requires at least one argument. `all()` without arguments asks nothing, as empty criteria `[]` do: a read sees every visible row, a write rejects it as an empty filter, and `Filter::not(Filter::all())` matches no row. Conditions collected into a list therefore need no guard for the list being empty: `Filter::all(...$conditions)`. `Filter` is created through these factories; its constructor is private and its properties are internal to the compiler. All branches are validated, including those eliminated by constant folding. SQL NULL logic still applies: `not(['price >' => '10.00'])` does not automatically include NULL prices.

A `Filter` may also be the value of an array entry, under a string key that only labels it: it joins the AND of the array. An input's filter fields, some of them built into a `Filter`, can thus be read as one array:

```php
['status' => 'active', 'q' => Filter::any(['sku LIKE' => '%chair%'], ['name LIKE' => '%chair%'])]
```

`related()` means EXISTS. Conditions inside one call must match the same related row. Separate calls can match different rows. Use `not(related(...))` for NOT EXISTS and a dotted path or nested calls for deeper relationships:

```php
use Solo\Repository\Filter;

$criteria = Filter::all(
    Filter::related('tags', ['slug' => 'sale', 'enabled' => true]),
    Filter::not(Filter::related('tags', ['slug' => 'blocked'])),
    Filter::related('category.parent', ['id' => 10]),
);
```

A path goes through relations of any kind and nests one call per relation: `related('tags.category', $criteria, $visibility)` is `related('tags', related('category', $criteria, $visibility))`. As in a `Load` path, the criteria and visibility belong to the last relation, and the relations before it see their active rows; nested calls give them conditions or a visibility of their own.

Related predicates filter owners without duplicating their rows. They do not restrict what `with()` loads. Raw SQL, implicit scopes and collection sorting are not accepted. Case sensitivity, collation and NULL ordering follow the database; LIKE escaping does not (see [LIKE patterns](#like-patterns)).

In read criteria, a key may name a field of a `BelongsTo` target by the dotted path an order takes, such as `category.code` or `category.parent.name LIKE`. It reads as `Filter::related()` on that target, so it sees active targets only, unlike an order path, which follows the visibility of the relation's load; conditions of one array on the same target share one EXISTS. Inside `Filter::related()`, a path starts at its target. Paths through `HasOne`, `HasMany` or `BelongsToMany`, such as `tags.slug`, are rejected before SQL: whether their conditions must match one related row is for `Filter::related()` to say. Writes reject paths.

Every statement has a budget of bound parameters, including locale JOINs and nested EXISTS, in which every value of an IN list counts. By default it is the platform limit: 65,535 for PostgreSQL and MySQL/MariaDB, 32,766 for SQLite 3.32 or later, and 900 for older SQLite and other platforms. `new Repository($db, $mapping, parameterLimit: 2000)` replaces it for that repository, its queries and its relation loads, for example to reject large root IN filters early. The value must be positive and must not exceed what the server accepts; raise it only on a platform whose real limit is above the default. Keyset iteration reserves one parameter for continuation. Oversized root criteria are rejected rather than split: splitting would change ordering, pagination or Boolean semantics. Loader batches, `findMany()`, `insertMany()` and `LinkSet` split their own internal work within this budget; an operation whose single row does not fit, such as a two-parameter pivot row under a budget of 1, throws InvalidArgumentException. Internal key lists (relation loads, `findMany()`, `lockForUpdate()` and `LinkSet` deletes) also hold at most 5,000 keys per statement, because longer IN lists can exceed MySQL's range-optimizer memory and turn index lookups into full scans.

## LIKE patterns

`LIKE` and `NOT LIKE` take SQL patterns: `%` matches any run of characters and `_` matches one character. On every supported database `\` escapes the character after it, so `\%`, `\_` and `\\` match `%`, `_` and `\` themselves; `\` before any other character matches that character. `Like` turns plain text, such as a search term from a request, into a pattern that matches the text literally:

```php
Like::escape(string $text): string;     // the text with "\", "%" and "_" escaped
Like::contains(string $text): string;   // "%" . Like::escape($text) . "%"
Like::startsWith(string $text): string; // Like::escape($text) . "%"
Like::endsWith(string $text): string;   // "%" . Like::escape($text)
```

```php
use Solo\Repository\Like;

$products->findBy(['sku LIKE' => Like::startsWith($prefix)], ['sku' => 'ASC']);
$products->count(['name NOT LIKE' => Like::contains('50%')]);
$products->findBy(['sku LIKE' => 'CH-' . Like::escape($series) . '-%']);
```

A pattern that ends in an unpaired `\` throws `InvalidArgumentException` before SQL, because the databases disagree on it: PostgreSQL rejects it, MySQL and MariaDB match a backslash, SQLite matches nothing. Patterns from `Like` never end in one: `Like::endsWith('\\')` ends in `\\`. Case sensitivity is the database's: SQLite ignores the case of ASCII letters, MySQL and MariaDB follow the column's collation, and PostgreSQL compares case-sensitively. A pattern with a fixed prefix, such as one from `startsWith()`, can use an index on MySQL and MariaDB, on PostgreSQL with a `text_pattern_ops` index or the C collation, and on SQLite with a `COLLATE NOCASE` index.

## Translation metadata and locale

```php
Translations::__construct(
    string $table,
    string $foreignKey,
    array $columns,                 // nonempty: list<string> of names, or array<string, string> name => type
    ?string $defaultLocale = null,
    string $localeColumn = 'locale',
);
```

All settings are public readonly properties. `columns` names the translated columns in either of two forms: a list entry is a column name, read as `Types::STRING`, and a keyed entry is a column name with its type. One array may mix the forms; a column named twice, once in each, is rejected, as is a list entry that is not a string. The `columns` property always holds the map of column name to type, whichever form was given. Translated columns support only `Types::STRING` and `Types::TEXT`, must be nullable in the database, and cannot use the foreign-key or locale-column name. A text column needs no type of its own: read as a string, it reads, compares and writes the same. The foreign-key and locale-column names must differ. Example configuration:

```php
use Solo\Repository\Translations;

$translations = new Translations(
    table: 'product_translations',
    foreignKey: 'product_id',
    columns: ['name', 'description'], // or ['name' => Types::STRING, 'description' => Types::TEXT]
    defaultLocale: 'en',
);
// Pass translations: $translations when creating Mapping.
```

The schema must enforce a foreign key to the owner's PK and UNIQUE `(foreignKey, localeColumn)`. Matching PK/FK types and collation are the application's responsibility. That pair must be the only possible uniqueness conflict when inserting translation data: MySQL's native upsert can react to any unique index, so extra UNIQUE constraints on translated fields require a separate application write operation. Mapping does not inspect or create the schema.

Ordinary model reads use `defaultLocale` with no fallback. Without a default locale, a read that names no locale joins no translations: translated fields come back NULL, and conditions, sorts and aggregates on them throw a `LogicException` until the read calls `withLocale()`. `withLocale('uk', fallback: 'en')` resolves each field independently as `COALESCE(uk.field, en.field)`. A missing row or NULL field can fall back; `''` and `'0'` remain valid translations. SELECT, WHERE, ORDER BY and related predicates use the same resolved expression.

Locale/fallback values must be nonempty after PHP `trim()`; their original text is otherwise preserved. The package does not canonicalize language tags or infer regional fallback. A fallback equal to the locale is redundant and removed. Calling `withLocale('en')` clears a previously configured fallback; the direct constructor rejects a fallback without a locale.

The effective locale and fallback are inherited by related reads and predicates, even through a non-translated entity. If the root has neither an explicit nor a default locale, the first translated entity with a default locale in each branch chooses it and passes it onward; translated entities above it read NULL translated fields. There is no per-include locale override. Translation JOINs are only added when fields used by a projection, condition or sort need them; full translated models include all translated fields.

## TranslationStore

Obtain the store from `$repository->translations()`:

```php
TranslationStore::get(int|string $id, string $locale): ?array; // array<string, string|null>|null
TranslationStore::all(int|string $id): array; // array<string, array<string, string|null>> by locale
TranslationStore::save(int|string $id, string $locale, array $patch): void;
TranslationStore::seed(int|string $id, array $locales, array $values): int; // list<string> locales
TranslationStore::delete(int|string $id, string $locale): int;
```

`get()` reads only the requested locale, without fallback, and returns all configured translated fields. NULL means no translation row; an existing row whose fields are all NULL returns an array. `all()` returns every stored locale of one owner with the same fields, keyed by locale in ascending order, or an empty array. `save()` accepts `array<string, string|null>` restricted to translated fields:

- Existing row: update only fields present in the patch.
- New row: omitted configured fields take their column defaults. A column without a default gets NULL, which leaves the field to the fallback locale when reading.
- Empty patch: validate ID and locale, then execute no SQL.

Each nonempty save performs one native upsert, without reading or hydrating the owner. It is implemented for PostgreSQL/SQLite with `ON CONFLICT`, and MySQL/MariaDB with `ON DUPLICATE KEY UPDATE`. Other platforms are rejected.

`seed()` fills locales that have no translation yet, for example every active locale of a new entity, and returns the number of rows inserted. Existing rows are left unchanged, so seeding can be repeated. Values follow the `save()` rules, and omitted fields of a new row take their column defaults. Duplicate locales collapse; an empty locale list or empty values execute no SQL. Only a conflict on the `(foreignKey, localeColumn)` pair is skipped: `ON CONFLICT ... DO NOTHING` on PostgreSQL/SQLite and a no-op `ON DUPLICATE KEY UPDATE` on MySQL/MariaDB, which reports existing rows as unchanged unless the connection enables `CLIENT_FOUND_ROWS`. Seeds larger than the parameter budget are split inside one transaction.

`delete()` removes one owner/locale pair and returns affected rows. These operations address physical owners, including soft-deleted owners, and participate in the caller's connection transaction. Database constraint errors propagate.

## Relations and Load

Import the four concrete definitions from `Solo\Repository\Relations`:

```php
BelongsTo::__construct(callable $target, string $foreignKey, ?callable $assign = null);
HasOne::__construct(callable $target, string $foreignKey, ?callable $assign = null);
HasMany::__construct(callable $target, string $foreignKey, ?callable $assign = null, array $orderBy = []);
BelongsToMany::__construct(
    callable $target,
    string $pivotTable,
    string $foreignPivotKey,
    string $relatedPivotKey,
    ?callable $assign = null,
    array $orderBy = [],
);
```

Names/keys are public readonly properties. `target` and `assign` are public readonly closures; `assign` is NULL for a relation that is only filtered by (`Filter::related()`) or linked (`links()`), and loading such a relation throws `LogicException` before SQL. The `orderBy` of a to-many definition is the default order of every load of that collection, normalized like `Load::orderBy`; a `Load` with its own non-empty order replaces it. The zero-argument `target` factory returns the target's `Mapping`; it is called lazily, on first use, so mappings may reference each other. Its result is kept for each owner mapping, so later loads, filters and link sets reuse it, and a factory may build the target `Mapping` itself. Related rows are read through the owner repository's connection and parameter budget. Related keys reference primary keys:

| Definition | Foreign-key location | `assign` signature |
|---|---|---|
| `BelongsTo<TOwner, TTarget>` | Owner's base columns | `callable(TOwner, ?TTarget): TOwner` |
| `HasOne<TOwner, TTarget>` | Target's base columns; enforce UNIQUE | `callable(TOwner, ?TTarget): TOwner` |
| `HasMany<TOwner, TTarget>` | Target's base columns | `callable(TOwner, list<TTarget>): TOwner` |
| `BelongsToMany<TOwner, TTarget>` | Pivot with two distinct FK columns | `callable(TOwner, list<TTarget>): TOwner` |

```php
use Solo\Repository\Relations\BelongsTo;

$relation = new BelongsTo(
    target: static fn(): Mapping => $categories,          // Mapping<Category>
    foreignKey: 'category_id',
    assign: static fn(Product $product, ?Category $category): Product => $product->withCategory($category),
);
```

Direct FK/PK type compatibility is checked within the integer family or within the string/ASCII/GUID family. Translated fields cannot be FKs. Pivot owner and target PK types may differ; each pivot FK must match its own referenced PK. Both pivot FKs and UNIQUE `(foreignPivotKey, relatedPivotKey)` are required. Additional pivot attributes need their own repository.

`assign(owner, related): object` must return the owner after mutation or a replacement immutable owner. The returned object is used for subsequent assignments and the final result. Nested includes are assigned before their parent. Missing visible to-one targets produce NULL; empty to-many targets produce `[]`. Unloaded relations retain the state established by the hydrator. A `HasOne` load matching multiple target rows throws instead of choosing one.

```php
Load::__construct(
    string $name,                   // relation name or dotted include path
    array|Filter $criteria = [],
    array $orderBy = [],
    Visibility $visibility = Visibility::Active,
);
```

`Load` properties are public readonly; sort directions are normalized to uppercase. `with()` takes a list of strings or Load objects:

```php
use Solo\Repository\Load;
use Solo\Repository\Visibility;

$query = $products->with([
    new Load('category', visibility: Visibility::All),
    'category.parent',
    new Load('tags', criteria: ['enabled' => true], orderBy: ['name' => 'ASC', 'id' => 'ASC']),
]);
```

A string creates the required path; a `Load` configures its final edge. In this example, `category.parent` retains Active visibility. Duplicate paths are merged; conflicting explicit settings for the same exact path are rejected. Criteria values are compared strictly, so NULL and `''` are different settings. Unknown relations and invalid target fields are checked when preparing model reads, including a read with `limit: 0`.

Load criteria limit related results, not owners. Root pagination happens before collection loading. For each owner batch, a direct relation uses one SELECT and a many-to-many relation uses a pivot SELECT plus a target SELECT. Translation JOINs add no separate query. Large owner sets need more batches. Integer keys are matched by value: a `BelongsTo` target shared by many owners is selected, hydrated and assigned as one object. String keys are matched in SQL through the owner table, so equality follows the database collation; each distinct target is still hydrated once. `Load.orderBy` orders each collection using the database; absent ordering is unspecified. There is no per-parent limit, lazy loading, identity map or automatic graph persistence.

## Visibility and soft deletion

`Visibility` is an enum with `Active`, `All` and `Deleted` cases:

| Visibility | Configured soft-delete column | No soft-delete column |
|---|---|---|
| `Active` | `IS NULL` | All rows |
| `All` | No visibility predicate | All rows |
| `Deleted` | `IS NOT NULL` | InvalidArgumentException |

Visibility is applied outside the user's Boolean group. A condition on `deleted_at` does not disable it. `withVisibility()` affects only the root; includes and `Filter::related()` default to Active independently. Override each with `Load(..., visibility: ...)` or `Filter::related(..., visibility: ...)`. Translation rows have no separate visibility policy.

## Repository writes

```php
Repository::insert(array $data): int;
Repository::insertGetId(array $data): int|string;
Repository::create(array $data): object;                    // T, read back by its ID
Repository::insertMany(array $rows, int $batchSize = 500): int;
Repository::upsert(array $key, array $data, array $onInsert = []): void;
Repository::update(int|string $id, array $patch): int;
Repository::updateBy(array|Filter $criteria, array $patch): int;
Repository::updateOrFail(int|string $id, array $patch): object;   // T, or RecordNotFoundException
Repository::delete(int|string $id): int;
Repository::deleteBy(array|Filter $criteria): int;
Repository::restore(int|string $id): int;
Repository::purge(int|string $id): int;
Repository::purgeBy(array|Filter $criteria): int;
Repository::purgeAll(): int;
Repository::lockForUpdate(int|string|array $ids): void;     // list<int|string> when an array
```

Data/patch arrays use base column names. Translated fields and unknown columns are rejected. Written values follow the type rules of criteria values (see [Criteria and Filter](#criteria-and-filter)) before any SQL, so `update($id, ['quantity' => 'abc'])` throws instead of storing 0; NULL passes through to the database. A backed enum case is written as its backing value under the same rules, in the data of `insert()`, `insertGetId()`, `insertMany()` and `create()`, in a patch, and in the three arrays of `upsert()`. Writes do not hydrate or reread models; `create()` and `updateOrFail()` are the two named for returning one. Every method returning `int`, except `insertGetId()`, returns affected rows. The database/driver controls affected-row semantics: zero from UPDATE does not prove that the row is absent.

Both `insert()` and `insertGetId()` perform an INSERT; do not call both for the same record. `generatedId: false` requires an explicit PK. With generated IDs, omit the PK to use the database identity, or supply one permitted by the schema. Empty insert data uses the database's empty identity INSERT syntax/defaults. `insertGetId()` returns the explicit normalized ID or retrieves a generated ID using PostgreSQL `RETURNING` or MySQL/SQLite driver support. No generated-ID strategy is promised for other platforms or database-generated UUIDs.

Explicit inserts do not override `GENERATED ALWAYS` or advance a PostgreSQL sequence to match a manually assigned ID. MySQL rejects explicit zero when `generatedId: true`, since server settings may reinterpret it as an identity request. Explicit GUID/string IDs are normalized by mapped type, not reread to discover a database-canonical spelling.

`create()` is `insertGetId()` followed by a read of the new row by its ID. It returns the model as the table stores the row: with the generated ID and the defaults of the columns the data left out. The read is the one `find()` makes, in the mapping's default locale, without relations or a lock, except that it sees every row, so a row inserted with its soft-delete column set is returned too. Translated fields of a new row read NULL: its translations are saved afterwards. A mapping without a primary key or a hydrator throws `LogicException` before anything is inserted, and invalid data is rejected as in `insertGetId()`. The INSERT and the SELECT are two statements with no transaction of their own. Should another writer remove the row between them, `create()` throws `RecordNotFoundException`, and the insert has still happened; inside a transaction no other writer can remove the row before the commit.

Patch semantics preserve omitted fields and write SQL NULL for explicit NULL. Patches cannot change the primary key or soft-delete column. An empty patch returns zero without SQL after validating its criteria. `updateBy()` and `deleteBy()` accept only base-column criteria and Boolean groups; translated fields and related predicates are rejected. Empty filters and filters folded to true, `Filter::all()` of nothing among them, are rejected before visibility is added. This is a guard against empty filters, not a proof that an arbitrary expression selects only a small subset. `purgeAll()` is the one write without a filter; use DBAL for other intentional all-row writes.

`updateOrFail()` is `update()` followed by `findOrFail()`, for a caller that goes on with the model: it updates the active row with the ID and returns that row as it is after the update, read with the default settings of `find()`. Its checks run in this order, all before SQL. A mapping without a primary key or a hydrator throws `LogicException`. The patch is validated as in `update()`: an unknown column, the primary key or soft-delete column, or a value of the wrong form throws `InvalidArgumentException`. Only then is the ID read, and one the type of the key rejects, such as `"007"` for an integer key, throws `RecordNotFoundException` as in `findOrFail()`, where `update()` throws `InvalidArgumentException`. After the statements, `RecordNotFoundException` means that no active row has the ID, so a soft-deleted row is not found either. The SELECT decides that, not the affected rows of the UPDATE: a patch that leaves the row unchanged, for which MySQL reports no affected row, still returns the model. An empty patch runs no UPDATE and still reads the row. The UPDATE and the SELECT are two statements: inside a transaction the read sees the row the update wrote, and outside one a concurrent writer may change or remove it in between.

With soft deletion, update methods affect only active rows. Delete methods set a UTC timestamp only on active rows; deleting an already deleted row returns zero without replacing its timestamp. `restore()` clears a deleted row's timestamp and requires soft-delete metadata. `purge()` and `purgeBy()` always delete physically, regardless of visibility; `purgeBy()` rejects empty criteria like `deleteBy()`. Without soft deletion, delete methods delete physically. Database FK rules determine cleanup of translations and pivot rows.

`purgeAll()` physically deletes every row of the table, the soft-deleted ones included, and returns the affected rows. It takes no criteria, so no empty or constant filter asks for it by accident, and it needs neither a primary key nor a hydrator. It runs `DELETE`, not `TRUNCATE`: it takes part in the surrounding transaction and can be rolled back, the foreign-key rules of the schema apply to every row, and an identity or sequence is not reset. A SQLite key declared without `AUTOINCREMENT` has no sequence to keep: after `purgeAll()` its IDs start from 1 again.

`lockForUpdate()` locks the physical rows with the given primary keys until the surrounding transaction ends, regardless of visibility, and rejects calls outside a transaction. IDs are normalized and deduplicated, and rows are locked in key order, which keeps concurrent lockers from deadlocking. Large key sets are split into statements of at most 5,000 keys. Integer keys are sorted before splitting, so the order holds across statements; string keys follow the database collation within each statement. It uses the platform's `SELECT ... FOR UPDATE`; SQLite has no row locks and runs the plain SELECT. Cross-process advisory locks, such as one critical section per order, stay in the application.

`insertMany()` takes a list of rows with identical column sets; key order may differ. It validates row structure before writing and splits by both `batchSize` and the parameter budget. A batch that fits one statement runs as that statement, which is atomic on its own; a split batch wraps all its chunks in one transaction/savepoint, so a later chunk failure rolls back earlier chunks. Like a failed `insert()`, a one-statement batch that fails inside a caller's transaction on PostgreSQL aborts that transaction; only a split batch rolls back to its own savepoint. An empty list returns zero; batch size must still be positive. It returns affected rows, not generated IDs.

`upsert()` writes the row of a unique key in one native statement: `ON CONFLICT` on PostgreSQL and SQLite, `ON DUPLICATE KEY UPDATE` on MySQL and MariaDB. It inserts `key + data + onInsert` as a new row or, when a row already holds the key, updates that row's `data` columns and leaves its key and other columns as they are. `onInsert` holds what only a new row gets, such as an explicit ID or a creation time; with empty `data` an existing row stays unchanged. The key must be nonempty, hold no NULL and name the columns of one unique index or of the primary key: PostgreSQL and SQLite use them as the conflict target and reject a key without such an index, while MySQL and MariaDB update the row on a conflict over any unique index of the table and insert another row when none covers the key. Each column appears once across the three arrays; `data` cannot change the primary key, and none of them the soft-delete column. The new row is validated like `insert()`, so a mapping without generated IDs needs the ID in `key` or `onInsert`. The row holding the key is updated even when it is soft-deleted, and stays deleted; `restore()` it explicitly. Affected-row counts of upserts differ between platforms, so `upsert()` returns nothing: read the row back by its key.

## LinkSet

Obtain link sets from `$repository->links('tags')`:

```php
LinkSet::attach(int|string $id, array $ids): void; // list<int|string> target IDs
LinkSet::detach(int|string $id, array $ids): void;
LinkSet::sync(int|string $id, array $ids): void;
```

The relation must be `BelongsToMany`. Owner and target IDs are normalized using their respective mapped PK types; target IDs are deduplicated. Input order does not define relation order.

- `attach()` adds missing links; existing links are unchanged.
- `detach()` removes the specified links; absent links are unchanged.
- `sync()` makes the physical set exactly match the supplied IDs; `sync($id, [])` removes all links for that owner.

Empty attach/detach lists execute no SQL after ID validation. Existing-link attach is a no-op in state, but can perform reads. These operations use physical pivot rows, including soft-deleted owners/targets; read visibility and Load criteria do not apply. String keys are resolved through SQL so comparisons respect the database's collation. Foreign-key violations propagate, and orphan cleanup for a schema without the required FKs is not promised. A pair that another writer stored after the operation read the set is skipped rather than raised as a unique violation: the INSERT carries `ON CONFLICT (foreignPivotKey, relatedPivotKey) DO NOTHING` on PostgreSQL and SQLite, which therefore need the required UNIQUE pair, and `ON DUPLICATE KEY UPDATE` on MySQL and MariaDB, which treat a conflict over any unique index of the pivot as that pair.

All nonempty attach/detach operations and every sync use a transaction/savepoint and split large statements. This provides rollback, not serialization of concurrent edits to the same set. Concurrent attaches of one pair both succeed on MySQL and on PostgreSQL in READ COMMITTED. A transaction whose snapshot is older than the other writer's commit is refused instead by MariaDB with `innodb_snapshot_isolation` (its default since 11.6, error 1020) and by PostgreSQL in REPEATABLE READ or SERIALIZABLE (a serialization failure), and two syncs of one set can still interleave. Writers that must agree on a final set need an application lock, such as `lockForUpdate()` of the owner row as the first statement of their transaction. No automatic retries or blanket `INSERT IGNORE` are used: only the conflict over the pair itself is skipped.

## Transactions and the DBAL escape hatch

Use `TransactionManager` to give a service transaction boundaries without giving it a SQL connection. Construct the manager and all participating repositories with the **same `Connection` instance**. The application chooses the connection and the boundary of the operation; the manager delegates commit, rollback and nested savepoints to DBAL. This example assumes translations and a `tags` many-to-many relation are configured:

```php
use Solo\Repository\TransactionManager;

$transactions = new TransactionManager($db); // $products also uses $db
$transactions->run(static function () use ($products, $id): void {
    $products->update($id, ['sku' => 'TABLE-02']);
    $products->translations()->save($id, 'uk', ['name' => 'Стіл']);
    $products->links('tags')->sync($id, [2, 5]);
});
```

`run(Closure $operation): mixed` takes a `Closure(): T`, invokes it once with no arguments, and returns the callback's result as `T` after DBAL commits or releases the savepoint. A thrown exception or error goes through DBAL's rollback handling. Construction opens no connection, and the manager does not close the application connection. There are no automatic retries, after-commit callbacks or distributed transactions.

`isActive(): bool` tells whether the connection is inside a transaction, whoever began it through DBAL: `run()`, `Connection::transactional()` or `beginTransaction()`, at any nesting depth. An operation that must own its commit, such as one whose effects outside the database cannot be rolled back, can check it and refuse to run inside a caller's transaction. It reports what DBAL tracks: a transaction opened in raw SQL or on the native driver connection is not seen.

Single CRUD statements, the two statements of `create()` and of `updateOrFail()`, upserts, translation upserts and an `insertMany()` that fits one statement do not add transactions. Composite operations use DBAL transactions, including nested savepoints in an outer transaction. They participate in `run()` on the same connection, and `run()` can also be nested inside an existing DBAL transaction. Successful nested calls do **not** commit the outer transaction; catching an inner failure lets the outer operation continue after rollback to the savepoint.

Repositories on another connection do not participate, even if they address the same database. Bind separate managers for separate database contexts and keep their lifetime aligned with their repositories, especially in workers that switch tenants. The manager does not inspect the repositories captured by a callback or detect mismatched connections.

The application owns external effects: a database rollback cannot undo an email, HTTP request or file deletion. Schedule such work after the successful **outermost** commit, or use an outbox written in the same transaction. Do not treat the return from a nested `run()` as an after-commit hook, and do not manually commit, roll back or use raw PDO transaction control inside the callback.

Direct `Connection::transactional()` remains supported in persistence code that already needs DBAL. `TransactionManager` is an optional facade over the same mechanism, not a second transaction implementation.

For joins, aggregates over several tables, advisory locks, raw projections, special types or other SQL features, use DBAL. To keep a mapping's criteria in such SQL, start from `ReadQuery::queryBuilder()`:

```php
$query = $stocks->read()->queryBuilder('s', ['store_id' => $storeId]);
$value = $query
    ->select('COALESCE(SUM(b.remaining * b.price), 0)')
    ->innerJoin('s', 'batches', 'b', 'b.product_id = s.product_id')
    ->andWhere('b.remaining > ' . $query->createNamedParameter(0, Types::INTEGER))
    ->fetchOne(); // a raw driver value
```

The builder has the mapped table under the alias in FROM, the criteria and the query's visibility in WHERE, and the translation joins the criteria need under the query locale. It selects nothing. Add your own conditions with `andWhere()`, never `where()`: DBAL's `where()` replaces the whole WHERE clause and silently drops the criteria and the soft-delete condition. Name the table by the alias, a lowercase SQL identifier, so that unquoted references such as `s.product_id` match it on every platform; the translation joins are named `<alias>_translation` and `<alias>_fallback`. Criteria values are bound as named parameters, so bind further values with `createNamedParameter()`. An IN list is one `ArrayParameterType` parameter that DBAL expands when it runs the statement: run the builder itself, or pass `getParameterTypes()` along with `getParameters()` when its SQL becomes part of another statement. Each call validates the criteria and returns a new builder; nothing runs until the caller executes it.

Everything the caller adds is plain DBAL: joined tables get no visibility or locale, and fetched rows are raw driver values, not converted through the mapping's types. Other DBAL queries, from `$db->createQueryBuilder()` or DBAL's execution methods, must apply any desired visibility, locale, parameter typing and result conversion explicitly.

## Errors and supported boundaries

| Failure | Expected category |
|---|---|
| Invalid metadata, unknown fields, unsupported filters/options, criteria paths through to-many relations or in writes, a write without a filter, a LIKE pattern ending in an unpaired `\`, invalid IDs, page requests or pages, or parameter budget | `InvalidArgumentException` |
| `findOrFail()` or `updateOrFail()` of an ID no visible row has, or the type of the key rejects; `create()` whose row is gone before it is read | `RecordNotFoundException` (a `RuntimeException`) |
| Missing translation metadata, restore without soft deletion, unsupported generated-ID/upsert platform, locking read outside a transaction, aggregate, page or query builder of a locking read | `LogicException` |
| Non-object hydration/assignment result, invalid relation factory result, multiple HasOne matches, invalid generated-ID result | `UnexpectedValueException` |
| SQL, FK, UNIQUE or DBAL type-conversion failure | Original DBAL/driver exception |
| Application callback failure or incompatible PHP parameter/return declaration | Original exception or PHP `TypeError` |

Validation happens before package SQL where possible; target relations are lazy, and custom callbacks/types can fail during execution. Exception messages and internal implementation types are not a parsing API.

The message for a name a mapping does not have says what kind of name was expected, which mapping was asked and, when one of its names is a likely misspelling away, which one: `Unknown mapped field "prise" of "products"; did you mean "price"?`. The kind is `column` for a base column, as in written data and write criteria, `field` for a base or translated field of a read, and `relation`. A name of the mapping is suggested when it is within a third of the given name's length in single-character edits, or within one edit for a name shorter than six characters. Letter case does not count, the closest name wins, and of equally close ones the first declared. Names longer than 64 bytes are not compared. Without such a name the message ends after the table: `Unknown mapped column "x" of "products".`.

SQLite is covered by the main suite; MySQL 8.4, MariaDB 12.3 and PostgreSQL 17 are covered by the real-database matrix. MariaDB uses the MySQL code paths for generated IDs and upserts; its locking reads also lock the rows they join, since it has no `FOR UPDATE OF`. Other DBAL platforms are not supported. Migrations must supply correct PK/FK types and collation, nullable translation/soft-delete fields, translation/pivot uniqueness and HasOne uniqueness; the package does not introspect these guarantees. There are no composite primary keys, alternate-key relations, schema generation, caches, change tracking, cascaded object writes or model identity guarantees.
