<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

/** A string-backed enum of LIKE patterns: one with a wildcard and one that ends in an unpaired escape. */
enum EnumValuePattern: string
{
    case StartsWithAl = 'al%';
    case Dangling = 'al\\';
}
