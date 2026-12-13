# Changelog

## 1.8.0 — unreleased

### Features

- `Repository` reads without `read()`: `find()`, `findOrFail()`, `findMany()`,
  `findOneBy()`, `findBy()`, `page()`, `exists()`, `count()`, `rows()`, `pluck()` and
  `value()` are the reads of `read()` with its settings, for a read that changes none of
  them: the active rows, the mapping's default locale, no relations and no lock.
  `withVisibility()` and `forUpdate()` join `read()`, `withLocale()` and `with()` as the
  ways to a `ReadQuery` with other settings. See
  [Repository and read queries](https://solophp.github.io/Repository/guide/api#repository-and-read-queries).
- `ReadQuery::findMany()` reads the entities with a list of IDs, keyed by ID. An ID
  without a visible row has no entry, any number of IDs is read in statements of at most
  5,000 keys, and the relations of `with()` are loaded for all of them together.
- `ReadQuery::pluck()` returns the values of one field over the matching rows, and
  `value()` that field of the first of them: `rows()` of one column without the row
  around each value.
- `Repository::create()` inserts a row and returns it read back by its ID, with the
  generated ID and the defaults of its columns. `updateOrFail()` updates the active row
  with an ID and returns it, and throws `RecordNotFoundException` when no active row has
  the ID, which the affected rows of `update()` do not tell. `purgeAll()` physically
  deletes every row of the table: the one write without a filter. See
  [Repository writes](https://solophp.github.io/Repository/guide/api#repository-writes).
- A backed enum case is a value in criteria and in written data, bound as its backing
  value, for the field types whose values are checked before SQL; the backing value
  must have the form of the field type. Types that take their values unchanged, such as
  JSON and custom types, receive the case itself. A model built by `Mapping::of()` reads
  such a column as the case, so its property is written and compared without `->value`.
  See [Criteria and Filter](https://solophp.github.io/Repository/guide/api#criteria-and-filter).
- `Translations` takes its columns as a list of names, each read as a string:
  `new Translations('product_translations', 'product_id', ['name', 'description'])`.
  The map of names to types still works, one array may mix the two forms, and `$columns`
  always holds the map. See
  [Translation metadata and locale](https://solophp.github.io/Repository/guide/api#translation-metadata-and-locale).
- `TransactionManager::isActive()` tells whether the connection is inside a transaction,
  whoever began it.

### Behavior changes

- `Repository` declares sixteen new final public methods: `find`, `findOrFail`,
  `findMany`, `findOneBy`, `findBy`, `page`, `exists`, `count`, `rows`, `pluck`, `value`,
  `withVisibility`, `forUpdate`, `create`, `updateOrFail` and `purgeAll`. PHP refuses to
  load a typed repository that declares a method of one of these names: rename it, or
  drop it where it did what the inherited method does. See
  [Typed repositories](https://solophp.github.io/Repository/guide/api#typed-repositories).
- `Filter::all()` without parts no longer throws. It asks nothing, as empty criteria do:
  a read sees every visible row, and a write rejects it as an empty filter.
  `Filter::any()` without parts still throws.
- The message for an unknown column, field or relation names the table of the mapping
  and, when one of its names is a likely misspelling away, that name:
  `Unknown mapped column "prise" of "products"; did you mean "price"?`, where it was
  `Unknown mapped column "prise".`. See
  [Errors and supported boundaries](https://solophp.github.io/Repository/guide/api#errors-and-supported-boundaries).
- A write without a filter is rejected with
  `A write requires a nonempty filter; purgeAll() deletes every row, and other all-row writes are SQL.`,
  where the message ended in `use DBAL for all-row writes.`.

## 1.7.0 — 2026-11-23

### Features

- `Mapping::of()` builds the mapping of a model whose constructor takes the row: each
  parameter is the column of the same name, its DBAL type follows its PHP type (`int` and
  int-backed enums `bigint`, `string` and string-backed enums `string`, `bool`, `float`,
  `array` as `json`, `DateTime` as `datetime`, `DateTimeImmutable`), and the hydrator
  passes the converted row to the constructor by name, building backed enums with
  `from()`. `types` names the columns whose type differs, such as a date, decimal or
  binary column, `except` the parameters with defaults that the table lacks, and
  translated fields stay with `Translations`. A smallint, integer or text column needs no
  entry: within its range, read as bigint or string it reads, compares and writes as under
  its own type, which the database suite checks on MySQL, MariaDB and PostgreSQL. Beyond the
  PHP integer range, bigint leaves a value to the server where integer rejects it first.
  See [Mapping and types](https://solophp.github.io/Repository/guide/api#mapping-and-types).
- `Mapping` takes and exposes `model`, the class its hydrator builds, when a mapping names
  it; `Mapping::of()` always does.

## 1.6.0 — 2026-11-15

### Features

- `Mapping` takes a `pageOrderKey`: the columns that identify a row of a table without a
  primary key, such as those of its composite key. `ReadQuery::page()` ends its orders
  with them as it ends a keyed mapping's with the primary key, so ties keep their pages
  there too. Nothing else reads them, and a mapping with a primary key rejects one.
- `PageRequest::orderEndingWith()` takes several columns, for a read of its own SQL that
  pages by a composite key. A column the order already names keeps its place and
  direction; the others follow in the direction of its last field.
  See [Pages](https://solophp.github.io/Repository/guide/api#pages).

### Behavior changes

- The types of a mapping are those of the connection's type provider, which DBAL 4.6
  gives every connection in place of the static type registry it deprecates. A type set
  with `Configuration::setTypeProvider()` is used, and no deprecated DBAL API is called.
- A type name the connection does not have is rejected with `InvalidArgumentException`
  when a `Repository` is built for the mapping, where `Mapping` rejected it before: a
  mapping has no connection to ask.

### Requirements

- Doctrine DBAL ^4.6, where it was ^4.3.

## 1.5.0 — 2026-11-10

### Features

- `Filter::related()` takes a dotted path through relations of any kind, such as
  `tags.category`, and nests one related filter per relation. As in a `Load` path,
  the criteria and visibility belong to the last relation.
  See [Criteria and Filter](https://solophp.github.io/Repository/guide/api#criteria-and-filter).

### Fixes

- A criteria path whose first segment is a number, such as `1.code`, is rejected with
  `InvalidArgumentException`, as any other unknown relation, instead of a `TypeError`.
- A write whose criteria name a path through an unknown relation says that paths are
  for reads, as it does for a known relation.

## 1.4.0 — 2026-11-09

### Features

- `ReadQuery::findOrFail()` throws `RecordNotFoundException` when no visible row has
  the ID, also for an ID no row can have, such as `"007"`, which `find()` rejects.
- Read criteria name a field of a `BelongsTo` target by its path, as an order does:
  `['category.name LIKE' => ...]` is a related filter on that target.
- A `Filter` may be the value of a criteria entry; it joins the AND of the array.
  See [Criteria and Filter](https://solophp.github.io/Repository/guide/api#criteria-and-filter).

## 1.3.0 — 2026-11-01

### Features

- `ReadQuery::page()` reads one page of entities and the number of matching rows on
  all pages as a `Page`, for a `PageRequest` of page number, size and order. The
  primary key ends the order, so ties keep their pages, and the total is counted only
  when the page cannot tell it. `Page::of()` applies the counting rule to custom SQL,
  and `PageRequest::orderEndingWith()` the ordering rule. See
  [Pages](https://solophp.github.io/Repository/guide/api#pages).

## 1.2.0 — 2026-10-30

### Features

- `TransactionManager::run()` provides transaction boundaries without exposing a
  SQL connection to services. It shares an application-owned DBAL connection with
  repositories, preserves callback result types, and delegates nested savepoints
  and rollback to DBAL without automatic retries or after-commit callbacks.

## 1.1.0 — 2026-10-28

### Fixes

- `LIKE` and `NOT LIKE` escape with `\` on every supported database, so `\%`,
  `\_` and `\\` match `%`, `_` and `\` themselves. SQLite has no default escape
  character, and under `NO_BACKSLASH_ESCAPES` neither has MySQL, nor MariaDB for
  single-byte character sets, so there `50\%` matched `50\` followed by
  anything. A LIKE, also in `queryBuilder()` SQL, now ends in `ESCAPE '\'` on
  SQLite and in `ESCAPE X'5C'` on MySQL and MariaDB. Both are literals: a bound
  escape character would cost a pattern with a fixed prefix its index range on
  MySQL and SQLite. PostgreSQL, which always escapes with `\`, gets no clause,
  so LIKE on `bytea` fields keeps working.

### Features

- `Like::escape()`, `contains()`, `startsWith()` and `endsWith()` turn plain
  text, such as a search term, into a LIKE pattern that matches it literally.

### Behavior changes

- On SQLite, and on MySQL and MariaDB under `NO_BACKSLASH_ESCAPES`, a `\` in a
  LIKE pattern escapes the character after it instead of matching a backslash:
  the pattern `C:\dir` now matches `C:dir`, and a backslash is written `\\`, as
  on PostgreSQL and by default on MySQL and MariaDB. Patterns without `\` match
  as before.
- A LIKE pattern that ends in an unpaired `\` throws `InvalidArgumentException`
  before SQL. PostgreSQL already rejected it, while MySQL, MariaDB and SQLite
  matched a trailing backslash.

## 1.0.0 — 2026-10-27

First stable release of **Solo Repository** (`solophp/repository`) with the
`Solo\Repository` namespace.

### Features

- Explicit, typed `Mapping` and `Repository`; constructing repositories and
  queries never opens a database connection. An application can extend
  `Repository` into a typed repository per table; its public methods are final,
  and minor releases may add new ones.
- Reusable `ReadQuery` with projection reads, `sum`/`min`/`max`/`avg` aggregates
  over the same criteria as `count`, bounded integer-ID iteration, and
  `queryBuilder()`, a DBAL `QueryBuilder` over the rows its criteria select.
- Ordering by fields of `BelongsTo` targets through dotted paths such as
  `category.name`, in reads, default relation orders and `Load` orders.
- Locking reads with `forUpdate()`, which never return an older version of a
  row, next to `lockForUpdate()` row locks.
- Mappings without a primary key for tables with composite keys; their rows are
  read and changed by criteria. A mapping read only as rows needs no hydrator.
- `Filter::all`, `any`, `not`, and related `EXISTS` predicates.
- Criteria values and written values must have a form of their field type before
  SQL, so a driver cannot silently turn `'12x'` into 12 or `'false'` into TRUE.
  Column ranges, precision and scale stay database constraints.
- One translation fallback rule for reading, filtering, and sorting; an
  optional default locale; native PATCH upserts, insert-missing `seed()` and
  `all()` locales of one owner through `TranslationStore`.
- Four relation types in `Solo\Repository\Relations`, generic over owner and
  target, with lazy target-`Mapping` factories called once per owner mapping,
  nested batch loading, locale inheritance, and explicit per-relation
  visibility and loading criteria. A relation without `assign` can be filtered
  by and linked but not loaded. A `BelongsTo` target shared by many owners is
  fetched and hydrated once; `HasMany` and `BelongsToMany` accept a default
  collection order.
- A bound-parameter budget that follows the platform limit and can be replaced
  per repository with `parameterLimit`; internal key lists stop at 5,000 keys
  per statement. IN lists are bound as one DBAL list parameter.
- Soft delete with `purge`/`purgeBy`, native upserts by a unique key, atomic
  `insertMany`, and many-to-many `LinkSet` operations that skip a pair another
  writer stored first.
- SQLite tests, MySQL 8.4/MariaDB 12.3/PostgreSQL 17 integration tests, and a
  PHP/DBAL CI matrix.

### Requirements

- PHP ^8.3 and Doctrine DBAL ^4.3, with the appropriate PDO driver.
- At most one primary key column, integer or string; relation keys reference
  primary keys.
- Application-managed FK/UNIQUE constraints and compatible key collations.
- Supported test matrix: SQLite, MySQL 8.4, MariaDB 12.3, PostgreSQL 17. Other
  DBAL platforms are not included in this release's compatibility claim.
