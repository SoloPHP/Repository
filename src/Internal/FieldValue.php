<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use BackedEnum;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use Stringable;

/**
 * Checks that a value has a form its field type binds as that same value, in criteria and in
 * written data. Drivers reinterpret other forms without an error: an integer column bound to
 * '1abc' matches or stores 1, and MySQL reads a boolean 'false' as TRUE. Only the form is
 * checked: the column's range, precision and scale stay database constraints, so SQLite, which
 * keeps decimals as REAL, still stores a 309-digit decimal as infinity. Types without a rule go
 * to DBAL unchanged: it rejects mistyped dates, intervals and bcmath numbers itself, while JSON
 * and custom types take their values as they are.
 *
 * Binary inputs require bytes directly. Other scalar rules bind a backed enum as the
 * integer or string a model built by Mapping::of() reads it from. A type without a rule keeps the
 * case itself: a custom type may be the one that converts it.
 *
 * @internal
 */
final class FieldValue
{
    /** `0` or an optionally negative decimal integer without a plus sign, leading zeros or whitespace. */
    public static function isCanonicalInteger(string $value): bool
    {
        return preg_match('/\A(?:0|-?[1-9][0-9]*)\z/', $value) === 1;
    }

    /** A stream would be exhausted after the first binding of a repeated parameter. */
    public static function assertBinary(string $field, string $type, mixed $value): void
    {
        if (($type === Types::BINARY || $type === Types::BLOB) && !is_string($value)) {
            throw new InvalidArgumentException(sprintf('Field "%s" requires a byte string.', $field));
        }
    }

    /**
     * The value to bind for the field: the backing value of a backed enum where the type has a rule,
     * and the value itself otherwise.
     */
    public static function accept(string $field, string $type, mixed $value): mixed
    {
        self::assertBinary($field, $type, $value);
        $scalar = $value instanceof BackedEnum ? $value->value : $value;
        $rule = self::rule($type, $scalar);
        if ($rule === null) {
            return $value;
        }
        [$valid, $expected] = $rule;
        if (!$valid) {
            throw new InvalidArgumentException(sprintf('Field "%s" requires %s.', $field, $expected));
        }

        return $scalar;
    }

    /**
     * Whether the value has the form of the type and what that form is, or NULL for a type without a rule.
     *
     * @return array{bool, string}|null
     */
    private static function rule(string $type, mixed $value): ?array
    {
        return match ($type) {
            Types::SMALLINT, Types::INTEGER, Types::BIGINT => [
                is_int($value) || (
                    is_string($value)
                    && self::isCanonicalInteger($value)
                    && ($type === Types::BIGINT || filter_var($value, FILTER_VALIDATE_INT) !== false)
                ),
                'an integer or a canonical decimal string',
            ],
            // Plain decimal notation, checked without a float cast so no digits are lost.
            Types::DECIMAL => [
                is_int($value)
                    || (is_float($value) && is_finite($value))
                    || (is_string($value) && preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/', $value) === 1),
                'a finite number or a decimal string',
            ],
            Types::FLOAT, Types::SMALLFLOAT => [
                is_int($value)
                    || (is_float($value) && is_finite($value))
                    || (is_string($value) && is_numeric($value) && is_finite((float) $value)),
                'a finite number or a numeric string',
            ],
            Types::BOOLEAN => [in_array($value, [true, false, 0, 1, '0', '1'], true), 'a boolean, 0 or 1'],
            Types::STRING, Types::ASCII_STRING, Types::TEXT, Types::GUID => [
                is_string($value) || is_int($value) || $value instanceof Stringable,
                'a string, an integer or a Stringable',
            ],
            // MySQL reads an integer as a member index, and false would become ''.
            Types::ENUM => [is_string($value) || $value instanceof Stringable, 'a string or a Stringable'],
            // DBAL turns anything but an array into NULL.
            Types::SIMPLE_ARRAY => [is_array($value), 'an array'],
            default => null,
        };
    }
}
