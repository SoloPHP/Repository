<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\Types\Types;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Solo\Repository\Database;
use Solo\Repository\Filter;
use Solo\Repository\Mapping;
use Solo\Repository\PageRequest;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Repository;

/** Mappings without a hydrator: tables read as rows, aggregates and SQL, never as entities. */
final class RowsOnlyMappingTest extends SqliteTestCase
{
    private Repository $links;
    private Repository $products;

    protected function setUp(): void
    {
        parent::setUp();
        $statements = [
            'CREATE TABLE products (id INTEGER PRIMARY KEY, code TEXT NOT NULL)',
            'CREATE TABLE product_categories (product_id INTEGER NOT NULL, category_id INTEGER NOT NULL, '
                . 'is_primary BOOLEAN NOT NULL, PRIMARY KEY (product_id, category_id))',
            "INSERT INTO products VALUES (1, 'chair'), (2, 'table'), (3, 'lamp')",
        ];
        foreach ($statements as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->links = new Repository($this->db, self::linkMapping());
        $this->links->insertMany([
            ['product_id' => 1, 'category_id' => 10, 'is_primary' => true],
            ['product_id' => 1, 'category_id' => 20, 'is_primary' => false],
            ['product_id' => 2, 'category_id' => 20, 'is_primary' => true],
        ]);
        $this->products = new Repository($this->db, new Mapping(
            'products',
            ['id' => Types::INTEGER, 'code' => Types::STRING],
            static fn (array $row): object => (object) $row,
            relations: ['categories' => new HasMany(
                self::linkMapping(...),
                'product_id',
                static function (object $product, array $links): object {
                    $product->categories = $links;

                    return $product;
                },
            )],
        ));
        $this->log->reset();
    }

    public function testRowsAggregatesQueryBuildersAndWritesNeedNoHydrator(): void
    {
        self::assertNull(self::linkMapping()->hydrate);

        self::assertSame(
            [['category_id' => 10, 'is_primary' => true], ['category_id' => 20, 'is_primary' => false]],
            $this->links->where(['product_id IN' => [1, 3]])->rows(['category_id', 'is_primary'], ['category_id' => 'ASC']),
        );
        self::assertSame(2, $this->links->where(['category_id' => 20])->count());
        self::assertTrue($this->links->where(['product_id' => 2])->exists());
        self::assertSame(50, $this->links->sum('category_id'));
        self::assertSame(
            [1, 2],
            array_map('intval', $this->links->where(['category_id' => 20])->dbalQuery('pc')
                ->select('pc.product_id')
                ->orderBy('pc.product_id')
                ->fetchFirstColumn()),
        );

        self::assertSame(1, $this->links->updateBy(['product_id' => 1, 'category_id' => 20], ['is_primary' => true]));
        self::assertSame(1, $this->links->deleteBy(['product_id' => 2]));
        self::assertSame(
            [['product_id' => 1, 'category_id' => 10], ['product_id' => 1, 'category_id' => 20]],
            $this->links->where(['is_primary' => true])->rows(['product_id', 'category_id'], ['category_id' => 'ASC']),
        );
    }

    public function testOwnersFilterByARelationWhoseTargetHasNoHydrator(): void
    {
        $products = $this->products;

        self::assertSame([['id' => 1]], $products->where(Filter::related('categories', ['category_id' => 10]))->rows(['id']));
        self::assertSame(
            ['chair', 'table'],
            array_map(
                static fn (object $product): string => $product->code,
                $products->where(Filter::related('categories'))->all(['id' => 'ASC']),
            ),
        );
    }

    #[DataProvider('entityReads')]
    public function testEntityReadsRequireAHydratorBeforeSql(Closure $read, string $table, string $operation): void
    {
        try {
            $read($this->links, $this->products, $this->db);
            self::fail('Reading entities must be rejected without a hydrator.');
        } catch (LogicException $exception) {
            self::assertSame(
                sprintf('%s requires a hydrator; mapping "%s" has none.', $operation, $table),
                $exception->getMessage(),
            );
            self::assertSame([], $this->log->statements());
        }
    }

    public static function entityReads(): iterable
    {
        $links = 'product_categories';
        yield 'all' => [static fn (Repository $rows): mixed => $rows->all(), $links, 'Reading entities'];
        yield 'first' => [
            static fn (Repository $rows): mixed => $rows->where(['product_id' => 1])->first(),
            $links,
            'Reading entities',
        ];
        yield 'an empty page' => [
            static fn (Repository $rows): mixed => $rows->all(limit: 0),
            $links,
            'Reading entities',
        ];
        yield 'keyset iteration' => [
            static fn (Repository $rows): mixed => $rows->iterateById(),
            $links,
            'Reading entities',
        ];
        // With an order: the links have no primary key, and a page of them needs one.
        yield 'a page' => [
            static fn (Repository $rows): mixed => $rows->page(new PageRequest(1, 10, ['product_id' => 'ASC'])),
            $links,
            'Reading entities',
        ];
        yield 'find by primary key' => [
            static fn (Repository $rows, Repository $products, Database $db): mixed => (new Repository(
                $db,
                new Mapping('products', ['id' => Types::INTEGER, 'code' => Types::STRING]),
            ))->find(1),
            'products',
            'Reading entities',
        ];
        yield 'find or fail by an ID the type of the key rejects' => [
            static fn (Repository $rows, Repository $products, Database $db): mixed => (new Repository(
                $db,
                new Mapping('products', ['id' => Types::INTEGER, 'code' => Types::STRING]),
            ))->findOrFail('007'),
            'products',
            'Reading entities',
        ];
        yield 'loading a relation' => [
            static fn (Repository $rows, Repository $products): mixed => $products->with(['categories'])->all(),
            $links,
            'Loading relation "categories"',
        ];
    }

    /** @return Mapping<object> */
    private static function linkMapping(): Mapping
    {
        return new Mapping(
            table: 'product_categories',
            columns: [
                'product_id' => Types::INTEGER,
                'category_id' => Types::INTEGER,
                'is_primary' => Types::BOOLEAN,
            ],
            primaryKey: null,
        );
    }
}
