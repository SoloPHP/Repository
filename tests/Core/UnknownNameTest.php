<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use Closure;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Database;
use Solo\Repository\Filter;
use Solo\Repository\Internal\UnknownName;
use Solo\Repository\Load;
use Solo\Repository\Mapping;
use Solo\Repository\Relations\BelongsTo;
use Solo\Repository\Relations\HasMany;
use Solo\Repository\Repository;
use Solo\Repository\Tests\Fixtures\QueryLog;
use Solo\Repository\Translations;

final class UnknownNameTest extends TestCase
{
    #[DataProvider('suggestions')]
    public function testSuggestions(string $name, array $known, ?string $expected): void
    {
        $message = sprintf('Unknown mapped field "%s" of "products"', $name);
        $message .= $expected === null ? '.' : sprintf('; did you mean "%s"?', $expected);
        self::assertSame($message, UnknownName::message('field', $name, 'products', $known));
    }

    public static function suggestions(): iterable
    {
        yield 'length 1: one edit of one allowed' => ['x', ['y'], 'y'];
        yield 'length 1: two edits of one allowed' => ['x', ['yz'], null];
        yield 'length 2: one edit of one allowed' => ['id', ['uid'], 'uid'];
        yield 'length 2: two edits of one allowed' => ['id', ['uuid'], null];
        yield 'length 3: one edit of one allowed' => ['sku', ['skus'], 'skus'];
        yield 'length 3: two edits of one allowed' => ['sku', ['slug'], null];
        yield 'length 5: one edit of one allowed' => ['price', ['prize'], 'prize'];
        yield 'length 5: adjacent swap' => ['pirce', ['price'], 'price'];
        yield 'swap in a short name' => ['suk', ['sku'], 'sku'];
        yield 'swap at the start' => ['rpice', ['price'], 'price'];
        yield 'swap at the end' => ['titel', ['title'], 'title'];
        yield 'non-adjacent swap' => ['irpce', ['price'], null];
        yield 'two substitutions' => ['proze', ['price'], null];
        yield 'two swaps' => ['anem', ['name'], null];
        yield 'swap with another edit' => ['pircee', ['prize'], null];
        yield 'length 6: two edits of two allowed' => ['statsu', ['status'], 'status'];
        yield 'length 6: two insertions of two allowed' => ['active', ['inactive'], 'inactive'];
        yield 'length 6: three edits of two allowed' => ['active', ['archived'], null];
        yield 'length 8: two edits of two allowed' => ['quantity', ['quality'], 'quality'];
        yield 'length 8: three edits of two allowed' => ['quantity', ['quantities'], null];
        yield 'length 9: three edits of three allowed' => ['createdat', ['created_on'], 'created_on'];
        yield 'length 9: four edits of three allowed' => ['createdat', ['updated_at'], null];
        yield 'empty' => ['', ['x'], null];
        yield 'no candidates' => ['name', [], null];
        yield 'case insensitive' => ['NAM', ['Name'], 'Name'];
        yield 'closest' => ['created', ['creator', 'create'], 'create'];
        yield 'first in a tie' => ['rat', ['cat', 'bat'], 'cat'];
        yield 'literal placeholder' => ['%d', ['%s'], '%s'];
        $max = str_repeat('a', 64);
        yield 'at limit' => [$max, [substr($max, 1)], substr($max, 1)];
        yield 'long candidate' => [$max, [$max . 'a'], null];
        yield 'long input' => [$max . 'a', [$max], null];
        yield 'byte limit' => [str_repeat('я', 33), [str_repeat('я', 32)], null];
    }

    #[DataProvider('repositoryCalls')]
    public function testUnknownNamesFailBeforeSql(Closure $call, string $message): void
    {
        $log = new QueryLog();
        $connection = $log->sqlite();
        $products = new Repository(Database::fromDbal($connection), new Mapping(
            'products',
            ['id' => Types::INTEGER, 'category_id' => Types::INTEGER, 'name' => Types::STRING],
            static fn(array $row): object => (object) $row,
            translations: new Translations('product_translations', 'product_id', ['title']),
            relations: [
                'category' => new BelongsTo(
                    self::categoryMapping(...),
                    'category_id',
                    static fn(object $owner): object => $owner,
                ),
                'variants' => new HasMany(
                    static fn() => new Mapping('variants', ['id' => Types::INTEGER, 'product_id' => Types::INTEGER]),
                    'product_idd',
                ),
            ],
        ));

        $this->expectExceptionObject(new InvalidArgumentException($message));
        try {
            $call($products);
        } finally {
            self::assertSame([], $log->statements());
        }
    }

    public static function repositoryCalls(): iterable
    {
        $field = 'Unknown mapped field "nme" of "products"; did you mean "name"?';
        $column = 'Unknown mapped column "nme" of "products"; did you mean "name"?';
        $target = 'Unknown mapped field "nme" of "categories"; did you mean "name"?';
        yield 'criteria' => [static fn(Repository $r) => $r->where(['nme' => 'Chair'])->all(), $field];
        yield 'folded condition' => [
            static fn(Repository $r) => $r->where(Filter::all(['id IN' => []], ['nme' => 'Chair']))->count(), $field,
        ];
        yield 'projection' => [static fn(Repository $r) => $r->pluck('nme'), $field];
        yield 'write' => [static fn(Repository $r) => $r->insert(['nme' => 'Lamp']), $column];
        yield 'write filter' => [static fn(Repository $r) => $r->deleteBy(['nme' => 'Lamp']), $column];
        yield 'translation' => [
            static fn(Repository $r) => $r->withLocale('en')->value('titl'),
            'Unknown mapped field "titl" of "products"; did you mean "title"?',
        ];
        yield 'no translated column in a patch' => [
            static fn(Repository $r) => $r->update(1, ['titl' => 'Lamp']),
            'Unknown mapped column "titl" of "products".',
        ];
        yield 'empty ID list' => [
            static fn(Repository $r) => $r->with(['categry'])->findMany([]),
            'Unknown mapped relation "categry" of "products"; did you mean "category"?',
        ];
        yield 'load' => [static fn(Repository $r) => $r->with([new Load('category', ['nme' => 'x'])])->all(), $target];
        yield 'path' => [static fn(Repository $r) => $r->where(Filter::related('category', ['nme' => 'x']))->exists(), $target];
        yield 'order' => [static fn(Repository $r) => $r->all(orderBy: ['category.nme' => 'ASC']), $target];
        yield 'foreign key of the target' => [
            static fn(Repository $r) => $r->where(Filter::related('variants'))->exists(),
            'Unknown mapped column "product_idd" of "variants"; did you mean "product_id"?',
        ];
    }

    private static function categoryMapping(): Mapping
    {
        return new Mapping(
            'categories',
            ['id' => Types::INTEGER, 'name' => Types::STRING],
            static fn(array $row): object => (object) $row,
        );
    }

    /** @param Closure(): mixed $define */
    #[DataProvider('mappingDefinitions')]
    public function testAMappingNamesItsTableForAColumnItsDefinitionMisspells(Closure $define, string $message): void
    {
        $this->expectExceptionObject(new InvalidArgumentException($message));
        $define();
    }

    /** @return iterable<string, array{Closure(): mixed, string}> */
    public static function mappingDefinitions(): iterable
    {
        $columns = ['id' => Types::INTEGER, 'category_id' => Types::INTEGER, 'deleted_at' => Types::DATETIME_IMMUTABLE];
        $hydrate = static fn(array $row): object => (object) $row;

        yield 'primary key' => [
            static fn(): Mapping => new Mapping('products', $columns, $hydrate, primaryKey: 'idd'),
            'Unknown mapped column "idd" of "products"; did you mean "id"?',
        ];
        yield 'soft-delete column' => [
            static fn(): Mapping => new Mapping('products', $columns, $hydrate, softDeleteColumn: 'deleted_att'),
            'Unknown mapped column "deleted_att" of "products"; did you mean "deleted_at"?',
        ];
        yield 'foreign key of a BelongsTo relation' => [
            static fn(): Mapping => new Mapping('products', $columns, $hydrate, relations: [
                'category' => new BelongsTo(static fn(): Mapping => self::categoryMapping(), 'categry_id'),
            ]),
            'Unknown mapped column "categry_id" of "products"; did you mean "category_id"?',
        ];
        yield 'page order key' => [
            static fn(): Mapping => new Mapping(
                'product_tags',
                ['product_id' => Types::INTEGER, 'tag_id' => Types::INTEGER],
                primaryKey: null,
                pageOrderKey: ['product_id', 'tag_idd'],
            ),
            'Unknown mapped column "tag_idd" of "product_tags"; did you mean "tag_id"?',
        ];
        yield 'page order key far from every column' => [
            static fn(): Mapping => new Mapping(
                'product_tags',
                ['product_id' => Types::INTEGER, 'tag_id' => Types::INTEGER],
                primaryKey: null,
                pageOrderKey: ['shelf'],
            ),
            'Unknown mapped column "shelf" of "product_tags".',
        ];
    }
}
