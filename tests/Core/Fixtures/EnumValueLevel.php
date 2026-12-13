<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

/** An int-backed enum with the two values a boolean column takes and one it refuses. */
enum EnumValueLevel: int
{
    case Zero = 0;
    case One = 1;
    case Two = 2;
}
