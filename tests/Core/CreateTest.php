<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Solo\Repository\Mapping;
use Solo\Repository\RecordNotFoundException;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Core\Fixtures\WriteArticle;
use Solo\Repository\Tests\Core\Fixtures\WriteArticleStatus;
use Solo\Repository\Tests\Core\Fixtures\WriteCurrency;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\TransactionManager;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;
use Stringable;

final class CreateTest extends TestCase
{
    private Connection $connection;
    private QueryLog $log;
    private Repository $articles;

    protected function setUp(): void
    {
        $this->log = new QueryLog();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($this->log)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->connection->executeStatement('CREATE TABLE articles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL UNIQUE DEFAULT \'untitled\',
            status TEXT NOT NULL DEFAULT \'draft\',
            views INTEGER NOT NULL DEFAULT 0,
            featured BOOLEAN NOT NULL DEFAULT 0,
            deleted_at DATETIME,
            unmapped TEXT DEFAULT \'not mapped\'
        )');
        $this->connection->executeStatement('CREATE TABLE article_translations (
            article_id INTEGER NOT NULL,
            locale TEXT NOT NULL,
            headline TEXT,
            PRIMARY KEY (article_id, locale)
        )');
        $this->connection->executeStatement('CREATE TABLE currencies (
            code TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            decimals INTEGER NOT NULL DEFAULT 2
        )');
        $this->articles = new Repository($this->connection, $this->articleMapping());
        $this->log->reset();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testInsertsTheRowAndReturnsItReadBackByItsGeneratedIdInTwoStatements(): void
    {
        $article = $this->articles->create(['title' => 'First']);

        self::assertSame(1, $article->id);
        self::assertSame('First', $article->title);
        $statements = $this->log->statements();
        self::assertCount(2, $statements);
        self::assertSame('INSERT INTO "articles" ("title") VALUES (?)', $statements[0]);
        self::assertStringStartsWith('SELECT ', $statements[1]);
        self::assertSame([1], array_values($this->log->queries[1]['params']));

        // Each create reads its own row.
        $this->log->reset();
        $second = $this->articles->create(['title' => 'Second']);
        self::assertSame(2, $second->id);
        self::assertSame('Second', $second->title);
        self::assertCount(2, $this->log->statements());
        self::assertSame(2, $this->storedArticles());
    }

    public function testTheModelCarriesTheColumnDefaultsTheInsertOmitted(): void
    {
        $article = $this->articles->create(['title' => 'Defaults']);

        self::assertSame('draft', $article->status);
        self::assertSame(0, $article->views);
        self::assertFalse($article->featured);
        self::assertNull($article->deleted_at);
        // The model is the mapped row: a column the mapping leaves out is not read.
        self::assertSame(
            ['deleted_at', 'featured', 'id', 'status', 'title', 'views'],
            $this->sortedKeys(get_object_vars($article)),
        );
    }

    public function testEmptyDataCreatesARowOfDefaultsOnly(): void
    {
        $article = $this->articles->create([]);

        self::assertSame(1, $article->id);
        self::assertSame('untitled', $article->title);
        self::assertSame('draft', $article->status);
        self::assertSame(0, $article->views);
        self::assertCount(2, $this->log->statements());
    }

    public function testTheModelHoldsTheValuesAsTheTableStoresThemNotAsTheyWereGiven(): void
    {
        $title = new class implements Stringable {
            public function __toString(): string
            {
                return 'Stringable title';
            }
        };

        $article = $this->articles->create(['title' => $title, 'views' => '7', 'featured' => 1]);

        self::assertSame('Stringable title', $article->title);
        self::assertSame(7, $article->views);
        self::assertTrue($article->featured);
    }

    public function testAnExplicitIdOfAGeneratedKeyIsTheIdOfTheModel(): void
    {
        self::assertSame(10, $this->articles->create(['id' => 10, 'title' => 'Ten'])->id);
        // A canonical integer string is the same ID, and the model holds it in the type of the key.
        self::assertSame(12, $this->articles->create(['id' => '12', 'title' => 'Twelve'])->id);
        // The sequence goes on after the explicit IDs.
        self::assertSame(13, $this->articles->create(['title' => 'Generated'])->id);
        self::assertSame(3, $this->storedArticles());
    }

    public function testAMappingWithoutAGeneratedIdCreatesTheRowOfTheIdItIsGiven(): void
    {
        $articles = new Repository($this->connection, $this->articleMapping(generatedId: false));

        $article = $articles->create(['id' => 42, 'title' => 'Explicit']);

        self::assertSame(42, $article->id);
        self::assertSame('Explicit', $article->title);
        self::assertSame('draft', $article->status);
        self::assertSame(
            ['INSERT INTO "articles" ("id", "title") VALUES (?, ?)'],
            array_slice($this->log->statements(), 0, 1),
        );
        self::assertCount(2, $this->log->statements());
        self::assertSame(43, $articles->create(['id' => '43', 'title' => 'From a string'])->id);
    }

    public function testAMappingWithoutAGeneratedIdRejectsDataWithoutTheIdBeforeSql(): void
    {
        $articles = new Repository($this->connection, $this->articleMapping(generatedId: false));

        try {
            $articles->create(['title' => 'No ID']);
            self::fail('A row without its explicit ID must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('An explicit primary key is required by this mapping.', $exception->getMessage());
        }

        self::assertSame([], $this->log->statements());
        self::assertSame(0, $this->storedArticles());
    }

    public function testAStringPrimaryKeyIsReadBackAsTheStringItIs(): void
    {
        $currencies = new Repository($this->connection, $this->currencyMapping());

        $euro = $currencies->create(['code' => 'EUR', 'name' => 'Euro']);

        self::assertInstanceOf(WriteCurrency::class, $euro);
        self::assertSame('EUR', $euro->code);
        self::assertSame('Euro', $euro->name);
        self::assertSame(2, $euro->decimals);
        self::assertSame([
            'INSERT INTO "currencies" ("code", "name") VALUES (?, ?)',
        ], array_slice($this->log->statements(), 0, 1));
        self::assertCount(2, $this->log->statements());

        // A key that looks like a number is still the string the table holds.
        self::assertSame('007', $currencies->create(['code' => '007', 'name' => 'Bond', 'decimals' => 0])->code);
        // An integer given for a string key is that key's string.
        self::assertSame('978', $currencies->create(['code' => 978, 'name' => 'Numeric'])->code);
        self::assertSame(
            ['007', '978', 'EUR'],
            $this->connection->fetchFirstColumn('SELECT code FROM currencies ORDER BY code'),
        );
    }

    public function testARowInsertedAsSoftDeletedIsReturnedThoughDefaultReadsDoNotSeeIt(): void
    {
        $articles = new Repository($this->connection, $this->articleMapping(softDelete: true));
        $deletedAt = new DateTimeImmutable('2026-03-04 05:06:07');

        $archived = $articles->create(['title' => 'Archived', 'deleted_at' => $deletedAt]);

        self::assertSame(1, $archived->id);
        self::assertSame('Archived', $archived->title);
        self::assertEquals($deletedAt, $archived->deleted_at);
        self::assertCount(2, $this->log->statements());
        self::assertNull($articles->find(1));
        self::assertSame(1, $articles->withVisibility(Visibility::Deleted)->findOrFail(1)->id);

        // An active row of the same mapping is returned as well.
        $live = $articles->create(['title' => 'Live']);
        self::assertSame(2, $live->id);
        self::assertNull($live->deleted_at);
        self::assertSame(2, $articles->findOrFail(2)->id);
    }

    public function testATranslatedMappingReturnsTheModelInItsDefaultLocale(): void
    {
        $this->translate(5, 'en', 'Hello');
        $this->translate(5, 'uk', 'Привіт');
        $articles = new Repository($this->connection, $this->articleMapping(
            translations: new Translations(
                'article_translations',
                'article_id',
                ['headline' => Types::STRING],
                defaultLocale: 'en',
            ),
        ));
        $this->log->reset();

        // A new row has no translation yet: the translated field is there and NULL.
        $fresh = $articles->create(['title' => 'Fresh']);
        self::assertSame(1, $fresh->id);
        self::assertTrue(property_exists($fresh, 'headline'));
        self::assertNull($fresh->headline);
        self::assertCount(2, $this->log->statements());

        // A translation that already waits for the ID is read in the default locale.
        $translated = $articles->create(['id' => 5, 'title' => 'Translated']);
        self::assertSame(5, $translated->id);
        self::assertSame('Hello', $translated->headline);
    }

    public function testATranslatedMappingWithoutADefaultLocaleReturnsNullTranslatedFields(): void
    {
        $this->translate(5, 'en', 'Hello');
        $articles = new Repository($this->connection, $this->articleMapping(
            translations: new Translations('article_translations', 'article_id', ['headline' => Types::STRING]),
        ));

        $article = $articles->create(['id' => 5, 'title' => 'No locale']);

        self::assertSame(5, $article->id);
        self::assertTrue(property_exists($article, 'headline'));
        self::assertNull($article->headline);
    }

    public function testATranslatedFieldIsNotAColumnCreateWrites(): void
    {
        $articles = new Repository($this->connection, $this->articleMapping(
            translations: new Translations(
                'article_translations',
                'article_id',
                ['headline' => Types::STRING],
                defaultLocale: 'en',
            ),
        ));
        $this->log->reset();

        try {
            $articles->create(['title' => 'Translated', 'headline' => 'Hello']);
            self::fail('A translated field is written through translations(), not create().');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Unknown mapped column "headline" of "articles".', $exception->getMessage());
        }

        self::assertSame([], $this->log->statements());
        self::assertSame(0, $this->storedArticles());
    }

    #[DataProvider('mappingsThatCannotReadTheRowBack')]
    public function testAMappingThatCannotReadTheRowBackInsertsNothing(
        bool $hydrator,
        ?string $primaryKey,
        string $message,
    ): void {
        $articles = new Repository(
            $this->connection,
            $this->articleMapping(hydrator: $hydrator, primaryKey: $primaryKey),
        );
        $this->log->reset();

        try {
            $articles->create(['title' => 'Never stored']);
            self::fail('A mapping that cannot return the model must reject create().');
        } catch (LogicException $exception) {
            // Not one of its subclasses, such as the InvalidArgumentException of bad data.
            self::assertSame(LogicException::class, $exception::class);
            self::assertSame($message, $exception->getMessage());
        }

        self::assertSame([], $this->log->statements());
        self::assertSame(0, $this->storedArticles());
    }

    public static function mappingsThatCannotReadTheRowBack(): iterable
    {
        yield 'no hydrator' => [false, 'id', 'create() requires a hydrator; mapping "articles" has none.'];
        yield 'no primary key' => [true, null, 'create() requires a primary key; mapping "articles" has none.'];
        yield 'neither' => [false, null, 'create() requires a primary key; mapping "articles" has none.'];
    }

    public function testTheSameRowsOnlyMappingStillInsertsWithInsertGetId(): void
    {
        // The check is create()'s own: the insert it is made of needs no hydrator.
        $articles = new Repository($this->connection, $this->articleMapping(hydrator: false));

        self::assertSame(1, $articles->insertGetId(['title' => 'Rows only']));
        self::assertSame(1, $this->storedArticles());
    }

    #[DataProvider('invalidData')]
    public function testInvalidDataIsRejectedBeforeSql(array $data, string $message): void
    {
        try {
            $this->articles->create($data);
            self::fail('Invalid data must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame($message, $exception->getMessage());
        }

        self::assertSame([], $this->log->statements());
        self::assertSame(0, $this->storedArticles());
    }

    public static function invalidData(): iterable
    {
        yield 'unknown column' => [
            ['title' => 'Valid', 'unmapped' => 'x'],
            'Unknown mapped column "unmapped" of "articles".',
        ];
        yield 'misspelled column' => [
            ['tittle' => 'Typo'],
            'Unknown mapped column "tittle" of "articles"; did you mean "title"?',
        ];
        yield 'a list instead of columns' => [['First'], 'Data must be keyed by mapped column names.'];
        yield 'a word in an integer column' => [
            ['title' => 'Valid', 'views' => 'many'],
            'Field "views" requires an integer or a canonical decimal string.',
        ];
        yield 'a float in an integer column' => [
            ['title' => 'Valid', 'views' => 1.5],
            'Field "views" requires an integer or a canonical decimal string.',
        ];
        yield 'a word in a boolean column' => [
            ['title' => 'Valid', 'featured' => 'yes'],
            'Field "featured" requires a boolean, 0 or 1.',
        ];
        yield 'an array in a string column' => [
            ['title' => ['Nested']],
            'Field "title" requires a string, an integer or a Stringable.',
        ];
        yield 'a noncanonical explicit ID' => [
            ['id' => '007', 'title' => 'Valid'],
            'Field "id" requires an integer or a canonical decimal string.',
        ];
        yield 'a NULL explicit ID' => [
            ['id' => null, 'title' => 'Valid'],
            'An explicit primary key must be an integer or string.',
        ];
    }

    public function testAFailedInsertIsNotReadBack(): void
    {
        $this->articles->create(['title' => 'Taken']);
        $this->log->reset();

        try {
            $this->articles->create(['title' => 'Taken']);
            self::fail('Expected a unique constraint violation.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame(['INSERT INTO "articles" ("title") VALUES (?)'], $this->log->statements());
        }

        self::assertSame(1, $this->storedArticles());
    }

    public function testARowRemovedBetweenTheInsertAndTheReadIsReportedAsNotFound(): void
    {
        // Another writer deletes the row after the insert, just before create() reads it.
        $this->log->beforeStatement = function (string $sql): void {
            if (str_starts_with($sql, 'SELECT ')) {
                $this->log->beforeStatement = null;
                $this->connection->executeStatement('DELETE FROM articles');
            }
        };

        try {
            $this->articles->create(['title' => 'Short-lived']);
            self::fail('A row that is gone before the read cannot be returned.');
        } catch (RecordNotFoundException $exception) {
            self::assertSame('articles', $exception->table);
            self::assertSame(1, $exception->id);
            self::assertSame('No visible row of "articles" has the requested ID.', $exception->getMessage());
        }

        $statements = $this->log->statements();
        self::assertCount(3, $statements);
        self::assertStringStartsWith('INSERT ', $statements[0]);
        self::assertStringStartsWith('SELECT ', $statements[1]);
        self::assertSame('DELETE FROM articles', $statements[2]);
    }

    public function testCreateTakesPartInTheSurroundingTransaction(): void
    {
        $transactions = new TransactionManager($this->connection);
        $failure = new RuntimeException('Abort the operation');

        try {
            $transactions->run(function () use ($failure): void {
                // The read sees the row of its own transaction.
                self::assertSame('Rolled back', $this->articles->create(['title' => 'Rolled back'])->title);
                throw $failure;
            });
            self::fail('The operation must fail.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame(0, $this->storedArticles());

        $kept = $transactions->run(fn (): object => $this->articles->create(['title' => 'Committed']));
        self::assertSame('Committed', $kept->title);
        self::assertSame(1, $this->storedArticles());
    }

    public function testAModelMappedFromItsConstructorIsBuiltWithItsDefaultsAndEnums(): void
    {
        $articles = new Repository(
            $this->connection,
            Mapping::of(WriteArticle::class, 'articles', softDeleteColumn: 'deleted_at'),
        );
        $this->log->reset();

        $draft = $articles->create(['title' => 'Typed']);

        self::assertInstanceOf(WriteArticle::class, $draft);
        self::assertSame(1, $draft->id);
        self::assertSame('Typed', $draft->title);
        self::assertSame(WriteArticleStatus::Draft, $draft->status);
        self::assertSame(0, $draft->views);
        self::assertFalse($draft->featured);
        self::assertNull($draft->deleted_at);
        self::assertCount(2, $this->log->statements());

        // A backed enum is written as its backing value and read back as the case.
        $published = $articles->create([
            'title' => 'Out',
            'status' => WriteArticleStatus::Published,
            'views' => 3,
            'featured' => true,
        ]);
        self::assertSame(2, $published->id);
        self::assertSame(WriteArticleStatus::Published, $published->status);
        self::assertSame(3, $published->views);
        self::assertTrue($published->featured);
        self::assertSame('published', $this->connection->fetchOne('SELECT status FROM articles WHERE id = 2'));
    }

    public function testAnImmutableModelIsBuiltOnceByTheHydratorFromTheStoredRow(): void
    {
        $rows = [];
        $currencies = new Repository($this->connection, $this->currencyMapping(
            static function (array $row) use (&$rows): WriteCurrency {
                $rows[] = $row;

                return new WriteCurrency(...$row);
            },
        ));

        $yen = $currencies->create(['code' => 'JPY', 'name' => 'Yen', 'decimals' => '0']);

        self::assertTrue((new ReflectionClass($yen))->isReadOnly());
        self::assertInstanceOf(WriteCurrency::class, $yen);
        self::assertSame(['JPY', 'Yen', 0], [$yen->code, $yen->name, $yen->decimals]);
        // The hydrator gets the row once, as the table stores it: with the converted default types.
        self::assertSame([['code' => 'JPY', 'name' => 'Yen', 'decimals' => 0]], $rows);

        $euro = $currencies->create(['code' => 'EUR', 'name' => 'Euro']);
        self::assertNotSame($yen, $euro);
        self::assertSame(2, $euro->decimals);
        self::assertCount(2, $rows);
    }

    private function articleMapping(
        bool $hydrator = true,
        ?string $primaryKey = 'id',
        bool $generatedId = true,
        bool $softDelete = false,
        ?Translations $translations = null,
    ): Mapping {
        return new Mapping(
            table: 'articles',
            columns: [
                'id' => Types::INTEGER,
                'title' => Types::STRING,
                'status' => Types::STRING,
                'views' => Types::INTEGER,
                'featured' => Types::BOOLEAN,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: $hydrator ? static fn(array $row): object => (object) $row : null,
            primaryKey: $primaryKey,
            generatedId: $generatedId,
            softDeleteColumn: $softDelete ? 'deleted_at' : null,
            translations: $translations,
        );
    }

    private function currencyMapping(?callable $hydrate = null): Mapping
    {
        return new Mapping(
            table: 'currencies',
            columns: ['code' => Types::STRING, 'name' => Types::STRING, 'decimals' => Types::INTEGER],
            hydrate: $hydrate ?? static fn(array $row): WriteCurrency => new WriteCurrency(...$row),
            primaryKey: 'code',
            generatedId: false,
        );
    }

    private function translate(int $id, string $locale, string $headline): void
    {
        $this->connection->insert(
            'article_translations',
            ['article_id' => $id, 'locale' => $locale, 'headline' => $headline],
        );
    }

    /** Counted past the repository, whatever the mapping can read. */
    private function storedArticles(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM articles');
    }

    /**
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private function sortedKeys(array $values): array
    {
        $keys = array_keys($values);
        sort($keys);

        return $keys;
    }
}
