<?php

declare(strict_types=1);

namespace Solo\Repository;

use InvalidArgumentException;

/**
 * @template-covariant T of object
 * @extends Repository<T>
 */
abstract readonly class MappedRepository extends Repository
{
    public function __construct(Database $db)
    {
        if (func_num_args() > 1) {
            throw new InvalidArgumentException('Configure the parameter limit on Database.');
        }
        parent::__construct($db, static::mapping());
    }

    /** @return Mapping<T> */
    abstract public static function mapping(): Mapping;
}
