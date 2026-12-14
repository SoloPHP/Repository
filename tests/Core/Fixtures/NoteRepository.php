<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

use Solo\Repository\MappedRepository;
use Solo\Repository\Mapping;
use Solo\Repository\Type;

/**
 * A typed repository: the class defines its mapping, so a container
 * can inject it by class, and the table's own queries live beside it.
 *
 * @extends MappedRepository<Note>
 */
final readonly class NoteRepository extends MappedRepository
{
    /** @return Mapping<Note> */
    public static function mapping(): Mapping
    {
        return new Mapping(
            table: 'notes',
            columns: ['id' => Type::Integer, 'title' => Type::String, 'done' => Type::SmallInt],
            hydrate: static fn (array $row): Note => new Note(...$row),
        );
    }

    /** @return list<Note> */
    public function open(): array
    {
        return $this->where(['done' => 0])->all(['id' => 'ASC']);
    }
}
