<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use BackedEnum;
use Closure;
use DateTime;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use Solo\Repository\Type;

/**
 * The columns of a model's constructor: each parameter is the column of the same name, typed by
 * the PHP type it declares, and the hydrator passes the converted row to the constructor by name.
 * The rule is closed: a parameter whose PHP type has no default DBAL type is named in the types
 * given, and anything else a model needs is a hand-written Mapping.
 *
 * @internal
 */
final class ModelColumns
{
    /**
     * The DBAL type each PHP parameter type implies. A DateTime parameter defaults to the mutable
     * "datetime", which DBAL 4.6 deprecates: it is named here, not by its deprecated constant, and
     * a connection without the type rejects the mapping when a Repository resolves it.
     */
    private const array TYPES = [
        'int' => Types::BIGINT,
        'string' => Types::STRING,
        'bool' => Types::BOOLEAN,
        'float' => Types::FLOAT,
        'array' => Types::JSON,
        DateTime::class => 'datetime',
        DateTimeImmutable::class => Types::DATETIME_IMMUTABLE,
    ];

    /**
     * The model's columns and its hydrator, which builds each backed enum from its column by from().
     *
     * @template M of object
     * @param class-string<M> $model
     * @param array<string, Type|string> $types DBAL types of the columns whose PHP type implies another.
     * @param array<mixed> $except Parameters without a column, which keep their defaults.
     * @param array<string, string> $translated Translated fields: not columns, and NULL without a translation.
     * @return array{array<string, Type|string>, Closure(array<string, mixed>): M}
     */
    public static function of(string $model, array $types, array $except, array $translated): array
    {
        $class = class_exists($model) ? new ReflectionClass($model) : null;
        if ($class === null || !$class->isInstantiable()) {
            throw new InvalidArgumentException(
                sprintf('A mapped model must be an instantiable class; "%s" is not.', $model),
            );
        }
        $parameters = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->isVariadic()) {
                throw new InvalidArgumentException(
                    sprintf('%s::__construct() takes no column as its variadic $%s.', $model, $parameter->getName()),
                );
            }
            $parameters[$parameter->getName()] = $parameter;
        }

        // Mapping checks that each type is a name.
        foreach (array_keys($types) as $field) {
            if (!isset($parameters[$field]) || isset($translated[$field])) {
                throw new InvalidArgumentException(
                    sprintf('Types must name base columns, which are parameters of %s::__construct().', $model),
                );
            }
        }
        if (!array_is_list($except)) {
            throw new InvalidArgumentException('Except must list parameter names.');
        }
        $excluded = [];
        foreach ($except as $field) {
            if (!is_string($field) || !isset($parameters[$field]) || !$parameters[$field]->isDefaultValueAvailable()) {
                throw new InvalidArgumentException(
                    sprintf('Except must list parameters of %s::__construct() that have default values.', $model),
                );
            }
            if (isset($types[$field]) || isset($translated[$field])) {
                throw new InvalidArgumentException(sprintf('Parameter "%s" cannot be excluded and mapped.', $field));
            }
            $excluded[$field] = true;
        }
        foreach (array_keys($translated) as $field) {
            $type = isset($parameters[$field]) ? $parameters[$field]->getType() : false;
            $string = $type === null || (
                $type instanceof ReflectionNamedType
                && in_array($type->getName(), ['string', 'mixed'], true)
                && $type->allowsNull()
            );
            if (!$string) {
                throw new InvalidArgumentException(sprintf(
                    'Translated field "%s" must be a nullable string parameter of %s::__construct(): '
                        . 'it reads a string, or NULL where a locale has no translation.',
                    $field,
                    $model,
                ));
            }
        }

        $columns = [];
        $enums = [];
        foreach ($parameters as $field => $parameter) {
            if (isset($excluded[$field]) || isset($translated[$field])) {
                continue;
            }
            $type = $parameter->getType();
            $name = null;
            if ($type instanceof ReflectionNamedType) {
                $name = $type->getName();
                if (!$type->isBuiltin() && enum_exists($name) && is_subclass_of($name, BackedEnum::class)) {
                    $name = (string) (new ReflectionEnum($name))->getBackingType();
                    $enums[$field] = [$type->getName(), $name === 'int'];
                }
            }
            $column = $types[$field] ?? ($name === null ? null : self::TYPES[$name] ?? null);
            if ($column === null) {
                throw new InvalidArgumentException(sprintf(
                    'Name the DBAL type of %s::$%s in types: %s.',
                    $model,
                    $field,
                    $type === null ? 'it declares no type' : sprintf('its type "%s" implies none', $type),
                ));
            }
            $columns[$field] = $column;
        }

        // A column may hold the backing value as the other scalar, such as a numeric string-backed
        // case in an integer column, or an int-backed one read as a string: from() takes its own.
        $hydrate = static function (array $row) use ($model, $enums): object {
            foreach ($enums as $field => [$enum, $intBacked]) {
                $value = $row[$field] ?? null;
                if ($intBacked && is_string($value) && FieldValue::isCanonicalInteger($value)) {
                    $value = filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $value;
                } elseif (!$intBacked && is_int($value)) {
                    $value = (string) $value;
                }
                if (is_int($value) || is_string($value)) {
                    $row[$field] = $enum::from($value);
                }
            }

            return new $model(...$row);
        };

        return [$columns, $hydrate];
    }
}
