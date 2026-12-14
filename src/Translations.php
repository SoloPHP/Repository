<?php

declare(strict_types=1);

namespace Solo\Repository;

use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use Solo\Repository\Internal\Identifier;
use Solo\Repository\Internal\Locale;

final readonly class Translations
{
    /** @var list<string> */
    public array $columns;

    /**
     * TEXT also converts streams returned by drivers for large values.
     * @internal
     * @var array<string, string>
     */
    public array $types;

    /**
     * @param list<string> $columns Translated fields, read as strings or NULL.
     * @param string|null $defaultLocale The locale of reads that name none. Without it, such reads
     *                                   join no translations and return NULL translated fields.
     */
    public function __construct(
        public string $table,
        public string $foreignKey,
        array $columns,
        public ?string $defaultLocale = null,
        public string $localeColumn = 'locale',
    ) {
        Identifier::assert($table);
        Identifier::assert($foreignKey);
        Identifier::assert($localeColumn);
        if ($defaultLocale !== null) {
            new Locale($defaultLocale);
        }

        if ($foreignKey === $localeColumn) {
            throw new InvalidArgumentException('Translation foreign key and locale column must be different.');
        }

        $this->types = $this->columnTypes($columns);
        $this->columns = array_keys($this->types);
    }

    /**
     * @param array<mixed> $columns
     * @return array<string, string>
     */
    private function columnTypes(array $columns): array
    {
        if ($columns === [] || !array_is_list($columns)) {
            throw new InvalidArgumentException('Translations require a non-empty list of column names.');
        }
        $types = [];
        foreach ($columns as $column) {
            if (!is_string($column)) {
                throw new InvalidArgumentException('Translation columns must be strings.');
            }
            Identifier::assert($column);
            if ($column === $this->foreignKey || $column === $this->localeColumn) {
                throw new InvalidArgumentException('Translation key and locale columns cannot be translated fields.');
            }
            if (isset($types[$column])) {
                throw new InvalidArgumentException(sprintf('Translated column "%s" is named twice.', $column));
            }
            $types[$column] = Types::TEXT;
        }

        return $types;
    }
}
