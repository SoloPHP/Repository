<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

use BackedEnum;

/** An interface of backed enums, such as ModelVatRate: a type no column can be read as. */
interface ModelLabeled extends BackedEnum
{
}
