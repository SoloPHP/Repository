<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Solo\Repository\Filter;
use Solo\Repository\Load;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Repository;
use Solo\Repository\Visibility;

final class EmptyFilterTest extends SqliteTestCase
{
    private const string NONEMPTY_FILTER =
        'A write requires a nonempty filter; use DBAL for all-row writes.';


    /** Posts with a soft-delete column: 1, 2, 3 and 5 are active and 4 is deleted. */
    private Repository $posts;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (
            [
                'CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
                'CREATE TABLE posts (id INTEGER PRIMARY KEY, author_id INTEGER, title TEXT NOT NULL, '
                    . 'views INTEGER NOT NULL, deleted_at DATETIME)',
                'CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER NOT NULL, body TEXT NOT NULL)',
                "INSERT INTO authors VALUES (1, 'Ann'), (2, 'Bob')",
                "INSERT INTO posts VALUES (1, 1, 'Alpha', 10, NULL), (2, 1, 'Beta', 25, NULL),"
                    . " (3, 2, 'Gamma', 40, NULL), (4, 2, 'Delta', 5, '2026-03-01 00:00:00'),"
                    . " (5, NULL, 'Epsilon', 0, NULL)",
                "INSERT INTO comments VALUES (1, 1, 'first'), (2, 1, 'second'), (3, 3, 'third'), (4, 4, 'hidden')",
            ] as $sql
        ) {
            $this->connection->executeStatement($sql);
        }
        $this->posts = new Repository($this->db, self::postMapping());
        $this->log->reset();
    }

    public function testAllOfNothingIsAFilter(): void
    {
        $parts = [];

        self::assertInstanceOf(Filter::class, Filter::all());
        self::assertEquals(Filter::all(), Filter::all(...$parts));
        self::assertNotEquals(Filter::all(), Filter::all([]));
        self::assertSame([], $this->log->statements());
    }

    public function testAnyOfAnEmptyListMatchesNothing(): void
    {
        $parts = [];
        self::assertEquals(Filter::any(), Filter::any(...$parts));
        self::assertSame(0, $this->posts->where(Filter::any())->count());
        self::assertSame(4, $this->posts->where(Filter::not(Filter::any()))->count());
    }

    #[DataProvider('constantCriteria')]
    public function testConstantFiltersPreserveVisibilityAndBindNoParameters(array|Filter $filter, array $ids): void
    {
        self::assertSame($ids, $this->posts->where($filter)->pluck('id', ['id' => 'ASC']));
        self::assertSame([], $this->log->queries[0]['params']);
    }

    public static function constantCriteria(): iterable
    {
        foreach (self::filtersThatAskNothing() as $name => $filter) {
            yield $name => [$filter, [1, 2, 3, 5]];
        }
        foreach (self::filtersThatMatchNothing() as $name => $filter) {
            yield $name => [$filter, []];
        }
    }

    public function testConstantFiltersRespectExplicitVisibility(): void
    {
        $deleted = $this->posts->withVisibility(Visibility::Deleted);
        self::assertSame([4], self::ids($deleted->where(Filter::all())->all()));
        self::assertSame([], $deleted->where(Filter::any())->all());
        self::assertSame(5, $this->posts->withVisibility(Visibility::All)->where(Filter::all())->count());
    }

    public function testTheStatementOfAllOfNothingHasAConstantTrueWhereAndNoParameters(): void
    {
        $read = $this->posts;

        self::assertSame(4, $read->where(Filter::all())->count());
        self::assertSame([1, 2, 3, 5], $read->where(Filter::all())->pluck('id', ['id' => 'ASC']));
        self::assertSame(0, $read->where(Filter::not(Filter::all()))->count());
        self::assertSame(5, $read->withVisibility(Visibility::All)->where(Filter::all())->count());

        self::assertSame([
            [
                'sql' => 'SELECT COUNT(*) FROM "posts" br_base WHERE (1 = 1) AND ("br_base"."deleted_at" IS NULL)',
                'params' => [],
            ],
            [
                'sql' => 'SELECT "br_base"."id" FROM "posts" br_base'
                    . ' WHERE (1 = 1) AND ("br_base"."deleted_at" IS NULL) ORDER BY "br_base"."id" ASC',
                'params' => [],
            ],
            [
                'sql' => 'SELECT COUNT(*) FROM "posts" br_base WHERE (1 = 0) AND ("br_base"."deleted_at" IS NULL)',
                'params' => [],
            ],
            ['sql' => 'SELECT COUNT(*) FROM "posts" br_base WHERE 1 = 1', 'params' => []],
        ], $this->log->queries);
    }

    public function testDirectReadsAcceptAnEmptyConjunction(): void
    {
        self::assertSame([1, 2, 3, 5], self::ids($this->posts->where(Filter::all())->all(['id' => 'ASC'])));
        self::assertSame(3, $this->posts->where(Filter::all())->first(['views' => 'DESC'])?->id);
        self::assertSame(4, $this->posts->where(Filter::all())->count());
        self::assertTrue($this->posts->where(Filter::all())->exists());
        self::assertSame([['id' => 5]], $this->posts->where(Filter::all())->rows(['id'], ['id' => 'DESC'], 1));
        self::assertSame(['Alpha', 'Beta'], $this->posts->where(Filter::all())->pluck('title', ['id' => 'ASC'], 2));
        self::assertSame('Epsilon', $this->posts->where(Filter::all())->value('title', ['views' => 'ASC']));
        self::assertSame(4, $this->posts->where(Filter::all())->page(new PageRequest(1, 2))->total);

        self::assertSame([], $this->posts->where(Filter::not(Filter::all()))->all());
        self::assertNull($this->posts->where(Filter::not(Filter::all()))->first());
        self::assertSame(0, $this->posts->where(Filter::not(Filter::all()))->count());
        self::assertFalse($this->posts->where(Filter::not(Filter::all()))->exists());
        self::assertSame([], $this->posts->where(Filter::not(Filter::all()))->pluck('title'));
        self::assertNull($this->posts->where(Filter::not(Filter::all()))->value('title'));
    }

    /**
     * @param array<string, mixed>|Filter $nested
     * @param array<string, mixed>|Filter $plain
     * @param list<int> $ids
     */
    #[DataProvider('nestedFilters')]
    public function testAllOfNothingAddsNothingToTheGroupThatHoldsIt(
        array|Filter $nested,
        array|Filter $plain,
        array $ids,
    ): void {
        $read = $this->posts;

        self::assertSame($ids, $read->where($plain)->pluck('id', ['id' => 'ASC']));
        self::assertSame(count($ids), $read->where($plain)->count());
        $statements = $this->log->queries;
        $this->log->reset();

        self::assertSame($ids, $read->where($nested)->pluck('id', ['id' => 'ASC']));
        self::assertSame(count($ids), $read->where($nested)->count());
        self::assertSame($statements, $this->log->queries);
    }

    /** @return iterable<string, array{array<string, mixed>|Filter, array<string, mixed>|Filter, list<int>}> */
    public static function nestedFilters(): iterable
    {
        $popular = ['views >' => 10];

        yield 'all() before a condition' => [Filter::all(Filter::all(), $popular), $popular, [2, 3]];
        yield 'all() after a condition' => [Filter::all($popular, Filter::all()), $popular, [2, 3]];
        yield 'all() between conditions' => [
            Filter::all($popular, Filter::all(), ['title !=' => 'Beta'], Filter::all(Filter::all())),
            Filter::all($popular, ['title !=' => 'Beta']),
            [3],
        ];
        yield 'all() in a part of any()' => [
            Filter::any(Filter::all(Filter::all(), ['id' => 1]), ['id' => 5]),
            Filter::any(['id' => 1], ['id' => 5]),
            [1, 5],
        ];
        yield 'all() beside a condition under not()' => [
            Filter::not(Filter::all(Filter::all(), $popular)),
            Filter::not($popular),
            [1, 5],
        ];
        yield 'any() of all() and a condition matches everything' => [
            Filter::any(Filter::all(), $popular),
            [],
            [1, 2, 3, 5],
        ];
        yield 'any() of a condition and all() matches everything' => [
            Filter::any(['id' => 999], Filter::all()),
            [],
            [1, 2, 3, 5],
        ];
        yield 'not(all()) in any() leaves the other part' => [
            Filter::any(Filter::not(Filter::all()), $popular),
            $popular,
            [2, 3],
        ];
        yield 'not(all()) in all() matches nothing' => [
            Filter::all($popular, Filter::not(Filter::all())),
            ['id IN' => []],
            [],
        ];
        yield 'not(not(all())) asks nothing' => [Filter::not(Filter::not(Filter::all())), [], [1, 2, 3, 5]];
    }

    /** @param array<string, mixed>|Filter $criteria */
    #[DataProvider('unknownFieldsBesideAllOfNothing')]
    public function testAPartBesideAllOfNothingIsStillValidated(array|Filter $criteria): void
    {
        try {
            $this->posts->where($criteria)->all();
            self::fail('Every part of a group is validated, also one a constant makes moot.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Unknown mapped field "missing" of "posts".', $exception->getMessage());
        }
        self::assertSame([], $this->log->statements());
    }

    /** @return iterable<string, array{array<string, mixed>|Filter}> */
    public static function unknownFieldsBesideAllOfNothing(): iterable
    {
        yield 'in all()' => [Filter::all(Filter::all(), ['missing' => 1])];
        yield 'in any(), which all() already decides' => [Filter::any(Filter::all(), ['missing' => 1])];
        yield 'in all(), which not(all()) already decides' => [
            Filter::all(Filter::not(Filter::all()), ['missing' => 1]),
        ];
    }

    /**
     * @param list<int> $ids
     */
    #[DataProvider('relatedFilters')]
    public function testARelatedFilterOfAllOfNothingAsksOnlyForARelatedRow(
        Filter $ofNothing,
        Filter $bare,
        array $ids,
    ): void {
        $read = $this->posts;

        self::assertSame($ids, $read->where($bare)->pluck('id', ['id' => 'ASC']));
        self::assertTrue($read->where($bare)->exists());
        $statements = $this->log->queries;
        $this->log->reset();

        self::assertSame($ids, $read->where($ofNothing)->pluck('id', ['id' => 'ASC']));
        self::assertTrue($read->where($ofNothing)->exists());
        self::assertSame($statements, $this->log->queries);
        self::assertStringContainsString('EXISTS (SELECT 1 FROM', $statements[0]['sql']);
        self::assertStringNotContainsString('1 = 1', $statements[0]['sql']);
        self::assertSame([], $statements[0]['params']);
    }

    /** @return iterable<string, array{Filter, Filter, list<int>}> */
    public static function relatedFilters(): iterable
    {
        yield 'a collection' => [Filter::related('comments', Filter::all()), Filter::related('comments'), [1, 3]];
        yield 'a collection, all() of all() and empty criteria' => [
            Filter::related('comments', Filter::all(Filter::all(), [])),
            Filter::related('comments'),
            [1, 3],
        ];
        yield 'a BelongsTo target' => [Filter::related('author', Filter::all()), Filter::related('author'), [1, 2, 3]];
        yield 'under not()' => [
            Filter::not(Filter::related('comments', Filter::all())),
            Filter::not(Filter::related('comments')),
            [2, 5],
        ];
        yield 'in all() of nothing else' => [
            Filter::all(Filter::all(), Filter::related('comments', Filter::all())),
            Filter::related('comments'),
            [1, 3],
        ];
    }

    public function testARelatedFilterOfNotAllMatchesNoOwnerWithoutASubquery(): void
    {
        $read = $this->posts;

        self::assertSame([], $read->where(Filter::related('comments', Filter::not(Filter::all())))->pluck('id'));
        self::assertSame(
            [1, 2, 3, 5],
            $read->where(Filter::not(Filter::related('comments', Filter::not(Filter::all()))))->pluck('id', ['id' => 'ASC']),
        );

        self::assertSame([
            'SELECT "br_base"."id" FROM "posts" br_base WHERE (1 = 0) AND ("br_base"."deleted_at" IS NULL)',
            'SELECT "br_base"."id" FROM "posts" br_base'
                . ' WHERE (1 = 1) AND ("br_base"."deleted_at" IS NULL) ORDER BY "br_base"."id" ASC',
        ], $this->log->statements());
    }

    /**
     * @param list<string|Load> $ofNothing
     * @param list<string|Load> $plain
     * @param array<int, list<int>> $comments
     */
    #[DataProvider('loads')]
    public function testALoadWithAllOfNothingLoadsWhatTheRelationHolds(
        array $ofNothing,
        array $plain,
        array $comments,
    ): void {
        $load = fn(array $relations): array => array_map(
            static fn(object $post): array => self::ids($post->comments),
            $this->posts->with($relations)->findMany([1, 2, 3, 5]),
        );

        self::assertSame($comments, $load($plain));
        $statements = $this->log->queries;
        $this->log->reset();

        self::assertSame($comments, $load($ofNothing));
        self::assertSame($statements, $this->log->queries);
        // The posts and one batch of their comments.
        self::assertCount(2, $statements);
    }

    /** @return iterable<string, array{list<string|Load>, list<string|Load>, array<int, list<int>>}> */
    public static function loads(): iterable
    {
        $everything = [1 => [1, 2], 2 => [], 3 => [3], 5 => []];
        $nothing = [1 => [], 2 => [], 3 => [], 5 => []];

        yield 'all() as the relation name loads it' => [
            [new Load('comments', Filter::all())],
            ['comments'],
            $everything,
        ];
        yield 'all() as empty criteria load it' => [
            [new Load('comments', Filter::all())],
            [new Load('comments', [])],
            $everything,
        ];
        yield 'all() of all()' => [
            [new Load('comments', Filter::all(Filter::all(), []))],
            ['comments'],
            $everything,
        ];
        yield 'all() beside a condition' => [
            [new Load('comments', Filter::all(Filter::all(), ['body !=' => 'second']))],
            [new Load('comments', ['body !=' => 'second'])],
            [1 => [1], 2 => [], 3 => [3], 5 => []],
        ];
        yield 'all() with an order of the load' => [
            [new Load('comments', Filter::all(), ['id' => 'DESC'])],
            [new Load('comments', [], ['id' => 'DESC'])],
            [1 => [2, 1], 2 => [], 3 => [3], 5 => []],
        ];
        yield 'not(all()) loads nothing, as an empty IN list' => [
            [new Load('comments', Filter::not(Filter::all()))],
            [new Load('comments', ['id IN' => []])],
            $nothing,
        ];
    }

    public function testALoadOfABelongsToTargetTakesAllOfNothing(): void
    {
        $authors = static fn(array $posts): array => array_map(
            static fn(object $post): ?string => $post->author?->name,
            $posts,
        );

        self::assertSame(
            [1 => 'Ann', 3 => 'Bob', 5 => null],
            $authors($this->posts->with([new Load('author', Filter::all())])->findMany([1, 3, 5])),
        );
        self::assertSame(
            [1 => null, 3 => null, 5 => null],
            $authors($this->posts->with([new Load('author', Filter::not(Filter::all()))])->findMany([1, 3, 5])),
        );
    }

    public function testDuplicateUnrestrictedLoadsAreRejectedBeforeReading(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->posts->with([new Load('comments', Filter::all()), new Load('comments')]);
    }

    /**
     * @param Closure(Repository<object>, array<string, mixed>|Filter): int $write
     * @param array<string, mixed>|Filter $nothingAsked
     */
    #[DataProvider('writesOfEverything')]
    public function testAWriteRejectsAFilterThatAsksNothingAndChangesNothing(
        Closure $write,
        array|Filter $nothingAsked,
        bool $softDelete,
    ): void {
        $posts = new Repository($this->db, self::postMapping($softDelete));
        $before = $this->snapshot();

        try {
            $write($posts, $nothingAsked);
            self::fail('A write without a filter must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(self::NONEMPTY_FILTER, $exception->getMessage());
        }
        self::assertSame([], $this->log->statements());
        self::assertSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{Closure, array<string, mixed>|Filter, bool}> */
    public static function writesOfEverything(): iterable
    {
        $filters = [...self::filtersThatAskNothing(), 'empty criteria' => []];
        foreach (self::writes() as $name => $write) {
            foreach ($filters as $spelling => $filter) {
                yield $name . ' by ' . $spelling => [$write, $filter, true];
                yield $name . ' by ' . $spelling . ', without a soft-delete column' => [$write, $filter, false];
            }
        }
    }

    /**
     * @param Closure(Repository<object>, array<string, mixed>|Filter): int $write
     * @param array<string, mixed>|Filter $nothingMatches
     */
    #[DataProvider('writesOfNothing')]
    public function testAWriteByNotAllAffectsNoRowAndRunsNoStatement(Closure $write, array|Filter $nothingMatches): void
    {
        $before = $this->snapshot();

        self::assertSame(0, $write($this->posts, $nothingMatches));
        self::assertSame([], $this->log->statements());
        self::assertSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{Closure, array<string, mixed>|Filter}> */
    public static function writesOfNothing(): iterable
    {
        foreach (self::writes() as $name => $write) {
            foreach (self::filtersThatMatchNothing() as $spelling => $filter) {
                yield $name . ' by ' . $spelling => [$write, $filter];
            }
        }
    }

    public function testAWriteTakesAllOfNothingBesideACondition(): void
    {
        self::assertSame(1, $this->posts->updateBy(Filter::all(Filter::all(), ['id' => 2]), ['title' => 'Plain']));
        self::assertSame(1, $this->posts->deleteBy(Filter::all(['views <' => 5], Filter::all())));
        self::assertSame(1, $this->posts->purgeBy(Filter::all(['id' => 1], Filter::all(Filter::all()))));

        // The statements of ['id' => 2], ['views <' => 5] and ['id' => 1]: all() of nothing leaves no trace.
        self::assertSame([
            'UPDATE "posts" SET "title" = ? WHERE ("id" = ?) AND ("deleted_at" IS NULL)',
            'UPDATE "posts" SET "deleted_at" = ? WHERE ("views" < ?) AND ("deleted_at" IS NULL)',
            'DELETE FROM "posts" WHERE "id" = ?',
        ], $this->log->statements());
        self::assertSame([1 => 'Plain', 2 => 2], $this->log->queries[0]['params']);
        self::assertSame(5, $this->log->queries[1]['params'][2]);
        self::assertSame([1 => 1], $this->log->queries[2]['params']);

        self::assertSame(
            [2 => 'Plain', 3 => 'Gamma', 4 => 'Delta', 5 => 'Epsilon'],
            array_column($this->snapshot(), 'title', 'id'),
        );
        self::assertSame([2, 3], $this->posts->pluck('id', ['id' => 'ASC']));
    }

    /**
     * @param list<int> $ids
     */
    #[DataProvider('searches')]
    public function testConditionsCollectedIntoAListNeedNoGuardForAnEmptyOne(
        ?string $title,
        ?int $views,
        bool $commented,
        array $ids,
    ): void {
        $filter = self::search($title, $views, $commented);

        self::assertSame($ids, self::ids($this->posts->where($filter)->all(['id' => 'ASC'])));
        self::assertSame(count($ids), $this->posts->where($filter)->count());
        self::assertSame($ids !== [], $this->posts->where($filter)->exists());

        $page = $this->posts->where($filter)->page(new PageRequest(1, 2, ['id' => 'ASC']));
        self::assertSame(array_slice($ids, 0, 2), self::ids($page->items));
        self::assertSame(count($ids), $page->total);
    }

    /** @return iterable<string, array{string|null, int|null, bool, list<int>}> */
    public static function searches(): iterable
    {
        yield 'no condition' => [null, null, false, [1, 2, 3, 5]];
        yield 'a title' => ['a', null, false, [1]];
        yield 'views' => [null, 10, false, [1, 2, 3]];
        yield 'a title and views' => ['b', 10, false, [2]];
        yield 'comments' => [null, null, true, [1, 3]];
        yield 'every condition' => ['g', 40, true, [3]];
        yield 'conditions no post meets' => ['e', 1, false, []];
    }

    public function testTheSameCollectedListStillNeedsAConditionForAWrite(): void
    {
        $before = $this->snapshot();

        try {
            $this->posts->deleteBy(self::search(null, null, false));
            self::fail('A search without conditions must not delete every post.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(self::NONEMPTY_FILTER, $exception->getMessage());
        }
        self::assertSame([], $this->log->statements());
        self::assertSame($before, $this->snapshot());

        self::assertSame(1, $this->posts->deleteBy(self::search('a', null, false)));
        self::assertSame([2, 3, 5], $this->posts->pluck('id', ['id' => 'ASC']));
    }

    public function testPartsSpreadByNameAreParts(): void
    {
        $parts = ['title' => ['title LIKE' => '%a'], 'views' => ['views >' => 10]];

        self::assertSame(
            [2, 3],
            $this->posts->where(Filter::all(...$parts))->pluck('id', ['id' => 'ASC']),
        );
        self::assertEquals(Filter::all(['title LIKE' => '%a'], ['views >' => 10]), Filter::all(...$parts));
    }

    /** The filter of a search form: one part per field that was filled in. */
    private static function search(?string $title, ?int $views, bool $commented): Filter
    {
        $parts = [];
        if ($title !== null) {
            $parts[] = ['title LIKE' => $title . '%'];
        }
        if ($views !== null) {
            $parts[] = ['views >=' => $views];
        }
        if ($commented) {
            $parts[] = Filter::related('comments');
        }

        return Filter::all(...$parts);
    }

    /**
     * The spellings of "no condition", beside empty criteria.
     *
     * @return array<string, array<string, mixed>|Filter>
     */
    private static function filtersThatAskNothing(): array
    {
        return [
            'all()' => Filter::all(),
            'all() of all()' => Filter::all(Filter::all()),
            'all() of empty criteria' => Filter::all([]),
            'all() of both, repeated' => Filter::all([], Filter::all(), Filter::all(Filter::all(), []), []),
            'not(not(all()))' => Filter::not(Filter::not(Filter::all())),
            'any() of all() and a condition' => Filter::any(Filter::all(), ['id' => 1]),
        ];
    }

    /**
     * The spellings of "no row".
     *
     * @return array<string, Filter>
     */
    private static function filtersThatMatchNothing(): array
    {
        return [
            'any()' => Filter::any(),
            'not(all())' => Filter::not(Filter::all()),
            'not(all() of all())' => Filter::not(Filter::all(Filter::all(), [])),
            'not(all()) beside a condition' => Filter::all(['id' => 1], Filter::not(Filter::all())),
            'any() of not(all())' => Filter::any(Filter::not(Filter::all())),
            'not(any() of all() and a condition)' => Filter::not(Filter::any(Filter::all(), ['id' => 1])),
        ];
    }

    /**
     * The writes that take criteria.
     *
     * @return array<string, Closure(Repository<object>, array<string, mixed>|Filter): int>
     */
    private static function writes(): array
    {
        return [
            'updateBy' => static fn(Repository $posts, array|Filter $criteria): int => $posts->updateBy(
                $criteria,
                ['title' => 'Overwritten'],
            ),
            'updateBy with an empty patch' => static fn(Repository $posts, array|Filter $criteria): int => $posts
                ->updateBy($criteria, []),
            'deleteBy' => static fn(Repository $posts, array|Filter $criteria): int => $posts->deleteBy($criteria),
            'purgeBy' => static fn(Repository $posts, array|Filter $criteria): int => $posts->purgeBy($criteria),
        ];
    }

    /** @return list<array<string, mixed>> Every post as the table stores it. */
    private function snapshot(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM posts ORDER BY id');
        $this->log->reset();

        return $rows;
    }

    /**
     * @param iterable<object> $entities
     * @return list<int>
     */
    private static function ids(iterable $entities): array
    {
        $ids = [];
        foreach ($entities as $entity) {
            $ids[] = $entity->id;
        }

        return $ids;
    }

    /** @return Mapping<object> */
    private static function postMapping(bool $softDelete = true): Mapping
    {
        $hydrate = static fn(array $row): object => (object) $row;
        $authors = new Mapping('authors', ['id' => Types::INTEGER, 'name' => Types::STRING], $hydrate);
        $comments = new Mapping(
            table: 'comments',
            columns: ['id' => Types::INTEGER, 'post_id' => Types::INTEGER, 'body' => Types::STRING],
            hydrate: $hydrate,
        );

        return new Mapping(
            table: 'posts',
            columns: [
                'id' => Types::INTEGER,
                'author_id' => Types::INTEGER,
                'title' => Types::STRING,
                'views' => Types::INTEGER,
                'deleted_at' => Types::DATETIME_IMMUTABLE,
            ],
            hydrate: $hydrate,
            softDeleteColumn: $softDelete ? 'deleted_at' : null,
            relations: [
                'author' => new BelongsTo(
                    static fn(): Mapping => $authors,
                    'author_id',
                    static function (object $post, ?object $author): object {
                        $post->author = $author;

                        return $post;
                    },
                ),
                'comments' => new HasMany(
                    static fn(): Mapping => $comments,
                    'post_id',
                    static function (object $post, array $comments): object {
                        $post->comments = $comments;

                        return $post;
                    },
                    ['id' => 'ASC'],
                ),
            ],
        );
    }
}
