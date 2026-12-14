<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Solo\Repository\Database;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\ReadQuery;
use Solo\Repository\RecordNotFoundException;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Core\Fixtures\Note;
use Solo\Repository\Tests\Core\Fixtures\QueryNoteRepository;
use Solo\Repository\Tests\Fixtures\RecordsStatements;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;

final class RepositoryReadsTest extends SqliteTestCase
{
    use RecordsStatements;

    // The active items as the default read hydrates them: no relation, the title of the default locale.
    private const array BRAVO = [
        'id' => 1, 'category_id' => 10, 'name' => 'bravo', 'deleted_at' => null, 'title' => 'One',
    ];
    private const array ALPHA = [
        'id' => 2, 'category_id' => 10, 'name' => 'alpha', 'deleted_at' => null, 'title' => 'Two',
    ];
    private const array DELTA = [
        'id' => 4, 'category_id' => 20, 'name' => 'delta', 'deleted_at' => null, 'title' => null,
    ];

    private Repository $items;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (
            [
                'CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
                'CREATE TABLE items (id INTEGER PRIMARY KEY, category_id INTEGER, name TEXT NOT NULL, '
                    . 'deleted_at DATETIME)',
                'CREATE TABLE item_translations (item_id INTEGER NOT NULL, locale TEXT NOT NULL, title TEXT, '
                    . 'PRIMARY KEY (item_id, locale))',
                'CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, '
                    . 'done INTEGER NOT NULL DEFAULT 0)',
            ] as $sql
        ) {
            $this->connection->executeStatement($sql);
        }
        $this->seedRows('categories', ['id', 'name'], [[10, 'Tables'], [20, 'Chairs']]);
        // Item 3 is soft-deleted; item 4 has no English title.
        $this->seedRows('items', ['id', 'category_id', 'name', 'deleted_at'], [
            [1, 10, 'bravo', null],
            [2, 10, 'alpha', null],
            [3, 20, 'charlie', '2026-01-01 00:00:00'],
            [4, 20, 'delta', null],
        ]);
        $this->seedRows('item_translations', ['item_id', 'locale', 'title'], [
            [1, 'en', 'One'], [1, 'uk', 'Odyn'], [2, 'en', 'Two'], [3, 'en', 'Three'], [4, 'uk', 'Chotyry'],
        ]);
        $this->items = new Repository($this->db, self::mapping());
        $this->log->reset();
    }

    public function testEmptyWherePreservesResultsAndSql(): void
    {
        $direct = $this->items->all(orderBy: ['id' => 'ASC']);
        $queries = $this->log->queries;
        $this->log->reset();

        self::assertSame([1, 2, 4], array_column($direct, 'id'));
        self::assertEquals($direct, $this->items->where([])->all(orderBy: ['id' => 'ASC']));
        self::assertSame($queries, $this->log->queries);
    }

    public function testEmptyWhereStillValidatesLaterConditions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->items->where([])->where(['nme' => 'unknown'])->count();
    }

    public function testDirectReadsSeeOnlyTheActiveRowsOfASoftDeleteMapping(): void
    {
        // The row is there for a read of every row, so the direct reads leave it out by their visibility.
        self::assertSame('charlie', $this->items->where([])->withVisibility(Visibility::All)->find(3)?->name);

        self::assertNull($this->items->find(3));
        self::assertSame([], $this->items->findMany([3]));
        self::assertNull($this->items->where(['id' => 3])->first());
        self::assertSame([1, 2, 4], array_column($this->items->all(['id' => 'ASC']), 'id'));
        self::assertSame(3, $this->items->page(new PageRequest(1, 1))->total);
        self::assertFalse($this->items->where(['id' => 3])->exists());
        self::assertSame(0, $this->items->where(['id' => 3])->count());
        self::assertSame([], $this->items->where(['id' => 3])->rows(['id']));
        self::assertSame([1, 2, 4], $this->items->pluck('id', ['id' => 'ASC']));
        self::assertNull($this->items->where(['id' => 3])->value('name'));

        $this->expectExceptionObject(new RecordNotFoundException('items', 3));
        $this->items->findOrFail(3);
    }

    public function testDirectReadsReadTheDefaultLocaleAndLoadNoRelations(): void
    {
        $item = $this->items->find(1);

        self::assertSame(self::BRAVO, (array) $item);
        self::assertCount(1, $this->log->queries);
        self::assertStringNotContainsString('"categories"', $this->log->queries[0]['sql']);
        self::assertSame(['en', 1], array_values($this->log->queries[0]['params']));
        foreach ($this->items->all() as $found) {
            self::assertObjectNotHasProperty('category', $found);
        }
        self::assertCount(2, $this->log->queries);

        // The mapping has both to offer: a read that asks for them gets them.
        self::assertSame('Odyn', $this->items->withLocale('uk')->find(1)?->title);
        self::assertSame('Tables', $this->items->with(['category'])->find(1)?->category->name);
    }

    public function testDirectReadsOfAMappingWithoutSoftDeleteSeeEveryRow(): void
    {
        $items = new Repository($this->db, self::mapping(softDelete: false));

        self::assertSame('charlie', $items->find(3)?->name);
        self::assertSame(4, $items->count());
        self::assertSame([1, 2, 3, 4], array_keys($items->findMany([4, 3, 2, 1])));
        self::assertSame([1, 2, 3, 4], $items->pluck('id', ['id' => 'ASC']));
    }

    #[DataProvider('rowReads')]
    public function testDirectReadsReadWithoutALockWhereTheServerHasRowLocks(Closure $read): void
    {
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform());
        $items = new Repository(Database::fromDbal($connection), self::mapping());

        $read($items);
        $plain = array_column($statements->getArrayCopy(), 0);
        $read($items->forUpdate());
        $locking = array_slice(array_column($statements->getArrayCopy(), 0), count($plain));

        self::assertCount(1, $plain);
        self::assertStringNotContainsString('FOR UPDATE', $plain[0]);
        self::assertSame([$plain[0] . ' FOR UPDATE OF "br_base"'], $locking);
    }

    public static function rowReads(): iterable
    {
        yield 'find' => [static fn(ReadQuery $read): mixed => $read->find(1)];
        yield 'findMany' => [static fn(ReadQuery $read): mixed => $read->findMany([1, 2])];
        yield 'first' => [static fn(ReadQuery $read): mixed => $read->where(['name' => 'alpha'])->first()];
        yield 'all' => [static fn(ReadQuery $read): mixed => $read->where(['name' => 'alpha'])->all()];
        yield 'exists' => [static fn(ReadQuery $read): mixed => $read->where(['name' => 'alpha'])->exists()];
        yield 'rows' => [static fn(ReadQuery $read): mixed => $read->where(['name' => 'alpha'])->rows(['id'])];
        yield 'pluck' => [static fn(ReadQuery $read): mixed => $read->where(['name' => 'alpha'])->pluck('id')];
        yield 'value' => [static fn(ReadQuery $read): mixed => $read->where(['name' => 'alpha'])->value('id')];
    }

    public function testWithVisibilityReturnsAReadOverTheDeletedRowsOrOverAllOfThem(): void
    {
        $deleted = $this->items->withVisibility(Visibility::Deleted);
        $all = $this->items->withVisibility(Visibility::All);
        $active = $this->items->withVisibility(Visibility::Active);

        self::assertInstanceOf(ReadQuery::class, $deleted);
        self::assertSame([3], array_column($deleted->all(), 'id'));
        self::assertSame('Three', $deleted->find(3)?->title);
        self::assertNull($deleted->find(1));
        self::assertSame([1, 2, 3, 4], array_column($all->all(['id' => 'ASC']), 'id'));
        self::assertSame(4, $all->count());
        self::assertSame([1, 2, 4], array_column($active->all(['id' => 'ASC']), 'id'));

        // The repository keeps its own reads on the active rows.
        self::assertSame(3, $this->items->count());
        self::assertNull($this->items->find(3));
    }

    public function testWithVisibilityOfDeletedRowsNeedsASoftDeleteColumn(): void
    {
        $items = new Repository($this->db, self::mapping(softDelete: false));
        self::assertSame(4, $items->withVisibility(Visibility::All)->count());
        $this->log->reset();

        $this->expectExceptionObject(
            new InvalidArgumentException('Deleted visibility requires a soft-delete column.'),
        );
        try {
            $items->withVisibility(Visibility::Deleted);
        } finally {
            self::assertSame([], $this->log->queries);
        }
    }

    public function testForUpdateKeepsTheLockThroughFurtherSettings(): void
    {
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform());
        $items = new Repository(Database::fromDbal($connection), self::mapping());

        $items->forUpdate()->withVisibility(Visibility::Deleted)->withLocale('uk')->where(['name' => 'charlie'])->all();

        $sql = array_column($statements->getArrayCopy(), 0);
        self::assertCount(1, $sql);
        self::assertStringContainsString('"br_base"."deleted_at" IS NOT NULL', $sql[0]);
        self::assertStringEndsWith(' FOR UPDATE OF "br_base"', $sql[0]);
        self::assertSame(['uk', 'charlie'], $statements->getArrayCopy()[0][1]);
    }

    public function testASubclassCallsTheDirectReadsOnItself(): void
    {
        $notes = new QueryNoteRepository($this->db);
        $notes->insertMany([
            ['title' => 'Write tests', 'done' => 0],
            ['title' => 'Ship', 'done' => 1],
            ['title' => 'Answer mail', 'done' => 0],
        ]);

        self::assertSame('Ship', $notes->titleOf(2));
        self::assertNull($notes->titleOf(99));
        self::assertEquals(new Note(1, 'Write tests', 0), $notes->get('1'));
        self::assertEquals(new Note(2, 'Ship', 1), $notes->byTitle('Ship'));
        self::assertNull($notes->byTitle('Sleep'));
        self::assertEquals([2 => new Note(2, 'Ship', 1), 3 => new Note(3, 'Answer mail', 0)], $notes->among([3, 2, 7]));
        self::assertEquals([new Note(1, 'Write tests', 0), new Note(3, 'Answer mail', 0)], $notes->open());
        self::assertTrue($notes->hasOpen());
        self::assertSame(2, $notes->openCount());
        self::assertSame(3, $notes->total());
        self::assertSame(
            [['id' => 3, 'done' => 0], ['id' => 2, 'done' => 1], ['id' => 1, 'done' => 0]],
            $notes->summary(),
        );
        self::assertSame(['Answer mail', 'Write tests'], $notes->openTitles());
        self::assertSame('Answer mail', $notes->latestTitle());

        $page = $notes->openPage(2, 1);
        self::assertEquals([new Note(1, 'Write tests', 0)], $page->items);
        self::assertSame(2, $page->total);

        $notes->updateBy(['done' => 0], ['done' => 1]);
        self::assertSame([], $notes->open());
        self::assertFalse($notes->hasOpen());
        self::assertSame([], $notes->openTitles());
        self::assertSame(3, $notes->total());
    }

    public function testASubclassReportsAMissingRowAndLocksOnlyInsideATransaction(): void
    {
        $notes = new QueryNoteRepository($this->db);
        $id = $notes->insertAndGetId(['title' => 'Write tests']);

        try {
            $notes->get(99);
            self::fail('No note has the ID.');
        } catch (RecordNotFoundException $exception) {
            self::assertSame(['notes', 99], [$exception->table, $exception->id]);
        }

        try {
            $notes->claim($id);
            self::fail('A row lock outside a transaction would end with its statement.');
        } catch (LogicException $exception) {
            self::assertSame('Row locks require an active transaction.', $exception->getMessage());
        }

        self::assertEquals(
            new Note($id, 'Write tests', 0),
            $this->connection->transactional(static fn(): ?Note => $notes->claim($id)),
        );
    }

    public function testWhereAccumulatesAndAppliesToEveryReadWithoutChangingItsSource(): void
    {
        $base = $this->items->where(['id >' => 1]);
        $query = $base->where(Filter::any(['id IN' => [1, 2]], ['category_id' => 20]));
        self::assertSame([], $this->log->queries);

        self::assertNull($query->find(1));
        self::assertSame(2, $query->findOrFail(2)->id);
        self::assertSame([2, 4], array_keys($query->findMany([1, 2, 3, 4])));
        self::assertNull($query->where(['id' => 1])->first());
        self::assertSame([4], array_column($query->where(['id >' => 2])->all(), 'id'));
        self::assertFalse($query->where(['id' => 1])->exists());
        self::assertSame(2, $query->count());
        self::assertSame(6, $query->sum('id'));
        self::assertSame(2, $query->min('id'));
        self::assertSame(4, $query->max('id'));
        self::assertSame(3.0, $query->avg('id'));
        self::assertSame([['id' => 4]], $query->where(['id >' => 2])->rows(['id']));
        self::assertSame(['alpha', 'delta'], $query->pluck('name', orderBy: ['id' => 'ASC']));
        self::assertSame('alpha', $query->value('name', orderBy: ['id' => 'ASC']));
        $page = $query->page(new PageRequest(2, 1));
        self::assertSame(2, $page->total);
        self::assertSame(4, $page->items[0]->id);
        self::assertSame([2, 4], array_column(iterator_to_array($query->iterateById(batchSize: 1)), 'id'));
        self::assertSame(2, (int) $query->dbalQuery('i')->select('COUNT(*)')->fetchOne());

        self::assertSame(0, $query->where(['id' => 1])->count());
        self::assertSame(2, $base->count());
        self::assertSame(3, $this->items->count());
        $this->expectException(RecordNotFoundException::class);
        $query->findOrFail(1);
    }

    public function testWhereConditionsAccumulateWithoutAffectingRelationLoads(): void
    {
        $query = $this->items->where(['id >' => 1])->where(['id >' => 0]);
        self::assertSame(2, $query->where(['id >' => 0])->count());
        self::assertSame(3, $query->withVisibility(Visibility::All)->count());
        $translated = $query->where(['title' => 'Odyn'])->withLocale('uk', 'en');
        self::assertSame([], $translated->all());
        $category = $query->where(Filter::related('category', ['name' => 'Chairs']))->with(['category']);
        self::assertSame('Chairs', $category->findOrFail(4)->category->name);
        self::assertSame([4], array_keys($category->findMany([1, 2, 3, 4])));
        self::assertSame(0, $category->where(Filter::any())->count());
        self::assertSame(2, $this->connection->transactional(
            static fn(): int => $query->forUpdate()->where(['id <' => 4])->findOrFail(2)->id,
        ));
    }

    public function testFindManyReservesScopeAndLocaleParametersForEveryBatch(): void
    {
        $items = new Repository(Database::fromDbal($this->connection, parameterLimit: 3), self::mapping());
        $rows = $items->where(['id >' => 1])->findMany([4, 1, 2]);

        self::assertSame([2, 4], array_keys($rows));
        self::assertSame(
            [['en', 1, 1], ['en', 1, 2], ['en', 1, 4]],
            array_map(static fn(array $q): array => array_values($q['params']), $this->log->selects()),
        );
    }

    public function testAnEmptyIdListStillChecksTheScope(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->items->where(['missing' => 1])->findMany([]);
    }

    public function testQuerySettingsKeepWritesOffTheResult(): void
    {
        foreach ([
            $this->items->where([]),
            $this->items->with([]),
            $this->items->withLocale('uk'),
            $this->items->withVisibility(Visibility::All),
            $this->items->forUpdate(),
        ] as $query) {
            self::assertSame(ReadQuery::class, $query::class);
            self::assertFalse(method_exists($query, 'update'));
        }
    }

    private static function mapping(bool $softDelete = true): Mapping
    {
        $categories = new Mapping(
            table: 'categories',
            columns: ['id' => Types::INTEGER, 'name' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
        );

        return new Mapping(
            table: 'items',
            columns: [
                'id' => Types::INTEGER,
                'category_id' => Types::INTEGER,
                'name' => Types::STRING,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: static fn(array $row): object => (object) $row,
            softDeleteColumn: $softDelete ? 'deleted_at' : null,
            translations: new Translations('item_translations', 'item_id', ['title'], 'en'),
            relations: [
                'category' => new BelongsTo(
                    static fn(): Mapping => $categories,
                    'category_id',
                    static function (object $item, ?object $category): object {
                        $item->category = $category;

                        return $item;
                    },
                ),
            ],
        );
    }
}
