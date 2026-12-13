<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Database;

/** A string-backed enum that a string column holds. */
enum SyntaxStatus: string
{
    case New = 'new';
    case Paid = 'paid';
    case Shipped = 'shipped';
}
