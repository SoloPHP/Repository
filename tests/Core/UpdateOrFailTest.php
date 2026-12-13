<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Mapping;
use Solo\Repository\RecordNotFoundException;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Core\Fixtures\WriteArticle;
use Solo\Repository\Tests\Core\Fixtures\WriteArticleStatus;
use Solo\Repository\Tests\Core\Fixtures\WriteCurrency;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;

final class UpdateOrFailTest extends TestCase
{
    private const string NOT_FOUND = 'No visible row of "items" has the requested ID.';
    private const string RESERVED = 'Use dedicated operations instead of changing ID or visibility.';

    private Connection $connection;
    private QueryLog $log;
    private Repository $items;

    protected function setUp(): void
    {
        $this->log = new QueryLog();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($this->log)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->connection->executeStatement('CREATE TABLE items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sku TEXT NOT NULL UNIQUE,
            amount INTEGER NOT NULL DEFAULT 0,
            note TEXT,
            deleted_at DATETIME
        )');
        $this->connection->executeStatement('CREATE TABLE item_translations (
            item_id INTEGER NOT NULL,
            locale TEXT NOT NULL,
            name TEXT,
            PRIMARY KEY (item_id, locale)
        )');
        $rows = [
            [1, 'a', 10, 'first', null],
            [2, 'b', 20, null, null],
            [3, 'c', 30, 'gone', '2026-01-01 00:00:00'],
        ];
        foreach ($rows as $row) {
            $this->connection->insert('items', array_combine(['id', 'sku', 'amount', 'note', 'deleted_at'], $row));
        }
        $this->items = new Repository($this->connection, $this->mapping());
        $this->log->reset();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testReturnsTheRowAsItIsAfterTheUpdateInOneUpdateAndOneSelect(): void
    {
        $item = $this->items->updateOrFail(1, ['sku' => 'changed', 'amount' => 15, 'note' => null]);

        self::assertSame(1, $item->id);
        self::assertSame('changed', $item->sku);
        self::assertSame(15, $item->amount);
        self::assertNull($item->note);
        self::assertNull($item->deleted_at);

        $statements = $this->log->statements();
        self::assertCount(2, $statements);
        self::assertStringStartsWith('UPDATE "items" SET ', $statements[0]);
        self::assertStringStartsWith('SELECT ', $statements[1]);

        // Only the row of the ID is changed.
        self::assertSame([
            [1, 'changed', 15, null, null],
            [2, 'b', 20, null, null],
            [3, 'c', 30, 'gone', '2026-01-01 00:00:00'],
        ], $this->stored());
    }

    public function testAColumnThePatchLeavesOutKeepsItsValueInTheModel(): void
    {
        $item = $this->items->updateOrFail(1, ['amount' => 11]);

        self::assertSame([1, 'a', 11, 'first'], [$item->id, $item->sku, $item->amount, $item->note]);
    }

    public function testACanonicalIntegerStringIsTheSameIdAndTheModelHoldsTheKeyType(): void
    {
        $item = $this->items->updateOrFail('2', ['amount' => '21']);

        self::assertSame(2, $item->id);
        self::assertSame(21, $item->amount);
        self::assertSame([2, 'b', 21, null, null], $this->stored()[1]);
    }

    public function testAnIdNoRowHasIsNotFoundWithItsTableAndId(): void
    {
        $before = $this->stored();

        try {
            $this->items->updateOrFail(999, ['sku' => 'nobody']);
            self::fail('An ID without a row must not be found.');
        } catch (RecordNotFoundException $exception) {
            self::assertSame('items', $exception->table);
            self::assertSame(999, $exception->id);
            self::assertSame(self::NOT_FOUND, $exception->getMessage());
        }

        self::assertSame($before, $this->stored());
    }

    #[DataProvider('idsTheIntegerKeyRejects')]
    public function testAnIdTheKeyTypeRejectsIsNotFoundRatherThanInvalid(string $id): void
    {
        try {
            $this->items->updateOrFail($id, ['sku' => 'nobody']);
            self::fail('An ID no row can have must not be found.');
        } catch (RecordNotFoundException $exception) {
            self::assertSame('items', $exception->table);
            // The ID is kept as it came, not as a number it resembles.
            self::assertSame($id, $exception->id);
            self::assertSame(self::NOT_FOUND, $exception->getMessage());
        }

        // No row can have the ID, so nothing is asked of the database.
        self::assertSame([], $this->log->statements());
        self::assertSame([1, 'a', 10, 'first', null], $this->stored()[0]);
    }

    public static function idsTheIntegerKeyRejects(): iterable
    {
        yield 'leading zeros' => ['007'];
        yield 'a word' => ['abc'];
        yield 'a number with a suffix' => ['1abc'];
        yield 'a decimal' => ['1.0'];
        yield 'surrounding whitespace' => [' 1'];
        yield 'a plus sign' => ['+1'];
        yield 'an empty string' => [''];
        yield 'beyond the integer range' => ['99999999999999999999'];
    }

    public function testTheSameRejectedIdIsInvalidForUpdate(): void
    {
        // update() is for IDs the application trusts: there such an ID is a mistake.
        $this->expectException(InvalidArgumentException::class);
        $this->items->update('007', ['sku' => 'nobody']);
    }

    public function testASoftDeletedRowIsNotFoundAndIsNotChanged(): void
    {
        try {
            $this->items->updateOrFail(3, ['sku' => 'revived', 'amount' => 0]);
            self::fail('A soft-deleted row is not an active one.');
        } catch (RecordNotFoundException $exception) {
            self::assertSame('items', $exception->table);
            self::assertSame(3, $exception->id);
            self::assertSame(self::NOT_FOUND, $exception->getMessage());
        }

        self::assertSame([3, 'c', 30, 'gone', '2026-01-01 00:00:00'], $this->stored()[2]);
        // The row is still there for a read that sees deleted rows.
        self::assertSame('c', $this->items->withVisibility(Visibility::Deleted)->findOrFail(3)->sku);
    }

    public function testAnEmptyPatchRunsNoUpdateAndStillReturnsTheModel(): void
    {
        $item = $this->items->updateOrFail(1, []);

        self::assertSame([1, 'a', 10, 'first'], [$item->id, $item->sku, $item->amount, $item->note]);
        $statements = $this->log->statements();
        self::assertCount(1, $statements);
        self::assertStringStartsWith('SELECT ', $statements[0]);
    }

    #[DataProvider('idsWithoutAnActiveRow')]
    public function testAnEmptyPatchStillFailsForAnIdWithoutAnActiveRow(int|string $id): void
    {
        $before = $this->stored();
        $this->log->reset();

        try {
            $this->items->updateOrFail($id, []);
            self::fail('An empty patch does not make the row exist.');
        } catch (RecordNotFoundException $exception) {
            self::assertSame('items', $exception->table);
            self::assertSame($id, $exception->id);
        }

        self::assertSame($before, $this->stored());
        foreach ($this->log->statements() as $sql) {
            self::assertStringStartsNotWith('UPDATE', $sql);
        }
    }

    public static function idsWithoutAnActiveRow(): iterable
    {
        yield 'no row' => [999];
        yield 'a soft-deleted row' => [3];
        yield 'an ID the key type rejects' => ['007'];
    }

    public function testAPatchThatChangesNothingStillReturnsTheModel(): void
    {
        $before = $this->stored();

        $item = $this->items->updateOrFail(1, ['sku' => 'a', 'amount' => 10]);

        self::assertSame([1, 'a', 10, 'first'], [$item->id, $item->sku, $item->amount, $item->note]);
        self::assertSame($before, $this->stored());
    }

    public function testARowTheUpdateReportsAsUnaffectedIsStillFound(): void
    {
        // MySQL counts no affected row for a patch that leaves the row as it is.
        $statements = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('getConfiguration')->willReturn(new Configuration());
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('createQueryBuilder')->willReturnCallback(
            static fn(): QueryBuilder => new QueryBuilder($connection),
        );
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 0;
            },
        );
        $connection->method('executeQuery')->willReturnCallback(
            function (string $sql) use (&$statements): Result {
                $statements[] = $sql;
                $result = $this->createStub(Result::class);
                $result->method('fetchAllAssociative')->willReturn([
                    ['id' => 1, 'sku' => 'a', 'amount' => 10, 'note' => 'first', 'deleted_at' => null],
                ]);

                return $result;
            },
        );

        $item = (new Repository($connection, $this->mapping()))->updateOrFail(1, ['sku' => 'a']);

        self::assertSame([1, 'a', 10, 'first'], [$item->id, $item->sku, $item->amount, $item->note]);
        self::assertCount(2, $statements);
        self::assertStringStartsWith('UPDATE `items` SET ', $statements[0]);
        self::assertStringStartsWith('SELECT ', $statements[1]);
    }

    #[DataProvider('invalidPatches')]
    public function testAnInvalidPatchIsRejectedBeforeTheIdIsConsidered(array $patch, string $message): void
    {
        $before = $this->stored();
        $this->log->reset();

        // An active row, no row, a soft-deleted row and an ID the key type rejects: the patch is wrong for all.
        foreach ([1, 999, 3, 'abc', '007'] as $id) {
            try {
                $this->items->updateOrFail($id, $patch);
                self::fail('An invalid patch must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        self::assertSame([], $this->log->statements());
        self::assertSame($before, $this->stored());
    }

    public static function invalidPatches(): iterable
    {
        yield 'the primary key' => [['id' => 2], self::RESERVED];
        yield 'the primary key beside a column' => [['sku' => 'moved', 'id' => 2], self::RESERVED];
        yield 'the primary key set to itself' => [['id' => 1], self::RESERVED];
        yield 'the soft-delete column set to NULL' => [['deleted_at' => null], self::RESERVED];
        yield 'the soft-delete column set to a date' => [
            ['deleted_at' => new DateTimeImmutable('2026-05-06 07:08:09')],
            self::RESERVED,
        ];
        yield 'an unknown column' => [['missing' => 1], 'Unknown mapped column "missing" of "items".'];
        yield 'a misspelled column' => [
            ['amout' => 1],
            'Unknown mapped column "amout" of "items"; did you mean "amount"?',
        ];
        yield 'an unknown column beside a valid one' => [
            ['sku' => 'valid', 'missing' => 1],
            'Unknown mapped column "missing" of "items".',
        ];
        yield 'a list instead of columns' => [['changed'], 'Data must be keyed by mapped column names.'];
        yield 'a decimal in an integer column' => [
            ['amount' => '1.5'],
            'Field "amount" requires an integer or a canonical decimal string.',
        ];
        yield 'an array in a string column' => [
            ['sku' => ['nested']],
            'Field "sku" requires a string, an integer or a Stringable.',
        ];
    }

    #[DataProvider('mappingsThatCannotReturnTheModel')]
    public function testAMappingThatCannotReturnTheModelFailsBeforeSql(
        bool $hydrator,
        ?string $primaryKey,
        string $message,
    ): void {
        $before = $this->stored();
        $items = new Repository($this->connection, $this->mapping(hydrator: $hydrator, primaryKey: $primaryKey));
        $this->log->reset();

        try {
            $items->updateOrFail(1, ['sku' => 'never']);
            self::fail('A mapping that cannot return the model must reject updateOrFail().');
        } catch (LogicException $exception) {
            // Not one of its subclasses, such as the InvalidArgumentException of a bad patch.
            self::assertSame(LogicException::class, $exception::class);
            self::assertSame($message, $exception->getMessage());
        }

        self::assertSame([], $this->log->statements());
        self::assertSame($before, $this->stored());
    }

    public static function mappingsThatCannotReturnTheModel(): iterable
    {
        yield 'no hydrator' => [false, 'id', 'updateOrFail() requires a hydrator; mapping "items" has none.'];
        yield 'no primary key' => [true, null, 'updateOrFail() requires a primary key; mapping "items" has none.'];
        yield 'neither' => [false, null, 'updateOrFail() requires a primary key; mapping "items" has none.'];
    }

    public function testTheSameRowsOnlyMappingStillUpdatesWithUpdate(): void
    {
        // The check is updateOrFail()'s own: the update it is made of needs no hydrator.
        $items = new Repository($this->connection, $this->mapping(hydrator: false));

        self::assertSame(1, $items->update(1, ['sku' => 'rows only']));
        self::assertSame('rows only', $this->stored()[0][1]);
    }

    public function testAFailedUpdateIsNotReadBack(): void
    {
        $before = $this->stored();
        $this->log->reset();

        try {
            $this->items->updateOrFail(1, ['sku' => 'b']);
            self::fail('Expected a unique constraint violation.');
        } catch (UniqueConstraintViolationException) {
            $statements = $this->log->statements();
            self::assertCount(1, $statements);
            self::assertStringStartsWith('UPDATE "items" SET ', $statements[0]);
        }

        self::assertSame($before, $this->stored());
    }

    public function testARowThatIsGoneBetweenTheUpdateAndTheReadIsNotFound(): void
    {
        // Another writer soft-deletes the row after the update, just before it is read.
        $this->log->beforeStatement = function (string $sql): void {
            if (str_starts_with($sql, 'SELECT ')) {
                $this->log->beforeStatement = null;
                $this->connection->executeStatement("UPDATE items SET deleted_at = '2026-06-07 08:09:10' WHERE id = 1");
            }
        };

        try {
            $this->items->updateOrFail(1, ['amount' => 11]);
            self::fail('A row that is gone before the read cannot be returned.');
        } catch (RecordNotFoundException $exception) {
            self::assertSame('items', $exception->table);
            self::assertSame(1, $exception->id);
            self::assertSame(self::NOT_FOUND, $exception->getMessage());
        }
    }

    public function testTheModelIsReadWithTheDefaultSettingsOfTheMapping(): void
    {
        $this->connection->insert('item_translations', ['item_id' => 1, 'locale' => 'en', 'name' => 'Chair']);
        $this->connection->insert('item_translations', ['item_id' => 1, 'locale' => 'uk', 'name' => 'Стілець']);
        $translations = new Translations(
            'item_translations',
            'item_id',
            ['name' => Types::STRING],
            defaultLocale: 'en',
        );
        $items = new Repository($this->connection, $this->mapping(translations: $translations));
        $this->log->reset();

        $item = $items->updateOrFail(1, ['amount' => 11]);

        self::assertSame(11, $item->amount);
        self::assertSame('Chair', $item->name);
        self::assertCount(2, $this->log->statements());
        // A row without a translation in the default locale has the field, as NULL.
        $untranslated = $items->updateOrFail(2, ['amount' => 22]);
        self::assertTrue(property_exists($untranslated, 'name'));
        self::assertNull($untranslated->name);

        // A translated field is not a column of the patch.
        $this->log->reset();
        try {
            $items->updateOrFail(1, ['name' => 'Armchair']);
            self::fail('A translated field is written through translations(), not a patch.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Unknown mapped column "name" of "items".', $exception->getMessage());
        }
        self::assertSame([], $this->log->statements());
        self::assertSame(
            'Chair',
            $this->connection->fetchOne("SELECT name FROM item_translations WHERE item_id = 1 AND locale = 'en'"),
        );
    }

    public function testAMappingWithoutSoftDeleteUpdatesAnyRowOfTheId(): void
    {
        // Without a soft-delete column every row is active, and deleted_at is a column like another.
        $items = new Repository($this->connection, $this->mapping(softDelete: false));

        $item = $items->updateOrFail(3, ['sku' => 'plain', 'deleted_at' => null]);

        self::assertSame([3, 'plain', 30], [$item->id, $item->sku, $item->amount]);
        self::assertNull($item->deleted_at);
        self::assertSame([3, 'plain', 30, 'gone', null], $this->stored()[2]);
    }

    public function testAStringPrimaryKeyAddressesTheRowAndAnEmptyIdIsNotFound(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE currencies (code TEXT PRIMARY KEY, name TEXT NOT NULL, decimals INTEGER NOT NULL DEFAULT 2)',
        );
        $this->connection->insert('currencies', ['code' => 'EUR', 'name' => 'Euro']);
        $this->connection->insert('currencies', ['code' => '978', 'name' => 'Numeric']);
        $currencies = new Repository($this->connection, new Mapping(
            table: 'currencies',
            columns: ['code' => Types::STRING, 'name' => Types::STRING, 'decimals' => Types::INTEGER],
            hydrate: static fn(array $row): WriteCurrency => new WriteCurrency(...$row),
            primaryKey: 'code',
            generatedId: false,
        ));

        $euro = $currencies->updateOrFail('EUR', ['decimals' => 3]);
        self::assertInstanceOf(WriteCurrency::class, $euro);
        self::assertSame(['EUR', 'Euro', 3], [$euro->code, $euro->name, $euro->decimals]);

        // An integer is the key's string.
        self::assertSame('978', $currencies->updateOrFail(978, ['name' => 'Renamed'])->code);
        self::assertSame('Renamed', $this->connection->fetchOne("SELECT name FROM currencies WHERE code = '978'"));

        // For a string key "007" is an ID like another, which here no row has; the empty string no row can have.
        foreach (['007', ''] as $id) {
            try {
                $currencies->updateOrFail($id, ['name' => 'Nobody']);
                self::fail('An ID without a row must not be found.');
            } catch (RecordNotFoundException $exception) {
                self::assertSame('currencies', $exception->table);
                self::assertSame($id, $exception->id);
            }
        }
        self::assertSame(
            ['Renamed', 'Euro'],
            $this->connection->fetchFirstColumn('SELECT name FROM currencies ORDER BY code'),
        );
    }

    public function testAModelMappedFromItsConstructorComesBackWithThePatchedEnum(): void
    {
        $this->connection->executeStatement('CREATE TABLE articles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT \'draft\',
            views INTEGER NOT NULL DEFAULT 0,
            featured BOOLEAN NOT NULL DEFAULT 0,
            deleted_at DATETIME
        )');
        $this->connection->insert('articles', ['id' => 4, 'title' => 'Typed']);
        $articles = new Repository(
            $this->connection,
            Mapping::of(WriteArticle::class, 'articles', softDeleteColumn: 'deleted_at'),
        );

        $article = $articles->updateOrFail(4, ['status' => WriteArticleStatus::Published, 'featured' => true]);

        self::assertInstanceOf(WriteArticle::class, $article);
        self::assertSame(4, $article->id);
        self::assertSame('Typed', $article->title);
        self::assertSame(WriteArticleStatus::Published, $article->status);
        self::assertTrue($article->featured);
        self::assertSame('published', $this->connection->fetchOne('SELECT status FROM articles WHERE id = 4'));
    }

    private function mapping(
        bool $hydrator = true,
        ?string $primaryKey = 'id',
        bool $softDelete = true,
        ?Translations $translations = null,
    ): Mapping {
        return new Mapping(
            table: 'items',
            columns: [
                'id' => Types::INTEGER,
                'sku' => Types::STRING,
                'amount' => Types::INTEGER,
                'note' => Types::STRING,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: $hydrator ? static fn(array $row): object => (object) $row : null,
            primaryKey: $primaryKey,
            softDeleteColumn: $softDelete ? 'deleted_at' : null,
            translations: $translations,
        );
    }

    /**
     * The rows as the table holds them, read past the repository.
     *
     * @return list<list<mixed>>
     */
    private function stored(): array
    {
        return $this->connection->fetchAllNumeric('SELECT id, sku, amount, note, deleted_at FROM items ORDER BY id');
    }
}
