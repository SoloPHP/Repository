---
layout: home

hero:
  name: Solo Repository
  text: Your models. Explicit queries.
  tagline: Typed PHP repositories with consistent translations and batch-loaded relations.
  image:
    src: /logo.svg
    alt: Solo Repository
  actions:
    - theme: brand
      text: Get started
      link: /guide/
    - theme: alt
      text: API reference
      link: /guide/api

features:
  - icon: 🧩
    title: Explicit mapping
    details: Map an existing table to ordinary PHP objects, or let a model's constructor give the columns and the hydrator. Values are converted before the model is built; partial reads return typed rows.
  - icon: 🔎
    title: Reusable queries
    details: Reuse filters with `where()` and set locale, visibility and relations independently. Group criteria with Filter, select owners by related rows with EXISTS, order by a BelongsTo path such as `category.name`, search with LIKE patterns that escape the same way on every database, and read pages that keep tied rows in place and count only when they must.
  - icon: ✍️
    title: Explicit writes
    details: Choose an affected count, a generated ID or a model. Atomic bulk inserts and pivot writes join the application's transactions.
  - icon: 🌐
    title: Consistent translations
    details: Per-field fallback uses the same value in SELECT, WHERE, and ORDER BY. Translation editing has a separate PATCH upsert API.
  - icon: 🔗
    title: Batch relations
    details: Load four relation types and nested paths in batches. Assign related objects to mutable or immutable models without lazy proxies.
  - icon: 🛠️
    title: SQL when you need it
    details: Run parameterized SQL and repository operations in a shared transaction with Database.
---

<style>
:root {
  --vp-home-hero-name-color: transparent;
  --vp-home-hero-name-background: linear-gradient(135deg, #06b6d4 0%, #8b5cf6 100%);
  --vp-home-hero-image-background-image: linear-gradient(135deg, #06b6d430 0%, #8b5cf630 100%);
  --vp-home-hero-image-filter: blur(44px);
}

.VPHero .VPImage {
  max-width: 200px;
  max-height: 200px;
}
</style>

## Map, write, and read

The application owns its schema and supplies `$db`, a `Solo\Repository\Database`.
For an existing `products` table with a generated integer `id`, `sku`, and
decimal `price`:

```php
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

$products = new Repository($db, Mapping::of(
    Product::class,
    table: 'products',
    types: ['price' => Type::Decimal],
));

$id = $products->insertAndGetId(['sku' => 'CHAIR', 'price' => '49.90']);
$products->update($id, ['price' => '59.90']);
$product = $products->find($id); // Product|null

$page = $products->where(['price >=' => '50.00'])->page(
    new PageRequest(page: 1, perPage: 20, orderBy: ['price' => 'ASC']),
);
```

`Mapping::of()` takes the columns and the hydrator from the constructor and
names only the columns whose type the default misreads; a model built another
way gets `new Mapping(table:, columns:, hydrate:)`. `insertAndFetch()` and `updateAndFetch()` return stored models.
`rows()` supports projections without hydration. Read the
[getting-started guide](./guide/index.md) and [API reference](./guide/api.md) for
translations, relations, visibility, and transaction contracts.

## Installation

PHP **8.3+**, Doctrine DBAL **^4.6**, and the matching PDO driver are required.
The integration matrix covers SQLite, MySQL 8.4, MariaDB 12.3, and PostgreSQL 17.

```sh
composer require solophp/repository
```

Continue with the [getting-started guide](./guide/index.md).
