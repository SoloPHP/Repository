<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

enum ModelOrderStatus: string
{
    case New = 'new';
    case Paid = 'paid';
}
