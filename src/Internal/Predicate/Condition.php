<?php

declare(strict_types=1);

namespace Solo\Repository\Internal\Predicate;

use InvalidArgumentException;
use Solo\Repository\Filter;
use Solo\Repository\Internal\FieldValue;
use Solo\Repository\Internal\Identifier;
use Solo\Repository\Mapping;
use Stringable;

/**
 * One validated field comparison; NULL values compile to IS [NOT] NULL.
 *
 * @internal
 */
final readonly class Condition
{
    private const string CONDITION = '/\A(' . Identifier::PATTERN
        . ')(?:\s+(=|!=|>=|<=|>|<|NOT\s+LIKE|LIKE|NOT\s+IN|IN))?\z/i';

    private function __construct(
        public string $field,
        public string $operator,
        public mixed $value,
        public string $type,
    ) {
    }

    /** @param Mapping<object> $mapping */
    public static function parse(string $condition, mixed $value, Mapping $mapping, bool $read): self|bool
    {
        if ($value instanceof Filter) {
            throw new InvalidArgumentException(sprintf(
                'A Filter cannot be the value of "%s". Use Filter::fromArray() for named filters '
                . 'or Filter::all() to combine conditions.',
                $condition,
            ));
        }
        if (preg_match(self::CONDITION, trim($condition), $matches) !== 1) {
            throw new InvalidArgumentException('Unsupported condition: ' . $condition);
        }

        $field = $matches[1];
        $operator = isset($matches[2]) ? strtoupper((string) preg_replace('/\s+/', ' ', $matches[2])) : '=';
        $type = $read ? $mapping->fieldType($field) : $mapping->columnType($field);
        $value = self::acceptValue($field, $type, $operator, $value);

        return $value === [] ? $operator === 'NOT IN' : new self($field, $operator, $value, $type);
    }

    /** The value as the condition binds it: checked, with a backed enum as its backing value. */
    private static function acceptValue(string $field, string $type, string $operator, mixed $value): mixed
    {
        if ($operator === 'IN' || $operator === 'NOT IN') {
            if (!is_array($value)) {
                throw new InvalidArgumentException('IN and NOT IN require an array of values.');
            }

            $elements = [];
            foreach ($value as $element) {
                if ($element === null || is_array($element) || $element instanceof Filter) {
                    throw new InvalidArgumentException('IN values cannot contain NULL, nested arrays or filters.');
                }
                $elements[] = FieldValue::accept($field, $type, $element);
            }

            return $elements;
        }

        if (is_array($value)) {
            throw new InvalidArgumentException('Array values require an explicit IN or NOT IN operator.');
        }

        if ($value === null) {
            if ($operator !== '=' && $operator !== '!=') {
                throw new InvalidArgumentException('NULL is only supported with = or !=.');
            }

            return null;
        }

        $value = FieldValue::accept($field, $type, $value);
        if (str_ends_with($operator, 'LIKE') && self::endsInEscape($value)) {
            throw new InvalidArgumentException(sprintf(
                'The LIKE pattern of field "%s" ends in an unpaired escape character "\\"; '
                . 'write "\\\\" for a literal backslash.',
                $field,
            ));
        }

        return $value;
    }

    /** A final "\" with nothing to escape: PostgreSQL rejects it, MySQL matches it, SQLite matches nothing. */
    private static function endsInEscape(mixed $value): bool
    {
        if (!is_string($value) && !$value instanceof Stringable) {
            return false;
        }
        $pattern = (string) $value;

        return (strlen($pattern) - strlen(rtrim($pattern, '\\'))) % 2 === 1;
    }
}
