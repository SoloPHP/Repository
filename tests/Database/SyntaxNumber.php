<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Database;

/**
 * A string-backed enum of numeric values: canonical integers, which integer and decimal columns
 * hold (and a boolean one as "0" and "1"), and a fraction, which only a decimal column takes.
 */
enum SyntaxNumber: string
{
    case Zero = '0';
    case One = '1';
    case Seven = '7';
    case Twenty = '20';
    case Half = '12.50';
}
