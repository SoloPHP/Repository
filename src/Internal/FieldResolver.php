<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Solo\Repository\Mapping;
use Solo\Repository\Visibility;

/**
 * Resolves logical read fields and adds translation and ordering joins once per SQL statement.
 *
 * @internal
 */
final class FieldResolver
{
    private bool $joined = false;
    public readonly ?Locale $locale;
    private readonly QueryBuilder $parameters;

    /** @var array<string, self> Fields of the BelongsTo targets joined for ordering, by relation path. */
    private array $targets = [];

    /**
     * @param Mapping<object> $mapping
     * @param QueryBuilder|null $parameters Statement that binds locale parameters; a subquery binds on its root.
     */
    public function __construct(
        private readonly Sql $sql,
        private readonly Mapping $mapping,
        public readonly QueryBuilder $query,
        public readonly string $alias,
        ?Locale $locale,
        ?QueryBuilder $parameters = null,
    ) {
        $this->locale = Locale::effective($locale, $mapping);
        $this->parameters = $parameters ?? $query;
    }

    public function expression(string $field): string
    {
        $this->mapping->fieldType($field);
        if (array_key_exists($field, $this->mapping->columns)) {
            return $this->sql->qualified($this->alias, $field);
        }

        $locale = $this->locale ?? throw new LogicException(sprintf(
            'Translated field "%s" needs a locale: read through withLocale() or give the mapping a default locale.',
            $field,
        ));
        $this->joinTranslations($locale);
        $primary = $this->sql->qualified($this->alias . '_translation', $field);

        return $locale->fallback === null
            ? $primary
            : 'COALESCE(' . $primary . ', ' . $this->sql->qualified($this->alias . '_fallback', $field) . ')';
    }

    /** Order paths follow active BelongsTo targets. Missing targets sort as NULL. */
    public function orderExpression(string $field): string
    {
        $dot = strrpos($field, '.');

        return $dot === false
            ? $this->expression($field)
            : $this->target(substr($field, 0, $dot))->expression(substr($field, $dot + 1));
    }

    /** A read field under its own name; without a locale, a translated field reads as NULL. */
    public function projection(string $field): string
    {
        if ($this->locale === null && isset($this->mapping->translations?->types[$field])) {
            return 'NULL AS ' . $this->sql->quote($field);
        }
        $expression = $this->expression($field);

        return array_key_exists($field, $this->mapping->columns)
            ? $expression
            : $expression . ' AS ' . $this->sql->quote($field);
    }

    /** Each relation path needs just one LEFT JOIN per statement. */
    private function target(string $path): self
    {
        if (isset($this->targets[$path])) {
            return $this->targets[$path];
        }

        $dot = strrpos($path, '.');
        $owner = $dot === false ? $this : $this->target(substr($path, 0, $dot));
        $name = $dot === false ? $path : substr($path, $dot + 1);
        $relation = $owner->mapping->requireBelongsTo($name);
        $target = $relation->resolve($owner->mapping);
        $alias = $this->alias . '_order' . (count($this->targets) + 1);
        $fields = new self(
            $this->sql,
            $target,
            $this->query,
            $alias,
            $owner->locale,
            $this->parameters,
        );
        $condition = $relation->joinCondition($this->sql, $owner->alias, $owner->mapping, $alias, $target);
        $visible = SoftDelete::condition($target, Visibility::Active, $fields->expression(...));
        $this->query->leftJoin(
            $owner->alias,
            $this->sql->quote($target->table),
            $alias,
            $visible === null ? $condition : $condition . ' AND ' . $visible,
        );

        return $this->targets[$path] = $fields;
    }

    private function joinTranslations(Locale $locale): void
    {
        if ($this->joined) {
            return;
        }

        $translations = $this->mapping->translations
            ?? throw new LogicException('Translated fields require a translation mapping.');

        $locales = [$this->alias . '_translation' => $locale->locale];
        if ($locale->fallback !== null) {
            $locales[$this->alias . '_fallback'] = $locale->fallback;
        }
        $this->sql->assertParameters(Sql::boundCount($this->parameters) + count($locales));

        $parameterIndex = 0;
        foreach ($locales as $alias => $language) {
            do {
                $parameterName = 'locale' . ++$parameterIndex;
            } while (array_key_exists($parameterName, $this->parameters->getParameters()));
            $parameter = $this->parameters->createNamedParameter($language, Types::STRING, ':' . $parameterName);
            $this->query->leftJoin(
                $this->alias,
                $this->sql->quote($translations->table),
                $alias,
                $this->sql->qualified($this->alias, $this->mapping->requirePrimaryKey('Translations'))
                    . ' = ' . $this->sql->qualified($alias, $translations->foreignKey)
                    . ' AND ' . $this->sql->qualified($alias, $translations->localeColumn) . ' = ' . $parameter,
            );
        }

        $this->joined = true;
    }
}
