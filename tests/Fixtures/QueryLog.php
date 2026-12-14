<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Fixtures;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Psr\Log\AbstractLogger;
use Stringable;

final class QueryLog extends AbstractLogger
{
    /** @var list<array{sql: string, params: array}> */
    public array $queries = [];

    /**
     * Called with the SQL of each statement before the connection sends it, so a test can act
     * between two statements of one call.
     *
     * @var (Closure(string): void)|null
     */
    public ?Closure $beforeStatement = null;

    public function sqlite(): Connection
    {
        return DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true],
            (new Configuration())->setMiddlewares([new Middleware($this)]),
        );
    }

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (isset($context['sql'])) {
            $this->queries[] = ['sql' => $context['sql'], 'params' => $context['params'] ?? []];
            if ($this->beforeStatement !== null) {
                ($this->beforeStatement)($context['sql']);
            }
        }
    }

    public function reset(): void
    {
        $this->queries = [];
    }

    /** @return list<array{sql: string, params: array}> */
    public function selects(): array
    {
        return array_values(array_filter(
            $this->queries,
            static fn(array $query): bool => str_starts_with(ltrim($query['sql']), 'SELECT '),
        ));
    }

    /** @return list<string> */
    public function statements(): array
    {
        return array_column($this->queries, 'sql');
    }

    /** @return list<list<mixed>> The values each statement bound, in the order of its placeholders. */
    public function boundValues(): array
    {
        return array_map(array_values(...), array_column($this->queries, 'params'));
    }
}
