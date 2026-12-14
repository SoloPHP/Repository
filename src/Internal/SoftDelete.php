<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Closure;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use Solo\Repository\Mapping;
use Solo\Repository\Visibility;

/**
 * The one visibility rule shared by reads, relation predicates and writes.
 *
 * @internal
 */
final class SoftDelete
{
    private const array MUTABLE_TYPES = [Types::DATETIME_MUTABLE, Types::DATETIMETZ_MUTABLE];
    private const array IMMUTABLE_TYPES = [Types::DATETIME_IMMUTABLE, Types::DATETIMETZ_IMMUTABLE];

    public static function supportsType(string $type): bool
    {
        return in_array($type, [...self::MUTABLE_TYPES, ...self::IMMUTABLE_TYPES], true);
    }

    /** The current UTC time in the form the column type binds. */
    public static function now(string $type): DateTimeInterface
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return in_array($type, self::MUTABLE_TYPES, true) ? DateTime::createFromImmutable($now) : $now;
    }

    /** @param Mapping<object> $mapping */
    public static function assertSupported(Mapping $mapping, Visibility $visibility): void
    {
        if ($visibility === Visibility::Deleted && $mapping->softDeleteColumn === null) {
            throw new InvalidArgumentException('Deleted visibility requires a soft-delete column.');
        }
    }

    /**
     * The condition on the soft-delete column, or NULL when every row is visible.
     *
     * @param Mapping<object> $mapping
     * @param Closure(string): string $expression Renders the soft-delete column for this statement.
     */
    public static function condition(Mapping $mapping, Visibility $visibility, Closure $expression): ?string
    {
        if ($mapping->softDeleteColumn === null || $visibility === Visibility::All) {
            return null;
        }

        return $expression($mapping->softDeleteColumn)
            . ($visibility === Visibility::Deleted ? ' IS NOT NULL' : ' IS NULL');
    }

    /**
     * Adds the condition to a statement that already has a WHERE clause.
     *
     * @param Mapping<object> $mapping
     * @param Closure(string): string $expression Renders the soft-delete column for this statement.
     */
    public static function restrict(
        QueryBuilder $query,
        Mapping $mapping,
        Visibility $visibility,
        Closure $expression,
    ): void {
        $condition = self::condition($mapping, $visibility, $expression);
        if ($condition !== null) {
            $query->andWhere($condition);
        }
    }
}
