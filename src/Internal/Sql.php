<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Closure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Types\TypeProvider;
use Generator;
use InvalidArgumentException;
use LogicException;

/**
 * The connection plus platform facts. The platform is resolved on first use, so constructing
 * repositories and queries never opens a connection.
 *
 * @internal
 */
final class Sql
{
    /** Budget for platforms without a known limit and for SQLite before 3.32. */
    private const int DEFAULT_PARAMETER_LIMIT = 900;

    /** MySQL plans larger IN lists as full scans with its default range-optimizer memory. */
    private const int KEY_BATCH_LIMIT = 5000;

    private const string KEY_PARAMETER = 'br_keys';

    /** @var positive-int|null */
    private ?int $parameterLimit;

    private ?AbstractPlatform $platform = null;

    public function __construct(private readonly Connection $connection, ?int $parameterLimit = null)
    {
        if ($parameterLimit !== null && $parameterLimit < 1) {
            throw new InvalidArgumentException('The parameter limit must be positive.');
        }

        $this->parameterLimit = $parameterLimit;
    }

    public function platform(): AbstractPlatform
    {
        return $this->platform ??= Session::run($this->connection, $this->connection->getDatabasePlatform(...));
    }

    public function builder(): QueryBuilder
    {
        return $this->connection->createQueryBuilder();
    }

    /** Runs a write built with the query builder. */
    public function execute(QueryBuilder $query): int
    {
        return (int) Session::run($this->connection, $query->executeStatement(...));
    }

    /**
     * Runs a parameterized write with resolved DBAL type names.
     *
     * @param list<mixed>|array<string, mixed> $params
     * @param array<int<0, max>, string>|array<string, string> $types
     */
    public function statement(string $sql, array $params, array $types): int
    {
        $this->assertParameters(count($params));

        return (int) Session::run(
            $this->connection,
            fn () => $this->connection->executeStatement($sql, $params, $types),
        );
    }

    /**
     * Runs a parameterized read with resolved DBAL type names.
     *
     * @template T
     * @param list<mixed>|array<string, mixed> $params
     * @param array<int<0, max>, string>|array<string, string> $types
     * @param Closure(Result): T $read
     * @return T
     */
    public function query(string $sql, array $params, array $types, Closure $read): mixed
    {
        $this->assertParameters(count($params));

        return Session::read(
            $this->connection,
            fn () => $this->connection->executeQuery($sql, $params, $types),
            $read,
        );
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function transaction(Closure $operation): mixed
    {
        return Session::transaction($this->connection, $operation);
    }

    public function lastInsertId(): int|string
    {
        return Session::run($this->connection, $this->connection->lastInsertId(...));
    }

    /**
     * Runs a SELECT built with the query builder and reads its result.
     *
     * @template T
     * @param Closure(Result): T $read
     * @param string|null $alias The table whose rows a locking read locks; see executeLocked().
     * @return T
     */
    public function fetch(QueryBuilder $query, Closure $read, bool $locked = false, ?string $alias = null): mixed
    {
        return Session::read(
            $this->connection,
            fn () => $locked ? $this->executeLocked($query, $alias) : $query->executeQuery(),
            $read,
        );
    }

    /**
     * Free the result before hydration can run another query. Release each raw row as it is consumed.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(QueryBuilder $query, bool $locked = false, ?string $alias = null): Generator
    {
        if ($this->readsNothing($query, $locked)) {
            return;
        }

        $rows = $this->fetch($query, static fn (Result $result) => $result->fetchAllAssociative(), $locked, $alias);
        for ($index = 0, $count = count($rows); $index < $count; ++$index) {
            $row = $rows[$index];
            unset($rows[$index]);
            yield $row;
        }
    }

    /**
     * The first column of every row.
     *
     * @return list<mixed>
     */
    public function column(QueryBuilder $query, bool $locked = false, ?string $alias = null): array
    {
        return $this->readsNothing($query, $locked)
            ? []
            : $this->fetch($query, static fn (Result $result) => $result->fetchFirstColumn(), $locked, $alias);
    }

    /** A limit of zero needs no SQL, but a locking read still requires its transaction. */
    private function readsNothing(QueryBuilder $query, bool $locked): bool
    {
        if ($query->getMaxResults() !== 0) {
            return false;
        }
        if ($locked) {
            $this->assertTransaction();
        }

        return true;
    }

    public function dialect(): ?Dialect
    {
        return Dialect::of($this->platform());
    }

    public function requireDialect(string $feature): Dialect
    {
        return $this->dialect()
            ?? throw new LogicException($feature . ' are supported only on PostgreSQL, MySQL and SQLite.');
    }

    /** The types of the connection, which a mapping names its column types by. */
    public function types(): TypeProvider
    {
        return $this->connection->getConfiguration()->getTypeProvider();
    }

    /**
     * Bound parameters allowed in one statement.
     *
     * @return positive-int
     */
    public function parameterLimit(): int
    {
        return $this->parameterLimit ??= match ($this->dialect()) {
            Dialect::MySQL, Dialect::PostgreSQL => 65535,
            Dialect::SQLite => version_compare($this->serverVersion(), '3.32.0', '>=')
                ? 32766
                : self::DEFAULT_PARAMETER_LIMIT,
            null => self::DEFAULT_PARAMETER_LIMIT,
        };
    }

    /**
     * Placeholders the query binds once DBAL expands its list parameters: a list counts every value.
     */
    public static function boundCount(QueryBuilder $query): int
    {
        $types = $query->getParameterTypes();
        $count = 0;
        foreach ($query->getParameters() as $key => $value) {
            $count += is_array($value) && ($types[$key] ?? null) instanceof ArrayParameterType ? count($value) : 1;
        }

        return $count;
    }

    /**
     * Bind an IN list as one DBAL array parameter when supported. Other bindings,
     * including booleans, need one placeholder per item.
     *
     * @param list<mixed> $values
     * @param Closure(mixed, string|ArrayParameterType): string $bind
     */
    public function bindList(string $type, array $values, Closure $bind): string
    {
        $list = $this->listParameter($type, $values);
        if ($list !== null) {
            return '(' . $bind(...$list) . ')';
        }

        $parameters = [];
        foreach ($values as $value) {
            $parameters[] = $bind($value, $type);
        }

        return '(' . implode(', ', $parameters) . ')';
    }

    /** "column IN (...)" over the key list that bindKeys() sets for each batch. */
    public function keysIn(string $column): string
    {
        return $column . ' IN (:' . self::KEY_PARAMETER . ')';
    }

    /**
     * All key types accepted by KeyType support DBAL array parameters. The batch size
     * already accounts for other bindings on this statement.
     *
     * @param non-empty-list<int|string> $keys
     */
    public function bindKeys(QueryBuilder $query, string $type, array $keys): void
    {
        $list = $this->listParameter($type, $keys)
            ?? throw new LogicException('Key columns must support list parameters.');

        $query->setParameter(self::KEY_PARAMETER, ...$list);
    }

    /**
     * @param list<mixed> $values
     * @return array{list<mixed>, ArrayParameterType}|null
     */
    private function listParameter(string $type, array $values): ?array
    {
        $dbalType = $this->types()->get($type);
        $listType = match ($dbalType->getBindingType()) {
            ParameterType::INTEGER => ArrayParameterType::INTEGER,
            ParameterType::STRING => ArrayParameterType::STRING,
            ParameterType::ASCII => ArrayParameterType::ASCII,
            ParameterType::BINARY => ArrayParameterType::BINARY,
            default => null,
        };
        if ($listType === null) {
            return null;
        }

        $platform = $this->platform();
        try {
            $convert = static fn (mixed $value) => $dbalType->convertToDatabaseValue($value, $platform);

            return [array_map($convert, $values), $listType];
        } catch (DbalException $e) {
            throw Session::translate($e);
        }
    }

    /** Row locks end with the transaction that holds them; outside one they would end with their statement. */
    public function assertTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Row locks require an active transaction.');
        }
    }

    /**
     * Runs a SELECT that locks the rows it reads until the transaction ends. Given the alias of
     * one table, PostgreSQL and MySQL 8 lock only the rows of that table (FOR UPDATE OF), as
     * PostgreSQL cannot lock the nullable side of an outer join; MariaDB and MySQL 5.7 have no OF
     * and also lock the rows the statement joins. SQLite has no row locks and runs the plain SELECT.
     */
    private function executeLocked(QueryBuilder $query, ?string $alias): Result
    {
        $this->assertTransaction();
        $dialect = $this->dialect();
        if ($dialect === Dialect::SQLite) {
            return $query->executeQuery();
        }
        if ($alias !== null && ($dialect === Dialect::PostgreSQL || $this->mysqlLocksOneTable())) {
            return $this->connection->executeQuery(
                $query->getSQL() . ' FOR UPDATE OF ' . $this->quote($alias),
                $query->getParameters(),
                $query->getParameterTypes(),
            );
        }

        return $query->forUpdate()->executeQuery();
    }

    private function serverVersion(): string
    {
        return Session::run($this->connection, $this->connection->getServerVersion(...));
    }

    /**
     * Whether the server is a MySQL that takes FOR UPDATE OF, as MySQL does from 8.0.1. Its
     * version tells, not DBAL's MySQL 8 platform classes: DBAL deprecates them and drops them
     * with MySQL 5.7, after which MySQLPlatform itself stands for MySQL 8. MariaDB, whose
     * platform is not a MySQLPlatform, has no OF.
     */
    private function mysqlLocksOneTable(): bool
    {
        return $this->platform() instanceof MySQLPlatform
            && version_compare($this->serverVersion(), '8.0.1', '>=');
    }

    public function assertParameters(int $count): void
    {
        // The SQLite limit depends on the library version: a statement that binds nothing need not connect for it.
        if ($count === 0) {
            return;
        }

        $limit = $this->parameterLimit();
        if ($count > $limit) {
            throw new InvalidArgumentException('The query exceeds the parameter limit of ' . $limit . '.');
        }
    }

    /**
     * Rows that fit into one statement next to the parameters it already binds.
     *
     * @return positive-int
     */
    public function batchSize(int $perRow = 1, int $reserved = 0): int
    {
        $rows = intdiv($this->parameterLimit() - $reserved, max(1, $perRow));
        if ($rows < 1) {
            throw new InvalidArgumentException(
                'The statement has no room for its rows within the parameter limit of ' . $this->parameterLimit() . '.',
            );
        }

        return $rows;
    }

    /**
     * Keys in one internal IN list: the room left by the statement, capped for the query planner.
     *
     * @return positive-int
     */
    public function keyBatchSize(int $reserved = 0): int
    {
        return min(self::KEY_BATCH_LIMIT, $this->batchSize(1, $reserved));
    }

    /**
     * The clause after a LIKE pattern that makes "\" its escape character. PostgreSQL always
     * escapes with "\" and gets none, as an ESCAPE literal would also stop it matching bytea.
     * SQLite and standard SQL have no default escape, and MySQL has none under
     * NO_BACKSLASH_ESCAPES, a mode that also reads '\\' as two characters, so MySQL names the
     * character in hex. Literals, unlike a bound parameter, let MySQL and SQLite plan a pattern
     * with a fixed prefix as an index range.
     */
    public function likeEscape(): string
    {
        return match ($this->dialect()) {
            Dialect::PostgreSQL => '',
            Dialect::MySQL => " ESCAPE X'5C'",
            Dialect::SQLite, null => " ESCAPE '\\'",
        };
    }

    public function quote(string $identifier): string
    {
        return $this->platform()->quoteSingleIdentifier($identifier);
    }

    public function qualified(string $alias, string $column): string
    {
        return $this->quote($alias) . '.' . $this->quote($column);
    }
}
