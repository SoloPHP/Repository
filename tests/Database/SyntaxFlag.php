<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Database;

/** An int-backed enum of the two integers a boolean column takes. */
enum SyntaxFlag: int
{
    case Off = 0;
    case On = 1;
}
