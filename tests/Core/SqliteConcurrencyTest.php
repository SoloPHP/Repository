<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Database;

/**
 * SQLite applies its busy timeout only to a transaction that has not read yet. A write that reads
 * first would fail at once while another connection writes to the same file.
 */
final class SqliteConcurrencyTest extends TestCase
{
    private const string WORKER = __DIR__ . '/../Fixtures/sqlite-write-worker.php';

    private string $path;
    private Database $writer;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'repo-concurrency-');
        $this->writer = Database::connect(['driver' => 'sqlite', 'path' => $this->path]);
    }

    protected function tearDown(): void
    {
        $this->writer->dbal()->close();
        foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
            if (is_file($this->path . $suffix)) {
                unlink($this->path . $suffix);
            }
        }
    }

    /** @param list<int|string> $expected */
    #[DataProvider('writes')]
    public function testWritesWaitForAnotherWriterOfTheSameFile(
        string $operation,
        string $select,
        array $expected,
        string $journal,
        bool $outer,
    ): void {
        self::assertSame($journal, $this->writer->fetchValue('PRAGMA journal_mode = ' . $journal));
        foreach (
            [
                'CREATE TABLE items (id INTEGER PRIMARY KEY, amount INTEGER NOT NULL)',
                'CREATE TABLE tags (id INTEGER PRIMARY KEY)',
                'CREATE TABLE labels (id TEXT PRIMARY KEY)',
                'CREATE TABLE item_tag (item_id INTEGER, tag_id INTEGER, PRIMARY KEY (item_id, tag_id))',
                'CREATE TABLE item_label (item_id INTEGER, tag_id TEXT, PRIMARY KEY (item_id, tag_id))',
                'INSERT INTO items VALUES (1, 10), (2, 20)',
                'INSERT INTO tags VALUES (1), (2), (3)',
                "INSERT INTO labels VALUES ('a'), ('b')",
                'INSERT INTO item_tag VALUES (1, 1), (2, 1)',
                "INSERT INTO item_label VALUES (1, 'a')",
            ] as $sql
        ) {
            $this->writer->execute($sql);
        }

        // Hold the write lock of the file until the other process is at its first write.
        $this->writer->execute('BEGIN IMMEDIATE');
        $this->writer->execute('UPDATE items SET amount = 21 WHERE id = 2');
        $worker = proc_open(
            [PHP_BINARY, self::WORKER, $this->path, $operation, $outer ? '1' : '0'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        self::assertIsResource($worker);
        $started = fgets($pipes[1]);
        usleep(50_000);
        $this->writer->execute('COMMIT');
        $result = stream_get_contents($pipes[1]);
        proc_close($worker);

        self::assertSame(["write\n", 'done'], [$started, $result]);
        self::assertSame($expected, $this->writer->fetchColumn($select));
        self::assertSame(21, $this->writer->fetchValue('SELECT amount FROM items WHERE id = 2'));
    }

    public static function writes(): iterable
    {
        $links = 'SELECT tag_id FROM item_tag WHERE item_id = 1 ORDER BY tag_id';
        $writes = [
            'updateAndFetch' => ['SELECT amount FROM items WHERE id = 1', [11]],
            'attach' => [$links, [1, 2]],
            'attach by string keys' => ['SELECT tag_id FROM item_label WHERE item_id = 1 ORDER BY tag_id', ['a', 'b']],
            'sync' => [$links, [2, 3]],
            'detach' => [$links, []],
        ];
        foreach ($writes as $operation => [$select, $expected]) {
            foreach (['delete', 'wal'] as $journal) {
                yield "$operation, $journal" => [$operation, $select, $expected, $journal, false];
                yield "$operation, $journal, in an outer transaction" => [
                    $operation, $select, $expected, $journal, true,
                ];
            }
        }
    }
}
