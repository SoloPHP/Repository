<?php

declare(strict_types=1);

namespace Solo\Repository;

enum Type: string
{
    case Integer = 'integer';
    case BigInt = 'bigint';
    case SmallInt = 'smallint';
    case String = 'string';
    case Text = 'text';
    case Boolean = 'boolean';
    case Decimal = 'decimal';
    case Float = 'float';
    case Json = 'json';
    case Binary = 'binary';
    case Date = 'date_immutable';
    case DateTime = 'datetime_immutable';
    case DateTimeTz = 'datetimetz_immutable';
    case Time = 'time_immutable';
    case Guid = 'guid';
}
