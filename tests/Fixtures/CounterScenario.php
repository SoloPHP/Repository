<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Solo\Repository\Database;
use Solo\Repository\Like;
use Solo\Repository\Mapping;
use Solo\Repository\Repository;

/**
 * One table of smallint, integer and text columns, read either by their exact types or by
 * Mapping::of(), which reads them as bigint and string: run() records what a mapping reads,
 * writes and compares over values within the columns' range, for two mappings to be compared.
 */
final class CounterScenario
{
    public const string TABLE = 'repo_model_counters';

    public static function schema(): Schema
    {
        $schema = new Schema();
        $counters = $schema->createTable(self::TABLE);
        $counters->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $counters->setPrimaryKey(['id']);
        $counters->addColumn('small', Types::SMALLINT);
        $counters->addColumn('medium', Types::INTEGER);
        $counters->addColumn('label', Types::STRING, ['length' => 50]);
        $counters->addColumn('body', Types::TEXT, ['notnull' => false]);
        $counters->addColumn('status', Types::STRING, ['length' => 20]);

        return $schema;
    }

    /** @return Mapping<Counter> */
    public static function exactMapping(): Mapping
    {
        return new Mapping(
            table: self::TABLE,
            columns: [
                'id' => Types::INTEGER,
                'small' => Types::SMALLINT,
                'medium' => Types::INTEGER,
                'label' => Types::STRING,
                'body' => Types::TEXT,
                'status' => Types::STRING,
            ],
            hydrate: static fn (array $row): Counter => new Counter(...$row),
        );
    }

    /** @return Mapping<Counter> */
    public static function derivedMapping(): Mapping
    {
        return Mapping::of(Counter::class, table: self::TABLE);
    }

    /**
     * The first row run() inserts, in the order of Counter's fields: the extremes of the columns.
     *
     * @return list<mixed>
     */
    public static function first(): array
    {
        return [1, 32767, 2147483647, 'max', str_repeat('é', 5000), 'open'];
    }

    /**
     * What one mapping reads, writes and compares, as plain values, from an empty table.
     *
     * @param Mapping<Counter> $mapping
     * @return array<string, mixed>
     */
    public static function run(Connection $connection, Mapping $mapping): array
    {
        $counters = new Repository(Database::fromDbal($connection), $mapping);
        $values = static fn (?Counter $counter): ?array => $counter === null ? null : [
            $counter->id,
            $counter->small,
            $counter->medium,
            $counter->label,
            $counter->body,
            $counter->status,
        ];
        $ids = static fn (array $counters): array => array_map(
            static fn (Counter $counter): int => $counter->id,
            $counters,
        );

        $seen = [];
        $seen['insert'] = $counters->insertAndGetId(
            array_combine(['id', 'small', 'medium', 'label', 'body', 'status'], self::first()),
        );
        $seen['insertMany'] = $counters->insertMany([
            ['id' => '2', 'small' => -32768, 'medium' => '-2147483648', 'label' => 'min', 'body' => null, 'status' => 'closed'],
            ['id' => 3, 'small' => '0', 'medium' => 123, 'label' => 'mid', 'body' => '', 'status' => 'open'],
        ]);
        $seen['find'] = $values($counters->find(1));
        $seen['allString'] = $values($counters->find('2'));
        $seen['compare'] = $ids($counters->where(['small >=' => '0', 'medium <' => 2147483647])->all(['id' => 'ASC']));
        $seen['in'] = $ids($counters->where(['medium IN' => [2147483647, '-2147483648']])->all(['id' => 'ASC']));
        $seen['null'] = $ids($counters->where(['body' => null])->all());
        $seen['empty'] = $ids($counters->where(['body' => ''])->all(['id' => 'ASC']));
        $seen['like'] = $ids($counters->where(['body LIKE' => Like::contains('éé')])->all());
        $seen['rows'] = $counters->rows(['id', 'small', 'medium', 'body'], ['small' => 'DESC']);
        $seen['aggregates'] = [
            $counters->where(['status' => 'open'])->count(),
            $counters->sum('small'),
            $counters->sum('medium'),
            $counters->min('medium'),
            $counters->max('small'),
        ];
        $seen['update'] = $counters->update(3, ['small' => '-5', 'body' => 'changed']);
        $seen['updateBy'] = $counters->updateBy(['medium <' => '0'], ['label' => 'negative']);
        $counters->upsert(['id' => 3], ['label' => 'upserted'], ['small' => 1, 'medium' => '1', 'status' => 'open']);
        $counters->upsert(['id' => 4], ['label' => 'inserted'], ['small' => '-1', 'medium' => -1, 'status' => 'closed']);
        $seen['afterWrites'] = array_map($values, $counters->all(['id' => 'ASC']));
        $connection->transactional(static fn () => $counters->lockForUpdate([1, '3']));
        $seen['delete'] = $counters->delete('2');
        $seen['count'] = $counters->count();

        return $seen;
    }
}
