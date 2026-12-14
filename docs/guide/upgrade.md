# Upgrading to 2.0

The runtime requirements stay at PHP 8.3+ and Doctrine DBAL ^4.6.
Existing tables, models and type names remain valid.

## Wrap the connection once

```php
use Solo\Repository\Database;
use Solo\Repository\Repository;

$db = Database::fromDbal($connection);
$products = new Repository(db: $db, mapping: $mapping);
```

The first constructor argument of `Repository` is now
`Database $db`. Change the named argument `connection:` to `db:`.
You can also [connect directly](./api.md#database). Use the same instance
for raw SQL, repositories and transactions. Use `Type::Decimal` in place of
`Types::DECIMAL` to remove the Doctrine import. Registered string names still work.

Move `parameterLimit` from the `Repository` constructor to the database
factory. Remove both named and positional limits from repository constructors.
All repositories using this instance share the budget, including relation loads.
The SQL helpers also check the number of supplied parameters.

```php
$db = Database::fromDbal($connection, parameterLimit: 2000);
$products = new Repository($db, $mapping);
```

Use byte strings for `Type::Binary`, `binary` and `blob` inputs. Read a stream once before passing
its contents to a query or write. For a string-backed enum, pass `$case->value` explicitly.

## Update exception handlers

Review `catch` clauses and tests that expect Doctrine exceptions from repositories.
Use the classes in `Solo\Repository` for calls through repositories and `Database`.

| Previous DBAL catch | 2.0 package catch |
| --- | --- |
| `Doctrine\DBAL\Exception\UniqueConstraintViolationException` | `Solo\Repository\UniqueConstraintViolationException` |
| `Doctrine\DBAL\Exception\RetryableException` | `Solo\Repository\RetryableTransactionException` |
| `Doctrine\DBAL\Exception` | `Solo\Repository\DatabaseException` |

Catch specific exceptions before `DatabaseException`, their common parent.
`getPrevious()` gives you the original DBAL exception. For example, a duplicate
key can become a domain error after the transaction has rolled back.

```php
use Solo\Repository\UniqueConstraintViolationException;

try {
    $db->transaction(static function () use ($products, $data, $tags): void {
        $id = $products->insertAndGetId($data);
        $products->links('tags')->sync($id, $tags);
    });
} catch (UniqueConstraintViolationException $error) {
    throw new DomainException('A unique value is already in use.', previous: $error);
}
```

Handle `RetryableTransactionException` outside the outermost transaction.
Retry the whole operation only when it is safe to repeat. The package never
retries automatically. Let a deadlock, or MariaDB's error 1020, escape the callback
where it occurred. Continuing there can commit later writes individually on MySQL
and MariaDB.

```php
use Solo\Repository\RetryableTransactionException;

// $write is a repeatable closure with no external side effects.
try {
    $db->transaction($write);
} catch (RetryableTransactionException) {
    $db->transaction($write); // One retry. A second failure propagates.
}
```

Calls made directly on `$db->dbal()` or a builder returned by `dbalQuery()`
still throw DBAL exceptions. A DBAL exception escaping a `$db->transaction()`
callback is translated at the transaction boundary.

If you keep an outer DBAL `Connection::transactional()`, let DBAL's
`ConnectionLost` escape the callback. DBAL uses it to skip rollback on a closed
connection. With `$db->transaction()` as the outer boundary, catch
`DatabaseException` outside the callback.

## Migrate transaction services

`TransactionManager` is now an interface, and `Database` implements it. Bind the interface
to the same `$db` instance as the repositories. Remove `new TransactionManager(...)` and
replace `run()` with `transaction()`. Use `inTransaction()` to check for an active
transaction. Update test doubles to implement the interface.

## Call reads directly

Remove `->read()` from call chains. `Repository<T>` now extends `ReadQuery<T>`.
All read methods, including aggregates and `dbalQuery()`, share one implementation.

| 1.x | 2.0 |
| --- | --- |
| `$products->read()->findBy($criteria)` | `$products->where($criteria)->all()` |
| `$products->read()->findOneBy($criteria)` | `$products->where($criteria)->first()` |
| `$products->read()->queryBuilder('p')` | `$products->dbalQuery('p')` |
| `$products->read()->find($id)` | `$products->find($id)` |
| `$products->read()->sum('price')` | `$products->sum('price')` |
| `$products->read()->iterateById()` | `$products->iterateById()` |
| `$products->read()->forUpdate()->find($id)` | `$products->forUpdate()->find($id)` |
| `$products->withLocale('uk')->find($id)` | Unchanged |

If a method accepts `ReadQuery<Product>` you can pass the repository itself.
Use `$products->where([])` when you want an independent object with no write methods.

Run locking reads inside a transaction even when the limit can be zero.
With `forUpdate()`, a zero limit now raises `LogicException` outside a transaction.
You can still prepare `iterateById()` before the transaction and consume it inside.

Validate route parameters before calling `findOrFail()` or `updateAndFetch()`.
IDs rejected by the mapping, such as `"007"` for an integer key, now throw
`InvalidArgumentException`. Catch `RecordNotFoundException` for valid IDs
without a visible row.

## Check typed repositories before loading them

PHP rejects a subclass that redeclares an inherited final method. Remove wrappers
that simply forward reads. Rename custom methods with domain-specific behavior,
such as `findPublished()`. Compare these additions with your own class.

- Query modifiers include `where`, `withVisibility` and `forUpdate`.
- Model reads include `find`, `findOrFail`, `findMany`, `first`, `all`, `page` and `iterateById`.
- Other reads include `rows`, `pluck`, `pairs`, `value`, `count`, `exists`, `sum`, `min`, `max`, `avg` and `dbalQuery`.
- New write names include `insertAndGetId`, `insertAndFetch` and `updateAndFetch`.

If a subclass only defines a mapping, extend [MappedRepository](./api.md#typed-repositories)
and implement `public static function mapping(): Mapping`. The inherited constructor
takes only `$db`. For a custom constructor, extend
`Repository` and call `parent::__construct($db, $mapping)`. Subclasses have access to
`protected Database $db`. The mapper and SQL helpers are private.

Remove any `$db` property from the subclass, including constructor promotion.
A private property conflicts with the inherited visibility. A promoted protected
property initializes the readonly value before the parent can set it.
Pass a plain parameter and use the inherited `$this->db` in custom methods.

```php
public function __construct(Database $db)
{
    parent::__construct($db, Mapping::of(Product::class, table: 'products'));
}
```

## Reuse filters

`where()` adds a condition to a new read query. It never changes the repository.
Repeated calls combine with AND. Move all read filters to `where()`, including
those previously passed to aggregates, projections, `page()`, `iterateById()`
and `dbalQuery()`. Remove empty positional filter arguments.

| 1.x | 2.0 |
| --- | --- |
| `$products->read()->findBy($filter, $order)` | `$products->where($filter)->all($order)` |
| `$products->read()->findOneBy([], $order)` | `$products->first($order)` |
| `$products->read()->count($filter)` | `$products->where($filter)->count()` |
| `$products->read()->rows($columns, $filter)` | `$products->where($filter)->rows($columns)` |
| `$products->read()->page($request, $filter)` | `$products->where($filter)->page($request)` |

Review positional arrays carefully. An old filter such as `['status' => 'ASC']`
is also a valid order specification. The second argument of `rows()` was the filter
in 1.x and is now the order. `all()` and `first()`, formerly `findBy()` and `findOneBy()`,
now take the order first. All three interpret such an array as sorting.
Use `where(['status' => 'ASC'])` to keep the equality condition.

```php
$active = $products->where(['status' => 'active']);
$cheap = $active->where(['price <' => '100.00']);

$count = $active->count();
$skus = $cheap->pluck('sku');
```

`Filter::all(...[])` now matches every visible row. `Filter::any(...[])` matches none.
Both used to throw. Review places that used exceptions to detect missing input.
Writes reject filters that simplify to true. A false filter changes zero rows.
Pass explicit criteria to `updateBy()`, `deleteBy()` and `purgeBy()`.

Replace dotted criteria keys with `Filter::related()`. Pass individual filters
directly to `where()`. Group conditions on a single related row in one `related()` call.

```php
// 1.4 to 1.7
$products->read()->findBy(['category.code' => 'chairs', 'search' => $searchFilter]);

// 2.0
$products->where(Filter::related('category', ['code' => 'chairs']))
    ->where($searchFilter)
    ->all();
```

If a form or input object already groups field comparisons and named filters
in one array, wrap that array once. Only `Filter::fromArray()` treats a filter's
string key as a label. It preserves ordinary comparisons, including zero and NULL.

```php
$criteria = [
    'active' => true,
    'has_stock' => Filter::any(['available >' => 0], ['supplier_stock >' => 0]),
];

$page = $products->where(Filter::fromArray($criteria))->page($request);
```

Omit unused filters from the input map. For example, `['has_stock' => null]`
means a NULL comparison on a field named `has_stock`.

Use `Filter::all()` to combine conditions in a single argument, including
`Load` criteria and write filters. Writes still accept only base fields.

## Check mappings and loads

String, ASCII and GUID primary keys now default to `generatedId: false`.
Integer keys still default to `true`. You can pass an existing `Mapping` directly
as a relation target. Keep factories for cycles and lazy resolution.

Combine explicit settings into one `Load` per path in each `with()` call. Even
identical duplicates are rejected. String paths may repeat and share prefixes.

Ordering by a `BelongsTo` path now uses active targets even when `with()`
loads deleted rows. Deleted targets sort as NULL. Check page boundaries if
your application relied on this interaction. Use explicit SQL if you need
to sort by the names of deleted targets.

Replace `Translations` type maps such as `['title' => Type::String, 'body' => Type::Text]`
with `['title', 'body']`. The `columns` property now holds that same list.
Iterate over its values to get field names. Both fields read as strings or NULL.

## Choose what a write returns

`insert()` and `update()` still return affected row counts. Rename `insertGetId()`
to `insertAndGetId()`. The new `insertAndFetch()` and `updateAndFetch()` return the stored
model. Both require a primary key and a hydrator. A failed read or model constructor rolls back the write.
An empty patch only reads the active row. See [repository writes](./api.md#repository-writes).

If you tried the unreleased 1.8 changes, replace `create()` with `insertAndFetch()`,
`updateOrFail()` with `updateAndFetch()` and `isActive()` with `inTransaction()`.
Move deliberate table-wide deletes from `purgeAll()` to explicit SQL through
`$db->execute()`.

Unknown-field messages now include the table and may suggest a correction. Catch the exception class instead of matching its text.
