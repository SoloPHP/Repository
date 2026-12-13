<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\Page;
use Solo\Repository\PageRequest;
use Solo\Repository\ReadQuery;
use Solo\Repository\RecordNotFoundException;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Core\Fixtures\Note;
use Solo\Repository\Tests\Core\Fixtures\ShortcutNoteRepository;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\Tests\Fixtures\RecordsStatements;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;
use stdClass;
use Throwable;

final class RepositoryShortcutsTest extends TestCase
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

    private Connection $connection;
    private QueryLog $log;
    private Repository $items;

    protected function setUp(): void
    {
        $this->log = new QueryLog();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($this->log)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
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
        $this->seed('categories', ['id', 'name'], [[10, 'Tables'], [20, 'Chairs']]);
        // Item 3 is soft-deleted; item 4 has no English title.
        $this->seed('items', ['id', 'category_id', 'name', 'deleted_at'], [
            [1, 10, 'bravo', null],
            [2, 10, 'alpha', null],
            [3, 20, 'charlie', '2026-01-01 00:00:00'],
            [4, 20, 'delta', null],
        ]);
        $this->seed('item_translations', ['item_id', 'locale', 'title'], [
            [1, 'en', 'One'], [1, 'uk', 'Odyn'], [2, 'en', 'Two'], [3, 'en', 'Three'], [4, 'uk', 'Chotyry'],
        ]);
        $this->items = new Repository($this->connection, self::mapping());
        $this->log->reset();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    #[DataProvider('reads')]
    public function testAShortcutReturnsWhatTheSameCallOnReadReturnsFromTheSameStatements(
        Closure $call,
        mixed $expected,
    ): void {
        $shortcut = self::plain($call($this->items));
        $shortcutStatements = $this->log->queries;
        $this->log->reset();
        $read = self::plain($call($this->items->read()));

        self::assertSame($expected, $shortcut);
        self::assertSame($read, $shortcut);
        self::assertNotSame([], $shortcutStatements);
        self::assertSame($this->log->queries, $shortcutStatements);
    }

    public static function reads(): iterable
    {
        yield 'find' => [static fn(Repository|ReadQuery $read): mixed => $read->find(1), self::BRAVO];
        yield 'find by a string ID' => [static fn(Repository|ReadQuery $read): mixed => $read->find('2'), self::ALPHA];
        yield 'find without a row' => [static fn(Repository|ReadQuery $read): mixed => $read->find(99), null];
        yield 'find of a soft-deleted row' => [static fn(Repository|ReadQuery $read): mixed => $read->find(3), null];
        yield 'findOrFail' => [static fn(Repository|ReadQuery $read): mixed => $read->findOrFail('4'), self::DELTA];
        yield 'findMany' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findMany([4, 1, 3, 99, '1']),
            [1 => self::BRAVO, 4 => self::DELTA],
        ];
        yield 'findOneBy' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findOneBy(['category_id' => 10], ['name' => 'ASC']),
            self::ALPHA,
        ];
        yield 'findOneBy without an order' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findOneBy(['name' => 'delta']),
            self::DELTA,
        ];
        yield 'findOneBy of a soft-deleted row' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findOneBy(['name' => 'charlie']),
            null,
        ];
        yield 'findOneBy with a filter' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findOneBy(
                Filter::any(['name' => 'charlie'], ['name' => 'delta']),
                ['id' => 'ASC'],
            ),
            self::DELTA,
        ];
        yield 'findBy with criteria and an order' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findBy(['category_id' => 10], ['name' => 'ASC']),
            [self::ALPHA, self::BRAVO],
        ];
        yield 'findBy with a limit and an offset' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findBy([], ['id' => 'DESC'], 2, 1),
            [self::ALPHA, self::BRAVO],
        ];
        yield 'findBy with named arguments' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findBy(orderBy: ['title' => 'DESC'], limit: 1),
            [self::ALPHA],
        ];
        yield 'findBy with a filter' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findBy(
                Filter::not(['category_id' => 10]),
                ['id' => 'ASC'],
            ),
            [self::DELTA],
        ];
        yield 'first page, told by its rows' => [
            static fn(Repository|ReadQuery $read): mixed => $read->page(new PageRequest(1, 5, ['name' => 'ASC'])),
            ['items' => [self::ALPHA, self::BRAVO, self::DELTA], 'total' => 3, 'page' => 1, 'perPage' => 5],
        ];
        yield 'full page, counted' => [
            static fn(Repository|ReadQuery $read): mixed => $read->page(new PageRequest(1, 2, ['id' => 'DESC'])),
            ['items' => [self::DELTA, self::ALPHA], 'total' => 3, 'page' => 1, 'perPage' => 2],
        ];
        yield 'page of criteria past the end' => [
            static fn(Repository|ReadQuery $read): mixed => $read->page(new PageRequest(2, 2), ['category_id' => 10]),
            ['items' => [], 'total' => 2, 'page' => 2, 'perPage' => 2],
        ];
        yield 'exists' => [static fn(Repository|ReadQuery $read): mixed => $read->exists(), true];
        yield 'exists with criteria' => [
            static fn(Repository|ReadQuery $read): mixed => $read->exists(['title' => 'Two']),
            true,
        ];
        yield 'exists of a soft-deleted row' => [
            static fn(Repository|ReadQuery $read): mixed => $read->exists(['name' => 'charlie']),
            false,
        ];
        yield 'count' => [static fn(Repository|ReadQuery $read): mixed => $read->count(), 3];
        yield 'count with criteria' => [
            static fn(Repository|ReadQuery $read): mixed => $read->count(['category_id' => 20]),
            1,
        ];
        yield 'count with a filter' => [
            static fn(Repository|ReadQuery $read): mixed => $read->count(Filter::any(['id' => 1], ['id' => 3])),
            1,
        ];
        yield 'rows' => [
            static fn(Repository|ReadQuery $read): mixed => $read->rows(['id', 'title'], [], ['id' => 'ASC']),
            [['id' => 1, 'title' => 'One'], ['id' => 2, 'title' => 'Two'], ['id' => 4, 'title' => null]],
        ];
        yield 'rows with criteria, a limit and an offset' => [
            static fn(Repository|ReadQuery $read): mixed => $read->rows(
                ['name'],
                ['id >' => 1],
                ['name' => 'DESC'],
                1,
                1,
            ),
            [['name' => 'alpha']],
        ];
        yield 'pluck' => [
            static fn(Repository|ReadQuery $read): mixed => $read->pluck('name', [], ['id' => 'ASC']),
            ['bravo', 'alpha', 'delta'],
        ];
        yield 'pluck with criteria, a limit and an offset' => [
            static fn(Repository|ReadQuery $read): mixed => $read->pluck('id', ['id <' => 5], ['id' => 'DESC'], 2, 1),
            [2, 1],
        ];
        yield 'pluck of a translated field' => [
            static fn(Repository|ReadQuery $read): mixed => $read->pluck('title', orderBy: ['id' => 'DESC']),
            [null, 'Two', 'One'],
        ];
        yield 'value' => [
            static fn(Repository|ReadQuery $read): mixed => $read->value(
                'name',
                ['category_id' => 10],
                ['name' => 'ASC'],
            ),
            'alpha',
        ];
        yield 'value without criteria' => [
            static fn(Repository|ReadQuery $read): mixed => $read->value('id', orderBy: ['id' => 'DESC']),
            4,
        ];
        yield 'value of a soft-deleted row' => [
            static fn(Repository|ReadQuery $read): mixed => $read->value('name', ['id' => 3]),
            null,
        ];
    }

    #[DataProvider('rejectedReads')]
    public function testAShortcutFailsAsTheSameCallOnReadFails(Closure $call, string $class, string $message): void
    {
        $shortcut = self::failure($call, $this->items);
        $shortcutStatements = $this->log->queries;
        $this->log->reset();
        $read = self::failure($call, $this->items->read());

        self::assertSame($class, $shortcut::class);
        self::assertSame($message, $shortcut->getMessage());
        self::assertSame($read::class, $shortcut::class);
        self::assertSame($read->getMessage(), $shortcut->getMessage());
        self::assertSame($this->log->queries, $shortcutStatements);
    }

    public static function rejectedReads(): iterable
    {
        $notFound = 'No visible row of "items" has the requested ID.';
        $unknown = 'Unknown mapped field "nme" of "items"; did you mean "name"?';

        yield 'find of an ID the key rejects' => [
            static fn(Repository|ReadQuery $read): mixed => $read->find('007'),
            InvalidArgumentException::class,
            'An integer primary key requires a canonical decimal ID.',
        ];
        yield 'findOrFail without a row' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findOrFail(99),
            RecordNotFoundException::class,
            $notFound,
        ];
        yield 'findOrFail of a soft-deleted row' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findOrFail(3),
            RecordNotFoundException::class,
            $notFound,
        ];
        yield 'findOrFail of an ID the key rejects' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findOrFail('007'),
            RecordNotFoundException::class,
            $notFound,
        ];
        yield 'findMany of an ID the key rejects' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findMany([1, '007']),
            InvalidArgumentException::class,
            'An integer primary key requires a canonical decimal ID.',
        ];
        yield 'findOneBy an unknown field' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findOneBy(['nme' => 'alpha']),
            InvalidArgumentException::class,
            $unknown,
        ];
        yield 'findBy an unknown order' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findBy([], ['nme' => 'ASC']),
            InvalidArgumentException::class,
            $unknown,
        ];
        yield 'findBy a negative limit' => [
            static fn(Repository|ReadQuery $read): mixed => $read->findBy([], [], -1),
            InvalidArgumentException::class,
            'Limit and offset must not be negative.',
        ];
        yield 'page by an unknown order' => [
            static fn(Repository|ReadQuery $read): mixed => $read->page(new PageRequest(1, 10, ['nme' => 'ASC'])),
            InvalidArgumentException::class,
            $unknown,
        ];
        yield 'exists by an unknown field' => [
            static fn(Repository|ReadQuery $read): mixed => $read->exists(['nme' => 'alpha']),
            InvalidArgumentException::class,
            $unknown,
        ];
        yield 'count by an unknown field' => [
            static fn(Repository|ReadQuery $read): mixed => $read->count(['nme' => 'alpha']),
            InvalidArgumentException::class,
            $unknown,
        ];
        yield 'rows without columns' => [
            static fn(Repository|ReadQuery $read): mixed => $read->rows([]),
            InvalidArgumentException::class,
            'Select columns must be a non-empty list.',
        ];
        yield 'pluck of an unknown field' => [
            static fn(Repository|ReadQuery $read): mixed => $read->pluck('nme'),
            InvalidArgumentException::class,
            $unknown,
        ];
        yield 'value of an unknown field' => [
            static fn(Repository|ReadQuery $read): mixed => $read->value('nme'),
            InvalidArgumentException::class,
            $unknown,
        ];
    }

    public function testShortcutsSeeOnlyTheActiveRowsOfASoftDeleteMapping(): void
    {
        // The row is there for a read of every row, so the shortcuts leave it out by their visibility.
        self::assertSame('charlie', $this->items->read()->withVisibility(Visibility::All)->find(3)?->name);

        self::assertNull($this->items->find(3));
        self::assertSame([], $this->items->findMany([3]));
        self::assertNull($this->items->findOneBy(['id' => 3]));
        self::assertSame([1, 2, 4], array_column($this->items->findBy([], ['id' => 'ASC']), 'id'));
        self::assertSame(3, $this->items->page(new PageRequest(1, 1))->total);
        self::assertFalse($this->items->exists(['id' => 3]));
        self::assertSame(0, $this->items->count(['id' => 3]));
        self::assertSame([], $this->items->rows(['id'], ['id' => 3]));
        self::assertSame([1, 2, 4], $this->items->pluck('id', [], ['id' => 'ASC']));
        self::assertNull($this->items->value('name', ['id' => 3]));

        $this->expectExceptionObject(new RecordNotFoundException('items', 3));
        $this->items->findOrFail(3);
    }

    public function testShortcutsReadTheDefaultLocaleAndLoadNoRelations(): void
    {
        $item = $this->items->find(1);

        self::assertSame(self::BRAVO, (array) $item);
        self::assertCount(1, $this->log->queries);
        self::assertStringNotContainsString('"categories"', $this->log->queries[0]['sql']);
        self::assertSame(['en', 1], array_values($this->log->queries[0]['params']));
        foreach ($this->items->findBy() as $found) {
            self::assertObjectNotHasProperty('category', $found);
        }
        self::assertCount(2, $this->log->queries);

        // The mapping has both to offer: a read that asks for them gets them.
        self::assertSame('Odyn', $this->items->withLocale('uk')->find(1)?->title);
        self::assertSame('Tables', $this->items->with(['category'])->find(1)?->category->name);
    }

    public function testShortcutsOfAMappingWithoutSoftDeleteSeeEveryRow(): void
    {
        $items = new Repository($this->connection, self::mapping(softDelete: false));

        self::assertSame('charlie', $items->find(3)?->name);
        self::assertSame(4, $items->count());
        self::assertSame([1, 2, 3, 4], array_keys($items->findMany([4, 3, 2, 1])));
        self::assertSame([1, 2, 3, 4], $items->pluck('id', [], ['id' => 'ASC']));
    }

    #[DataProvider('rowReads')]
    public function testShortcutsReadWithoutALockWhereTheServerHasRowLocks(Closure $read): void
    {
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform());
        $items = new Repository($connection, self::mapping());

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
        yield 'find' => [static fn(Repository|ReadQuery $read): mixed => $read->find(1)];
        yield 'findMany' => [static fn(Repository|ReadQuery $read): mixed => $read->findMany([1, 2])];
        yield 'findOneBy' => [static fn(Repository|ReadQuery $read): mixed => $read->findOneBy(['name' => 'alpha'])];
        yield 'findBy' => [static fn(Repository|ReadQuery $read): mixed => $read->findBy(['name' => 'alpha'])];
        yield 'exists' => [static fn(Repository|ReadQuery $read): mixed => $read->exists(['name' => 'alpha'])];
        yield 'rows' => [static fn(Repository|ReadQuery $read): mixed => $read->rows(['id'], ['name' => 'alpha'])];
        yield 'pluck' => [static fn(Repository|ReadQuery $read): mixed => $read->pluck('id', ['name' => 'alpha'])];
        yield 'value' => [static fn(Repository|ReadQuery $read): mixed => $read->value('id', ['name' => 'alpha'])];
    }

    public function testWithVisibilityReturnsAReadOverTheDeletedRowsOrOverAllOfThem(): void
    {
        $deleted = $this->items->withVisibility(Visibility::Deleted);
        $all = $this->items->withVisibility(Visibility::All);
        $active = $this->items->withVisibility(Visibility::Active);

        self::assertInstanceOf(ReadQuery::class, $deleted);
        self::assertSame([3], array_column($deleted->findBy(), 'id'));
        self::assertSame('Three', $deleted->find(3)?->title);
        self::assertNull($deleted->find(1));
        self::assertSame([1, 2, 3, 4], array_column($all->findBy([], ['id' => 'ASC']), 'id'));
        self::assertSame(4, $all->count());
        self::assertSame([1, 2, 4], array_column($active->findBy([], ['id' => 'ASC']), 'id'));

        // The repository keeps its own reads on the active rows.
        self::assertSame(3, $this->items->count());
        self::assertNull($this->items->find(3));
    }

    public function testWithVisibilityRunsTheStatementsOfReadWithThatVisibility(): void
    {
        foreach (Visibility::cases() as $visibility) {
            $this->log->reset();
            $shortcut = $this->items->withVisibility($visibility)->pluck('id', [], ['id' => 'ASC']);
            $shortcutStatements = $this->log->queries;
            $this->log->reset();

            self::assertSame(
                $this->items->read()->withVisibility($visibility)->pluck('id', [], ['id' => 'ASC']),
                $shortcut,
                $visibility->name,
            );
            self::assertCount(1, $shortcutStatements);
            self::assertSame($this->log->queries, $shortcutStatements, $visibility->name);
        }
    }

    public function testWithVisibilityOfDeletedRowsNeedsASoftDeleteColumn(): void
    {
        $items = new Repository($this->connection, self::mapping(softDelete: false));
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

    public function testForUpdateReturnsALockingReadThatNeedsATransaction(): void
    {
        $locking = $this->items->forUpdate();
        self::assertInstanceOf(ReadQuery::class, $locking);

        try {
            $locking->find(1);
            self::fail('A row lock outside a transaction would end with its statement.');
        } catch (LogicException $exception) {
            self::assertSame('Row locks require an active transaction.', $exception->getMessage());
            self::assertSame([], $this->log->queries);
        }

        $this->connection->beginTransaction();
        try {
            self::assertSame(self::BRAVO, (array) $locking->find(1));
            self::assertSame(self::BRAVO, (array) $this->items->forUpdate()->find(1));
            self::assertNull($this->items->forUpdate()->find(3));
            self::assertCount(3, $this->log->queries);
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testForUpdateReadsCannotCountWhileTheShortcutsOfTheRepositoryStayPlain(): void
    {
        $locking = $this->items->forUpdate();

        // Asking for a locking read changes nothing for the repository: its shortcuts need no transaction.
        self::assertSame(self::BRAVO, (array) $this->items->find(1));
        self::assertSame(3, $this->items->count());
        $this->log->reset();

        $this->connection->beginTransaction();
        try {
            $locking->count();
            self::fail('An aggregate cannot lock the rows it counts.');
        } catch (LogicException $exception) {
            self::assertSame(
                'Aggregates do not lock rows; lock them with a locking findBy() or rows().',
                $exception->getMessage(),
            );
            self::assertSame([], $this->log->queries);
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testForUpdateKeepsTheLockThroughFurtherSettings(): void
    {
        [$connection, $statements] = $this->recordingConnection(new PostgreSQLPlatform());
        $items = new Repository($connection, self::mapping());

        $items->forUpdate()->withVisibility(Visibility::Deleted)->withLocale('uk')->findBy(['name' => 'charlie']);

        $sql = array_column($statements->getArrayCopy(), 0);
        self::assertCount(1, $sql);
        self::assertStringContainsString('"br_base"."deleted_at" IS NOT NULL', $sql[0]);
        self::assertStringEndsWith(' FOR UPDATE OF "br_base"', $sql[0]);
        self::assertSame(['uk', 'charlie'], $statements->getArrayCopy()[0][1]);
    }

    public function testASubclassCallsTheShortcutsOnItself(): void
    {
        $notes = new ShortcutNoteRepository($this->connection);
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
        $notes = new ShortcutNoteRepository($this->connection);
        $id = $notes->insertGetId(['title' => 'Write tests']);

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

    #[DataProvider('shortcutNames')]
    public function testEveryShortcutIsAFinalPublicMethodOfTheRepository(string $name): void
    {
        $method = new ReflectionMethod(Repository::class, $name);

        self::assertTrue($method->isPublic());
        self::assertTrue($method->isFinal());
        self::assertFalse($method->isStatic());
        self::assertSame(Repository::class, $method->getDeclaringClass()->getName());
    }

    #[DataProvider('shortcutNames')]
    public function testEveryShortcutTakesTheArgumentsOfTheReadMethodItStandsFor(string $name): void
    {
        $shortcut = new ReflectionMethod(Repository::class, $name);
        $read = new ReflectionMethod(ReadQuery::class, $name);

        self::assertSame(self::signature($read), self::signature($shortcut));
    }

    public static function shortcutNames(): iterable
    {
        $names = [
            'find', 'findOrFail', 'findMany', 'findOneBy', 'findBy', 'page', 'exists', 'count',
            'rows', 'pluck', 'value', 'withVisibility', 'forUpdate',
        ];
        foreach ($names as $name) {
            yield $name => [$name];
        }
    }

    /**
     * The parameters as a caller sees them, and the return type; a setting of ReadQuery returns
     * itself, where the repository returns the ReadQuery.
     *
     * @return array{list<array{string, string, bool, mixed}>, string}
     */
    private static function signature(ReflectionMethod $method): array
    {
        $return = (string) $method->getReturnType();

        return [
            array_map(
                static fn(ReflectionParameter $parameter): array => [
                    $parameter->getName(),
                    (string) $parameter->getType(),
                    $parameter->isDefaultValueAvailable(),
                    $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
                ],
                $method->getParameters(),
            ),
            $return === 'self' ? $method->getDeclaringClass()->getName() : $return,
        ];
    }

    /** The exception a read throws, for comparing the shortcut's with the read's. */
    private static function failure(Closure $call, Repository|ReadQuery $read): Throwable
    {
        try {
            $call($read);
        } catch (InvalidArgumentException | RecordNotFoundException $exception) {
            return $exception;
        }

        self::fail('The read must be rejected.');
    }

    /** Entities and pages as plain arrays, so that two reads of the same rows compare the same. */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof Page) {
            return [
                'items' => self::plain($value->items),
                'total' => $value->total,
                'page' => $value->request->page,
                'perPage' => $value->request->perPage,
            ];
        }
        if ($value instanceof stdClass) {
            return (array) $value;
        }

        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }

    /**
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    private function seed(string $table, array $columns, array $rows): void
    {
        foreach ($rows as $row) {
            $this->connection->insert($table, array_combine($columns, $row));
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
            translations: new Translations('item_translations', 'item_id', ['title' => Types::STRING], 'en'),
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
