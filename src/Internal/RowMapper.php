<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;
use Solo\Repository\Mapping;
use UnexpectedValueException;

/**
 * @internal
 * @template-covariant T of object
 */
final readonly class RowMapper
{
    /** @var array<string, Type> */
    private array $types;
    private ?PrimaryKey $primaryKey;

    /** @param Mapping<T> $mapping */
    public function __construct(public Mapping $mapping, public Sql $sql)
    {
        $known = $sql->types();
        $types = [];
        foreach ($mapping->readColumns() as $column => $type) {
            if (!$known->has($type)) {
                throw new InvalidArgumentException(
                    sprintf('Column "%s" must use a registered DBAL type name.', $column),
                );
            }
            $types[$column] = $known->get($type);
        }
        $this->types = $types;

        $this->primaryKey = $mapping->primaryKey === null
            ? null
            : new PrimaryKey($mapping, $sql, $types[$mapping->primaryKey]);
    }

    public function key(string $operation = 'Matching rows'): PrimaryKey
    {
        $this->mapping->requirePrimaryKey($operation);
        assert($this->primaryKey !== null);

        return $this->primaryKey;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function convert(array $row): array
    {
        $platform = $this->sql->platform();
        try {
            foreach ($row as $column => $value) {
                if (isset($this->types[$column])) {
                    $row[$column] = $this->types[$column]->convertToPHPValue($value, $platform);
                }
            }
        } catch (DbalException $e) {
            throw Session::translate($e);
        }

        return $row;
    }

    public function convertValue(string $field, mixed $value): mixed
    {
        return $this->convert([$field => $value])[$field];
    }

    /**
     * @param array<string, mixed> $row Already converted DBAL values.
     * @return T
     */
    public function hydrate(array $row): object
    {
        /** @var mixed $entity */
        $entity = ($this->mapping->hydrate ?? $this->mapping->requireHydrator('Reading entities'))($row);

        if (!is_object($entity)) {
            throw new UnexpectedValueException('The mapping hydrator must return an object.');
        }

        /** @var T $entity */
        return $entity;
    }
}
