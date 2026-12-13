<?php

declare(strict_types=1);

// Run from the repository after composer install: php examples/crud.php
require dirname(__DIR__) . '/vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\Repository;
use Solo\Repository\Visibility;

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$db->executeStatement(
    'CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, '
    . 'sku TEXT UNIQUE, price DECIMAL(10, 2), deleted_at DATETIME)',
);

final readonly class Item
{
    public function __construct(
        public int $id,
        public string $sku,
        public string $price,
        public ?DateTimeImmutable $deleted_at,
    ) {
    }
}

// The constructor gives the columns and builds the model; only the decimal is named.
$items = new Repository(
    connection: $db,
    mapping: Mapping::of(
        Item::class,
        table: 'items',
        types: ['price' => Types::DECIMAL],
        softDeleteColumn: 'deleted_at',
    ),
);

$db->transactional(static function () use ($items): void {
    $items->insertMany([
        ['sku' => 'TABLE', 'price' => '199.90'],
        ['sku' => 'CHAIR', 'price' => '49.90'],
        ['sku' => 'LAMP', 'price' => '29.90'],
    ], batchSize: 2);
});

$chair = $items->findOneBy(['sku' => 'CHAIR']);
assert($chair instanceof Item);
$items->update($chair->id, ['price' => '59.90']);
$items->delete($chair->id);

// The repository reads the active rows; another visibility starts a query of its own.
echo 'Active: ' . $items->count() . '; including deleted: '
    . $items->withVisibility(Visibility::All)->count() . PHP_EOL;

$export = $items->read()->iterateById(
    criteria: Filter::any(['price >=' => '100.00'], ['sku' => 'LAMP']),
    batchSize: 1,
);
foreach ($export as $item) {
    echo $item->id . ': ' . $item->sku . ' = ' . $item->price . PHP_EOL;
}

$items->restore($chair->id);
echo json_encode($items->rows(['id', 'sku'], orderBy: ['id' => 'ASC']), JSON_THROW_ON_ERROR) . PHP_EOL;

$cheapest = $items->page(new PageRequest(page: 1, perPage: 2, orderBy: ['price' => 'ASC']));
echo 'Cheapest ' . count($cheapest->items) . ' of ' . $cheapest->total . ': '
    . implode(', ', array_column($cheapest->items, 'sku')) . PHP_EOL;
$db->close();
