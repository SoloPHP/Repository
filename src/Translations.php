<?php

declare(strict_types=1);

namespace Solo\Repository;

use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use Solo\Repository\Internal\Identifier;
use Solo\Repository\Internal\Locale;

final readonly class Translations
{
    /** @var array<string, string> The translated columns and their DBAL types, string or text. */
    public array $columns;

    /**
     * @param array<array-key, string> $columns The translated columns: a list of names, each read as a
     *                                          string, or names with their DBAL type, string or text.
     *                                          Both read and write the same; one array may mix the forms.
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

        $this->columns = self::columns($columns, $foreignKey, $localeColumn);
    }

    /**
     * @param array<mixed> $columns
     * @return array<string, string>
     */
    private static function columns(array $columns, string $foreignKey, string $localeColumn): array
    {
        if ($columns === []) {
            throw new InvalidArgumentException('Translations require at least one translated column.');
        }

        $typed = [];
        foreach ($columns as $column => $type) {
            // A list entry is a column name, read as a string.
            if (is_int($column)) {
                [$column, $type] = [$type, Types::STRING];
            }
            if (!is_string($column)) {
                throw new InvalidArgumentException(
                    'Translation columns must be column names, or column names with their types.',
                );
            }

            Identifier::assert($column);

            if ($column === $foreignKey || $column === $localeColumn) {
                throw new InvalidArgumentException('Translation key and locale columns cannot be translated fields.');
            }

            if (!in_array($type, [Types::STRING, Types::TEXT], true)) {
                throw new InvalidArgumentException('Translated columns must use the DBAL string or text type.');
            }

            if (array_key_exists($column, $typed)) {
                throw new InvalidArgumentException(sprintf('Translated column "%s" is named twice.', $column));
            }
            $typed[$column] = $type;
        }

        return $typed;
    }
}
