<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Solo\Repository\Database;
use Solo\Repository\Filter;
use Solo\Repository\Internal\FieldResolver;
use Solo\Repository\Internal\Locale;
use Solo\Repository\Internal\PredicateCompiler;
use Solo\Repository\Mapping;
use Solo\Repository\ReadQuery;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\BelongsToMany;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Relations\HasOne;
use Solo\Repository\Repository;
use Solo\Repository\Translations;
use Solo\Repository\Visibility;

final class RelatedFilterTest extends SqliteTestCase
{
    private Repository $products;
    private Mapping $categories;
    private Mapping $tags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTables();
        $this->seed();
        $this->categories = new Mapping(
            table: 'categories',
            columns: [
                'id' => Types::INTEGER,
                'parent_id' => Types::INTEGER,
                'code' => Types::STRING,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: self::forbiddenHydration(...),
            softDeleteColumn: 'deleted_at',
            translations: new Translations('category_translations', 'category_id', ['name'], 'de'),
            relations: [
                'parent' => new BelongsTo(
                    fn (): Mapping => $this->categories,
                    'parent_id',
                    self::forbiddenAssign(...),
                ),
            ],
        );
        $this->tags = new Mapping(
            table: 'tags',
            columns: [
                'id' => Types::INTEGER,
                'category_id' => Types::INTEGER,
                'slug' => Types::STRING,
                'color' => Types::STRING,
                'size' => Types::STRING,
                'enabled' => Types::BOOLEAN,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: self::forbiddenHydration(...),
            softDeleteColumn: 'deleted_at',
            translations: new Translations('tag_translations', 'tag_id', ['name'], 'uk'),
            relations: [
                'category' => new BelongsTo(
                    fn (): Mapping => $this->categories,
                    'category_id',
                    self::forbiddenAssign(...),
                ),
            ],
        );
        $this->products = $this->productRepository();
        $this->log->reset();
    }

    #[DataProvider('relationCases')]
    public function testAllRelationKindsUseTheirOwnTargetScope(Filter $criteria, array $ids): void
    {
        self::assertSame($ids, $this->ids($this->products, $criteria));
        self::assertCount(1, $this->log->statements());
        self::assertStringContainsString('EXISTS (SELECT 1', $this->log->statements()[0]);
    }

    #[DataProvider('relationCases')]
    public function testQueryBuilderCorrelatesEveryRelationKindToItsAlias(Filter $criteria, array $ids): void
    {
        $builder = $this->products->where($criteria)->dbalQuery('p')->select('p.id')->orderBy('p.id');

        self::assertSame($ids, $builder->fetchFirstColumn());
        self::assertStringContainsString('"p_related1"', $this->log->statements()[0]);
    }

    public function testQueryBuilderRejectsRelationLoads(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Query builders cannot load relations');

        $this->products->with(['category'])->dbalQuery('p');
    }

    public static function relationCases(): iterable
    {
        yield 'belongs to' => [Filter::related('category', ['code' => 'chairs']), [2, 6]];
        yield 'has one' => [Filter::related('detail', ['note' => 'good']), [1]];
        yield 'has many' => [Filter::related('reviews', ['rating >=' => 4]), [1, 2]];
        yield 'many to many' => [Filter::related('tags', ['enabled' => true]), [1, 2]];
        yield 'exists without conditions' => [Filter::related('tags'), [1, 2]];
        yield 'not exists' => [Filter::not(Filter::related('tags')), [3, 4, 6]];
    }

    public function testOneRelatedCallRequiresTheSameRowButSeparateCallsMayUseDifferentRows(): void
    {
        self::assertSame([2], $this->ids($this->products, Filter::related('tags', [
            'color' => 'red',
            'size' => 'large',
        ])));
        self::assertSame([1, 2], $this->ids($this->products, Filter::all(
            Filter::related('tags', ['color' => 'red']),
            Filter::related('tags', ['size' => 'large']),
        )));
    }

    public function testOrInsideAndOutsideRelatedPreservesGroupingAndVisibility(): void
    {
        self::assertSame([1, 2], $this->ids($this->products, Filter::related('tags', Filter::any(
            ['slug' => 'red-small'],
            ['slug' => 'red-large'],
        ))));
        $criteria = Filter::any(['id' => 4], Filter::related('tags', ['slug' => 'red-large']));
        self::assertSame([2, 4], $this->ids($this->products, $criteria));
        self::assertSame([2, 4, 5], $this->ids(
            $this->products->withVisibility(Visibility::All),
            $criteria,
        ));
    }

    public function testMultipleMatchingRelatedRowsDoNotDuplicateParentsOrChangePagination(): void
    {
        $criteria = Filter::related('tags', ['color' => 'red', 'size' => 'large']);
        self::assertSame(1, $this->products->where($criteria)->count());
        self::assertTrue($this->products->where($criteria)->exists());
        self::assertSame([['id' => 2]], $this->products->where($criteria)->rows(['id'], ['id' => 'ASC'], 1));
        self::assertSame([], $this->products->where($criteria)->rows(['id'], ['id' => 'ASC'], 1, 1));
    }

    public function testRelationVisibilityIsExplicitAndCannotBeOverriddenByAUserOrBranch(): void
    {
        self::assertSame([], $this->ids($this->products, Filter::related('tags', Filter::any(
            ['slug' => 'not-present'],
            ['deleted_at !=' => null],
        ))));
        self::assertSame([3, 6], $this->ids($this->products, Filter::related(
            'tags',
            visibility: Visibility::Deleted,
        )));
        self::assertSame([1, 2, 3, 6], $this->ids($this->products, Filter::related(
            'tags',
            visibility: Visibility::All,
        )));
        self::assertSame([1, 2, 5], $this->ids(
            $this->products->withVisibility(Visibility::All),
            Filter::related('tags'),
        ));
        self::assertSame([], $this->ids($this->products, Filter::related(
            'tags',
            Filter::related('category', ['code' => 'hidden']),
            Visibility::All,
        )));
        self::assertSame([3, 6], $this->ids($this->products, Filter::related(
            'tags',
            Filter::related('category', ['code' => 'hidden'], Visibility::All),
            Visibility::All,
        )));
    }

    public function testNestedAndSelfRelationsCorrelateToTheImmediateOwner(): void
    {
        $categories = new Repository($this->db, $this->categories);
        self::assertSame([2], $this->ids($categories, Filter::related(
            'parent',
            ['code' => 'furniture'],
        )));
        self::assertSame([2, 6], $this->ids($this->products, Filter::related(
            'category',
            Filter::related('parent', ['code' => 'furniture']),
        )));
        self::assertSame([1, 2], $this->ids($this->products, Filter::related(
            'tags',
            Filter::related('category', Filter::related('parent', ['code' => 'furniture'])),
        )));
    }

    public function testRootDefaultLocaleIsInheritedEvenWhenTheRootDoesNotNeedATranslationJoin(): void
    {
        self::assertSame([2], $this->ids($this->products, Filter::related('tags', ['name' => 'Sale'])));
        self::assertStringNotContainsString('product_translations', $this->log->statements()[0]);
        self::assertSame(['en', 'Sale'], array_values($this->log->queries[0]['params']));
    }

    public function testExplicitLocaleAndFallbackAreInheritedThroughNestedRelatedFilters(): void
    {
        $query = $this->products->withLocale('uk', 'en');
        self::assertSame([1], $this->ids($query, Filter::related('tags', ['name' => 'Blue Large'])));
        self::assertSame([2], $this->ids($query, Filter::related('tags', ['name' => ''])));
        self::assertSame([1, 2], $this->ids($query, Filter::related(
            'tags',
            Filter::related('category', ['name' => 'Chairs']),
        )));
        self::assertSame(['uk', 'en', 'Chairs'], array_values($this->log->queries[2]['params']));
    }

    public function testFirstTranslatedDescendantSuppliesItsDefaultAndPassesItDown(): void
    {
        $products = $this->productRepository(translated: false);
        self::assertSame([2], $this->ids($products, Filter::related('tags', ['name' => 'Розпродаж'])));
        self::assertSame([2, 6], $this->ids($products, Filter::related('category', ['name' => 'Stühle'])));
        self::assertSame([], $this->ids($products, Filter::related(
            'tags',
            Filter::related('category', ['name' => 'Stühle']),
        )));
        self::assertSame([1], $this->ids($products->withLocale('uk', 'en'), Filter::related(
            'tags',
            ['name' => 'Blue Large'],
        )));
    }

    public function testSiblingAndNestedExistsHaveIndependentAliasesAndParameters(): void
    {
        $criteria = Filter::all(
            Filter::related('tags', ['name' => 'Sale']),
            Filter::related('tags', ['name' => 'Disabled']),
            Filter::related('tags', Filter::related('category', ['name' => 'Chairs'])),
        );
        self::assertSame([2], $this->ids($this->products, $criteria));
        self::assertSame(4, substr_count($this->log->statements()[0], 'EXISTS (SELECT 1'));
        preg_match_all('/FROM "(?:tags|categories)" (br_base_related[0-9]+)/', $this->log->statements()[0], $matches);
        self::assertCount(4, array_unique($matches[1]));
        self::assertCount(6, $this->log->queries[0]['params']);
        self::assertCount(3, array_filter($this->log->queries[0]['params'], static fn ($value): bool => $value === 'en'));
    }

    public function testFoldedRelatedBranchesDoNotCreateExistsJoinsOrBindings(): void
    {
        $builder = $this->connection->createQueryBuilder()->select('1')->from('products', 'br_base');
        $db = $this->db->sql;
        $mapping = $this->productMapping();
        $fields = new FieldResolver($db, $mapping, $builder, 'br_base', new Locale('uk', 'en'));
        $compiler = new PredicateCompiler($db, $mapping, $builder, $fields);
        self::assertTrue($compiler->compile(Filter::any([], Filter::related('tags', ['name' => 'Ignored']))));
        self::assertSame([], $builder->getParameters());
        self::assertSame('SELECT 1 FROM products br_base', $builder->getSQL());

        self::assertSame(2, $this->products->where(Filter::related('tags', Filter::any(
            [],
            ['name' => 'Ignored'],
        )))->count());
        self::assertStringNotContainsString('tag_translations', $this->log->statements()[0]);
        self::assertSame([], $this->log->queries[0]['params']);
        self::assertSame(5, $this->products->where(Filter::not(Filter::related('tags', ['id IN' => []])))->count());
    }

    /** @param array<string, mixed>|Filter $criteria */
    #[DataProvider('invalidCriteria')]
    public function testEveryRelatedBranchIsValidatedBeforeSqlEvenWhenItWouldBeFolded(array|Filter $criteria): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->products->where($criteria)->count();
        } finally {
            self::assertSame([], $this->log->statements());
        }
    }

    public static function invalidCriteria(): iterable
    {
        yield 'unknown relation' => [Filter::related('unknown')];
        yield 'field belongs to root rather than target' => [Filter::related('tags', ['sku' => 'one'])];
        yield 'nested unknown relation' => [Filter::related('tags', Filter::related('unknown'))];
        yield 'unknown nested field' => [Filter::related('tags', Filter::related('category', ['slug' => 'wrong']))];
        yield 'unknown branch under true' => [Filter::any([], Filter::related('unknown'))];
        yield 'unknown target field under false' => [Filter::all(['id IN' => []], Filter::related('tags', ['x' => 1]))];
        yield 'invalid nested branch under true' => [Filter::related('tags', Filter::any([], ['name LIKE' => null]))];
        yield 'deleted visibility without metadata' => [Filter::related('detail', visibility: Visibility::Deleted)];
        yield 'dotted field' => [['category.code' => 'chairs']];
        yield 'colliding paths' => [[' category.id' => 1, 'category.id' => 2]];
        yield 'filter as field value' => [['category_id' => Filter::related('category')]];
    }

    /** @param array<string, mixed>|Filter $criteria */
    #[DataProvider('writeCriteria')]
    public function testWriteModeRejectsRelatedPredicatesIncludingFoldedBranches(array|Filter $criteria): void
    {
        foreach (['updateBy', 'deleteBy'] as $operation) {
            try {
                if ($operation === 'updateBy') {
                    $this->products->updateBy($criteria, ['sku' => 'changed']);
                } else {
                    $this->products->deleteBy($criteria);
                }
                self::fail('Related write criteria must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('only for read queries', $exception->getMessage());
                self::assertSame([], $this->log->statements());
            }
        }
    }

    public static function writeCriteria(): iterable
    {
        yield 'direct' => [Filter::related('tags')];
        yield 'named related filter' => [Filter::fromArray(['tags' => Filter::related('tags')])];
        yield 'under true' => [Filter::any([], Filter::related('tags'))];
        yield 'under false' => [Filter::all(['id IN' => []], Filter::related('tags'))];
        yield 'empty related set' => [Filter::related('tags', ['id IN' => []])];
        yield 'unknown related filter' => [Filter::related('maker')];
    }

    public function testEmptySegmentsAndSqlFragmentsAreNotRelationPaths(): void
    {
        $names = ['', 'tags.', '.tags', 'tags..category', 'tags WHERE 1=1', 'tags.category; DROP TABLE tags'];
        foreach ($names as $name) {
            try {
                Filter::related($name);
                self::fail('A related filter must use a relation name or a dotted relation path.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->log->statements());
            }
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>, Filter, list<int>}> */
    public static function relationPaths(): iterable
    {
        yield 'through BelongsTo' => [
            'category.parent',
            ['code' => 'furniture'],
            Filter::related('category', Filter::related('parent', ['code' => 'furniture'])),
            [2, 6],
        ];
        yield 'through BelongsToMany' => [
            'tags.category',
            ['code' => 'chairs'],
            Filter::related('tags', Filter::related('category', ['code' => 'chairs'])),
            [1, 2],
        ];
        yield 'three relations' => [
            'tags.category.parent',
            ['code' => 'furniture'],
            Filter::related('tags', Filter::related('category', Filter::related('parent', ['code' => 'furniture']))),
            [1, 2],
        ];
    }

    /**
     * @param array<string, mixed> $criteria
     * @param list<int> $ids
     */
    #[DataProvider('relationPaths')]
    public function testARelationPathIsTheNestedRelatedFilters(
        string $path,
        array $criteria,
        Filter $nested,
        array $ids,
    ): void {
        $related = Filter::related($path, $criteria);
        self::assertEquals($nested, $related);
        self::assertSame($ids, $this->ids($this->products, $related));
        self::assertSame($ids, $this->ids($this->products, $nested));
        self::assertSame($this->log->statements()[1], $this->log->statements()[0]);
        self::assertSame($this->log->queries[1]['params'], $this->log->queries[0]['params']);
    }

    public function testAPathAppliesItsVisibilityToTheLastRelation(): void
    {
        // Tag 4, active and linked to product 2, joins the deleted category of the deleted tag 5
        $this->connection->executeStatement('UPDATE tags SET category_id = 3 WHERE id = 4');

        $all = Filter::related('tags.category', ['code' => 'hidden'], Visibility::All);
        $nested = Filter::related('tags', Filter::related('category', ['code' => 'hidden'], Visibility::All));
        self::assertEquals($nested, $all);
        $active = Filter::related('tags.category', ['code' => 'hidden']);
        self::assertSame([], $this->ids($this->products, $active));
        // Products 3 and 6 reach the category only through the deleted tag 5
        self::assertSame([2], $this->ids($this->products, $all));
    }

    public function testNegatedRelatedFilterKeepsRowsWithoutAnActiveTarget(): void
    {
        $chairs = Filter::related('category', ['code' => 'chairs']);
        self::assertSame([1, 3, 4], $this->ids($this->products, Filter::not($chairs)));
    }

    public function testFromArrayCombinesComparisonsAndNamedFilters(): void
    {
        $criteria = Filter::fromArray([
            'id IN' => [1, 2, 4],
            'q' => Filter::any(['category_id' => null], ['sku IN' => ['sku-2', 'sku-6']]),
            'category' => Filter::related('category'),
        ]);

        self::assertSame([2], $this->ids($this->products, $criteria));
    }

    public function testFromArrayRequiresNamedEntries(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Filter::fromArray([Filter::any()]);
    }

    public function testFromArrayCannotTurnAnEmptyInputIntoAnUnrestrictedWrite(): void
    {
        $empty = Filter::fromArray([]);
        self::assertSame(5, $this->products->where($empty)->count());
        $this->expectException(InvalidArgumentException::class);
        $this->products->deleteBy($empty);
    }

    public function testLabelledFilterSuggestsFromArrayBeforeLookingUpTheLabelAsAField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Filter::fromArray()');
        $this->products->where(['q' => Filter::any(['sku' => 'sku-1'])])->count();
    }

    public function testWriteRejectsFiltersInFieldValuesBeforeSql(): void
    {
        try {
            $this->products->deleteBy(['id' => Filter::any(['sku' => 'sku-1'])]);
            self::fail('A field must not be discarded when its value is a filter.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Filter::fromArray()', $error->getMessage());
            self::assertSame([], $this->log->statements());
        }
    }

    public function testGlobalParameterBudgetIncludesRootFieldsNestedValuesAndEveryLocaleJoin(): void
    {
        foreach ([false, true] as $extraParameter) {
            $this->log->reset();
            $criteria = Filter::all(
                ['id IN' => range(1, $extraParameter ? 898 : 897)],
                Filter::related('tags', ['name' => 'Sale']),
            );
            if ($extraParameter) {
                try {
                    $this->products->where($criteria)->rows(['id', 'name']);
                    self::fail('Root and related locale bindings must share one parameter budget.');
                } catch (InvalidArgumentException) {
                    self::assertSame([], $this->log->statements());
                }
            } else {
                self::assertSame(
                    [['id' => 2, 'name' => null]],
                    $this->products->where($criteria)->rows(['id', 'name']),
                );
                self::assertCount(900, $this->log->queries[0]['params']);
            }
        }

        $this->log->reset();
        $criteria = Filter::all(
            ['id IN' => range(1, 894)],
            Filter::related('tags', ['name' => 'Розпродаж']),
            Filter::related('tags', ['name' => '']),
        );
        self::assertSame([2], $this->ids($this->products->withLocale('uk', 'en'), $criteria));
        self::assertCount(900, $this->log->queries[0]['params']);
    }

    public function testExistingNamedParametersAreNotOverwrittenByRelatedLocalesOrValues(): void
    {
        $builder = $this->connection->createQueryBuilder()->select('br_base.id')->from('products', 'br_base');
        $builder->setParameter('locale1', 'keep', Types::STRING);
        $builder->setParameter('predicate1', 'keep', Types::STRING);
        $builder->setParameter('dcValue1', 'keep', Types::STRING);
        $db = $this->db->sql;
        $mapping = $this->productMapping();
        $fields = new FieldResolver($db, $mapping, $builder, 'br_base', null);
        $sql = (new PredicateCompiler($db, $mapping, $builder, $fields))
            ->compile(Filter::related('tags', ['name' => 'Sale']));
        self::assertIsString($sql);
        self::assertSame([
            'locale1' => 'keep',
            'predicate1' => 'keep',
            'dcValue1' => 'keep',
            'locale2' => 'en',
            'predicate2' => 'Sale',
        ], $builder->getParameters());
        $builder->where($sql)->andWhere(':locale1 = :predicate1 AND :dcValue1 = :locale1')->orderBy('br_base.id');
        self::assertSame([2, 5], array_map('intval', $builder->executeQuery()->fetchFirstColumn()));
    }

    public function testStringKeysReservedIdentifiersAndValuesRemainSafe(): void
    {
        $this->connection->executeStatement('CREATE TABLE "order" ("key" TEXT PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE "group" ("select" TEXT PRIMARY KEY, "where" TEXT)');
        $this->connection->executeStatement('CREATE TABLE "join" ("order" TEXT, "group" TEXT)');
        $value = "x' OR 1=1 --";
        $this->connection->executeStatement('INSERT INTO "order" VALUES (?), (?)', ['01', '1']);
        $this->connection->executeStatement('INSERT INTO "group" VALUES (?, ?)', ['tag-key', $value]);
        $this->connection->executeStatement('INSERT INTO "join" VALUES (?, ?)', ['01', 'tag-key']);
        $tags = new Mapping(
            table: 'group',
            columns: ['select' => Types::STRING, 'where' => Types::STRING],
            hydrate: self::forbiddenHydration(...),
            primaryKey: 'select',
            generatedId: false,
        );
        $repository = new Repository($this->db, new Mapping(
            table: 'order',
            columns: ['key' => Types::STRING],
            hydrate: self::forbiddenHydration(...),
            primaryKey: 'key',
            generatedId: false,
            relations: [
                'groups' => new BelongsToMany(
                    static fn (): Mapping => $tags,
                    'join',
                    'order',
                    'group',
                    self::forbiddenAssign(...),
                ),
            ],
        ));
        $this->log->reset();

        self::assertSame(
            [['key' => '01']],
            $repository->where(Filter::related('groups', ['where' => $value]))->rows(['key']),
        );
        self::assertStringNotContainsString($value, $this->log->statements()[0]);
        self::assertSame([$value], array_values($this->log->queries[0]['params']));
    }

    public function testRelationsAndTranslationJoinsRespectTheReferencedPrimaryKeyCollation(): void
    {
        $statements = [
            'CREATE TABLE case_owners (key TEXT COLLATE NOCASE PRIMARY KEY, target_key TEXT)',
            'CREATE TABLE case_labels (key TEXT COLLATE NOCASE PRIMARY KEY, owner_key TEXT)',
            'CREATE TABLE case_links (owner_key TEXT, label_key TEXT)',
            'CREATE TABLE case_owner_translations (owner_key TEXT, locale TEXT, name TEXT, UNIQUE(owner_key, locale))',
            'CREATE TABLE case_label_translations (label_key TEXT, locale TEXT, name TEXT, UNIQUE(label_key, locale))',
            "INSERT INTO case_owners VALUES ('Owner', 'label')",
            "INSERT INTO case_labels VALUES ('Label', 'owner')",
            "INSERT INTO case_links VALUES ('owner', 'label')",
            "INSERT INTO case_owner_translations VALUES ('owner', 'en', 'Owner translation')",
            "INSERT INTO case_label_translations VALUES ('label', 'en', 'Label translation')",
        ];
        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }
        $labels = new Mapping(
            table: 'case_labels',
            columns: ['key' => Types::STRING, 'owner_key' => Types::STRING],
            hydrate: self::forbiddenHydration(...),
            primaryKey: 'key',
            generatedId: false,
            translations: new Translations('case_label_translations', 'label_key', ['name'], 'uk'),
        );
        $target = static fn (): Mapping => $labels;
        $repository = new Repository($this->db, new Mapping(
            table: 'case_owners',
            columns: ['key' => Types::STRING, 'target_key' => Types::STRING],
            hydrate: self::forbiddenHydration(...),
            primaryKey: 'key',
            generatedId: false,
            translations: new Translations('case_owner_translations', 'owner_key', ['name'], 'en'),
            relations: [
                'featured' => new BelongsTo($target, 'target_key', self::forbiddenAssign(...)),
                'single' => new HasOne($target, 'owner_key', self::forbiddenAssign(...)),
                'many' => new HasMany($target, 'owner_key', self::forbiddenAssign(...)),
                'linked' => new BelongsToMany(
                    $target,
                    'case_links',
                    'owner_key',
                    'label_key',
                    self::forbiddenAssign(...),
                ),
            ],
        ));

        foreach (['featured', 'single', 'many', 'linked'] as $relation) {
            self::assertSame([['key' => 'Owner']], $repository->where(Filter::related($relation))->rows(['key']));
            self::assertSame(
                [['key' => 'Owner', 'name' => 'Owner translation']],
                $repository->where(Filter::related($relation, ['name' => 'Label translation']))->rows(['key', 'name']),
            );
        }
    }

    private function productRepository(bool $translated = true): Repository
    {
        return new Repository(Database::fromDbal($this->connection, parameterLimit: 900), $this->productMapping($translated));
    }

    private function productMapping(bool $translated = true): Mapping
    {
        $details = new Mapping(
            'details',
            ['id' => Types::INTEGER, 'product_id' => Types::INTEGER, 'note' => Types::STRING],
            self::forbiddenHydration(...),
        );
        $reviews = new Mapping(
            'reviews',
            [
                'id' => Types::INTEGER,
                'product_id' => Types::INTEGER,
                'rating' => Types::INTEGER,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            self::forbiddenHydration(...),
            softDeleteColumn: 'deleted_at',
        );

        return new Mapping(
            table: 'products',
            columns: [
                'id' => Types::INTEGER,
                'category_id' => Types::INTEGER,
                'sku' => Types::STRING,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: self::forbiddenHydration(...),
            softDeleteColumn: 'deleted_at',
            translations: $translated
                ? new Translations('product_translations', 'product_id', ['name'], 'en')
                : null,
            relations: [
                'category' => new BelongsTo(
                    fn (): Mapping => $this->categories,
                    'category_id',
                    self::forbiddenAssign(...),
                ),
                'tags' => new BelongsToMany(
                    fn (): Mapping => $this->tags,
                    'product_tag',
                    'product_id',
                    'tag_id',
                    self::forbiddenAssign(...),
                ),
                'detail' => new HasOne(static fn (): Mapping => $details, 'product_id', self::forbiddenAssign(...)),
                'reviews' => new HasMany(
                    static fn (): Mapping => $reviews,
                    'product_id',
                    self::forbiddenAssign(...),
                ),
            ],
        );
    }

    private function createTables(): void
    {
        $statements = [
            'CREATE TABLE products (id INTEGER PRIMARY KEY, category_id INTEGER, sku TEXT, deleted_at DATETIME)',
            'CREATE TABLE categories (id INTEGER PRIMARY KEY, parent_id INTEGER, code TEXT, deleted_at DATETIME)',
            'CREATE TABLE tags (id INTEGER PRIMARY KEY, category_id INTEGER, slug TEXT, color TEXT, size TEXT, '
                . 'enabled INTEGER, deleted_at DATETIME)',
            'CREATE TABLE details (id INTEGER PRIMARY KEY, product_id INTEGER UNIQUE, note TEXT)',
            'CREATE TABLE reviews (id INTEGER PRIMARY KEY, product_id INTEGER, rating INTEGER, deleted_at DATETIME)',
            'CREATE TABLE product_tag (product_id INTEGER, tag_id INTEGER, PRIMARY KEY (product_id, tag_id))',
            'CREATE TABLE product_translations '
                . '(product_id INTEGER, locale TEXT, name TEXT, UNIQUE(product_id, locale))',
            'CREATE TABLE tag_translations (tag_id INTEGER, locale TEXT, name TEXT, UNIQUE(tag_id, locale))',
            'CREATE TABLE category_translations '
                . '(category_id INTEGER, locale TEXT, name TEXT, UNIQUE(category_id, locale))',
        ];
        foreach ($statements as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    private function seed(): void
    {
        foreach ([[1, null, 'furniture', null], [2, 1, 'chairs', null], [3, 1, 'hidden', '2026-01-01']] as $row) {
            $this->connection->executeStatement('INSERT INTO categories VALUES (?, ?, ?, ?)', $row);
        }
        foreach ([[1, 1], [2, 2], [3, 3], [4, null], [5, 1], [6, 2]] as [$id, $category]) {
            $this->connection->insert('products', [
                'id' => $id,
                'category_id' => $category,
                'sku' => 'sku-' . $id,
                'deleted_at' => $id === 5 ? '2026-01-01' : null,
            ]);
        }
        $tags = [
            [1, 1, 'red-small', 'red', 'small', 1, null],
            [2, 2, 'blue-large', 'blue', 'large', 1, null],
            [3, 2, 'red-large', 'red', 'large', 1, null],
            [4, 1, 'disabled', 'red', 'large', 0, null],
            [5, 3, 'hidden', 'red', 'large', 1, '2026-01-01'],
            [6, 1, 'alpha', 'blue', 'small', 1, null],
        ];
        foreach ($tags as $row) {
            $this->connection->executeStatement('INSERT INTO tags VALUES (?, ?, ?, ?, ?, ?, ?)', $row);
        }
        foreach ([[1, 1], [1, 2], [1, 6], [2, 3], [2, 4], [3, 5], [5, 3], [6, 5]] as $row) {
            $this->connection->executeStatement('INSERT INTO product_tag VALUES (?, ?)', $row);
        }
        $this->connection->executeStatement("INSERT INTO details VALUES (1, 1, 'good'), (2, 2, 'bad')");
        $this->connection->executeStatement("INSERT INTO reviews VALUES
            (1, 1, 5, NULL), (2, 1, 1, NULL), (3, 2, 4, NULL), (4, 3, 5, '2026-01-01')");
        $tagTranslations = [
            [1, 'en', 'Red Small'], [1, 'uk', 'Малий'],
            [2, 'en', 'Blue Large'], [2, 'uk', null],
            [3, 'en', 'Sale'], [3, 'uk', 'Розпродаж'],
            [4, 'en', 'Disabled'], [4, 'uk', ''],
        ];
        foreach ($tagTranslations as $row) {
            $this->connection->executeStatement('INSERT INTO tag_translations VALUES (?, ?, ?)', $row);
        }
        $categoryTranslations = [
            [1, 'en', 'Furniture'], [1, 'uk', 'Меблі'], [1, 'de', 'Möbel'],
            [2, 'en', 'Chairs'], [2, 'uk', null], [2, 'de', 'Stühle'],
        ];
        foreach ($categoryTranslations as $row) {
            $this->connection->executeStatement('INSERT INTO category_translations VALUES (?, ?, ?)', $row);
        }
    }

    private function ids(ReadQuery $query, array|Filter $criteria): array
    {
        return array_column($query->where($criteria)->rows(['id'], ['id' => 'ASC']), 'id');
    }

    private static function forbiddenHydration(array $row): never
    {
        throw new RuntimeException('Predicate reads must not hydrate models.');
    }

    private static function forbiddenAssign(object $owner, object|array|null $related): never
    {
        throw new RuntimeException('Related predicates must not assign models.');
    }
}
