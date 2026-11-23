<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

/** A string-backed enum of numeric values, which an integer column holds as numbers. */
enum ModelVatRate: string implements ModelLabeled
{
    case Standard = '20';
    case Reduced = '7';
}
