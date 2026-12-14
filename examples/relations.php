<?php

declare(strict_types=1);

// Run after composer install: php examples/relations.php
require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/definitions.php';

use Solo\Repository\Database;

use function Solo\Repository\Examples\catalog;
use function Solo\Repository\Examples\createProduct;
use function Solo\Repository\Examples\productRepository;
use function Solo\Repository\Examples\stockReport;

$db = Database::connect(['driver' => 'sqlite', 'memory' => true]);
$db->execute('PRAGMA foreign_keys = ON');
$schema = [
    'CREATE TABLE categories (id INTEGER PRIMARY KEY, deleted_at DATETIME)',
    'CREATE TABLE tags (id INTEGER PRIMARY KEY, slug TEXT, enabled BOOLEAN, deleted_at DATETIME)',
    'CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, '
        . 'category_id INTEGER REFERENCES categories(id), sku TEXT UNIQUE, '
        . 'price DECIMAL(10, 2), status TEXT, deleted_at DATETIME)',
    'CREATE TABLE category_translations (category_id INTEGER REFERENCES categories(id), '
        . 'locale TEXT, name TEXT, UNIQUE(category_id, locale))',
    'CREATE TABLE tag_translations (tag_id INTEGER REFERENCES tags(id), '
        . 'locale TEXT, name TEXT, UNIQUE(tag_id, locale))',
    'CREATE TABLE product_translations (product_id INTEGER REFERENCES products(id), '
        . 'locale TEXT, name TEXT, description TEXT, UNIQUE(product_id, locale))',
    'CREATE TABLE product_tags (product_id INTEGER REFERENCES products(id), '
        . 'tag_id INTEGER REFERENCES tags(id), UNIQUE(product_id, tag_id))',
];
foreach ($schema as $sql) {
    $db->execute($sql);
}
$db->execute('INSERT INTO categories (id) VALUES (?)', [1]);
$db->execute('INSERT INTO category_translations VALUES (?, ?, ?)', [1, 'en', 'Furniture']);
foreach ([[1, 'sale', 'Sale', 1], [2, 'new', 'New', 1], [3, 'disabled', 'Disabled', 0]] as $tag) {
    [$id, $slug, $name, $enabled] = $tag;
    $db->execute('INSERT INTO tags (id, slug, enabled) VALUES (?, ?, ?)', [$id, $slug, $enabled]);
    $db->execute('INSERT INTO tag_translations VALUES (?, ?, ?)', [$id, 'en', $name]);
}

$products = productRepository($db);
$id = createProduct($db, $products, categoryId: 1, tagIds: [1, 2, 3]);
assert(stockReport($db) === [['category_id' => 1, 'product_count' => 1]]);
$result = catalog($products);
if (count($result) !== 1) {
    throw new RuntimeException('The catalog must load the product.');
}
$product = $result[0];
$tagNames = array_map(static fn($tag): ?string => $tag->name, $product->tags());
if ($product->category()?->name !== 'Furniture' || $tagNames !== ['New', 'Sale']) {
    throw new RuntimeException('Relations must inherit the locale/fallback and their own loading criteria.');
}
echo json_encode([
    'name' => $product->name,
    'category' => $product->category()->name,
    'tags' => $tagNames,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . PHP_EOL;

$products->links('tags')->sync($id, [2]);
if (catalog($products) !== []) {
    throw new RuntimeException('Filter::related must exclude a product after its sale link is removed.');
}
foreach ($products->withLocale('uk', 'en')->with(['category', 'tags'])->iterateById(batchSize: 1) as $product) {
    echo $product->sku . ': ' . $product->name . ', tags=' . count($product->tags()) . PHP_EOL;
}
