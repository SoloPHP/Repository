<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

use Doctrine\DBAL\Connection;
use Solo\Repository\Page;
use Solo\Repository\PageRequest;
use Solo\Repository\Repository;
use Solo\Repository\Visibility;

/**
 * A typed repository whose own queries call the read shortcuts on $this, without read().
 *
 * @extends Repository<Note>
 */
final readonly class ShortcutNoteRepository extends Repository
{
    public function __construct(Connection $connection)
    {
        parent::__construct($connection, NoteRepository::mapping());
    }

    public function titleOf(int|string $id): ?string
    {
        return $this->find($id)?->title;
    }

    public function get(int|string $id): Note
    {
        return $this->findOrFail($id);
    }

    public function byTitle(string $title): ?Note
    {
        return $this->findOneBy(['title' => $title]);
    }

    /**
     * @param list<int|string> $ids
     * @return array<Note>
     */
    public function among(array $ids): array
    {
        return $this->findMany($ids);
    }

    /** @return list<Note> */
    public function open(): array
    {
        return $this->findBy(['done' => 0], ['id' => 'ASC']);
    }

    /** @return Page<Note> */
    public function openPage(int $page, int $perPage): Page
    {
        return $this->page(new PageRequest($page, $perPage, ['title' => 'ASC']), ['done' => 0]);
    }

    public function hasOpen(): bool
    {
        return $this->exists(['done' => 0]);
    }

    public function openCount(): int
    {
        return $this->count(['done' => 0]);
    }

    /** @return list<array<string, mixed>> */
    public function summary(): array
    {
        return $this->rows(['id', 'done'], [], ['id' => 'DESC']);
    }

    /** @return list<mixed> */
    public function openTitles(): array
    {
        return $this->pluck('title', ['done' => 0], ['title' => 'ASC']);
    }

    public function latestTitle(): mixed
    {
        return $this->value('title', [], ['id' => 'DESC']);
    }

    public function total(): int
    {
        return $this->withVisibility(Visibility::All)->count();
    }

    /** Reads the note for a change: only inside a transaction. */
    public function claim(int $id): ?Note
    {
        return $this->forUpdate()->find($id);
    }
}
