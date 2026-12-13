<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

/** A string-backed enum of the forms a numeric column takes or refuses. */
enum EnumValueNumeral: string
{
    case One = '1';
    case Half = '0.50';
    case Exponent = '1e3';
    case Beyond = '9223372036854775808';
    case Padded = '007';
    case Overflow = '1e999';
    case Word = 'many';
}
