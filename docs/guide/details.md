# Behavior in detail

Solo Repository provides typed reads, explicit writes, translations with one fallback rule and batch-loaded relations. [Getting started](index.md) shows the setup, and the [public API](api.md) describes the contracts. This page explains how the pieces behave and how the package is tested.

## What is included

`Database`, `TransactionManager`, `Type`, `Mapping`, `Repository`, `MappedRepository`, `ReadQuery`, `Filter::fromArray/all/any/not/related`, `Like`, `Visibility`, `Translations`, `TranslationStore`, four relation types, `Load`, `LinkSet`, `PageRequest` and `Page`. Reads of models, by criteria, by one ID or by many, and projections down to one field, pages with a total, aggregates, ordering by fields of `BelongsTo` targets, LIKE patterns that escape the same way on every database, locking reads, count/exists, CRUD, `insertAndFetch()` and `updateAndFetch()` that return the model, atomic `insertMany`, native upserts by a unique key, soft delete, batched iteration by ID, translations with one fallback rule and batch loading of nested relations. The runnable examples `examples/crud.php`, `examples/translations.php` and `examples/relations.php` use in-memory SQLite:

```sh
composer install
php examples/crud.php
php examples/translations.php
php examples/relations.php
vendor/bin/phpunit --testsuite Core
composer test
```

`Mapping` takes `translations` and `relations`. `withLocale()`, `with()`, `withVisibility()` and `forUpdate()` return independent read settings; the read methods of `Repository` itself read with the default ones. `translations()` and `links()` give a separate write API. Catalog and export scenarios are part of the integration tests.

The bound-parameter budget of a statement includes the locale parameters of its JOINs; keyset iteration keeps one of them for the continuation. By default it is the platform limit: 65,535 for PostgreSQL and MySQL/MariaDB, 32,766 for SQLite 3.32+, 900 for older SQLite and other platforms. The `parameterLimit` argument of `Database::connect()` or `Database::fromDbal()` sets a positive budget shared by all repositories on that instance, for example to reject large root IN filters earlier. The value must not exceed the server's limit; raise it only on a platform whose real limit is above the default. Internal key lists (relation loads, `findMany()`, `lockForUpdate()`, deletes in `LinkSet`) are additionally capped at 5,000 keys per statement: a longer IN list can exceed the memory of MySQL's range optimizer and turn an index lookup into a full scan. Creating repositories and queries does not open a connection: the platform is detected when the first statement is built. A table name is a plain name, without a schema prefix.

An ID of an integer primary key is accepted as an int or a canonical decimal string: non-numeric values and PHP integer overflow for integer/smallint are rejected, so a wrong ID cannot turn into someone else's numeric key. Criteria values are checked against the field type the same way: an integer field takes an int or a canonical decimal string; decimal a finite number or a decimal string without an exponent; float a finite number or a numeric string with a finite value; boolean `bool`, `0` or `1` (also as a string); string fields a string, an integer or a `Stringable`; enum a string or a `Stringable` (MySQL reads an integer as the element number); `simple_array` an array, in written data only (criteria can only compare such a field with NULL). Otherwise the driver would silently turn `'12x'` into 12, and MySQL `'false'` into TRUE. Dates, intervals and bcmath numbers are checked by DBAL itself; JSON and custom types get the value as is. Binary and BLOB fields require byte strings. Pass a string-backed enum’s value explicitly for these fields. A case of a backed enum, in criteria and in written data, stands for its backing value under these rules and is bound as that value; a type without a rule gets the case itself, so a custom type may convert it. The form of a value is checked, not the range, precision or scale of the column: that stays a database constraint. SQLite, for example, stores decimal as REAL, and a value that is too large becomes infinity there.

The main test suite uses SQLite. A separate `Database` suite runs on real MySQL 8.4, MariaDB 12.3 and PostgreSQL 17 with native PDO prepares. It runs apart from `composer test`: a missing URL, an unreachable database and skipped tests count as failures.

Solo Repository turns database rows into ordinary PHP objects, resolves translations with fallback and loads relations in batches. `Database` runs parameterized SQL on the same connection as the repositories. The package does not track changes of objects and does not save object graphs automatically.

## Testing on MySQL, MariaDB and PostgreSQL

The shared suite checks generated IDs and CRUD, decimal/bool/date/JSON conversion, that the smallint, integer and text columns of a `Mapping::of()` model read, compare and write as their exact types do, LIKE escaping (on MySQL and MariaDB also under `NO_BACKSLASH_ESCAPES`), soft delete and keyset iteration, pages whose ties fall to the key, native row upserts and PATCH upserts of translations, the single fallback rule, four relation types, nested EXISTS, ordering by `BelongsTo` paths, filtering by related rows and `findOrFail()` of hidden rows. Locking reads are checked with a second session: which rows the lock holds and how such a read differs from the snapshot of a REPEATABLE READ transaction on each database. A second session also stores a pair between the read and the insert of `attach()`: at the server's isolation level and at REPEATABLE READ the suite checks where the conflict is skipped and where the transaction is refused. Separate scenarios check batch boundaries, a statement with the server's maximum number of parameters (65,535), ordering of a 905-item collection, release of the previous page, string keys and native PostgreSQL UUIDs, rollback of a late batch and continuation of an outer transaction after a savepoint. The schemas have real FK and UNIQUE constraints; the tests run SQL on the servers without platform mocks.

`.github/workflows/tests.yml` keeps three jobs of the main SQLite suite and runs `Database` on each of the three databases for the same combinations:

| PHP | DBAL constraint at install |
|---|---|
| 8.3 | `4.6.*`, the minimum supported branch |
| 8.3 | `^4.6`, the latest compatible release |
| 8.5 | `^4.6`, the latest compatible release |

Your own test database needs `REPOSITORY_DATABASE_URL` and the matching `pdo_mysql` or `pdo_pgsql` extension. `mysql://` (MySQL and MariaDB) and `postgresql://` URLs are supported; the database name must end in `_test`. The suite creates and drops its own fixture tables with the `repo_` prefix, so it needs a dedicated test database:

```sh
REPOSITORY_DATABASE_URL='mysql://repository:repository@127.0.0.1:3306/repository_test' composer test:database
REPOSITORY_DATABASE_URL='postgresql://repository:repository@127.0.0.1:5432/repository_test' composer test:database
```

Locally, Docker with Compose v2 is enough. `compose.database.yml` creates the `solo-repository-database` project with MySQL 8.4, MariaDB 12.3, PostgreSQL 17 and a PHP runner. No ports are published to the host, and the data of all databases lives in tmpfs. The runner mounts the repository read-only; dependencies are installed by a separate command before the tests run:

```sh
docker compose -f compose.database.yml build tests
docker run --rm -v "$PWD":/workspace -w /workspace \
  solo-repository-database-tests:local composer install --no-interaction --prefer-dist

# MySQL: the default URL.
docker compose -f compose.database.yml run --rm tests

# MariaDB and PostgreSQL: the same suite, another URL.
REPOSITORY_DATABASE_URL='mysql://repository:repository@mariadb:3306/repository_test' \
  docker compose -f compose.database.yml run --rm tests
REPOSITORY_DATABASE_URL='postgresql://repository:repository@postgres:5432/repository_test' \
  docker compose -f compose.database.yml run --rm tests

# Remove the containers, the network and the temporary data.
docker compose -f compose.database.yml down --volumes --remove-orphans
```

Compose waits for the health checks of all three databases. The runner's command is `php vendor/bin/phpunit -c phpunit.database.xml --do-not-cache-result`; connection errors are not turned into skips. Pass `PHP_VERSION=8.5` at build time to pick the PHP version. To check the minimum DBAL branch locally, run `composer update --with='doctrine/dbal:4.6.*'` in the same runner instead of `composer install`; this changes the local `composer.lock` and `vendor`, so restore the dependencies you need afterwards.

MySQL 8.4, MariaDB 12.3 and PostgreSQL 17 are the verified server platforms. MariaDB uses the same code paths as MySQL (generated IDs, upserts of rows and translations); its locking reads have no `FOR UPDATE OF`. Other platforms are not supported.

## Design decisions

| Area | Decision |
|---|---|
| Foundation | PHP ≥ 8.3, Doctrine DBAL 4.x with 4.6 as the minimum. No other runtime dependencies |
| Model | Any object, built by an explicit `hydrate(array): object` function, or by its constructor through `Mapping::of()`, which reads the constructor's parameters once when the mapping is built. No base `Entity`, no attributes, no property access |
| Configuration | One immutable `Mapping`: table, column types, key, hydrator and optional features |
| Reads | `Repository` inherits the complete `ReadQuery` API. Each modifier returns a new query with no write methods. |
| Writes | Explicit operations on data. The plain writes return affected rows or an explicitly requested ID and never re-read the model; `insertAndFetch()` and `updateAndFetch()` are the two operations named for reading the row back |
| Translations | One resolver for the value in SELECT, filters and sorting; fallback per field |
| Relations | Explicit definitions and assign functions; batch loading instead of queries from objects |
| Complex SQL | `Database::fetchAll()` for raw SQL or `ReadQuery::dbalQuery()` for a builder with mapped criteria |

Not part of the package: unit of work, identity map, lazy proxies, dirty tracking, cascading graph saves, schema generation, query cache, event bus, advisory locks, a container of its own and separate Composer packages. The application defines business operations, transactions across several repositories and retry rules.

## Structure

```text
ReadQuery<T>
   ├── where / with / withLocale / withVisibility / forUpdate → ReadQuery<T>
   └── find / findMany / page / rows / count / … → ReadExecutor → Sql → DBAL

Repository<T> extends ReadQuery<T>
   ├── insert / insertMany / upsert → Insert → Sql → DBAL
   ├── update / delete / purge → Sql → DBAL
   ├── insertAndFetch / updateAndFetch → transaction with model hydration
   ├── translations() → TranslationStore
   └── links(name) → LinkSet
```

Public types include `Database`, `TransactionManager`, `Type`, `MappedRepository<T>`, `Repository<T>`, `Mapping<T>`, `ReadQuery<T>`, `Filter`, `Like`, `Visibility`, `Load`, `PageRequest`, `Page<T>`, `Translations`, four relation definitions, `TranslationStore`, `LinkSet` and the exceptions `DatabaseException`, `UniqueConstraintViolationException`, `RetryableTransactionException` and `RecordNotFoundException`. The type `T` is given by PHPDoc generics for static analysis and is covariant; relation definitions are generic over owner and target, so the analyser checks `assign` against the target's mapping. At runtime the package checks that the hydrator and `assign` return an object. The `Internal` namespace and members marked `@internal` are not a supported application API: the constructors of `ReadQuery`, `LinkSet` and `TranslationStore` (they come from `Repository`), the properties of `Filter`, `Database::$sql`, `Translations::$types`, the `require*()` methods of `Mapping` and the methods of `Relations\Relation`.

### How a read runs

Each modifier on `ReadQuery` returns an independent read. The reads share the same `RowMapper`. A terminal call asks `ReadExecutor` to build a fresh statement with the accumulated conditions. Each iterator owns its statement and rebinds only the last primary key as it advances.

`FieldResolver` resolves fields and joins translations and ordering paths. `Condition` validates individual comparisons. `PredicateCompiler` validates the whole filter before folding constants and generating SQL. Each `Database` shares one `Sql` instance across repositories for bound lists, parameter limits, quoting, row locks and running statements. `Session` handles execution, transactions and exception translation.

`RelationQuery` prepares the statements for one relation and matches rows to owners.
It reuses its statements across batches, changing only the key list. `RelationLoader`
prepares the tree before reading the owners, loads children and calls each assignment
callback. `RowMapper` converts database values and hydrates models. `PrimaryKey` validates IDs, removes duplicates and orders integer keys for batched reads and locks.

### How a write runs

`Repository`, `TranslationStore` and `LinkSet` validate their own inputs. They share `Insert` for SQL generation, generated IDs, conflict handling and atomic batches. `Sql` runs their parameterized statements and transactions, and those of the public `Database`. `Internal\Session` translates DBAL errors and handles nested transaction recovery.

The package has no SQL AST of its own, no dialect engine and no public `select/from/join/groupBy/having` methods. The application can pass parameterized SQL to `Database`. To keep the mapping's criteria in such SQL, `where($criteria)->dbalQuery($alias)` returns a DBAL `QueryBuilder` with the table under the alias in FROM, the criteria and visibility in WHERE, and the translation JOINs the criteria need in the query's locale. It has no SELECT: the application adds it, along with joins, grouping and sorting. Add your own conditions with `andWhere()`, not `where()`: `where()` in DBAL replaces the whole WHERE clause, and the criteria and soft delete would silently disappear. The alias is a lowercase SQL identifier, so that unquoted references such as `s.product_id` match it on every platform; translation JOINs are named `<alias>_translation` and `<alias>_fallback`. Criteria values are bound as named parameters, so bind your own values with `createNamedParameter()` too. An `IN` list is one `ArrayParameterType` parameter that DBAL expands at execution, so run the builder's SQL through the builder itself or together with `getParameterTypes()`. Everything the application adds is plain DBAL: joined tables get no visibility or locale, and result rows are not converted by the mapping's types. A non-empty `with()` is an error.

## Mapping and models

`Mapping` holds `table`, `columns`, `hydrate`, `primaryKey = 'id'` (NULL for a table without a single-column key), `generatedId = null`, and the optional `translations`, `relations`, `softDeleteColumn`, `pageOrderKey` and `model` (the class the hydrator builds, for tools and tests).

`hydrate` may be NULL for a table that is read only as rows, such as a link table without a model of its own. `rows()`, `pluck()`, `pairs()`, `value()`, `count()`, `exists()`, aggregates, `dbalQuery()`, related filters and the writes that return no model work for it, while `find()`, `findOrFail()`, `findMany()`, `first()`, `all()`, `page()`, `iterateById()`, `insertAndFetch()`, `updateAndFetch()` and loading it as a relation target throw `LogicException` before SQL.

`Mapping::of()` derives `columns` and `hydrate` from a model's constructor: a parameter is the column of its name, typed by its PHP type, and the hydrator calls the constructor with the converted row by name, building backed enums with `from()`. Writes and criteria take the case of such an enum back and bind its backing value, so a model's property round-trips without `->value`. Only what the default misreads is named, in `types`; parameters the table lacks, in `except`. A model that is not a plain constructor of its row keeps a hand-written hydrator. The rule does not convert names and reads no attributes: the constructor stays the model's own.

`columns` is an associative array of `column_name => Type|string`. These names are used in filters, sorting, writes and row results. It is also an allowlist: an unknown field is an error before SQL. camelCase, private properties and constructors stay the hydrator's job. SQL identifiers are validated and quoted by DBAL; values are always bound as parameters.

One `int|string` primary key is supported, or none. `primaryKey: null` describes a table without a single-column key, for example with a composite key: its rows are read, inserted and changed by criteria (`all`, `first`, `page`, `rows`, `pluck`, `pairs`, `value`, `count`, `exists`, aggregates, `dbalQuery`, `insert`, `insertMany`, `upsert`, `updateBy`, `deleteBy`, `purgeBy`). Operations by ID (`find`, `findOrFail`, `findMany`, `insertAndGetId`, `insertAndFetch`, `update`, `updateAndFetch`, `delete`, `restore`, `purge`, `lockForUpdate`) throw `LogicException`, and `iterateById` throws `InvalidArgumentException`, all before SQL. Such a table has no generated ID, and an inserted row has at least one column.

Without a primary key there are no translations, and the only possible relation is `BelongsTo`: `HasOne`, `HasMany` and `BelongsToMany` find their owner by its key. `HasOne` and `HasMany` can load such a table, but `BelongsTo` and `BelongsToMany` cannot, since they reference the target's key. `Filter::related` through its `BelongsTo` works with any key type, while loading needs an integer target key: string keys are compared in SQL by the database collation, through the owner's primary key. Addressing a row by a composite key and relations over alternative unique keys are not supported. The hydrator gets every declared base and translated column, not `SELECT *`.

`pageOrderKey` names the columns that identify a row of such a table, such as those of its composite key. `page()` ends its orders with them as it ends a keyed mapping's with the primary key; nothing else reads them, so it is not a composite primary key. They are base columns of the mapping, each named once; with a primary key a page order key is rejected. Their uniqueness is guaranteed by the schema, as is a primary key's.

A given primary key must be part of `columns`; a relation's foreign key is part of the `columns` of its side. By default only integer primary keys are generated. Set `generatedId: false` when the application supplies an integer key. A mapping is validated at once, except for what only a connection knows: its type names are resolved by the type provider of the connection when a repository is built. The requirements on a lazy target side are checked when the relation is first resolved.

After a read, values are converted by DBAL before `hydrate` is called. `decimal`, for example, stays a string, and `datetime_immutable` becomes a `DateTimeImmutable`. For writes and comparisons, DBAL gets the type name and converts the value once. An `IN` list, after each element is checked, is converted by the field type into database values and bound as one DBAL list parameter, which DBAL expands at execution; a type without a list binding, such as boolean, binds each element separately. Every value of a list counts toward the parameter budget. Custom types are registered in DBAL; there is no second registry of codecs. Types that need special SQL wrappers are not part of the first contract.

For relation loads, keys are taken from the **converted rows**, before `hydrate`. The loader does not read `$model->id` or `$model->category_id`. Related key types must be compatible. For string keys, the foreign key and its primary key must use the same comparison rules (collation). The `target` factory returns the target's mapping and is called lazily, which allows cyclic configuration without a separate registry. Related rows are read through the owner repository's connection.

## Reads

`Repository<T>` provides all the reads on `ReadQuery<T>` with default settings.
`where()` adds a condition to the root query. Each call adds an AND condition.
These filters apply to ID lookups, aggregates, pagination, iteration and exported
DBAL builders. Each relation load has its own criteria.
The repository and all earlier queries retain their settings.

```php
where(array|Filter $criteria): self;
withLocale(string $locale, ?string $fallback = null): self;
with(array $relations): self;              // list<string|Load>
withVisibility(Visibility $visibility): self;
forUpdate(): self;                         // locking read

find(int|string $id): ?object;             // T|null
findOrFail(int|string $id): object;        // T, or RecordNotFoundException
findMany(array $ids): array;               // array<T> by ID
first(array $orderBy = []): ?object;
all(
    array $orderBy = [],
    ?int $limit = null,
    int $offset = 0,
): array;                                 // list<T>
page(PageRequest $request): Page;   // Page<T>
exists(): bool;
count(): int;
sum(string $field): mixed;   // zero of its type when no rows match
min(string $field): mixed;   // NULL when no rows match
max(string $field): mixed;
avg(string $field): ?float;
rows(
    array $columns,
    array $orderBy = [],
    ?int $limit = null,
    int $offset = 0,
): array;                                 // list<array<string, mixed>>
pluck(
    string $field,
    array $orderBy = [],
    ?int $limit = null,
    int $offset = 0,
): array;                                 // list<mixed>, one field of each row
pairs(
    string $key,
    string $value,
    array $orderBy = [],
    ?int $limit = null,
    int $offset = 0,
): array;                                 // array<int|string, mixed>
value(string $field, array $orderBy = []): mixed;   // of the first row
iterateById(int $batchSize = 500): iterable;
dbalQuery(string $alias): QueryBuilder;
```

Every `with*` returns a new object. Terminal methods do not reset the settings: a query can be repeated and branched independently. `with()` replaces the whole list of loads, and `with([])` clears it. A DBAL builder is never kept as shared mutable state.

`find()` and `first()` limit the SELECT to one row. `findOrFail()` raises `RecordNotFoundException` if `find()` would return NULL. Both reject an ID such as `"007"` for an integer key with `InvalidArgumentException` before SQL. Database-specific checks, including column ranges and UUID syntax, still run on the server. A mapping without a primary key or a locking read outside a transaction raises `LogicException`. `exists()` selects a constant with LIMIT 1. `count()` counts root rows. Neither loads relations.

`findMany` reads the entities with a list of IDs and returns them by ID, the primary key of each row: an ID without a visible row has no entry, and a repeated ID has one. An integer key, or a string key that is a canonical integer, is an integer array key, as PHP has it. Integer keys come in ascending order; string keys in the database's order within a statement. An ID the type of the key rejects is rejected as in `find`. The list may hold more IDs than one statement can bind: it is read in statements of at most 5,000 keys, each within the parameter budget, and the relations of `with()` are loaded for all the entities together rather than per statement. An empty list returns an empty array without SQL. Visibility, locale and loads apply as in `all`; a locking read locks the rows and needs a transaction even for an empty list.

`sum`, `min`, `max` and `avg` aggregate one readable field (a translated one too, in the query's locale) over the same rows `count` counts: the same criteria, relation predicates and visibility. The total of a filtered list matches its filter. `sum`, `min` and `max` convert the result by the field's DBAL type: the sum of a decimal is a string, exact except on SQLite, which keeps decimals as REAL, and `max('created_at')` is a `DateTimeImmutable`. Without matching rows `sum` returns the zero of the field's type and the others return NULL. `sum` and `avg` take only smallint, integer, bigint, decimal, float and smallfloat fields; other fields are rejected before SQL. Aggregates over several tables are built with DBAL.

`rows` returns only the requested columns, converted by their DBAL types. It does not create partially filled models. A non-empty `with()` with `rows` is an error rather than being silently ignored; use a separate branch of the query with `with([])`.

`pairs` projects two fields as keys and values. Repeated keys keep their last value.

`pluck` and `value` are `rows` of one column without the row around the value. `pluck` returns the field of every matching row as a list, NULLs included; `value` returns the field of the first row in the given order, with LIMIT 1. NULL from `value` means either that no row matches or that the field is NULL there, and `exists` tells which. Both convert by the field's DBAL type and inherit the rules of `rows`: a non-empty `with()` is an error, and a locking read locks.

Without `orderBy` the order is undefined. For a stable page, the application ends the ordering with a unique key. Negative limits and offsets and unknown sort directions are rejected; `limit: 0` returns an empty list. `all()` collections are materialized in full within the given limit.

`page()` reads one page with `all()` and its total with `count()`, over the same criteria, visibility and locale. It ends the requested order with the primary key, or with the `pageOrderKey` of a mapping without one, so ties keep their pages; it counts only when the page cannot tell the total, and a locking read rejects it. The rules, including those for mappings without a primary key and for `Page::of()` over custom SQL, are in [Pages](api.md#pages).

Each `BelongsTo` step of an order such as `['category.parent.name' => 'DESC']` adds one LEFT JOIN per distinct path. The join selects active targets even if `with()` loads deleted rows. Missing and deleted targets sort as NULL, first in ascending order on MySQL, MariaDB and SQLite and last on PostgreSQL. The locale and fallback propagate one step at a time. A mapping's default locale applies only if the parent passed none. The same rules apply inside an ordered collection. Paths through `HasOne`, `HasMany` or `BelongsToMany` are rejected before SQL.

`forUpdate()` makes the same read a locking one: `find`, `findOrFail`, `findMany`, `first`, `all`, `rows`, `pluck`, `pairs`, `value`, `exists` and each batch of `iterateById` run `SELECT ... FOR UPDATE` and hold the rows they read until the transaction ends; outside a transaction they throw `LogicException`. A plain read in a REPEATABLE READ transaction answers from its snapshot, while a locking read never returns an older version of a row: MySQL reads the latest committed one, and PostgreSQL and MariaDB (with `innodb_snapshot_isolation`, the default since 11.6) refuse a row changed after the snapshot with a serialization failure, and the transaction has to start over. The rows of the read's own table are locked: PostgreSQL and MySQL 8.0.1 or later (told by the server version) get `FOR UPDATE OF`, while MariaDB and MySQL 5.7, which lack it, also lock the joined rows of translations and sorting. Relation loads read without locks. Aggregates, `page()` and `dbalQuery()` of a locking read throw `LogicException`. SQLite has no row locks and runs a plain SELECT. Rows are locked in the order the database reads them; transactions that lock overlapping sets of rows read them in key order or take `lockForUpdate()` first. MySQL and MariaDB lock every row they read to answer, so with an ordering no index serves (by a relation path, for example) a read with a limit locks all matching rows, not only the page.

## Filters without a second QueryBuilder

A plain array is an AND over fields:

```php
['status' => 'active', 'price >=' => '50.00', 'id IN' => [1, 2, 3]]
```

The operators are `=`, `!=`, `>`, `>=`, `<`, `<=`, `IN`, `NOT IN`, `LIKE` and `NOT LIKE`; no suffix means `=`. `= null` and `!= null` become IS NULL and IS NOT NULL. NULL with other operators, NULL inside IN and an array without an explicit IN are rejected. `IN []` is false and `NOT IN []` is true. LIKE takes the SQL wildcards `%` and `_` and escapes with `\` on every database; case, collation and NULL order depend on the database.

The escape character is the one part of LIKE that the package makes the same everywhere. PostgreSQL always escapes with `\`. SQLite has no default escape character, and under `NO_BACKSLASH_ESCAPES` neither has MySQL, nor MariaDB for single-byte character sets such as latin1; in that mode both also read the string `'\\'` as two characters. So the compiler ends every LIKE with `ESCAPE '\'` on SQLite and `ESCAPE X'5C'` on MySQL and MariaDB, where the hex literal is one backslash in every SQL mode. The character is a literal, not a bound parameter: with a bound one, MySQL and SQLite no longer plan a pattern with a fixed prefix as an index range. PostgreSQL gets no clause, which also keeps LIKE working on `bytea` fields, where an ESCAPE literal would compare bytea with text. A pattern that ends in an unpaired `\` is rejected before SQL, because the databases disagree on it. `Like::escape()`, `contains()`, `startsWith()` and `endsWith()` build patterns that match text literally.

The key carries both the field and the operator, so criteria keys are built only from fixed strings in code, never from request parameters or other input. Whoever controls a key chooses the operator: `filter[price >=]=0` would turn an equality into a comparison. When users choose the fields to filter by, map each allowed name to a fixed key.

The five `Filter` factories group conditions and express relations:

```php
Filter::fromArray(array $criteria): Filter;
Filter::all(array|Filter ...$parts): Filter;
Filter::any(array|Filter ...$parts): Filter;
Filter::not(array|Filter $part): Filter;
Filter::related(
    string $relation,
    array|Filter $criteria = [],
    Visibility $visibility = Visibility::Active,
): Filter;
```

`Filter::any()` without arguments matches no rows. `all` without arguments means true, as an empty array does: a read then sees every visible row, a write rejects it as an empty filter, and conditions collected into a list need no guard for the list being empty. Pass filters directly to `where()` or combine them with `Filter::all()` or `Filter::any()`. Logical groups are kept as written; simple constants are normalized. NOT follows SQL three-valued logic: `NOT(price > 10)`, for example, does not include NULL prices automatically.

`related('tags', ['color' => 'red', 'size' => 'large'])` means **one** related row with both properties and compiles to EXISTS. Two separate `related('tags', ...)` inside `all` allow two different rows. `not(related(...))` is NOT EXISTS. OR inside related stays OR. Root rows are not multiplied by matching relations.

A relation path nests one `related` per relation: `related('tags.category', ['code' => 'chairs'])` is `related('tags', related('category', ['code' => 'chairs']))`. As in a `Load` path, the criteria and visibility belong to the last relation, and the relations before it see their active rows. All four relation types support these paths.

`Filter::fromArray()` converts a string-keyed input map to an AND group. Each
`Filter` value becomes a group member directly. Every other entry becomes a
single field comparison. The compiler validates the resulting group as usual.

Criteria arrays compare fields of the current mapping. Dotted keys, SQL fragments and unknown fields are rejected. Use `Filter::related('category', ['code' => 'chairs'])` to select owners by category. Each EXISTS has its own alias and parameters.

An arbitrary root filter with a large IN is not split into several queries: that would change the semantics of OR, ordering and limits. Exceeding the parameter budget is an explicit error; another way to pass a large set is written with DBAL. Relation loads, `findMany()`, `lockForUpdate()`, `insertMany()` and `LinkSet` can split their internal batches.

## Translations

`Translations` sets `table`, `foreignKey`, `columns`, an optional `defaultLocale` and `localeColumn = 'locale'`. `columns` is a non-empty list of distinct names such as `['name', 'description']`. Translated fields are nullable string/text, and their names do not overlap with the base columns. A UNIQUE `(foreignKey, localeColumn)` and a foreign key to the base table are required. For a portable PATCH upsert, this pair must be the only possible unique conflict when translated data is inserted; additional UNIQUE constraints on translated fields need a separate operation of the application. This restriction follows the behavior of [MySQL ON DUPLICATE KEY](https://dev.mysql.com/doc/refman/8.4/en/insert-on-duplicate.html).

The UNIQUE constraint must allow one row per owner and locale with the same ID comparison rules as the owner's primary key. For a string primary key with `COLLATE NOCASE` in SQLite, for example, the translation foreign key also needs `COLLATE NOCASE`: a binary UNIQUE would allow two translations for `Owner` and `owner`, although they are one owner. Matching types, collations and constraints are set by the application's migrations, without automatic schema introspection in the repository.

The technical `foreignKey` and `localeColumn` are not part of the translated `columns` and are not available in a patch.

A plain read uses `defaultLocale` without fallback. Without `defaultLocale`, a read that names no locale makes no translation JOIN: translated fields come back NULL, and conditions, sorting and aggregates on them throw `LogicException` until the read calls `withLocale()`. `withLocale('uk', fallback: 'en')` chooses the pair explicitly. There is no implicit global language, no fallback chain and no fallback to a base-table column. An empty locale is rejected; equal primary and fallback locales collapse into one language.

| Value for `uk` | Value for `en` | Result with fallback `en` |
|---|---|---|
| No row | `"Chair"` | `"Chair"` |
| NULL | `"Chair"` | `"Chair"` |
| `""` | `"Chair"` | `""` |
| `"0"` | `"Chair"` | `"0"` |
| `"Стілець"` | `"Chair"` | `"Стілець"` |
| NULL | No row | NULL |

Fallback is thus `COALESCE(primary.field, fallback.field)`, chosen independently for each field. Without fallback a missing row or NULL gives NULL. The hydrator must accept that value or apply a rule the application chose explicitly.

One `FieldResolver` serves the projection, WHERE, ORDER BY and conditions inside relations. A filter on `name` checks exactly the value with fallback that will be shown.

The effective language pair of the root read is inherited by relations and relation predicates. When the root has neither `withLocale()` nor `defaultLocale`, in each branch the first translated entity with a `defaultLocale` applies it, and it is inherited from there; translated entities above it read NULL in their translated fields. For one language across the whole graph, set `withLocale()` on the root, even if the root itself is not translated. A per-load language override is not supported.

When a model is read from a translated repository with `defaultLocale`, that language means a JOIN by default. `rows`, `count` and `exists` add a translation JOIN only when their fields or filters need it. Unlocalized physical rows can be read directly through DBAL; there is no separate `withoutLocale()`.

`TranslationStore` separates editing from display:

```php
get(int|string $id, string $locale): ?array;           // own fields, without fallback
all(int|string $id): array;                            // every locale of the owner, ascending
save(int|string $id, string $locale, array $patch): void;
seed(int|string $id, array $locales, array $values): int;   // rows inserted
delete(int|string $id, string $locale): int;
```

`save` is an atomic upsert of **only the given fields**. Patch values are strings or NULL. An omitted field is not changed, NULL enables fallback on read, and `""` stores an empty translation. When the row is created, translated fields that were not sent get the column default; for a column without a DEFAULT that is NULL, and fallback applies on read. An empty patch is a no-op after the ID and the locale are checked. Translated fields in a plain `insert/update` and in write criteria are rejected. Store operations use the physical ID, including a soft-deleted owner; the rules of admin editing are the application's.

Saving runs one native upsert: `ON CONFLICT` on SQLite/PostgreSQL or `ON DUPLICATE KEY UPDATE` on MySQL/MariaDB. It takes part in the transaction of the given DBAL connection; FK errors are not suppressed. On other platforms a non-empty `save` fails before SQL. Without `Mapping.translations`, `Repository::translations()` is an explicit error too.

`seed` creates a translation for each locale that does not have one yet, for example for all active languages of a new entity, and returns the number of inserted rows. Existing rows are not changed, so repeating a seed is safe. Values follow the rules of `save`, and fields not sent get the column default in a new row. A conflict on the `(foreignKey, localeColumn)` pair is skipped: `ON CONFLICT ... DO NOTHING` on PostgreSQL/SQLite and a no-op `ON DUPLICATE KEY UPDATE` on MySQL/MariaDB, without `INSERT IGNORE`. FK errors still propagate. A conflict over another unique index raises an error on PostgreSQL/SQLite, but MySQL/MariaDB take the conflict of a new row for the pair: `seed` skips the locale, and `save` of a locale the owner does not have yet updates the other owner's row.

`get` returns every declared translated field, converted by DBAL. NULL instead of an array means there is no row; an existing row with all NULLs returns an array. `all` returns the same fields for each stored locale of the owner, keyed by locale in ascending order; without translations it is an empty array.

## Relations

The `BelongsTo`, `HasOne`, `HasMany` and `BelongsToMany` definitions accept a target mapping or a lazy factory and an optional `assign` callback. The `target` factory is called once, on first use, and its mapping is remembered for the owner mapping. `assign` can be left out of a relation that is only filtered by or used through `links()`; loading such a relation throws `LogicException` before SQL. In PHPDoc it is `callable(TOwner, ?TTarget): TOwner` for to-one and `callable(TOwner, list<TTarget>): TOwner` for to-many. `assign` returns the original object after a setter, or a new immutable model. For to-one the argument is an object or NULL, for to-many a list, possibly empty.

Relation definitions live in the `Solo\Repository\Relations` namespace (plural).

For `BelongsTo` the `foreignKey` is on the owner; for `HasOne/HasMany` it is on the target table. In both cases the reference points to a primary key. `BelongsToMany` takes `pivotTable`, `foreignPivotKey` and `relatedPivotKey`; a UNIQUE on the key pair and both foreign keys are required. A pivot with additional attributes is modelled as a separate repository.

`HasMany` and `BelongsToMany` accept an optional `orderBy`, the default order of the collection for every load (images by `position`, for example). A `Load` with its own non-empty `orderBy` replaces it.

```php
$query = $query->with([
    'category',
    new Load('tags', criteria: ['enabled' => true], orderBy: ['name' => 'ASC']),
]);
```

`Load(name, criteria = [], orderBy = [], visibility = Visibility::Active)` holds the settings of one relation. `with(['category.parent'])` means a finite load path, not a recursive walk of the graph. Unknown relations are errors. A Load condition limits the loaded collection; it **does not filter owners**. Owners are selected with `Filter::related`, and its conditions do not change the content of `with()` automatically.

`Load` also takes a full path, such as `Load('category.parent', ...)`. Strings create the structure of a path; an explicit Load sets the settings of one edge. So `with([new Load('category', visibility: Visibility::All), 'category.parent'])` includes a deleted category, but its parent stays Active. String paths can repeat. A second explicit `Load` for one path throws `InvalidArgumentException`, even with identical settings.

The loader runs one query for to-one and has-many relations and two for many-to-many: the pivot, then the related models. That is the budget per path and per key batch, not a promise of two queries at any volume. Large IN lists are split with the parameter budget and already bound parameters in mind. A translation JOIN adds no separate round trip.

Integer keys are compared by value: a `BelongsTo` target is selected by the unique foreign keys, hydrated once and passed to all owners as one object; `HasOne/HasMany` are selected by `fk IN (...)` without joining the owners. String keys are matched in SQL by a JOIN with the owner table, so equality follows the database collation; each distinct target is hydrated once per batch of owners.

A `BelongsToMany` load batches owners. The target query uses `IN (SELECT …)` to read the linked target IDs from the pivot. It binds the owner IDs of the batch next to the values of the `Load` criteria and the locales, which leave less room for owners, and never binds the target IDs. The database orders all matching targets in one query, even when their number exceeds the parameter limit. The loader hydrates each target once per batch and assigns it to every linked owner in query order.

Owners are selected and limited before collections are loaded. Results are matched by typed row keys. A non-empty `Load.orderBy` sets the order of each collection's items, and otherwise the relation's own `orderBy` does; with neither, the order is not guaranteed. `HasOne` requires the foreign key to be unique in the target table; several matches are a data error. A limit per parent, lazy loading, cross-connection relations and automatic cascades are not supported.

Relations that were not loaded stay as the hydrator left them. A loaded to-one without a visible target is assigned as NULL. One PHP instance per row across queries is not guaranteed.

## Soft delete

`softDeleteColumn` must be part of `Mapping.columns` with a nullable datetime type. Reads add IS NULL by default. `Visibility::All` removes the restriction and `Visibility::Deleted` adds IS NOT NULL; without soft delete `Active/All` are equivalent, and `Deleted` is a query configuration error.

`withVisibility()` changes only the root. Relations and relation predicates use `Active` by default; `Load.visibility` and `Filter::related(..., visibility: ...)` override it explicitly. A translation JOIN has no soft delete of its own.

The visibility condition is added outside the user's group: `visible AND (criteria)`. Naming `deleted_at` in the criteria does not turn it off. That is why `not(related('tags', []))` means the absence of **visible** tags.

`update/updateBy/updateAndFetch` change only active rows; changing the soft-delete column through a patch is forbidden. `delete/deleteBy` set a UTC timestamp on active rows only; deleting again returns 0 and keeps the earlier timestamp. Without soft delete these methods delete physically. `restore(id)` clears the timestamp of a deleted row only and requires soft delete to be configured. `purge(id)` and `purgeBy(criteria)` delete rows physically regardless of visibility; an empty `purgeBy` criterion is rejected, as for `deleteBy`. Cleanup of translations and pivots on physical deletion is defined by the application's FKs and migrations.

## Writes and transactions

The write contract of `Repository<T>`:

```php
insert(array $data): int;                              // affected rows
insertAndGetId(array $data): int|string;                  // the ID, not affected rows
insertAndFetch(array $data): object;                           // T: the new row, read back by its ID
insertMany(array $rows, int $batchSize = 500): int;     // affected rows
upsert(array $key, array $data, array $onInsert = []): void;
update(int|string $id, array $patch): int;
updateBy(array|Filter $criteria, array $patch): int;
updateAndFetch(int|string $id, array $patch): object;    // T: the active row after the update
delete(int|string $id): int;
deleteBy(array|Filter $criteria): int;
restore(int|string $id): int;
purge(int|string $id): int;
purgeBy(array|Filter $criteria): int;
lockForUpdate(int|string|array $ids): void;            // inside a transaction only
translations(): TranslationStore;
links(string $relation): LinkSet;                      // BelongsToMany only
```

`insert` and `insertAndGetId` each perform an insert: do not call both for one record. With `generatedId: false` the ID is required. With `generatedId: true` a given ID is allowed, or an integer identity/sequence generates one. UUIDs generated by the database are not part of this contract; an application UUID is passed explicitly.

An explicit ID is allowed only where the database schema allows it. The package adds no override for GENERATED ALWAYS and does not resynchronize a sequence after a manual insert.

On MySQL with `generatedId: true` an explicit zero ID is rejected: without NO_AUTO_VALUE_ON_ZERO the server may replace it with a new key. To have a key generated, leave the ID out.

`insertAndGetId` uses the given ID or the platform's verified strategy and returns the key converted by its mapping type. PostgreSQL gets the key through INSERT RETURNING, MySQL and SQLite through the driver's last-insert-ID support. A possible extra round trip for the ID is not a re-read of the model; there is no promise of "always one SQL statement" here.

`insertAndFetch` calls `insertAndGetId` and reads the model with `Visibility::All` in the same
transaction, so a row inserted as soft-deleted is returned too. A default locale takes
one extra parameter on the read. A failed hydration rolls the insert back.

A patch does not change omitted fields; NULL writes SQL NULL. Values are checked against the column type before SQL, by the same rules as criteria values: `update($id, ['quantity' => 'abc'])` throws instead of writing 0. The primary key cannot be changed. An empty patch returns 0 without SQL. `updateBy/deleteBy` accept only base columns and logical groups; relation and translation predicates are rejected, so that no portable UPDATE/DELETE with JOINs is promised.

`updateAndFetch(id, patch)` checks and locks the active row before updating it. SQLite has no row
locks, and a transaction that reads first cannot wait for another writer, so there the update runs
first and the final read reports a missing row.
The final read, a locking one except on SQLite, returns the stored model even if the driver reports zero changed rows.
A missing row raises `RecordNotFoundException`. An invalid ID raises `InvalidArgumentException`. An empty patch only
calls `findOrFail`. See [write semantics](./api.md#repository-writes).

A write rejects empty criteria and filters that fold to true before applying visibility.
A filter that folds to false returns zero. Use `$db->execute()` to change a whole table.

`insertMany` takes rows with one set of fields; key order does not matter. Different sets are rejected before the first write. An empty list returns 0. Chunks respect the parameter limit, and the operation is atomic: a batch that fits one statement runs as that statement without a transaction, and a split batch runs in one transaction or savepoint. Like a failed `insert`, such a batch that fails inside the caller's transaction on PostgreSQL aborts that transaction; only a split batch rolls back to its own savepoint. The returned affected count depends on the driver: 0 from an UPDATE does not prove that no row exists.

`upsert(key, data, onInsert)` writes the row of a unique key in one native statement: `ON CONFLICT` on PostgreSQL and SQLite, `ON DUPLICATE KEY UPDATE` on MySQL and MariaDB. A new row gets `key + data + onInsert`; an existing one updates only the `data` columns, and the key and other columns stay as they were. `onInsert` holds what only a new row needs: an explicit ID, a creation time. With an empty `data` an existing row is not changed. The key is non-empty, has no NULL and names the columns of one unique index or the primary key: PostgreSQL and SQLite use it as the conflict target and reject a key without such an index, while MySQL and MariaDB update the row on a conflict with any unique index of the table and insert another row when no index covers the key. Each column appears in the three arrays once; `data` does not change the primary key, and none of them holds the soft-delete column. A new row is checked as in `insert`, so with `generatedId: false` the ID goes into `key` or `onInsert`. The row of the key is updated even when it is soft-deleted, and stays deleted; an explicit `restore` brings it back. Platforms count the affected rows of an upsert differently, so the method returns nothing: read the row back by its key.

`lockForUpdate(ids)` locks the physical rows with these primary keys until the end of the current transaction with `SELECT ... FOR UPDATE`; outside a transaction the call is rejected. IDs are normalized and deduplicated, and rows are locked in key order, to reduce the risk of deadlocks. Large sets are split into statements of 5,000 keys; integer keys are sorted before splitting, so the order holds across statements, while string keys follow the database collation within each statement. SQLite has no row locks and runs a plain SELECT. Cross-process advisory locks ("one critical section per order") stay in the application.

Combine operations with `$db->transaction(...)` on the shared database. A single-statement write, an upsert and an `insertMany` that fits one statement open no extra transaction. `insertAndFetch`, `updateAndFetch` with a nonempty patch, multi-statement `insertMany` and `LinkSet` operations use a DBAL transaction or nested savepoint and propagate errors. There are no automatic retries. A service can depend on the `TransactionManager` interface implemented by `Database`. Its `transaction()` and `inTransaction()` methods use the same connection as the repositories.

`LinkSet` provides `attach(id, ids): void`, `detach(id, ids): void` and `sync(id, ids): void`. Input IDs are normalized by the type of the target's primary key and deduplicated; their order is not kept. Attaching an existing link and detaching a missing one are no-ops; `sync` sets the exact set, and `sync(id, [])` clears it. Attaching or detaching an empty list does nothing.

A sync reads every physical pivot row of the owner, including references to hidden soft-deleted targets. An attach looks only for the links it is given, unless the target keys are strings or the list exceeds one statement. Display filters do not become write filters. For string IDs, LinkSet also reads the canonical keys through SQL, so that attach, detach and sync follow the database collation and different spellings of one ID. FK errors are not hidden. A pair that another writer stored after the operation read the set is skipped instead of becoming a unique-key error: the INSERT carries `ON CONFLICT (foreignPivotKey, relatedPivotKey) DO NOTHING` on PostgreSQL and SQLite, which therefore need the required UNIQUE on the pair, and `ON DUPLICATE KEY UPDATE` on MySQL and MariaDB, where a conflict with any unique index of the pivot counts as that pair. The transaction guarantees a rollback of a partial change but does not serialize concurrent syncs and attaches. Concurrent attaches of one pair succeed on MySQL and on PostgreSQL in READ COMMITTED. A transaction whose snapshot is older than the other writer's commit is refused by MariaDB with snapshot isolation (the default since 11.6) with error 1020, and by PostgreSQL in REPEATABLE READ and SERIALIZABLE with a serialization failure; two syncs of one set can still interleave. When several processes must arrive at one set, the application takes the owner's lock (`lockForUpdate()` as the transaction's first statement) or another strategy for concurrent writes in a shared transaction. On PostgreSQL the owner's lock is enough in READ COMMITTED, its default; in REPEATABLE READ the snapshot is taken before the lock is granted, so a writer that waited can still sync against the old set without an error.

On SQLite, `attach` and `sync` with a nonempty list start with a DELETE of no rows, which takes the write lock before
the first read. Without it SQLite would refuse the later write at once, rather than wait, while
another connection writes.

## Large reads and complex SQL

`iterateById` batches by keyset: `id > lastId`, `ORDER BY id ASC`, `LIMIT batchSize`. It needs a single smallint, integer or bigint primary key whose values do not change, takes no other ordering and uses neither OFFSET nor a preliminary COUNT. The batch size must be positive.

Filters, locale, visibility and includes are the same for every batch. Memory holds the current owners **and their related rows**; an unbounded fan-out can be large. Finished DBAL results are released, and no history of objects is kept. What the consumer itself keeps is not limited by the library.

This is not a server-side cursor and not a snapshot under concurrent changes. For a consistent export the application chooses the transaction and isolation of its database. For an arbitrary order, a composite cursor, raw streamed rows and reports, use DBAL.

Raw SQL through `Database` needs explicit visibility, joins and result conversion. Use `dbalQuery()` to start with the mapped criteria and visibility already applied.

## Platforms and errors

The verified matrix is PostgreSQL 17 (`pdo_pgsql`), MySQL 8.4 and MariaDB 12.3 (`pdo_mysql`) and SQLite (`pdo_sqlite`). CI checks the minimum DBAL 4.6 branch and the latest compatible release. MariaDB is handled as MySQL; SQL Server and other platforms are not declared compatible just because DBAL has a driver for them, and compatibility with older server versions is not claimed.

The SQL builder, quoting, parameters, types and transactions are delegated to DBAL. Narrow operations without a suitable common API check the platform explicitly: generated IDs, upserts, row locks and the LIKE escape character. There is no "treat everything unknown as PostgreSQL" branch and no general INSERT IGNORE that would hide unrelated constraint violations.

Errors in mapping definitions and unsupported query parameters are detected before SQL as far as possible; lazy relations are checked when first resolved. An unknown column, field or relation is reported with the table of its mapping and, when one of the mapping's names is a likely misspelling away, with that name: `Unknown mapped field "prise" of "products"; did you mean "price"?`. `DatabaseException` preserves the underlying failure in `getPrevious()`. Invalid results of a hydrator or `assign` are contract errors, not skipped models.

## Verified behavior

Integration scenarios check a catalog with categories and tags, translations, page limits, atomic writes and iteration by ID. They check the independence of locale and includes, same-row/OR/NOT EXISTS predicates, soft delete, projections, NULL and empty translations, typed keys, batch splitting, rollback and an `assign` that returns an immutable model.

For a catalog with category and tags within one batch, the tests check 4 SELECTs: owners, category, pivot, tags. For an UPDATE by ID, one UPDATE without a SELECT. When keyset iteration moves to the next page, the tests check that the objects of the finished batch are released. Performance in milliseconds depends on data, platform and schema and is not a promise of an advantage over an ORM.

## Built on DBAL

The design builds on existing DBAL APIs: [QueryBuilder](https://www.doctrine-project.org/projects/doctrine-dbal/en/4.6/reference/query-builder.html), [parameters and data retrieval](https://www.doctrine-project.org/projects/doctrine-dbal/en/4.6/reference/data-retrieval-and-manipulation.html), [types](https://www.doctrine-project.org/projects/doctrine-dbal/en/4.6/reference/types.html) and [transactions](https://www.doctrine-project.org/projects/doctrine-dbal/en/4.6/reference/transactions.html). The minimum supported and the current DBAL 4.x releases are both checked.
