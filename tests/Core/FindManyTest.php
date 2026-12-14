<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Solo\Repository\Database;
use Solo\Repository\Load;
use Solo\Repository\Mapping;
use Solo\Repository\ReadQuery;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\BelongsToMany;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Relations\Relation;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\RecordsStatements;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;
use stdClass;
use Throwable;

final class FindManyTest extends SqliteTestCase
{
    use RecordsStatements;


    protected function setUp(): void
    {
        parent::setUp();
        foreach (
            [
                'CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL, deleted_at DATETIME)',
                'CREATE TABLE items (id INTEGER PRIMARY KEY, category_id INTEGER, sku TEXT NOT NULL, '
                    . 'deleted_at DATETIME, unmapped TEXT)',
                'CREATE TABLE item_translations (item_id INTEGER NOT NULL, locale TEXT NOT NULL, name TEXT, '
                    . 'PRIMARY KEY (item_id, locale))',
                'CREATE TABLE notes (id INTEGER PRIMARY KEY, item_id INTEGER NOT NULL, body TEXT NOT NULL)',
                'CREATE TABLE tags (id INTEGER PRIMARY KEY, slug TEXT NOT NULL)',
                'CREATE TABLE item_tags (item_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, '
                    . 'PRIMARY KEY (item_id, tag_id))',
                'CREATE TABLE codes (code TEXT PRIMARY KEY, label TEXT NOT NULL)',
                'CREATE TABLE handles (handle TEXT PRIMARY KEY COLLATE NOCASE, label TEXT NOT NULL)',
            ] as $sql
        ) {
            $this->connection->executeStatement($sql);
        }
        $this->seedRows('categories', ['id', 'name', 'deleted_at'], [
            [10, 'Tables', null], [20, 'Chairs', null], [30, 'Lamps', '2026-01-01 00:00:00'],
        ]);
        // Item 11 is soft-deleted; item 80 has no category and item 5 one that is soft-deleted.
        $this->seedRows('items', ['id', 'category_id', 'sku', 'deleted_at', 'unmapped'], [
            [-7, 10, 'sku--7', null, 'x'],
            [0, 20, 'sku-0', null, 'x'],
            [3, 10, 'sku-3', null, 'x'],
            [5, 30, 'sku-5', null, 'x'],
            [11, 10, 'sku-11', '2026-02-03 04:05:06', 'x'],
            [20, 20, 'sku-20', null, 'x'],
            [80, null, 'sku-80', null, 'x'],
        ]);
        $this->seedRows('item_translations', ['item_id', 'locale', 'name'], [
            [-7, 'en', 'Minus seven'], [0, 'en', 'Zero'], [3, 'en', 'Three'], [3, 'uk', 'Try'],
            [11, 'en', 'Eleven'], [20, 'en', 'Twenty'], [20, 'uk', 'Dvadtsiat'], [80, 'en', 'Eighty'],
        ]);
        $this->seedRows('notes', ['id', 'item_id', 'body'], [
            [1, 3, 'alpha'], [2, 3, 'bravo'], [3, 20, 'charlie'], [4, -7, 'delta'],
        ]);
        $this->seedRows('tags', ['id', 'slug'], [[101, 'red'], [102, 'blue']]);
        $this->seedRows('item_tags', ['item_id', 'tag_id'], [[3, 101], [3, 102], [20, 102]]);
        $this->seedRows('codes', ['code', 'label'], [
            ['abc', 'word'], ['7', 'seven'], ['007', 'agent'], ['-3', 'negative'], ['1.5', 'decimal'],
        ]);
        $this->seedRows('handles', ['handle', 'label'], [['Ada', 'first'], ['bob', 'second']]);
        $this->log->reset();
    }

    public function testReturnsTheEntitiesByIdFromOneStatementOfTheMappedColumns(): void
    {
        $found = $this->items()->findMany([3, 20]);

        self::assertSame([3, 20], array_keys($found));
        self::assertSame(
            ['id' => 3, 'category_id' => 10, 'sku' => 'sku-3', 'deleted_at' => null],
            (array) $found[3],
        );
        self::assertSame('sku-20', $found[20]->sku);
        self::assertCount(1, $this->log->queries);
        self::assertSame([[3, 20]], $this->boundValues());
        $sql = $this->log->queries[0]['sql'];
        self::assertStringContainsString('"br_base"."id" IN (?, ?)', $sql);
        self::assertStringNotContainsString('unmapped', $sql);
        self::assertStringNotContainsString('*', $sql);
        self::assertStringNotContainsString('LIMIT', $sql);
    }

    public function testAnIdWithoutAVisibleRowHasNoEntryAndARepeatedIdHasOne(): void
    {
        $hydrations = 0;
        $items = $this->items(hydrate: static function (array $row) use (&$hydrations): object {
            ++$hydrations;

            return (object) $row;
        });

        // 999 has no row, 11 a soft-deleted one; 3 is asked for three times, as an integer and as a string.
        $found = $items->findMany([3, 999, 3, 11, '3', 0]);

        self::assertSame([0, 3], array_keys($found));
        self::assertSame(['sku-0', 'sku-3'], array_column($found, 'sku'));
        self::assertSame(2, $hydrations);
        self::assertSame([[0, 3, 11, 999]], $this->boundValues());
    }

    public function testIdsWithoutAnyRowReturnNothingFromOneStatement(): void
    {
        self::assertSame([], $this->items()->findMany([998, 999, 11]));
        self::assertCount(1, $this->log->queries);
    }

    /** @param list<int|string> $ids */
    #[DataProvider('unorderedIds')]
    public function testIntegerKeysComeInAscendingOrderWhateverTheOrderOfTheIds(array $ids, ?int $parameterLimit): void
    {
        $found = $this->items($parameterLimit)->findMany($ids);

        self::assertSame([-7, 0, 3, 20, 80], array_keys($found));
        self::assertSame(['sku--7', 'sku-0', 'sku-3', 'sku-20', 'sku-80'], array_column($found, 'sku'));
    }

    public static function unorderedIds(): iterable
    {
        // As strings, "20" sorts before "3" and "-7" after nothing: the keys are compared as integers.
        yield 'descending' => [[80, 20, 3, 0, -7], null];
        yield 'shuffled' => [[3, 80, -7, 20, 0], null];
        yield 'strings' => [['20', '3', '80', '-7', '0'], null];
        yield 'mixed forms with repeats' => [[20, '3', 80, '20', -7, 3, '0'], null];
        yield 'across statements of two keys' => [[80, 20, 3, 0, -7], 2];
        yield 'across statements of one key' => [['3', 80, -7, '20', 0], 1];
    }

    public function testAnEmptyListReturnsNothingWithoutSql(): void
    {
        self::assertSame([], $this->items()->findMany([]));
        self::assertSame([], $this->items()->with(['category', 'notes'])->findMany([]));
        self::assertSame([], $this->items(translated: true)->withLocale('uk', 'en')->findMany([]));
        self::assertSame([], $this->items()->withVisibility(Visibility::All)->findMany([]));
        $limited = $this->items(1, translated: true)->withLocale('uk', 'en');
        self::assertSame([], $limited->findMany([]));
        self::assertSame([], $limited->where(['id >' => 0])->findMany([]));
        self::assertSame([], $this->log->queries);
    }

    #[DataProvider('relationsThatCannotLoad')]
    public function testAnEmptyListStillValidatesTheRelationsOfTheRead(
        string $relation,
        string $class,
        string $message,
    ): void {
        $read = $this->items()->with([$relation]);

        foreach ([[], [3]] as $ids) {
            try {
                $read->findMany($ids);
                self::fail('The relation cannot be loaded.');
            } catch (Throwable $exception) {
                self::assertSame($class, $exception::class);
                self::assertSame($message, $exception->getMessage());
                self::assertSame([], $this->log->queries);
            }
        }
    }

    public static function relationsThatCannotLoad(): iterable
    {
        yield 'unknown relation' => [
            'categry',
            InvalidArgumentException::class,
            'Unknown mapped relation "categry" of "items"; did you mean "category"?',
        ];
        yield 'relation without an assign callback' => [
            'unassigned',
            LogicException::class,
            'Relation "unassigned" has no assign callback to load into.',
        ];
        yield 'unknown nested relation' => [
            'category.parent',
            InvalidArgumentException::class,
            'Unknown mapped relation "parent" of "categories".',
        ];
    }

    #[DataProvider('parameterLimits')]
    public function testMoreIdsThanFitOneStatementAreReadInSeveralAndAllReturned(int $limit, int $statements): void
    {
        // Eight distinct IDs: six active rows, a soft-deleted one and one without a row.
        $found = $this->items($limit)->findMany([80, 3, 5, -7, 999, 20, 0, 11, 3]);

        self::assertSame([-7, 0, 3, 5, 20, 80], array_keys($found));
        self::assertSame(
            ['sku--7', 'sku-0', 'sku-3', 'sku-5', 'sku-20', 'sku-80'],
            array_column($found, 'sku'),
        );
        self::assertCount($statements, $this->log->queries);
        foreach ($this->boundValues() as $values) {
            self::assertLessThanOrEqual($limit, count($values));
        }
        // Every key is bound once, in ascending order across the statements.
        self::assertSame([-7, 0, 3, 5, 11, 20, 80, 999], array_merge(...$this->boundValues()));
    }

    public static function parameterLimits(): iterable
    {
        yield 'one key a statement' => [1, 8];
        yield 'two keys a statement' => [2, 4];
        yield 'three keys a statement' => [3, 3];
        yield 'five keys a statement' => [5, 2];
        yield 'seven keys a statement' => [7, 2];
        yield 'all keys in one statement' => [8, 1];
        yield 'room to spare' => [900, 1];
    }

    public function testEachStatementOfASplitReadBindsAFullChunkOfKeys(): void
    {
        $this->items(3)->findMany([80, 3, 5, -7, 999, 20, 0, 11]);

        self::assertSame([[-7, 0, 3], [5, 11, 20], [80, 999]], $this->boundValues());
        foreach ($this->log->statements() as $sql) {
            self::assertStringContainsString('ORDER BY "br_base"."id" ASC', $sql);
        }
    }

    public function testTheLocaleAStatementBindsLeavesLessRoomForItsKeys(): void
    {
        $items = $this->items(3, translated: true);

        // The default locale takes one of the three parameters of a statement.
        $found = $items->findMany([20, 3, 0, 80, -7]);
        self::assertSame([-7, 0, 3, 20, 80], array_keys($found));
        self::assertSame([['en', -7, 0], ['en', 3, 20], ['en', 80]], $this->boundValues());

        // A locale with a fallback takes two.
        $this->log->reset();
        $found = $items->withLocale('uk', 'en')->findMany([20, 3, 0]);
        self::assertSame([0 => 'Zero', 3 => 'Try', 20 => 'Dvadtsiat'], array_column($found, 'name', 'id'));
        self::assertSame([['uk', 'en', 0], ['uk', 'en', 3], ['uk', 'en', 20]], $this->boundValues());
    }

    public function testAStatementReadsAtMostFiveThousandKeys(): void
    {
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform());

        // PostgreSQL takes 65535 parameters; the cap keeps the IN list one the planner still uses an index for.
        $found = (new Repository(Database::fromDbal($connection), self::itemMapping()))->findMany(range(5001, 1, -1));

        self::assertSame([], $found);
        self::assertSame([[range(1, 5000)], [[5001]]], array_column($statements->getArrayCopy(), 1));
        self::assertSame(
            [[ArrayParameterType::INTEGER], [ArrayParameterType::INTEGER]],
            array_column($statements->getArrayCopy(), 2),
        );
    }

    public function testALockingReadLocksTheRowsOfEveryStatementInAscendingKeyOrder(): void
    {
        $rows = [
            [['id' => 1, 'category_id' => null, 'sku' => 'a', 'deleted_at' => null]],
            [['id' => 3, 'category_id' => null, 'sku' => 'c', 'deleted_at' => null]],
        ];
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform(), $rows);

        $found = (new Repository(Database::fromDbal($connection, parameterLimit: 2), self::itemMapping()))->forUpdate()->findMany([3, 1, 2]);

        self::assertSame([1 => 'a', 3 => 'c'], array_column($found, 'sku', 'id'));
        self::assertSame([[[1, 2]], [[3]]], array_column($statements->getArrayCopy(), 1));
        foreach (array_column($statements->getArrayCopy(), 0) as $sql) {
            self::assertStringEndsWith(' ORDER BY "br_base"."id" ASC FOR UPDATE OF "br_base"', $sql);
        }
    }

    /** @param list<int|string> $ids */
    #[DataProvider('idsOfALockingRead')]
    public function testALockingReadNeedsATransactionEvenForNoIds(array $ids, array $expected): void
    {
        $read = $this->items()->forUpdate();

        try {
            $read->findMany($ids);
            self::fail('A row lock outside a transaction would end with its statement.');
        } catch (LogicException $exception) {
            self::assertSame('Row locks require an active transaction.', $exception->getMessage());
            self::assertSame([], $this->log->queries);
        }

        $this->connection->beginTransaction();
        try {
            self::assertSame($expected, array_keys($read->findMany($ids)));
        } finally {
            $this->connection->rollBack();
        }
        self::assertCount($ids === [] ? 0 : 1, $this->log->queries);
    }

    public static function idsOfALockingRead(): iterable
    {
        yield 'no IDs' => [[], []];
        yield 'IDs' => [[20, 3, 11], [3, 20]];
    }

    public function testRelationsOfEveryKindAreLoadedIntoTheEntities(): void
    {
        $found = $this->items()->with(['category', 'notes', 'tags'])->findMany([80, 3, 20, -7, 999]);

        self::assertSame([-7, 3, 20, 80], array_keys($found));
        self::assertSame('Tables', $found[-7]->category->name);
        self::assertSame('Tables', $found[3]->category->name);
        self::assertSame('Chairs', $found[20]->category->name);
        self::assertNull($found[80]->category);
        self::assertSame(['delta'], array_column($found[-7]->notes, 'body'));
        self::assertSame(['alpha', 'bravo'], array_column($found[3]->notes, 'body'));
        self::assertSame(['charlie'], array_column($found[20]->notes, 'body'));
        self::assertSame([], $found[80]->notes);
        self::assertSame([], $found[-7]->tags);
        self::assertSame(['red', 'blue'], array_column($found[3]->tags, 'slug'));
        self::assertSame(['blue'], array_column($found[20]->tags, 'slug'));
        self::assertSame([], $found[80]->tags);

        // One statement for the items, one for each direct relation and two for the pivot relation.
        self::assertCount(5, $this->log->queries);
        self::assertStringContainsString('FROM "items"', $this->log->queries[0]['sql']);
        self::assertStringContainsString('FROM "categories"', $this->log->queries[1]['sql']);
        self::assertStringContainsString('FROM "notes"', $this->log->queries[2]['sql']);
        self::assertStringContainsString('FROM "item_tags"', $this->log->queries[3]['sql']);
        self::assertStringContainsString('FROM "tags"', $this->log->queries[4]['sql']);
    }

    /** @param list<int> $ids */
    #[DataProvider('idsWithRelations')]
    public function testTheNumberOfRelationStatementsDoesNotGrowWithTheNumberOfRecords(array $ids): void
    {
        $found = $this->items()->with(['category', 'notes', 'tags'])->findMany($ids);

        self::assertCount(count($ids), $found);
        self::assertCount(5, $this->log->queries);
    }

    public static function idsWithRelations(): iterable
    {
        yield 'one record' => [[3]];
        yield 'two records' => [[3, 20]];
        yield 'every active record' => [[-7, 0, 3, 5, 20, 80]];
    }

    public function testABelongsToRelationIsLoadedOnceForTheRecordsOfAllStatements(): void
    {
        $hydrations = 0;
        $categories = new Mapping(
            table: 'categories',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING],
            hydrate: static function (array $row) use (&$hydrations): object {
                ++$hydrations;

                return (object) $row;
            },
        );
        $items = new Repository(Database::fromDbal($this->connection, parameterLimit: 2), self::itemMapping(relations: [
            'category' => new BelongsTo(static fn(): Mapping => $categories, 'category_id', self::assign('category')),
        ]));

        // Two statements of two items each, and each statement has an item of either category.
        $found = $items->with(['category'])->findMany([-7, 0, 3, 20]);

        self::assertSame([[-7, 0], [3, 20], [10, 20]], $this->boundValues());
        self::assertSame(
            [-7 => 'Tables', 0 => 'Chairs', 3 => 'Tables', 20 => 'Chairs'],
            array_map(static fn(object $item): string => $item->category->name, $found),
        );
        // Loaded once for all four records, a category is one object for its items of both statements.
        self::assertSame(2, $hydrations);
        self::assertSame($found[-7]->category, $found[3]->category);
        self::assertSame($found[0]->category, $found[20]->category);
    }

    public function testAHasManyRelationIsLoadedInOneBatchWhenItsKeysFitOneStatement(): void
    {
        // With the default locale bound, a statement of five parameters reads four items, while the
        // keys of the untranslated notes of all five items fit one statement of their own.
        $items = $this->items(5, translated: true);

        $found = $items->with(['notes'])->findMany([-7, 0, 3, 20, 80]);

        self::assertSame(
            [-7 => ['delta'], 0 => [], 3 => ['alpha', 'bravo'], 20 => ['charlie'], 80 => []],
            array_map(static fn(object $item): array => array_column($item->notes, 'body'), $found),
        );
        self::assertSame([['en', -7, 0, 3, 20], ['en', 80], [-7, 0, 3, 20, 80]], $this->boundValues());
    }

    public function testRelationKeysBeyondTheParameterLimitAreSplitByTheLimitNotByTheItemStatements(): void
    {
        $found = $this->items(2)->with(['notes'])->findMany([-7, 0, 3, 5, 20]);

        self::assertSame(
            [-7 => ['delta'], 0 => [], 3 => ['alpha', 'bravo'], 5 => [], 20 => ['charlie']],
            array_map(static fn(object $item): array => array_column($item->notes, 'body'), $found),
        );
        // Three statements read the five items and three more their notes: the keys of the notes are the
        // five item IDs again, which the same limit splits the same way.
        self::assertSame([[-7, 0], [3, 5], [20], [-7, 0], [3, 5], [20]], $this->boundValues());
        self::assertSame(
            ['items', 'items', 'items', 'notes', 'notes', 'notes'],
            array_map(
                static fn(string $sql): string => str_contains($sql, 'FROM "notes"') ? 'notes' : 'items',
                $this->log->statements(),
            ),
        );
    }

    public function testALoadAppliesItsCriteriaOrderAndVisibility(): void
    {
        $found = $this->items()->with([
            new Load('notes', ['body !=' => 'alpha'], ['body' => 'DESC']),
            new Load('category', visibility: Visibility::All),
        ])->findMany([3, 5, 20]);

        self::assertSame(
            [3 => ['bravo'], 5 => [], 20 => ['charlie']],
            array_map(static fn(object $item): array => array_column($item->notes, 'body'), $found),
        );
        self::assertSame('Lamps', $found[5]->category->name);

        // Without the load of every row, the soft-deleted category of item 5 is not visible.
        self::assertNull($this->items()->with(['category'])->findMany([5])[5]->category);
    }

    public function testTheResultHoldsTheEntitiesTheAssignCallbackReturned(): void
    {
        $items = new Repository($this->db, self::itemMapping(relations: [
            'notes' => new HasMany(
                static fn(): Mapping => self::noteMapping(),
                'item_id',
                static function (object $item, array $notes): object {
                    $copy = clone $item;
                    $copy->notes = $notes;

                    return $copy;
                },
                ['id' => 'ASC'],
            ),
        ]));

        $found = $items->with(['notes'])->findMany([20, 3]);

        self::assertSame([3, 20], array_keys($found));
        self::assertSame(['alpha', 'bravo'], array_column($found[3]->notes, 'body'));
        self::assertSame(['charlie'], array_column($found[20]->notes, 'body'));
    }

    public function testKeysAreTheRowsPrimaryKeysNotValuesOfTheModels(): void
    {
        $items = $this->items(hydrate: static fn(array $row): object => new class ($row['sku']) {
            public int $id = 1;

            public function __construct(public readonly string $sku)
            {
            }
        });

        $found = $items->findMany([20, -7]);

        self::assertSame([-7, 20], array_keys($found));
        self::assertSame('sku--7', $found[-7]->sku);
        self::assertSame('sku-20', $found[20]->sku);
    }

    public function testWithLocaleReadsTheTranslatedFields(): void
    {
        $items = $this->items(translated: true);

        self::assertSame(
            [3 => 'Three', 80 => 'Eighty'],
            array_column($items->findMany([80, 3]), 'name', 'id'),
        );
        self::assertSame(
            [3 => 'Try', 80 => null],
            array_column($items->withLocale('uk')->findMany([80, 3]), 'name', 'id'),
        );
        self::assertSame(
            [3 => 'Try', 80 => 'Eighty'],
            array_column($items->withLocale('uk', 'en')->findMany([80, 3]), 'name', 'id'),
        );
        self::assertSame([['en', 3, 80], ['uk', 3, 80], ['uk', 'en', 3, 80]], $this->boundValues());
    }

    public function testWithoutALocaleTranslatedFieldsAreNullAndNoTranslationIsJoined(): void
    {
        $items = new Repository($this->db, self::itemMapping(translated: true, defaultLocale: null));

        self::assertSame([3 => null, 80 => null], array_column($items->findMany([80, 3]), 'name', 'id'));
        self::assertStringNotContainsString('item_translations', $this->log->queries[0]['sql']);
        self::assertSame([[3, 80]], $this->boundValues());
    }

    /** @param list<int> $expected */
    #[DataProvider('visibilities')]
    public function testWithVisibilityChoosesTheRowsTheReadSees(Visibility $visibility, array $expected): void
    {
        $found = $this->items()->withVisibility($visibility)->findMany([999, 20, 11, 3]);

        self::assertSame($expected, array_keys($found));
        self::assertSame($expected, array_column($found, 'id'));
        self::assertCount(1, $this->log->queries);
    }

    public static function visibilities(): iterable
    {
        yield 'active' => [Visibility::Active, [3, 20]];
        yield 'all' => [Visibility::All, [3, 11, 20]];
        yield 'deleted' => [Visibility::Deleted, [11]];
    }

    public function testAStringKeyThatIsACanonicalIntegerIsAnIntegerArrayKey(): void
    {
        $found = $this->codes()->findMany(['abc', '7', '007', '-3', '1.5', 'missing']);

        // "7" and "-3" are integer keys, as PHP has it; "007" and "1.5" are not canonical integers.
        // The keys of one statement come in the order of the database: bytewise for this column.
        self::assertSame([-3, '007', '1.5', 7, 'abc'], array_keys($found));
        self::assertSame('seven', $found[7]->label);
        self::assertSame('7', $found[7]->code);
        self::assertSame('agent', $found['007']->label);
        self::assertSame('007', $found['007']->code);
        self::assertSame('-3', $found[-3]->code);
        self::assertSame('decimal', $found['1.5']->label);
        self::assertSame('word', $found['abc']->label);
        self::assertCount(1, $this->log->queries);
    }

    public function testAnIntegerIdOfAStringKeyIsItsDecimalString(): void
    {
        $found = $this->codes()->findMany([7, '7', -3]);

        self::assertSame([-3, 7], array_keys($found));
        self::assertSame(['-3', '7'], array_column($found, 'code'));
        // The integer 7 and the string "7" are one ID, bound once as a string; "007" is another, not asked for.
        self::assertCount(1, $this->log->queries);
        $bound = $this->boundValues()[0];
        sort($bound, SORT_STRING);
        self::assertSame(['-3', '7'], $bound);
    }

    public function testStringKeysBeyondOneStatementAreAllReturned(): void
    {
        $found = $this->codes(2)->findMany(['abc', '7', '007', '-3', '1.5', 'missing']);

        self::assertCount(3, $this->log->queries);
        foreach ($this->boundValues() as $values) {
            self::assertCount(2, $values);
        }
        $bound = array_merge(...$this->boundValues());
        sort($bound, SORT_STRING);
        self::assertSame(['-3', '007', '1.5', '7', 'abc', 'missing'], $bound);
        // The order across statements is that of the database within each, so the entries are looked up by key.
        self::assertCount(5, $found);
        $labels = [-3 => 'negative', '007' => 'agent', '1.5' => 'decimal', 7 => 'seven', 'abc' => 'word'];
        foreach ($labels as $key => $label) {
            self::assertContains($key, array_keys($found));
            self::assertSame($label, $found[$key]->label);
        }
    }

    public function testRepeatedRowAcrossBatchesHydratesAndLoadsOnlyOnce(): void
    {
        $this->connection->executeStatement('ALTER TABLE handles ADD COLUMN category_id INTEGER DEFAULT 10');
        $hydrations = 0;
        $handles = new Repository(Database::fromDbal($this->connection, parameterLimit: 1), new Mapping(
            table: 'handles',
            columns: ['handle' => Types::STRING, 'category_id' => Types::INTEGER],
            hydrate: static function (array $row) use (&$hydrations): object {
                ++$hydrations;

                return (object) $row;
            },
            primaryKey: 'handle',
            generatedId: false,
            relations: ['category' => self::itemMapping()->relation('category')],
        ));

        $found = $handles->with(['category'])->findMany(['ADA', 'ada']);

        self::assertSame(['Ada'], array_keys($found));
        self::assertSame('Tables', $found['Ada']->category->name);
        self::assertSame(1, $hydrations);
    }

    public function testAnEntryIsKeyedByTheKeyOfItsRowWhateverFormOfItTheCollationMatched(): void
    {
        $handles = new Repository($this->db, new Mapping(
            table: 'handles',
            columns: ['handle' => Types::STRING, 'label' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
            primaryKey: 'handle',
            generatedId: false,
        ));

        // The column compares without case, so both spellings name the row stored as "Ada".
        $found = $handles->findMany(['ADA', 'ada', 'BOB']);

        self::assertSame(['Ada', 'bob'], array_keys($found));
        self::assertSame('first', $found['Ada']->label);
        self::assertSame('second', $found['bob']->label);
    }

    #[DataProvider('invalidIds')]
    public function testIdsTheKeyRejectsAreRejectedBeforeSqlAsTheOtherReadsByIdRejectThem(
        array $ids,
        string $message,
    ): void {
        $items = $this->items();

        foreach ([$items, $items->with(['category']), $items->withVisibility(Visibility::All)] as $read) {
            self::assertSame($message, self::rejection(static fn(): array => $read->findMany($ids)));
        }
        // The locking of rows by ID takes the same list and gives the same answer.
        $this->connection->beginTransaction();
        try {
            self::assertSame($message, self::rejection(static fn() => $items->lockForUpdate($ids)));
        } finally {
            $this->connection->rollBack();
        }
        // A list of one ID is rejected as find() rejects that ID.
        if (count($ids) === 1 && (is_int($ids[0] ?? null) || is_string($ids[0] ?? null))) {
            self::assertSame($message, self::rejection(static fn(): ?object => $items->find($ids[0])));
        }
        self::assertSame([], $this->log->queries);
    }

    public static function invalidIds(): iterable
    {
        $list = 'IDs must be a list.';
        $scalar = 'IDs must be integers or strings.';
        $canonical = 'An integer primary key requires a canonical decimal ID.';

        yield 'associative' => [['first' => 3], $list];
        yield 'list with a gap' => [[1 => 3, 2 => 20], $list];
        yield 'null' => [[null], $scalar];
        yield 'float' => [[3.0], $scalar];
        yield 'boolean' => [[true], $scalar];
        yield 'nested list' => [[[3]], $scalar];
        yield 'object' => [[new stdClass()], $scalar];
        yield 'leading zeros' => [['007'], $canonical];
        yield 'decimal string' => [['3.0'], $canonical];
        yield 'plus sign' => [['+3'], $canonical];
        yield 'whitespace' => [[' 3'], $canonical];
        yield 'empty string' => [[''], $canonical];
        yield 'word' => [['three'], $canonical];
        yield 'negative zero' => [['-0'], $canonical];
        yield 'beyond the integer range' => [
            ['99999999999999999999'],
            'The primary key ID is outside the PHP integer range.',
        ];
        yield 'one invalid ID among valid ones' => [[3, 20, '007', 80], $canonical];
        yield 'null after valid IDs' => [[3, null], $scalar];
    }

    public function testAnEmptyIdOfAStringKeyIsRejectedBeforeSql(): void
    {
        $codes = $this->codes();

        $message = self::rejection(static fn(): array => $codes->findMany(['abc', '']));

        self::assertSame('A string primary key requires a non-empty ID.', $message);
        self::assertSame($message, self::rejection(static fn(): ?object => $codes->find('')));
        self::assertSame([], $this->log->queries);
    }

    /** @param list<int|string> $ids */
    #[DataProvider('readsThatCannotAnswer')]
    public function testAMappingWithoutAPrimaryKeyCannotFindMany(Closure $read, array $ids): void
    {
        $items = new Repository($this->db, self::itemMapping(primaryKey: null));

        try {
            $read($items)->findMany($ids);
            self::fail('Rows of a mapping without a primary key are not addressed by ID.');
        } catch (LogicException $exception) {
            self::assertSame(LogicException::class, $exception::class);
            self::assertSame('findMany() requires a primary key; mapping "items" has none.', $exception->getMessage());
            self::assertSame([], $this->log->queries);
        }
    }

    /** @param list<int|string> $ids */
    #[DataProvider('readsThatCannotAnswer')]
    public function testAMappingWithoutAHydratorCannotFindMany(Closure $read, array $ids): void
    {
        $items = new Repository($this->db, self::itemMapping(hydrate: false));

        try {
            $read($items)->findMany($ids);
            self::fail('A mapping without a hydrator builds no entities.');
        } catch (LogicException $exception) {
            self::assertSame(LogicException::class, $exception::class);
            self::assertSame(
                'Reading entities requires a hydrator; mapping "items" has none.',
                $exception->getMessage(),
            );
            self::assertSame([], $this->log->queries);
        }
    }

    public static function readsThatCannotAnswer(): iterable
    {
        yield 'IDs' => [static fn(Repository $items): ReadQuery => $items, [3, 20]];
        yield 'no IDs' => [static fn(Repository $items): ReadQuery => $items, []];
        yield 'scoped read' => [static fn(Repository $items): ReadQuery => $items->where(['id' => 3]), [3]];
    }

    /** The message of the InvalidArgumentException the call must throw. */
    private static function rejection(Closure $call): string
    {
        try {
            $call();
        } catch (InvalidArgumentException $exception) {
            self::assertSame(InvalidArgumentException::class, $exception::class);

            return $exception->getMessage();
        }

        self::fail('The IDs must be rejected.');
    }

    /**
     * The values each logged statement bound, in the order of its placeholders.
     *
     * @return list<list<mixed>>
     */
    private function boundValues(): array
    {
        return array_map(
            static fn(array $query): array => array_values($query['params']),
            $this->log->queries,
        );
    }

    private function items(?int $parameterLimit = null, bool $translated = false, ?Closure $hydrate = null): Repository
    {
        return new Repository(
            Database::fromDbal($this->connection, parameterLimit: $parameterLimit),
            self::itemMapping(translated: $translated, hydrate: $hydrate),
        );
    }

    private function codes(?int $parameterLimit = null): Repository
    {
        return new Repository(Database::fromDbal($this->connection, parameterLimit: $parameterLimit), new Mapping(
            table: 'codes',
            columns: ['code' => Types::STRING, 'label' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
            primaryKey: 'code',
            generatedId: false,
        ));
    }

    /**
     * @param Closure|false|null $hydrate FALSE for a mapping without a hydrator.
     * @param array<string, Relation>|null $relations
     */
    private static function itemMapping(
        bool $translated = false,
        Closure|false|null $hydrate = null,
        ?string $primaryKey = 'id',
        ?string $defaultLocale = 'en',
        ?array $relations = null,
    ): Mapping {
        $model = static fn(array $row): object => (object) $row;
        $categories = new Mapping(
            table: 'categories',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING, 'deleted_at' => Types::DATETIME_IMMUTABLE],
            hydrate: $model,
            softDeleteColumn: 'deleted_at',
        );
        $tags = new Mapping(
            table: 'tags',
            columns: ['id' => Types::INTEGER, 'slug' => Types::STRING],
            hydrate: $model,
        );

        return new Mapping(
            table: 'items',
            columns: [
                'id' => Types::INTEGER,
                'category_id' => Types::INTEGER,
                'sku' => Types::STRING,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: $hydrate === false ? null : ($hydrate ?? $model),
            primaryKey: $primaryKey,
            generatedId: $primaryKey !== null,
            softDeleteColumn: 'deleted_at',
            translations: $translated
                ? new Translations('item_translations', 'item_id', ['name'], $defaultLocale)
                : null,
            relations: $relations ?? ($primaryKey === null ? [] : [
                'category' => new BelongsTo(
                    static fn(): Mapping => $categories,
                    'category_id',
                    self::assign('category'),
                ),
                'unassigned' => new BelongsTo(static fn(): Mapping => $categories, 'category_id'),
                'notes' => new HasMany(
                    static fn(): Mapping => self::noteMapping(),
                    'item_id',
                    self::assign('notes'),
                    ['id' => 'ASC'],
                ),
                'tags' => new BelongsToMany(
                    static fn(): Mapping => $tags,
                    'item_tags',
                    'item_id',
                    'tag_id',
                    self::assign('tags'),
                    ['id' => 'ASC'],
                ),
            ]),
        );
    }

    private static function noteMapping(): Mapping
    {
        return new Mapping(
            table: 'notes',
            columns: ['id' => Types::INTEGER, 'item_id' => Types::INTEGER, 'body' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
        );
    }

    private static function assign(string $name): Closure
    {
        return static function (object $owner, mixed $related) use ($name): object {
            $owner->{$name} = $related;

            return $owner;
        };
    }
}
