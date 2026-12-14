<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use Solo\Repository\Database;
use Solo\Repository\Filter;
use Solo\Repository\Load;
use Solo\Repository\Mapping;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\BelongsToMany;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Relations\HasOne;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\RelationModels;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;
use UnexpectedValueException;
use WeakReference;

final class RelationLoaderTest extends SqliteTestCase
{
    use RelationModels;

    private Mapping $categories;
    private Mapping $profiles;
    private Mapping $notes;
    private Mapping $tags;
    private Repository $items;

    protected function setUp(): void
    {
        parent::setUp();
        $schema = [
            'CREATE TABLE categories (id INTEGER PRIMARY KEY, parent_id INTEGER, deleted_at DATETIME)',
            'CREATE TABLE category_translations (category_id INTEGER, locale TEXT, name TEXT, '
                . 'UNIQUE(category_id, locale))',
            'CREATE TABLE items (id INTEGER PRIMARY KEY, category_id INTEGER, sku TEXT, deleted_at DATETIME)',
            'CREATE TABLE item_translations (item_id INTEGER, locale TEXT, name TEXT, UNIQUE(item_id, locale))',
            'CREATE TABLE profiles (id INTEGER PRIMARY KEY, item_id INTEGER, label TEXT)',
            'CREATE TABLE notes (id INTEGER PRIMARY KEY, item_id INTEGER, body TEXT, '
                . 'enabled BOOLEAN, deleted_at DATETIME)',
            'CREATE TABLE tags (id INTEGER PRIMARY KEY, slug TEXT, enabled BOOLEAN, deleted_at DATETIME)',
            'CREATE TABLE tag_translations (tag_id INTEGER, locale TEXT, name TEXT, UNIQUE(tag_id, locale))',
            'CREATE TABLE item_tags (item_id INTEGER, tag_id INTEGER, UNIQUE(item_id, tag_id))',
        ];
        foreach ($schema as $sql) {
            $this->connection->executeStatement($sql);
        }
        $this->connection->executeStatement(
            "INSERT INTO categories VALUES (10, 100, NULL), (20, 100, '2026-01-01 00:00:00'), (100, NULL, NULL)"
        );
        foreach ([10 => 'Category', 20 => 'Hidden category', 100 => 'Parent'] as $id => $name) {
            foreach (['en', 'uk', 'fr'] as $locale) {
                $this->connection->insert('category_translations', [
                    'category_id' => $id, 'locale' => $locale, 'name' => $name . ' ' . strtoupper($locale),
                ]);
            }
        }
        foreach ([1 => 10, 2 => 10, 3 => 20, 4 => null, 5 => 10] as $id => $category) {
            $this->connection->insert('items', [
                'id' => $id,
                'category_id' => $category,
                'sku' => 'SKU-' . $id,
                'deleted_at' => $id === 5 ? '2026-01-01 00:00:00' : null,
            ]);
            foreach (['en', 'uk'] as $locale) {
                $this->connection->insert('item_translations', [
                    'item_id' => $id, 'locale' => $locale, 'name' => 'Item ' . $id . ' ' . strtoupper($locale),
                ]);
            }
        }
        $this->connection->executeStatement("INSERT INTO profiles VALUES (1, 1, 'One'), (2, 2, 'Two')");
        $this->connection->executeStatement(
            "INSERT INTO notes VALUES (21, 1, 'zeta', 0, NULL), (22, 1, 'alpha', 1, NULL), "
            . "(23, 2, 'beta', 1, '2026-01-01 00:00:00'), (24, 2, 'gamma', 1, NULL), "
            . "(25, 3, 'different', 1, NULL)"
        );
        $this->connection->executeStatement(
            "INSERT INTO tags VALUES (101, 'first', 1, NULL), (102, 'second', 1, NULL), "
            . "(103, 'disabled', 0, NULL), (104, 'hidden', 1, '2026-01-01 00:00:00')"
        );
        foreach ([101 => 'Zulu', 102 => 'Alpha', 103 => 'Bravo', 104 => 'Hidden'] as $id => $name) {
            $this->connection->insert('tag_translations', ['tag_id' => $id, 'locale' => 'en', 'name' => $name]);
        }
        $this->connection->executeStatement(
            "INSERT INTO tag_translations VALUES (101, 'uk', NULL), (102, 'uk', 'Beta UK'), "
            . "(103, 'uk', 'Zero UK'), (104, 'uk', 'Hidden UK')"
        );
        $this->connection->executeStatement(
            'INSERT INTO item_tags VALUES (1, 101), (1, 102), (1, 103), (1, 104), (2, 102), (3, 103), (5, 101)'
        );

        $parents = $this->categoryMapping(defaultLocale: 'fr');
        $this->categories = $this->categoryMapping([
            'parent' => new BelongsTo(static fn(): Mapping => $parents, 'parent_id', self::assign('parent')),
        ], 'uk');
        $this->profiles = new Mapping(
            'profiles',
            ['id' => Types::INTEGER, 'item_id' => Types::INTEGER, 'label' => Types::STRING],
            self::model(...),
        );
        $this->notes = new Mapping(
            'notes',
            [
                'id' => Types::INTEGER, 'item_id' => Types::INTEGER, 'body' => Types::STRING,
                'enabled' => Types::BOOLEAN, 'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            self::model(...),
            softDeleteColumn: 'deleted_at',
        );
        $this->tags = new Mapping(
            'tags',
            [
                'id' => Types::INTEGER, 'slug' => Types::STRING,
                'enabled' => Types::BOOLEAN, 'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            self::model(...),
            softDeleteColumn: 'deleted_at',
            translations: new Translations('tag_translations', 'tag_id', ['name'], 'en'),
        );
        $this->items = $this->itemRepository();
        $this->log->reset();
    }

    public function testFourRelationKindsLoadInSixQueriesForPrivateImmutableModels(): void
    {
        $items = $this->items->with([
            'category', 'profile',
            new Load('notes', orderBy: ['body' => 'ASC']),
            new Load('tags', orderBy: ['name' => 'ASC']),
        ])->all(orderBy: ['id' => 'ASC']);

        self::assertSame([1, 2, 3, 4], self::ids($items));
        self::assertCount(6, $this->log->statements());
        self::assertSame(10, $items[0]->relation('category')->value('id'));
        self::assertSame('One', $items[0]->relation('profile')->value('label'));
        self::assertSame([22, 21], self::ids($items[0]->relation('notes')));
        self::assertSame([102, 103, 101], self::ids($items[0]->relation('tags')));
        self::assertNull($items[2]->relation('category'));
        self::assertNull($items[3]->relation('category'));
        self::assertNull($items[3]->relation('profile'));
        self::assertSame([], $items[3]->relation('notes'));
        self::assertSame([], $items[3]->relation('tags'));
        self::assertTrue($items[3]->loaded('tags'));
        self::assertObjectNotHasProperty('id', $items[0]);
    }

    public function testCatalogHasFourQueriesWithSharedBelongsToTargets(): void
    {
        $items = $this->items->with(['category', 'tags'])->where(['id IN' => [1, 2]])->all(['id' => 'ASC']);

        self::assertCount(4, $this->log->statements());
        self::assertSame(10, $items[0]->relation('category')->value('id'));
        self::assertSame($items[0]->relation('category'), $items[1]->relation('category'));
        self::assertSame(['en', 10], array_values($this->log->queries[1]['params']));
    }

    public function testSharedIntegerBelongsToTargetIsFetchedAndHydratedOnce(): void
    {
        $hydrations = 0;
        $categories = new Mapping(
            'categories',
            ['id' => Types::INTEGER, 'parent_id' => Types::INTEGER, 'deleted_at' => Types::DATETIME_IMMUTABLE],
            static function (array $row) use (&$hydrations): object {
                $hydrations++;
                return self::model($row);
            },
            softDeleteColumn: 'deleted_at',
        );
        $items = $this->itemRepository(relations: [
            'category' => new BelongsTo(static fn(): Mapping => $categories, 'category_id', self::assign('category')),
        ]);

        $models = $items->with(['category'])->where(['id IN' => [1, 2, 3, 4]])->all(['id' => 'ASC']);

        self::assertSame(1, $hydrations);
        self::assertSame($models[0]->relation('category'), $models[1]->relation('category'));
        self::assertNull($models[2]->relation('category'));
        self::assertNull($models[3]->relation('category'));
        self::assertSame([10, 20], array_values($this->log->queries[1]['params']));
        self::assertStringNotContainsString('"items"', $this->log->statements()[1]);
    }

    public function testSharedStringBelongsToTargetIsJoinedButHydratedOnce(): void
    {
        $this->connection->executeStatement('CREATE TABLE case_parents (id TEXT PRIMARY KEY COLLATE NOCASE)');
        $this->connection->executeStatement(
            'CREATE TABLE case_owners (id TEXT PRIMARY KEY COLLATE NOCASE, parent_id TEXT)'
        );
        $this->connection->executeStatement("INSERT INTO case_parents VALUES ('parent-a')");
        $this->connection->executeStatement(
            "INSERT INTO case_owners VALUES ('one', 'PARENT-A'), ('three', NULL), ('two', 'parent-a')"
        );
        $hydrations = 0;
        $parents = new Mapping(
            'case_parents',
            ['id' => Types::STRING],
            static function (array $row) use (&$hydrations): object {
                $hydrations++;
                return self::model($row);
            },
        );
        $owners = new Repository($this->db, new Mapping(
            'case_owners',
            ['id' => Types::STRING, 'parent_id' => Types::STRING],
            self::model(...),
            relations: [
                'parent' => new BelongsTo(static fn(): Mapping => $parents, 'parent_id', self::assign('parent')),
            ],
        ));
        $this->log->reset();

        $models = $owners->with(['parent'])->all(orderBy: ['id' => 'ASC']);

        self::assertSame(1, $hydrations);
        self::assertSame('parent-a', $models[0]->relation('parent')->value('id'));
        self::assertNull($models[1]->relation('parent'));
        self::assertSame($models[0]->relation('parent'), $models[2]->relation('parent'));
        self::assertCount(2, $this->log->statements());
        self::assertStringContainsString('"case_owners"', $this->log->statements()[1]);
    }

    public function testLoadFiltersCollectionsWithoutRemovingOwners(): void
    {
        $items = $this->items->with([
            new Load('notes', criteria: ['enabled' => true], orderBy: ['body' => 'ASC']),
            new Load('tags', criteria: ['enabled' => false]),
        ])->all(orderBy: ['id' => 'ASC']);

        self::assertSame([1, 2, 3, 4], self::ids($items));
        self::assertSame([22], self::ids($items[0]->relation('notes')));
        self::assertSame([103], self::ids($items[0]->relation('tags')));
        self::assertSame([], $items[1]->relation('tags'));
        self::assertSame([], $items[3]->relation('tags'));
    }

    public function testRelatedPredicateDoesNotRestrictLoadedCollection(): void
    {
        $items = $this->items
            ->with([new Load('tags', orderBy: ['id' => 'ASC'])])
            ->where(Filter::related('tags', ['slug' => 'first']))
            ->all();

        self::assertSame([1], self::ids($items));
        self::assertSame([101, 102, 103], self::ids($items[0]->relation('tags')));
    }

    public function testOwnerVisibilityDoesNotLeakIntoRelationVisibility(): void
    {
        $item = $this->items->with(['category', 'tags'])->withVisibility(Visibility::Deleted)->find(5);

        self::assertSame(10, $item->relation('category')->value('id'));
        self::assertSame([101], self::ids($item->relation('tags')));
        $visible = $this->items->with([
            new Load('category', visibility: Visibility::All),
            new Load('tags', visibility: Visibility::Deleted),
        ])->where(['id IN' => [1, 3]])->all(['id' => 'ASC']);
        self::assertSame([104], self::ids($visible[0]->relation('tags')));
        self::assertSame(20, $visible[1]->relation('category')->value('id'));
        self::assertSame([], $visible[1]->relation('tags'));
    }

    public function testNestedPathPreservesImmutableAssignmentsAndInheritsRootDefaultLocale(): void
    {
        $item = $this->items->with(['category.parent'])->find(1);

        self::assertSame('Item 1 EN', $item->value('name'));
        self::assertSame('Category EN', $item->relation('category')->value('name'));
        self::assertSame('Parent EN', $item->relation('category')->relation('parent')->value('name'));
        self::assertCount(3, $this->log->statements());
    }

    public function testFirstTranslatedEntityDefinesDefaultBelowAnUntranslatedRoot(): void
    {
        $items = $this->itemRepository(translated: false);
        $default = $items->with(['category.parent'])->find(1);
        self::assertSame('Category UK', $default->relation('category')->value('name'));
        self::assertSame('Parent UK', $default->relation('category')->relation('parent')->value('name'));

        $explicit = $items->withLocale('en')->with(['category.parent'])->find(1);
        self::assertSame('Category EN', $explicit->relation('category')->value('name'));
        self::assertSame('Parent EN', $explicit->relation('category')->relation('parent')->value('name'));
    }

    public function testTargetsWithoutADefaultLocaleReadNullTextUntilTheRootNamesOne(): void
    {
        $categories = $this->categoryMapping(defaultLocale: null);
        $items = $this->itemRepository(translated: false, relations: [
            'category' => new BelongsTo(static fn(): Mapping => $categories, 'category_id', self::assign('category')),
        ]);
        $this->log->reset();

        self::assertNull($items->with(['category'])->find(1)->relation('category')->value('name'));
        self::assertStringNotContainsString('category_translations', implode(' ', $this->log->statements()));
        self::assertSame(
            'Category EN',
            $items->withLocale('en')->with(['category'])->find(1)->relation('category')->value('name'),
        );
    }

    public function testInheritedFallbackIsSharedByRelationProjectionFilterAndOrder(): void
    {
        $items = $this->items->withLocale('uk', 'en')->with([
            new Load('tags', criteria: ['name IN' => ['Zulu', 'Beta UK']], orderBy: ['name' => 'ASC']),
        ])->where(['id IN' => [1, 2, 3]])->all(['id' => 'ASC']);

        self::assertSame([102, 101], self::ids($items[0]->relation('tags')));
        self::assertSame('Zulu', $items[0]->relation('tags')[1]->value('name'));
        self::assertSame([102], self::ids($items[1]->relation('tags')));
        self::assertSame([], $items[2]->relation('tags'));
    }

    public function testNestedLoadOptionsApplyToTheExactEdge(): void
    {
        $item = $this->items->with([
            'category.parent',
            new Load('category.parent', criteria: ['name' => 'not found']),
        ])->find(1);

        self::assertSame(10, $item->relation('category')->value('id'));
        self::assertTrue($item->relation('category')->loaded('parent'));
        self::assertNull($item->relation('category')->relation('parent'));
    }

    public function testCollectionsUseTheRelationDefaultOrderUnlessTheLoadSetsOne(): void
    {
        $notes = $this->notes;
        $tags = $this->tags;
        $items = $this->itemRepository(relations: [
            'notes' => new HasMany(static fn(): Mapping => $notes, 'item_id', self::assign('notes'), ['body' => 'desc']),
            'tags' => new BelongsToMany(
                static fn(): Mapping => $tags,
                'item_tags',
                'item_id',
                'tag_id',
                self::assign('tags'),
                ['id' => 'DESC'],
            ),
        ]);

        $item = $items->with(['notes', 'tags'])->find(1);
        self::assertSame([21, 22], self::ids($item->relation('notes')));
        self::assertSame([103, 102, 101], self::ids($item->relation('tags')));

        $item = $items->with([new Load('notes', orderBy: ['body' => 'ASC']), new Load('tags', ['enabled' => true])])
            ->find(1);
        self::assertSame([22, 21], self::ids($item->relation('notes')));
        self::assertSame([102, 101], self::ids($item->relation('tags')));
    }

    public function testUnknownDefaultOrderFieldFailsBeforeOwnerSql(): void
    {
        $notes = $this->notes;
        $items = $this->itemRepository(relations: [
            'notes' => new HasMany(static fn(): Mapping => $notes, 'item_id', self::assign('notes'), ['missing' => 'ASC']),
        ]);
        $this->log->reset();

        $this->expectException(InvalidArgumentException::class);
        try {
            $items->with(['notes'])->find(1);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public function testRootLimitIsAppliedBeforeCollections(): void
    {
        $items = $this->items->with(['notes', 'tags'])->all(orderBy: ['id' => 'ASC'], limit: 1);

        self::assertSame([1], self::ids($items));
        self::assertCount(2, $items[0]->relation('notes'));
        self::assertCount(3, $items[0]->relation('tags'));
        self::assertCount(4, $this->log->statements());
        self::assertStringContainsString('LIMIT 1', $this->log->statements()[0]);
        self::assertStringNotContainsString('LIMIT', $this->log->statements()[3]);
    }

    public function testEmptyOwnersAndEmptyMembershipDoNotLoadUnneededTargets(): void
    {
        self::assertSame([], $this->items->with(['category.parent', 'tags'])->where(['id' => 999])->all());
        self::assertCount(1, $this->log->statements());
        $this->log->reset();

        $item = $this->items->with(['category', 'tags'])->find(4);
        self::assertNull($item->relation('category'));
        self::assertSame([], $item->relation('tags'));
        self::assertCount(2, $this->log->statements());
    }

    public function testWithBranchesAreReusableAndScalarReadsIgnoreIncludes(): void
    {
        $full = $this->items->with(['category', 'tags']);
        $bare = $full->with([]);
        self::assertTrue($full->find(1)->loaded('tags'));
        self::assertFalse($bare->find(1)->loaded('tags'));
        self::assertTrue($full->find(1)->loaded('tags'));
        $this->log->reset();

        self::assertSame(4, $full->count());
        self::assertTrue($full->where(['id' => 1])->exists());
        self::assertCount(2, $this->log->statements());
        self::assertStringNotContainsString('item_tags', implode(' ', $this->log->statements()));
        $this->log->reset();
        try {
            $full->rows(['id']);
            self::fail('Rows cannot include object relations.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->log->statements());
        }
    }

    public function testZeroLimitStillValidatesLoadsWithoutSql(): void
    {
        self::assertSame([], $this->items->with(['category.parent', 'tags'])->all(limit: 0));
        self::assertSame([], $this->log->statements());

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->items->with(['category.missing'])->all(limit: 0);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public function testInvalidNestedPathsAndLoadFiltersFailBeforeOwnerSql(): void
    {
        $loads = [
            ['category.missing'],
            [new Load('tags', criteria: ['missing' => 1])],
            [new Load('tags', orderBy: ['missing' => 'ASC'])],
            [new Load('profile', visibility: Visibility::Deleted)],
        ];
        foreach ($loads as $load) {
            try {
                $this->items->with($load)->find(999);
                self::fail('All relation paths and settings must be validated before reading owners.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->log->statements());
            }
        }
    }

    public function testHasOneRejectsMultipleMatchingRows(): void
    {
        // Deliberately violate the schema contract to exercise the loader's cardinality check.
        $this->connection->insert('profiles', ['id' => 3, 'item_id' => 1, 'label' => 'Duplicate']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('HasOne');
        $this->items->with(['profile'])->find(1);
    }

    public function testAssignMustReturnAnObject(): void
    {
        $notes = $this->notes;
        $items = $this->itemRepository(relations: [
            'notes' => new HasMany(static fn(): Mapping => $notes, 'item_id', static fn(): string => 'invalid'),
        ]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('assign');
        $items->with(['notes'])->find(1);
    }

    public function testKeysAreCapturedBeforeMapperChangesVisibleIdentity(): void
    {
        $items = $this->itemRepository(hydrate: static function (array $row): object {
            $row['id'] = 999;
            $row['category_id'] = 999;
            return self::model($row);
        });
        $item = $items->with(['category', 'profile', 'tags'])->find(1);

        self::assertSame(999, $item->value('id'));
        self::assertSame(10, $item->relation('category')->value('id'));
        self::assertSame(1, $item->relation('profile')->value('id'));
        self::assertCount(3, $item->relation('tags'));
    }

    public function testKeysetKeepsRelationsAndReleasesCompletedOwnerBatches(): void
    {
        $query = $this->items->withLocale('uk', 'en')->with(['category', 'tags']);
        $references = [];
        $ids = [];
        foreach ($query->iterateById(batchSize: 2) as $item) {
            if (count($ids) === 2) {
                foreach ($references as $reference) {
                    self::assertNull($reference->get(), 'Previous owner and related models must be released.');
                }
                $references = [];
            }
            $ids[] = $item->value('id');
            self::assertTrue($item->loaded('tags'));
            self::assertSame('Item ' . $item->value('id') . ' UK', $item->value('name'));
            if (count($ids) <= 2) {
                $references[] = WeakReference::create($item);
                $references[] = WeakReference::create($item->relation('category'));
                foreach ($item->relation('tags') as $tag) {
                    $references[] = WeakReference::create($tag);
                }
                unset($tag);
            }
        }

        self::assertSame([1, 2, 3, 4], $ids);
        self::assertCount(9, $this->log->statements());
    }

    public function testLargeOwnerBatchesReserveLoadCriteriaParameters(): void
    {
        foreach (range(1000, 1901) as $id) {
            $this->connection->insert('items', ['id' => $id, 'sku' => 'Bulk-' . $id]);
        }
        $this->connection->insert('notes', ['id' => 1000, 'item_id' => 1000, 'body' => 'first', 'enabled' => 1]);
        $this->connection->insert('notes', ['id' => 1901, 'item_id' => 1901, 'body' => 'last', 'enabled' => 1]);
        $this->log->reset();

        $items = $this->items->with([new Load('notes', ['enabled' => true])])->where(['id >=' => 1000])->all(
            ['id' => 'ASC'],
        );
        self::assertCount(902, $items);
        self::assertSame([1000], self::ids($items[0]->relation('notes')));
        self::assertSame([1901], self::ids($items[901]->relation('notes')));
        self::assertCount(3, $this->log->statements());
        self::assertCount(900, $this->log->queries[1]['params']);
        self::assertCount(4, $this->log->queries[2]['params']);
    }

    public function testEveryJoinedStringKeyBatchBindsOnlyItsOwnOwners(): void
    {
        $this->connection->executeStatement('CREATE TABLE batch_owners (id TEXT PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE batch_children (id TEXT PRIMARY KEY, owner_id TEXT)');
        foreach (['a', 'b', 'c'] as $id) {
            $this->connection->insert('batch_owners', ['id' => $id]);
            $this->connection->insert('batch_children', ['id' => $id . '-child', 'owner_id' => $id]);
        }
        $children = new Mapping(
            'batch_children',
            ['id' => Types::STRING, 'owner_id' => Types::STRING],
            self::model(...),
        );
        $owners = new Repository(Database::fromDbal($this->connection, parameterLimit: 2), new Mapping(
            'batch_owners',
            ['id' => Types::STRING],
            self::model(...),
            relations: [
                'children' => new HasMany(static fn(): Mapping => $children, 'owner_id', self::assign('children')),
            ],
        ));
        $this->log->reset();

        $items = $owners->with(['children'])->all(orderBy: ['id' => 'ASC']);

        self::assertSame(
            [['a-child'], ['b-child'], ['c-child']],
            array_map(fn(object $item): array => self::ids($item->relation('children')), $items),
        );
        // Every batch rebinds the key list of one prepared read, so none carries the keys of another.
        self::assertCount(3, $this->log->statements());
        self::assertCount(2, $this->log->queries[1]['params']);
        self::assertCount(1, $this->log->queries[2]['params']);
    }

    public function testManyToManyFanoutBeyondParameterLimitKeepsGlobalCollectionOrder(): void
    {
        foreach (range(1000, 1904) as $id) {
            $this->connection->insert('tags', ['id' => $id, 'slug' => 'bulk-' . $id, 'enabled' => 1]);
            $this->connection->insert('tag_translations', [
                'tag_id' => $id, 'locale' => 'en', 'name' => sprintf('Name-%04d', 1904 - $id),
            ]);
            $this->connection->insert('item_tags', ['item_id' => 4, 'tag_id' => $id]);
        }
        $this->log->reset();

        $item = $this->items->with([new Load('tags', orderBy: ['name' => 'ASC'])])->find(4);
        self::assertSame(range(1904, 1000), self::ids($item->relation('tags')));
        self::assertCount(3, $this->log->statements());
        self::assertCount(2, $this->log->queries[2]['params']);
        self::assertStringContainsString(
            '"br_base"."id" IN (SELECT "br_pivot"."tag_id" FROM "item_tags" br_pivot',
            $this->log->statements()[2],
        );
    }

    public function testLocaleParametersLeaveSpaceForRelationKeysBeforeOwnerSql(): void
    {
        $query = $this->items->withLocale('uk', 'en')->with([
            new Load('tags', ['id IN' => range(1, 897)]),
        ]);
        $item = $query->find(1);
        self::assertCount(3, $item->relation('tags'));
        self::assertCount(900, $this->log->queries[2]['params']);
        $this->log->reset();

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->items->withLocale('uk', 'en')->with([
                new Load('tags', ['id IN' => range(1, 898)]),
            ])->find(1);
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public function testTextKeysRemainDistinctWithoutPhpArrayKeyCoercion(): void
    {
        $this->connection->executeStatement('CREATE TABLE text_owners (id TEXT PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE text_children (id TEXT PRIMARY KEY, owner_id TEXT)');
        $this->connection->executeStatement("INSERT INTO text_owners VALUES ('0'), ('01'), ('1')");
        $this->connection->executeStatement("INSERT INTO text_children VALUES ('a', '01'), ('b', '1')");
        $children = new Mapping(
            'text_children',
            ['id' => Types::STRING, 'owner_id' => Types::STRING],
            self::model(...),
        );
        $owners = new Repository($this->db, new Mapping(
            'text_owners',
            ['id' => Types::STRING],
            self::model(...),
            relations: ['children' => new HasMany(
                static fn(): Mapping => $children,
                'owner_id',
                self::assign('children'),
            )],
        ));

        $models = $owners->with(['children'])->all(orderBy: ['id' => 'ASC']);
        self::assertSame(['0', '01', '1'], self::ids($models));
        self::assertSame([], $models[0]->relation('children'));
        self::assertSame(['a'], self::ids($models[1]->relation('children')));
        self::assertSame(['b'], self::ids($models[2]->relation('children')));
    }

    public function testStringKeyRelationsFollowDatabaseCollationWithDifferentlyCasedForeignKeys(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE case_parents (id TEXT PRIMARY KEY COLLATE NOCASE)'
        );
        $this->connection->executeStatement(
            'CREATE TABLE case_owners (id TEXT PRIMARY KEY COLLATE NOCASE, parent_id TEXT)'
        );
        $this->connection->executeStatement(
            'CREATE TABLE case_children (id TEXT PRIMARY KEY COLLATE NOCASE, owner_id TEXT)'
        );
        $this->connection->executeStatement(
            'CREATE TABLE case_pivot (owner_id TEXT, child_id TEXT, UNIQUE(owner_id, child_id))'
        );
        $this->connection->executeStatement("INSERT INTO case_parents VALUES ('parent-a')");
        $this->connection->executeStatement("INSERT INTO case_owners VALUES ('owner-a', 'PARENT-A')");
        $this->connection->executeStatement("INSERT INTO case_children VALUES ('child-a', 'OWNER-A')");
        $this->connection->executeStatement("INSERT INTO case_pivot VALUES ('OWNER-A', 'CHILD-A')");
        $parents = new Mapping(
            'case_parents',
            ['id' => Types::STRING],
            self::model(...),
        );
        $children = new Mapping(
            'case_children',
            ['id' => Types::STRING, 'owner_id' => Types::STRING],
            self::model(...),
        );
        $owners = new Repository($this->db, new Mapping(
            'case_owners',
            ['id' => Types::STRING, 'parent_id' => Types::STRING],
            self::model(...),
            relations: [
                'parent' => new BelongsTo(static fn(): Mapping => $parents, 'parent_id', self::assign('parent')),
                'one' => new HasOne(static fn(): Mapping => $children, 'owner_id', self::assign('one')),
                'many' => new HasMany(static fn(): Mapping => $children, 'owner_id', self::assign('many')),
                'linked' => new BelongsToMany(
                    static fn(): Mapping => $children,
                    'case_pivot',
                    'owner_id',
                    'child_id',
                    self::assign('linked'),
                ),
            ],
        ));
        $this->log->reset();

        $item = $owners->with(['parent', 'one', 'many', 'linked'])->find('OWNER-A');
        self::assertNotNull($item->relation('parent'));
        self::assertSame('parent-a', $item->relation('parent')->value('id'));
        self::assertSame('child-a', $item->relation('one')->value('id'));
        self::assertSame(['child-a'], self::ids($item->relation('many')));
        self::assertSame(['child-a'], self::ids($item->relation('linked')));
        self::assertCount(6, $this->log->statements());
    }

    public function testManyToManyUsesTargetCollationWhenPivotIgnoresCase(): void
    {
        $this->db->execute('CREATE TABLE labels (code TEXT PRIMARY KEY COLLATE BINARY)');
        $this->db->execute('CREATE TABLE item_labels (
            item_id INTEGER, label TEXT COLLATE NOCASE, PRIMARY KEY (item_id, label)
        )');
        $this->db->execute("INSERT INTO labels VALUES ('A'), ('a'), ('B'), ('b')");
        $this->db->execute("INSERT INTO item_labels VALUES (1, 'A'), (2, 'a'), (1, 'B'), (2, 'B')");
        $hydrated = [];
        $labels = new Mapping(
            'labels',
            ['code' => Types::STRING],
            static function (array $row) use (&$hydrated): object {
                $hydrated[] = $row['code'];

                return (object) $row;
            },
            primaryKey: 'code',
        );
        $items = new Repository($this->db, new Mapping(
            'items',
            ['id' => Types::INTEGER],
            self::model(...),
            relations: [
                'labels' => new BelongsToMany($labels, 'item_labels', 'item_id', 'label', self::assign('labels')),
            ],
        ));

        $loaded = $items->with([new Load('labels', orderBy: ['code' => 'ASC'])])->findMany([1, 2]);

        self::assertSame(['A', 'B', 'a'], $hydrated);
        self::assertSame(['A', 'B'], array_column($loaded[1]->relation('labels'), 'code'));
        self::assertSame(['B', 'a'], array_column($loaded[2]->relation('labels'), 'code'));
    }

    public function testInternalOwnerKeyDoesNotOverwriteMappedOrTranslatedFields(): void
    {
        // String keys load through an owner join, which selects the owner key under a free alias.
        $this->connection->executeStatement('CREATE TABLE text_owners (id TEXT PRIMARY KEY)');
        $this->connection->executeStatement(
            'CREATE TABLE text_profiles (id TEXT PRIMARY KEY, owner_id TEXT, br_owner_id TEXT)'
        );
        $this->connection->executeStatement(
            'CREATE TABLE text_profile_translations (profile_id TEXT, locale TEXT, br_owner_id_ TEXT, '
            . 'UNIQUE(profile_id, locale))'
        );
        $this->connection->executeStatement("INSERT INTO text_owners VALUES ('owner')");
        $this->connection->executeStatement("INSERT INTO text_profiles VALUES ('profile', 'owner', 'visible base')");
        $this->connection->executeStatement(
            "INSERT INTO text_profile_translations VALUES ('profile', 'en', 'visible translation')"
        );
        $profiles = new Mapping(
            'text_profiles',
            ['id' => Types::STRING, 'owner_id' => Types::STRING, 'br_owner_id' => Types::STRING],
            static function (array $row): object {
                self::assertSame(['id', 'owner_id', 'br_owner_id', 'br_owner_id_'], array_keys($row));
                return self::model($row);
            },
            translations: new Translations(
                'text_profile_translations',
                'profile_id',
                ['br_owner_id_'],
                'en',
            ),
        );
        $owners = new Repository($this->db, new Mapping(
            'text_owners',
            ['id' => Types::STRING],
            self::model(...),
            relations: [
                'profile' => new HasOne(static fn(): Mapping => $profiles, 'owner_id', self::assign('profile')),
            ],
        ));

        $profile = $owners->with(['profile'])->find('owner')->relation('profile');
        self::assertSame('visible base', $profile->value('br_owner_id'));
        self::assertSame('visible translation', $profile->value('br_owner_id_'));
    }

    private function itemRepository(
        bool $translated = true,
        ?array $relations = null,
        ?Closure $hydrate = null,
    ): Repository {
        return new Repository(Database::fromDbal($this->connection, parameterLimit: 900), new Mapping(
            'items',
            [
                'id' => Types::INTEGER, 'category_id' => Types::INTEGER,
                'sku' => Types::STRING, 'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            $hydrate ?? self::model(...),
            softDeleteColumn: 'deleted_at',
            translations: $translated
                ? new Translations('item_translations', 'item_id', ['name'], 'en')
                : null,
            relations: $relations ?? [
                'category' => new BelongsTo(
                    fn(): Mapping => $this->categories,
                    'category_id',
                    self::assign('category'),
                ),
                'profile' => new HasOne(fn(): Mapping => $this->profiles, 'item_id', self::assign('profile')),
                'notes' => new HasMany(fn(): Mapping => $this->notes, 'item_id', self::assign('notes')),
                'tags' => new BelongsToMany(
                    fn(): Mapping => $this->tags,
                    'item_tags',
                    'item_id',
                    'tag_id',
                    self::assign('tags'),
                ),
            ],
        ));
    }

    private function categoryMapping(array $relations = [], ?string $defaultLocale = 'en'): Mapping
    {
        return new Mapping(
            'categories',
            ['id' => Types::INTEGER, 'parent_id' => Types::INTEGER, 'deleted_at' => Types::DATETIME_IMMUTABLE],
            self::model(...),
            softDeleteColumn: 'deleted_at',
            translations: new Translations(
                'category_translations',
                'category_id',
                ['name'],
                $defaultLocale,
            ),
            relations: $relations,
        );
    }
}
