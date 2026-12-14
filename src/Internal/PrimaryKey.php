<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use Solo\Repository\Mapping;
use UnexpectedValueException;

/** @internal */
final readonly class PrimaryKey
{
    public string $table;
    public string $column;
    public string $type;
    public KeyType $family;
    private Type $dbalType;

    /** @param Mapping<object> $mapping */
    public function __construct(Mapping $mapping, private Sql $sql, ?Type $resolved = null)
    {
        $this->table = $mapping->table;
        $this->column = $mapping->requirePrimaryKey('Normalizing IDs');
        $this->type = $mapping->columnType($this->column);
        $this->family = KeyType::of($this->type) ?? throw new UnexpectedValueException('Unsupported primary key type.');
        $this->dbalType = $resolved ?? $sql->types()->get($this->type);
    }

    /** Prefixed so that numeric strings never collapse into integer array keys. */
    public static function index(mixed $value): string
    {
        return 'key:' . self::keyValue($value);
    }

    /** A converted key value; integer and string key types convert to nothing else. */
    public static function keyValue(mixed $value): int|string
    {
        if (!is_int($value) && !is_string($value)) {
            throw new UnexpectedValueException('Keys must be integers or strings.');
        }

        return $value;
    }

    /** Normalizes a primary key value read from the database. */
    public function fromDatabase(mixed $value): int|string
    {
        return $this->normalize(self::keyValue($value));
    }

    public function indexFromDatabase(mixed $value): string
    {
        return self::index($this->fromDatabase($value));
    }

    /**
     * Distinct normalized IDs indexed for matching.
     *
     * @param array<mixed> $ids
     * @return array<string, int|string>
     */
    public function normalizeMany(array $ids): array
    {
        if (!array_is_list($ids)) {
            throw new InvalidArgumentException('IDs must be a list.');
        }
        $normalized = [];
        foreach ($ids as $id) {
            if (!is_int($id) && !is_string($id)) {
                throw new InvalidArgumentException('IDs must be integers or strings.');
            }
            $id = $this->normalize($id);
            $normalized[self::index($id)] = $id;
        }

        return $normalized;
    }

    /**
     * Use the same order for locking and reading batches. A BIGINT outside PHP's range
     * stays a decimal string. Comparing its sign, length and digits avoids float rounding.
     *
     * @param array<mixed> $ids
     * @return list<int|string>
     */
    public function ordered(array $ids): array
    {
        $values = array_values($this->normalizeMany($ids));
        if ($this->family === KeyType::Integer) {
            // Only a BIGINT outside PHP's range stays a string; plain integers sort natively.
            if (array_filter($values, is_string(...)) === []) {
                sort($values);
            } else {
                usort($values, self::compareIntegers(...));
            }
        }

        return $values;
    }

    private static function compareIntegers(int|string $left, int|string $right): int
    {
        if (is_int($left) && is_int($right)) {
            return $left <=> $right;
        }
        $a = (string) $left;
        $b = (string) $right;
        if (($a[0] === '-') !== ($b[0] === '-')) {
            return $a[0] === '-' ? -1 : 1;
        }

        $order = strlen($a) <=> strlen($b) ?: strcmp($a, $b);

        return $a[0] === '-' ? -$order : $order;
    }

    /** @return array<string, int|string> */
    public function criteria(int|string $id): array
    {
        return [$this->column => $this->normalize($id)];
    }

    public function normalize(int|string $id): int|string
    {
        if ($this->family === KeyType::Integer) {
            if (is_string($id) && !FieldValue::isCanonicalInteger($id)) {
                throw new InvalidArgumentException('An integer primary key requires a canonical decimal ID.');
            }

            if ($this->type !== Types::BIGINT && filter_var($id, FILTER_VALIDATE_INT) === false) {
                throw new InvalidArgumentException('The primary key ID is outside the PHP integer range.');
            }
        } else {
            $id = (string) $id;

            if ($id === '') {
                throw new InvalidArgumentException('A string primary key requires a non-empty ID.');
            }
        }

        try {
            $id = $this->dbalType->convertToPHPValue($id, $this->sql->platform());
        } catch (DbalException $e) {
            throw Session::translate($e);
        }

        if (!is_int($id) && !is_string($id)) {
            throw new UnexpectedValueException('The mapped primary key must convert to an integer or string.');
        }

        return $id;
    }
}
