<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use UnitEnum;

/**
 * A custom type that converts an enum case itself, to "case:" and the name of the case, which no
 * backing value is, and records every value it is given to convert.
 */
final class EnumValueCodeType extends Type
{
    public const string NAME = 'repo_enum_value_code';

    /** @var list<mixed> */
    public static array $received = [];

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getStringTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): mixed
    {
        self::$received[] = $value;

        return $value instanceof UnitEnum ? 'case:' . $value->name : $value;
    }
}
