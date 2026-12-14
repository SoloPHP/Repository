<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core\Fixtures;

use Solo\Repository\Database;
use Solo\Repository\Page;
use Solo\Repository\PageRequest;
use Solo\Repository\Repository;
use Solo\Repository\Visibility;

/**
 * A typed repository whose own queries call inherited methods on $this.
 *
 * @extends Repository<Note>
 */
final readonly class QueryNoteRepository extends Repository
{
    public function __construct(Database $db)
    {
        parent::__construct($db, NoteRepository::mapping());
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
        return $this->where(['title' => $title])->first();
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
        return $this->where(['done' => 0])->all(['id' => 'ASC']);
    }

    /** @return Page<Note> */
    public function openPage(int $page, int $perPage): Page
    {
        return $this->where(['done' => 0])->page(new PageRequest($page, $perPage, ['title' => 'ASC']));
    }

    public function hasOpen(): bool
    {
        return $this->where(['done' => 0])->exists();
    }

    public function openCount(): int
    {
        return $this->where(['done' => 0])->count();
    }

    /** @return list<array<string, mixed>> */
    public function summary(): array
    {
        return $this->rows(['id', 'done'], ['id' => 'DESC']);
    }

    /** @return list<mixed> */
    public function openTitles(): array
    {
        return $this->where(['done' => 0])->pluck('title', ['title' => 'ASC']);
    }

    public function latestTitle(): mixed
    {
        return $this->value('title', ['id' => 'DESC']);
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
