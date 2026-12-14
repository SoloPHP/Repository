<?php

declare(strict_types=1);

namespace Solo\Repository;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Result;
use InvalidArgumentException;
use SensitiveParameter;
use Solo\Repository\Internal\FieldValue;
use Solo\Repository\Internal\Session;
use Solo\Repository\Internal\Sql;

/**
 * One connection shared by repositories, SQL and transactions.
 *
 * @phpstan-import-type Params from DriverManager
 * @phpstan-type Bindings list<mixed>|array<string, mixed>
 * @phpstan-type Types array<int<0, max>, Type|string>|array<string, Type|string>
 */
final readonly class Database implements TransactionManager
{
    /** @internal Platform and parameter budget shared by this database's repositories. */
    public Sql $sql;

    private function __construct(private Connection $connection, ?int $parameterLimit)
    {
        $this->sql = new Sql($connection, $parameterLimit);
    }

    /** @param array<string, mixed> $config */
    public static function connect(#[SensitiveParameter] array $config, ?int $parameterLimit = null): self
    {
        $driver = $config['driver'] ?? null;
        if (in_array($driver, ['sqlite', 'mysql', 'pgsql'], true)) {
            $config = ['driver' => 'pdo_' . $driver] + $config;
        }

        /** @var Params $config */
        try {
            return new self(DriverManager::getConnection($config), $parameterLimit);
        } catch (DbalException $e) {
            throw Session::translate($e);
        }
    }

    public static function fromDbal(Connection $connection, ?int $parameterLimit = null): self
    {
        return new self($connection, $parameterLimit);
    }

    public function dbal(): Connection
    {
        return $this->connection;
    }

    /**
     * @param Bindings $params
     * @param Types $types
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = [], array $types = []): array
    {
        return $this->fetch($sql, $params, $types, static fn (Result $r) => $r->fetchAllAssociative());
    }

    /**
     * @param Bindings $params
     * @param Types $types
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = [], array $types = []): ?array
    {
        $row = $this->fetch($sql, $params, $types, static fn (Result $r) => $r->fetchAssociative());

        return $row === false ? null : $row;
    }

    /**
     * @param Bindings $params
     * @param Types $types
     * @return list<mixed>
     */
    public function fetchColumn(string $sql, array $params = [], array $types = []): array
    {
        return $this->fetch($sql, $params, $types, static fn (Result $r) => $r->fetchFirstColumn());
    }

    /**
     * @param Bindings $params
     * @param Types $types
     */
    public function fetchValue(string $sql, array $params = [], array $types = []): mixed
    {
        return $this->fetch($sql, $params, $types, static fn (Result $r) => $r->fetchNumeric()[0] ?? null);
    }

    /**
     * @param Bindings $params
     * @param Types $types
     */
    public function execute(string $sql, array $params = [], array $types = []): int
    {
        return $this->sql->statement($sql, $params, self::types($types, $params));
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function transaction(Closure $operation): mixed
    {
        return $this->sql->transaction($operation);
    }

    public function inTransaction(): bool
    {
        return $this->connection->isTransactionActive();
    }

    /**
     * @template T
     * @param Bindings $params
     * @param Types $types
     * @param Closure(Result): T $read
     * @return T
     */
    private function fetch(string $sql, array $params, array $types, Closure $read): mixed
    {
        return $this->sql->query($sql, $params, self::types($types, $params), $read);
    }

    /**
     * @param array<mixed> $types Checked here, as DBAL's own binding enums are an easy mistake.
     * @param Bindings $params
     * @return array<int<0, max>, string>|array<string, string>
     */
    private static function types(array $types, array $params): array
    {
        $names = [];
        foreach ($types as $key => $type) {
            $name = $type instanceof Type ? $type->value : $type;
            if (!is_string($name)) {
                throw new InvalidArgumentException(sprintf(
                    'The type of parameter "%s" must be a Type or a DBAL type name; use dbal() for other bindings.',
                    $key,
                ));
            }
            if (isset($params[$key])) {
                FieldValue::assertBinary((string) $key, $name, $params[$key]);
            }
            $names[$key] = $name;
        }

        /** @var array<int<0, max>, string>|array<string, string> $names Keyed as the caller keyed the types. */
        return $names;
    }
}
