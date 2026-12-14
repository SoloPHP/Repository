# Solo Repository

[![Latest Version on Packagist](https://img.shields.io/packagist/v/solophp/repository.svg)](https://packagist.org/packages/solophp/repository)
[![PHP Version](https://img.shields.io/badge/PHP-8.3%2B-8892BF.svg)](https://php.net/)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

Typed PHP repositories for SQLite, MySQL, MariaDB and PostgreSQL. Map a table to your own objects, read through reusable queries, write explicitly, and get translations with one fallback rule and relations loaded in batches.

[Upgrading from 1.x to 2.0](https://solophp.github.io/Repository/guide/upgrade)

## Installation

```bash
composer require solophp/repository
```

Requires PHP 8.3+ and the matching PDO driver. Composer installs Doctrine DBAL ^4.6 internally. Tested on MySQL 8.4, MariaDB 12.3, PostgreSQL 17 and SQLite.

## Example

```php
use Solo\Repository\Database;
use Solo\Repository\Type;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\Repository;

final readonly class Product
{
    public function __construct(public int $id, public string $sku, public string $price)
    {
    }
}

$db = Database::connect(['driver' => 'sqlite', 'memory' => true]);
$db->execute('CREATE TABLE products (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    sku TEXT NOT NULL UNIQUE,
    price DECIMAL(10, 2) NOT NULL
)');

// The constructor gives the columns and builds the model; only the decimal is named.
$products = new Repository($db, Mapping::of(Product::class, table: 'products', types: ['price' => Type::Decimal]));

$chair = $products->insertAndFetch(['sku' => 'CHAIR', 'price' => '49.90']);
$chair = $products->updateAndFetch($chair->id, ['price' => '59.90']);

$budget = $products->where(['price <' => '100.00']);
$cheapest = $budget->first(orderBy: ['price' => 'ASC']);
$skus = $budget->pairs('id', 'sku', orderBy: ['sku' => 'ASC']);
$page = $budget->page(new PageRequest(1, 20, ['price' => 'ASC']));
```

Every read works directly on `Repository`. Each `where()` adds a condition and returns
a reusable `ReadQuery` without writes. `insertAndFetch()` and `updateAndFetch()` return the
stored model in a transaction. Use `insertAndGetId()` for an ID or `update()` for the
affected count.

`Mapping::of()` reads each constructor parameter as the column of its name, typed by its PHP type (`int`, `string`, `bool`, `float`, `array` as JSON, dates and backed enums), and builds the model from values already converted by DBAL. Only a column whose type the default misreads, such as a date, decimal or binary one, is named in `types`. A model built another way gets a hand-written mapping: `new Mapping(table: 'products', columns: [...], hydrate: Product::fromRow(...))`. The columns of the mapping are the only fields a read or a write accepts.

Use `$db->transaction($operation)` to combine repository calls with parameterized SQL.
Services that only need transaction control can accept `$db` through the `TransactionManager` interface.
To share an existing DBAL connection, wrap it once with `Database::fromDbal($connection)`.
See [Transactions and DBAL](https://solophp.github.io/Repository/guide/api#transactions-and-the-dbal-escape-hatch).

## Documentation

**[Full Documentation](https://solophp.github.io/Repository/)**

- [Getting Started](https://solophp.github.io/Repository/guide/)
- [Typed Repositories](https://solophp.github.io/Repository/guide/api#typed-repositories)
- [Mapping and Types](https://solophp.github.io/Repository/guide/api#mapping-and-types)
- [Read Queries](https://solophp.github.io/Repository/guide/api#repository-and-read-queries)
- [Pages](https://solophp.github.io/Repository/guide/api#pages)
- [Criteria and Filter](https://solophp.github.io/Repository/guide/api#criteria-and-filter)
- [LIKE Patterns](https://solophp.github.io/Repository/guide/api#like-patterns)
- [Translations](https://solophp.github.io/Repository/guide/api#translation-metadata-and-locale)
- [Relations](https://solophp.github.io/Repository/guide/api#relations-and-load)
- [Writes](https://solophp.github.io/Repository/guide/api#repository-writes)
- [Transactions and DBAL](https://solophp.github.io/Repository/guide/api#transactions-and-the-dbal-escape-hatch)
- [Behavior in Detail](https://solophp.github.io/Repository/guide/details)
- [Changelog](CHANGELOG.md)

## License

MIT. See [LICENSE](LICENSE).
