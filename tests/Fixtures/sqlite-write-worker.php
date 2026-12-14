<?php

declare(strict_types=1);

/*
 * Runs one write on a SQLite file from a process of its own, for SqliteConcurrencyTest.
 * Prints "write" right before the first writing statement is sent, then "done" or the failure.
 *
 * Arguments: the database path, the operation, and 1 to run it inside an outer transaction.
 */

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Types\Types;
use Solo\Repository\Database;
use Solo\Repository\Mapping;
use Solo\Repository\Relations\BelongsToMany;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\QueryLog;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $path, $operation, $outer] = $argv;

$log = new QueryLog();
$db = Database::fromDbal(DriverManager::getConnection(
    ['driver' => 'pdo_sqlite', 'path' => $path],
    (new Configuration())->setMiddlewares([new Middleware($log)]),
));
$db->execute('PRAGMA busy_timeout = 10000');
$hydrate = static fn(array $row): object => (object) $row;
$relation = static fn(string $tags, string $pivot, string $type): BelongsToMany => new BelongsToMany(
    new Mapping($tags, ['id' => $type], $hydrate, generatedId: false),
    $pivot,
    'item_id',
    'tag_id',
);
$items = new Repository($db, new Mapping(
    'items',
    ['id' => Types::INTEGER, 'amount' => Types::INTEGER],
    $hydrate,
    relations: [
        'tags' => $relation('tags', 'item_tag', Types::INTEGER),
        'labels' => $relation('labels', 'item_label', Types::STRING),
    ],
));
$write = match ($operation) {
    'updateAndFetch' => static fn() => $items->updateAndFetch(1, ['amount' => 11]),
    'attach' => static fn() => $items->links('tags')->attach(1, [1, 2]),
    'attach by string keys' => static fn() => $items->links('labels')->attach(1, ['a', 'b']),
    'sync' => static fn() => $items->links('tags')->sync(1, [2, 3]),
    'detach' => static fn() => $items->links('tags')->detach(1, [1]),
};
$log->beforeStatement = static function (string $sql) use ($log): void {
    if (preg_match('/^(INSERT|UPDATE|DELETE)\b/', $sql) === 1) {
        $log->beforeStatement = null;
        echo "write\n";
    }
};

try {
    $outer === '1' ? $db->transaction($write) : $write();
    echo 'done';
} catch (Throwable $e) {
    echo $e::class, ': ', $e->getMessage();
}
