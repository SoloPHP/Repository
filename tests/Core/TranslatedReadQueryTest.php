<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Solo\Repository\Database;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\ReadQuery;
use Solo\Repository\Repository;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;

final class TranslatedReadQueryTest extends SqliteTestCase
{
    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        $this->connection->executeStatement(
            'CREATE TABLE items ('
            . 'id INTEGER PRIMARY KEY, sku TEXT NOT NULL, enabled BOOLEAN NOT NULL, '
            . 'created_at DATETIME NOT NULL, deleted_at DATETIME, unmapped TEXT)'
        );
        $this->connection->executeStatement(
            'CREATE TABLE item_translations ('
            . 'item_id INTEGER NOT NULL REFERENCES items(id), locale TEXT NOT NULL, '
            . 'name TEXT, description TEXT, UNIQUE(item_id, locale))'
        );
        foreach (range(1, 10) as $id) {
            $this->connection->insert('items', [
                'id' => $id,
                'sku' => 'SKU-' . $id,
                'enabled' => $id === 2 ? 0 : 1,
                'created_at' => '2026-01-02 03:04:05',
                'deleted_at' => $id === 9 ? '2026-02-03 04:05:06' : null,
                'unmapped' => 'not selected',
            ]);
        }
        $translations = [
            [1, 'en', 'Bravo', 'English one'],
            [1, 'uk', null, 'Ukrainian one'],
            [2, 'en', 'Alpha', 'English two'],
            [2, 'uk', 'Zulu', null],
            [3, 'en', 'Charlie', 'English three'],
            [4, 'en', 'Delta', 'English four'],
            [4, 'uk', '', ''],
            [5, 'en', 'Echo', 'English five'],
            [5, 'uk', '0', '0'],
            [6, 'en', 'Foxtrot', 'English six'],
            [6, 'uk', '   ', '  '],
            [7, 'en', null, null],
            [7, 'uk', null, null],
            [9, 'en', 'Hidden EN', 'Deleted English'],
            [9, 'uk', 'Hidden UK', 'Deleted Ukrainian'],
            [10, 'uk', 'Solo', 'Only Ukrainian'],
        ];
        foreach ($translations as [$id, $locale, $name, $description]) {
            $this->connection->insert('item_translations', [
                'item_id' => $id,
                'locale' => $locale,
                'name' => $name,
                'description' => $description,
            ]);
        }
        $this->repository = new Repository(Database::fromDbal($this->connection, parameterLimit: 900), $this->mapping());
        $this->log->reset();
    }

    public function testBareReadUsesOnlyTheDefaultLocale(): void
    {
        self::assertSame('Alpha', $this->repository->find(2)->name);
        self::assertNull($this->repository->find(10)->name);
        self::assertCount(2, $this->log->statements());
        foreach ($this->log->statements() as $sql) {
            self::assertSame(1, $this->joinCount($sql));
        }
    }

    public function testPairsApplyScopesAndFallbackInOneQuery(): void
    {
        $query = $this->repository->where(['id <=' => 3])->withLocale('uk', fallback: 'en');
        self::assertSame(
            [2 => 'English two', 1 => 'Ukrainian one'],
            $query->where(['id <' => 3])->pairs('id', 'description', orderBy: ['id' => 'DESC']),
        );
        self::assertCount(1, $this->log->statements());
        self::assertSame(2, $this->joinCount($this->log->statements()[0]));
    }

    public function testFallbackIsResolvedIndependentlyForEachField(): void
    {
        $query = $this->repository->withLocale('uk', fallback: 'en');

        self::assertSame(
            [
                ['id' => 1, 'name' => 'Bravo', 'description' => 'Ukrainian one'],
                ['id' => 2, 'name' => 'Zulu', 'description' => 'English two'],
                ['id' => 3, 'name' => 'Charlie', 'description' => 'English three'],
            ],
            $query->where(['id IN' => [1, 2, 3]])->rows(['id', 'name', 'description'], ['id' => 'ASC']),
        );
        self::assertCount(1, $this->log->statements());
        self::assertSame(2, $this->joinCount($this->log->statements()[0]));
    }

    public function testEmptyZeroAndWhitespaceTranslationsDoNotFallBack(): void
    {
        self::assertSame(
            [
                ['id' => 4, 'name' => '', 'description' => ''],
                ['id' => 5, 'name' => '0', 'description' => '0'],
                ['id' => 6, 'name' => '   ', 'description' => '  '],
            ],
            $this->repository->withLocale('uk', 'en')->where(['id IN' => [4, 5, 6]])->rows(
                ['id', 'name', 'description'], ['id' => 'ASC'],
            ),
        );
    }

    public function testMissingAndAllNullTranslationsPreserveOwnersWithNullFields(): void
    {
        self::assertSame(
            [
                ['id' => 7, 'name' => null, 'description' => null],
                ['id' => 8, 'name' => null, 'description' => null],
                ['id' => 10, 'name' => 'Solo', 'description' => 'Only Ukrainian'],
            ],
            $this->repository->withLocale('uk', 'en')->where(['id IN' => [7, 8, 10]])->rows(
                ['id', 'name', 'description'], ['id' => 'ASC'],
            ),
        );
    }

    public function testExplicitNoFallbackAndEqualFallbackUseOneLocaleJoin(): void
    {
        foreach ([null, 'uk'] as $fallback) {
            $this->log->reset();
            $item = $this->repository->withLocale('uk', $fallback)->find(1);
            self::assertNull($item->name);
            self::assertSame('Ukrainian one', $item->description);
            self::assertSame(1, $this->joinCount($this->log->statements()[0]));
            self::assertSame(1, count(array_filter(
                $this->log->queries[0]['params'],
                static fn(mixed $value): bool => $value === 'uk',
            )));
        }
    }

    public function testHydratorReceivesAllMappedTypedAndTranslatedFields(): void
    {
        $item = $this->repository->withLocale('uk', 'en')->find(2);

        self::assertSame(
            ['id', 'sku', 'enabled', 'created_at', 'deleted_at', 'name', 'description'],
            array_keys(get_object_vars($item)),
        );
        self::assertSame(2, $item->id);
        self::assertFalse($item->enabled);
        self::assertInstanceOf(DateTimeImmutable::class, $item->created_at);
        self::assertSame('Zulu', $item->name);
        self::assertSame('English two', $item->description);
    }

    public function testPartialProjectionDoesNotHydrateOrAddOtherFields(): void
    {
        $mapping = $this->mapping(static function (): object {
            throw new RuntimeException('Partial rows must not hydrate.');
        });
        $repository = new Repository($this->db, $mapping);

        self::assertSame(
            [['id' => 1, 'name' => 'Bravo']],
            $repository->withLocale('uk', 'en')->where(['id' => 1])->rows(['id', 'name']),
        );
        self::assertStringNotContainsString('description', $this->log->statements()[0]);
        self::assertSame(2, $this->joinCount($this->log->statements()[0]));
    }

    #[DataProvider('translatedOperators')]
    public function testAllFilterOperatorsUseTheDisplayedResolvedValue(
        string $condition,
        mixed $value,
        array $expectedIds,
    ): void {
        $query = $this->repository->withLocale('uk', 'en');
        $criteria = Filter::all(['id IN' => [1, 2, 3, 7, 8]], [$condition => $value]);
        $rows = $query->where($criteria)->rows(['id', 'name'], ['id' => 'ASC']);

        self::assertSame($expectedIds, array_column($rows, 'id'));
        $names = [1 => 'Bravo', 2 => 'Zulu', 3 => 'Charlie', 7 => null, 8 => null];
        foreach ($rows as $row) {
            self::assertSame($names[$row['id']], $row['name']);
        }
        self::assertSame(count($expectedIds), $query->where($criteria)->count());
        self::assertSame($expectedIds !== [], $query->where($criteria)->exists());
        self::assertCount(3, $this->log->statements());
        foreach ($this->log->statements() as $sql) {
            self::assertSame(2, $this->joinCount($sql));
        }
    }

    public static function translatedOperators(): array
    {
        return [
            'equal' => ['name', 'Bravo', [1]],
            'not equal' => ['name !=', 'Bravo', [2, 3]],
            'greater' => ['name >', 'Bravo', [2, 3]],
            'greater or equal' => ['name >=', 'Charlie', [2, 3]],
            'less' => ['name <', 'Charlie', [1]],
            'less or equal' => ['name <=', 'Charlie', [1, 3]],
            'in' => ['name IN', ['Bravo', 'Charlie'], [1, 3]],
            'not in' => ['name NOT IN', ['Bravo', 'Charlie'], [2]],
            'like' => ['name LIKE', 'Br%', [1]],
            'not like' => ['name NOT LIKE', 'Br%', [2, 3]],
            'null' => ['name', null, [7, 8]],
            'not null' => ['name !=', null, [1, 2, 3]],
        ];
    }

    public function testLogicalGroupsKeepFallbackAndSoftDeleteSemantics(): void
    {
        $criteria = Filter::all(
            Filter::any(['name' => 'Bravo'], ['name LIKE' => 'Hidden%'], ['name' => 'Zulu']),
            Filter::not(['name' => 'Zulu']),
        );
        $query = $this->repository->withLocale('uk', 'en');

        self::assertSame([1], array_column($query->where($criteria)->rows(['id']), 'id'));
        self::assertSame(
            [1, 9],
            array_column($query->withVisibility(Visibility::All)->where($criteria)->rows(['id'], ['id' => 'ASC']), 'id'),
        );
        self::assertSame(
            [3],
            array_column($query->where(Filter::all(
                ['id IN' => [1, 3, 7, 8]],
                Filter::not(['name' => 'Bravo']),
            ))->rows(['id']), 'id'),
        );
        self::assertSame([], $query->where(['name IN' => []])->rows(['id']));
    }

    public function testSortingUsesResolvedValuesEvenWithBaseOnlyProjection(): void
    {
        $query = $this->repository->withLocale('uk', 'en');
        $criteria = ['id IN' => [1, 2, 3]];

        self::assertSame(
            [
                ['id' => 1, 'name' => 'Bravo'],
                ['id' => 3, 'name' => 'Charlie'],
                ['id' => 2, 'name' => 'Zulu'],
            ],
            $query->where($criteria)->rows(['id', 'name'], ['name' => 'ASC', 'id' => 'ASC']),
        );
        self::assertSame(
            [['id' => 3]],
            $query->where($criteria)->rows(['id'], ['name' => 'ASC', 'id' => 'ASC'], 1, 1),
        );
        self::assertSame(2, $this->joinCount($this->log->statements()[1]));
    }

    public function testBaseProjectionCountAndExistsNeedNoTranslationJoins(): void
    {
        $query = $this->repository->withLocale('uk', 'en');

        self::assertSame([['id' => 1, 'sku' => 'SKU-1']], $query->where(['id' => 1])->rows(['id', 'sku']));
        self::assertSame(8, $query->where(['enabled' => true])->count());
        self::assertTrue($query->where(['id' => 1])->exists());
        self::assertCount(3, $this->log->statements());
        foreach ($this->log->statements() as $index => $sql) {
            self::assertSame(0, $this->joinCount($sql));
            self::assertNotContains('uk', $this->log->queries[$index]['params']);
            self::assertNotContains('en', $this->log->queries[$index]['params']);
        }
    }

    public function testLocaleAndVisibilityBranchesPreserveEachOtherAndRemainReusable(): void
    {
        $default = $this->repository;
        $uk = $default->withLocale('uk', 'en');
        $deleted = $uk->withVisibility(Visibility::Deleted);
        $deletedEnglish = $deleted->withLocale('en');

        self::assertSame('Zulu', $uk->find(2)->name);
        self::assertSame('Hidden UK', $deleted->find(9)->name);
        self::assertSame('Hidden EN', $deletedEnglish->find(9)->name);
        self::assertSame('Alpha', $default->find(2)->name);
        self::assertNull($uk->find(9));
        self::assertSame('Zulu', $uk->find(2)->name);
    }

    public function testLocaleOnUntranslatedMappingIsAllowedAndAddsNoJoins(): void
    {
        $repository = new Repository($this->db, $this->mapping(translated: false));
        $item = $repository->withLocale('uk', 'en')->find(1);

        self::assertSame('SKU-1', $item->sku);
        self::assertObjectNotHasProperty('name', $item);
        self::assertSame(0, $this->joinCount($this->log->statements()[0]));
        self::assertNotContains('uk', $this->log->queries[0]['params']);
    }

    public function testLocaleValuesAreBoundParameters(): void
    {
        $locale = "uk' OR 1=1 --";
        $this->connection->insert('item_translations', [
            'item_id' => 1,
            'locale' => $locale,
            'name' => 'Exact unusual locale',
            'description' => null,
        ]);
        $this->log->reset();

        $item = $this->repository->withLocale($locale, 'en')->find(1);
        self::assertSame('Exact unusual locale', $item->name);
        self::assertSame('English one', $item->description);
        self::assertStringNotContainsString($locale, $this->log->statements()[0]);
        self::assertContains($locale, $this->log->queries[0]['params']);
        self::assertContains('en', $this->log->queries[0]['params']);
    }

    public function testEmptyLocalesAndInvalidLogicalFieldsFailBeforeSql(): void
    {
        foreach ([['', null], ['   ', null], ["\t\n", null], ['uk', ''], ['uk', ' ']] as [$locale, $fallback]) {
            try {
                $this->repository->withLocale($locale, $fallback);
                self::fail('Empty locales must be rejected when configuring the query.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->log->statements());
            }
        }

        $query = $this->repository->withLocale('uk', 'en');
        $requests = [
            fn () => $query->rows(['missing']),
            fn () => $query->where(['translations.name' => 'Bravo'])->rows(['name']),
            fn () => $query->rows(['name'], ['COALESCE(name, description)' => 'ASC']),
            fn () => $query->where(['name >' => null])->all(),
            fn () => $query->where(Filter::all(['name IN' => []], ['missing' => 1]))->all(),
        ];
        foreach ($requests as $request) {
            try {
                $request();
                self::fail('Invalid logical fields must not become SQL.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->log->statements());
            }
        }
    }

    public function testBaseWritesRejectTranslatedFieldsAndPredicatesBeforeSql(): void
    {
        $requests = [
            ['insert', [['sku' => 'new', 'name' => 'Translation']]],
            ['insertMany', [[['sku' => 'new', 'name' => 'Translation']]]],
            ['update', [1, ['name' => 'Translation']]],
            ['updateBy', [['name' => 'Bravo'], ['sku' => 'changed']]],
            ['deleteBy', [Filter::any(['id' => 1], ['description' => 'English one'])]],
        ];
        foreach ($requests as [$method, $arguments]) {
            try {
                $this->repository->{$method}(...$arguments);
                self::fail('Base writes must reject translated fields.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->log->statements());
            }
        }
    }

    public function testKeysetRetainsLocaleFallbackTranslatedCriteriaAndVisibility(): void
    {
        $query = $this->repository->withVisibility(Visibility::All)->withLocale('uk', 'en');
        $items = iterator_to_array($query->where(['name IN' => ['Bravo', 'Charlie', 'Hidden UK', 'Solo']])->iterateById(
            batchSize: 2,
        ), false);

        self::assertSame([1, 3, 9, 10], array_column($items, 'id'));
        self::assertSame(['Bravo', 'Charlie', 'Hidden UK', 'Solo'], array_column($items, 'name'));
        self::assertCount(3, $this->log->statements());
        foreach ($this->log->statements() as $sql) {
            self::assertSame(2, $this->joinCount($sql));
            self::assertStringNotContainsString('OFFSET', $sql);
            self::assertStringNotContainsString('COUNT(', $sql);
        }
    }

    public function testProjectionParameterBudgetIncludesEveryLocaleJoin(): void
    {
        foreach ([['en', null, 899], ['uk', 'en', 898]] as [$locale, $fallback, $count]) {
            $this->log->reset();
            $query = $this->repository->withLocale($locale, $fallback);
            self::assertCount(9, $query->where(['id IN' => range(1, $count)])->rows(['id', 'name']));
            self::assertCount(900, $this->log->queries[0]['params']);

            $this->log->reset();
            try {
                $query->where(['id IN' => range(1, $count + 1)])->rows(['id', 'name']);
                self::fail('Locale parameters must count toward the query limit.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->log->statements());
            }
        }
    }

    public function testKeysetParameterBudgetReservesLocalesAndContinuationEagerly(): void
    {
        foreach ([['en', null, 898], ['uk', 'en', 897]] as [$locale, $fallback, $count]) {
            $this->log->reset();
            $query = $this->repository->withLocale($locale, $fallback);
            $iterable = $query->where(['id IN' => range(1, $count)])->iterateById(batchSize: 2);
            self::assertSame([], $this->log->statements());
            self::assertCount(9, iterator_to_array($iterable, false));
            self::assertCount(900, $this->log->queries[1]['params']);

            $this->log->reset();
            try {
                $query->where(['id IN' => range(1, $count + 1)])->iterateById(batchSize: 2);
                self::fail('Cursor and locale parameter capacity must be checked before iteration.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->log->statements());
            }
        }
    }

    public function testFilterAndOrderOnlyJoinsAlsoConsumeParameterCapacity(): void
    {
        $query = $this->repository->withLocale('uk', 'en');
        $criteria = ['id IN' => range(1, 897), 'name' => 'Bravo'];
        self::assertSame(1, $query->where($criteria)->count());
        self::assertTrue($query->where($criteria)->exists());
        self::assertCount(900, $this->log->queries[0]['params']);
        self::assertCount(900, $this->log->queries[1]['params']);
        self::assertCount(9, $query->where(['id IN' => range(1, 898)])->rows(['id'], ['name' => 'ASC']));
        self::assertCount(900, $this->log->queries[2]['params']);

        $this->log->reset();
        foreach (['count', 'exists', 'rows'] as $method) {
            try {
                if ($method === 'rows') {
                    $query->where(['id IN' => range(1, 899)])->rows(['id'], ['name' => 'ASC']);
                } else {
                    $query->where(['id IN' => range(1, 898), 'name' => 'Bravo'])->{$method}();
                }
                self::fail('Joins needed only for WHERE or ORDER BY must count toward the parameter limit.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->log->statements());
            }
        }
    }

    public function testFoldedTranslationFiltersDoNotAddUnusedJoinsOrParameters(): void
    {
        $query = $this->repository->withLocale('uk', 'en');
        $criteria = Filter::all(
            ['id IN' => range(1, 900)],
            Filter::any(['name' => 'Bravo'], ['id NOT IN' => []]),
        );

        self::assertCount(9, $query->where($criteria)->rows(['id']));
        self::assertSame(0, $this->joinCount($this->log->statements()[0]));
        self::assertCount(900, $this->log->queries[0]['params']);
        self::assertNotContains('uk', $this->log->queries[0]['params']);
    }

    public function testCustomStringKeyAndReservedIdentifiersResolveWithoutAmbiguousColumns(): void
    {
        $this->connection->executeStatement('CREATE TABLE "order" ("key" TEXT PRIMARY KEY, "language" TEXT)');
        $this->connection->executeStatement(
            'CREATE TABLE "group" ("key" TEXT, "language" TEXT, "select" TEXT, UNIQUE("key", "language"))',
        );
        $this->connection->executeStatement('INSERT INTO "order" VALUES (?, ?)', ['item-1', 'base-language']);
        $this->connection->executeStatement('INSERT INTO "group" VALUES (?, ?, ?)', ['item-1', 'en', 'Chair']);
        $repository = new Repository($this->db, new Mapping(
            table: 'order',
            columns: ['key' => Types::STRING, 'language' => Types::STRING],
            hydrate: static fn(array $row): object => (object) $row,
            primaryKey: 'key',
            generatedId: false,
            translations: new Translations(
                table: 'group',
                foreignKey: 'key',
                columns: ['select'],
                defaultLocale: 'en',
                localeColumn: 'language',
            ),
        ));

        $query = $repository->withLocale('uk', 'en');
        self::assertSame('Chair', $query->find('item-1')->select);
        self::assertSame(
            [['key' => 'item-1', 'language' => 'base-language', 'select' => 'Chair']],
            $query->where(['select' => 'Chair'])->rows(['key', 'language', 'select'], ['select' => 'ASC']),
        );
    }

    private function mapping(?Closure $hydrate = null, bool $translated = true, ?string $defaultLocale = 'en'): Mapping
    {
        return new Mapping(
            table: 'items',
            columns: [
                'id' => Types::INTEGER,
                'sku' => Types::STRING,
                'enabled' => Types::BOOLEAN,
                'created_at' => Types::DATETIME_IMMUTABLE,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: $hydrate ?? static fn(array $row): object => (object) $row,
            softDeleteColumn: 'deleted_at',
            translations: $translated ? new Translations(
                table: 'item_translations',
                foreignKey: 'item_id',
                columns: ['name', 'description'],
                defaultLocale: $defaultLocale,
                localeColumn: 'locale',
            ) : null,
        );
    }

    public function testPagesOfATranslatedOrderBreakTiesByTheKey(): void
    {
        // Items 7, 8 and 10 have no English name and tie on NULL, which SQLite orders first.
        $query = $this->repository->withLocale('en');

        $first = $query->page(new PageRequest(1, 3, ['name' => 'ASC']));
        self::assertSame([7, 8, 10], array_column($first->items, 'id'));
        self::assertSame(9, $first->total);

        $last = $query->page(new PageRequest(3, 3, ['name' => 'DESC']));
        self::assertSame([10, 8, 7], array_column($last->items, 'id'));
        self::assertSame(9, $last->total);
    }

    public function testQueryBuilderJoinsOnlyTheTranslationsItsCriteriaNeed(): void
    {
        $query = $this->repository->withLocale('uk', fallback: 'en');

        $builder = $query->where(['name LIKE' => '%o%'])->dbalQuery('i')->select('i.id')->orderBy('i.id');
        self::assertSame([1, 10], $builder->fetchFirstColumn());
        self::assertSame(2, $this->joinCount($this->log->statements()[0]));
        self::assertStringContainsString('"i_translation"."name"', $this->log->statements()[0]);
        self::assertStringContainsString('"i_fallback"."name"', $this->log->statements()[0]);
        self::assertSame(['uk', 'en', '%o%'], array_values($this->log->queries[0]['params']));

        $this->log->reset();
        self::assertSame([2], $query->where(['enabled' => false])->dbalQuery('i')->select('i.id')->fetchFirstColumn());
        self::assertSame(0, $this->joinCount($this->log->statements()[0]));
    }

    public function testWithoutADefaultLocaleReadsJoinNoTranslationsAndReturnNullText(): void
    {
        $items = new Repository($this->db, $this->mapping(defaultLocale: null));

        $item = $items->find(1);
        self::assertSame([null, null], [$item->name, $item->description]);
        self::assertSame([['id' => 2, 'name' => null]], $items->where(['id' => 2])->rows(['id', 'name']));
        self::assertSame(2, $items->where(['id IN' => [1, 2]])->count());
        self::assertCount(3, $this->log->statements());
        foreach ($this->log->statements() as $sql) {
            self::assertSame(0, $this->joinCount($sql));
        }
        self::assertSame('Bravo', $items->withLocale('en')->find(1)->name);
    }

    #[DataProvider('readsNeedingALocale')]
    public function testTranslatedConditionsSortsAndAggregatesNeedALocaleWithoutADefault(Closure $read): void
    {
        $items = new Repository($this->db, $this->mapping(defaultLocale: null));

        try {
            $read($items);
            self::fail('A translated field without a locale must be rejected.');
        } catch (LogicException $exception) {
            self::assertSame(
                'Translated field "name" needs a locale: read through withLocale() or give the mapping a default locale.',
                $exception->getMessage(),
            );
            self::assertSame([], $this->log->statements());
        }
    }

    public static function readsNeedingALocale(): iterable
    {
        yield 'condition' => [static fn(ReadQuery $query): mixed => $query->where(['name' => 'Bravo'])->all()];
        yield 'order' => [static fn(ReadQuery $query): mixed => $query->all(['name' => 'ASC'])];
        yield 'aggregate' => [static fn(ReadQuery $query): mixed => $query->max('name')];
        yield 'count' => [static fn(ReadQuery $query): mixed => $query->where(['name LIKE' => 'B%'])->count()];
        yield 'query builder' => [static fn(ReadQuery $query): mixed => $query->where(['name' => 'Bravo'])->dbalQuery('i')];
    }

    private function joinCount(string $sql): int
    {
        return substr_count(strtoupper($sql), ' JOIN ');
    }
}
