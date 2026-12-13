<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Database;

/** An int-backed enum that an integer column holds, and a decimal one as a whole number. */
enum SyntaxPriority: int
{
    case Low = 1;
    case High = 2;
    case Urgent = 3;
}
