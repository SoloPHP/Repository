<?php

declare(strict_types=1);

namespace Solo\Repository;

use Doctrine\DBAL\Result;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use Solo\Repository\Internal\Insert;
use Solo\Repository\Internal\Locale;
use Solo\Repository\Internal\PrimaryKey;
use Solo\Repository\Internal\RowMapper;
use Solo\Repository\Internal\Sql;
use UnexpectedValueException;

final readonly class TranslationStore
{
    private Translations $translations;
    private Sql $sql;
    private PrimaryKey $key;

    /**
     * @internal Obtain translation stores from Repository::translations().
     * @param RowMapper<object> $mapper
     */
    public function __construct(private RowMapper $mapper)
    {
        $this->sql = $mapper->sql;
        $mapping = $mapper->mapping;
        $this->translations = $mapping->translations
            ?? throw new LogicException('A translation store requires translation metadata.');
        $this->key = $mapper->key('Translations');
    }

    /** @return array<string, string|null>|null */
    public function get(int|string $id, string $locale): ?array
    {
        $id = $this->key->normalize($id);
        $locale = (new Locale($locale))->locale;
        $sql = 'SELECT ' . $this->fieldList() . $this->fromLocale();
        $row = $this->sql->query(
            $sql,
            [$id, $locale],
            [$this->key->type, Types::STRING],
            static fn (Result $result) => $result->fetchAssociative(),
        );
        if ($row === false) {
            return null;
        }

        /** @var array<string, string|null> $converted Translated columns convert to strings or NULL. */
        $converted = $this->mapper->convert($row);

        return $converted;
    }

    /**
     * Every stored translation of the owner, keyed by locale in ascending order.
     *
     * @return array<string, array<string, string|null>>
     */
    public function all(int|string $id): array
    {
        $id = $this->key->normalize($id);
        $localeColumn = $this->translations->localeColumn;
        $locale = $this->sql->quote($localeColumn);
        $sql = 'SELECT ' . $locale . ', ' . $this->fieldList()
            . ' FROM ' . $this->sql->quote($this->translations->table)
            . ' WHERE ' . $this->sql->quote($this->translations->foreignKey) . ' = ?'
            . ' ORDER BY ' . $locale;
        $rows = $this->sql->query(
            $sql,
            [$id],
            [$this->key->type],
            static fn (Result $result) => $result->fetchAllAssociative(),
        );

        $translations = [];
        foreach ($rows as $row) {
            $code = $row[$localeColumn];
            if (!is_string($code)) {
                throw new UnexpectedValueException('A translation locale must be a string.');
            }
            unset($row[$localeColumn]);
            /** @var array<string, string|null> $fields Translated columns convert to strings or NULL. */
            $fields = $this->mapper->convert($row);
            $translations[$code] = $fields;
        }

        return $translations;
    }

    /**
     * Writes the patched fields of one locale. A new row gets only these fields; the others take
     * their column defaults.
     *
     * @param array<string, string|null> $patch
     */
    public function save(int|string $id, string $locale, array $patch): void
    {
        $id = $this->key->normalize($id);
        $locale = (new Locale($locale))->locale;
        $this->validatePatch($patch);
        if ($patch !== []) {
            $this->upsert($id, [$locale], $patch, true);
        }
    }

    /**
     * Inserts the translation of every locale that has none yet; existing rows stay unchanged.
     * As in save(), omitted fields of a new row take their column defaults.
     *
     * @param list<string> $locales
     * @param array<string, string|null> $values
     * @return int Rows inserted.
     */
    public function seed(int|string $id, array $locales, array $values): int
    {
        $id = $this->key->normalize($id);
        $locales = $this->distinctLocales($locales);
        $this->validatePatch($values);
        if ($locales === [] || $values === []) {
            return 0;
        }

        return $this->upsert($id, $locales, $values, false);
    }

    public function delete(int|string $id, string $locale): int
    {
        $id = $this->key->normalize($id);
        $locale = (new Locale($locale))->locale;

        return $this->sql->statement('DELETE' . $this->fromLocale(), [$id, $locale], [$this->key->type, Types::STRING]);
    }

    private function fromLocale(): string
    {
        return ' FROM ' . $this->sql->quote($this->translations->table)
            . ' WHERE ' . $this->sql->quote($this->translations->foreignKey) . ' = ?'
            . ' AND ' . $this->sql->quote($this->translations->localeColumn) . ' = ?';
    }

    /**
     * @param array<mixed> $locales
     * @return list<string>
     */
    private function distinctLocales(array $locales): array
    {
        $distinct = [];
        foreach ($locales as $locale) {
            if (!is_string($locale)) {
                throw new InvalidArgumentException('Locales must be strings.');
            }
            $distinct[$locale] = (new Locale($locale))->locale;
        }

        return array_values($distinct);
    }

    /** @param array<array-key, mixed> $patch */
    private function validatePatch(array $patch): void
    {
        foreach ($patch as $column => $value) {
            if (!is_string($column) || !isset($this->translations->types[$column])) {
                throw new InvalidArgumentException(
                    'A translation patch may contain only configured translated fields.',
                );
            }

            if ($value !== null && !is_string($value)) {
                throw new InvalidArgumentException('Translated values must be strings or NULL.');
            }
        }
    }

    /**
     * Inserts one row per locale with the given values; omitted fields take their column defaults.
     * A conflicting row gets the given values, or with $update false stays unchanged. Statements
     * split at the parameter limit run in one transaction.
     *
     * @param non-empty-list<string> $locales
     * @param array<string, string|null> $values
     * @return int Affected rows.
     */
    private function upsert(int|string $id, array $locales, array $values, bool $update): int
    {
        $owner = $this->translations->foreignKey;
        $language = $this->translations->localeColumn;
        $types = [$owner => $this->key->type, $language => Types::STRING] + $this->translations->types;
        $rows = [];
        foreach ($locales as $locale) {
            $rows[] = [$owner => $id, $language => $locale] + $values;
        }

        return (new Insert($this->sql, $this->translations->table, $types))->upsert(
            $rows,
            [$owner, $language],
            $update ? $values : [],
            'Translation upserts',
        );
    }

    private function fieldList(): string
    {
        return implode(', ', array_map($this->sql->quote(...), $this->translations->columns));
    }
}
