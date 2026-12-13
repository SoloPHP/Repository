<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

enum WriteArticleStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
