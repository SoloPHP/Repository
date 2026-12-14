<?php

declare(strict_types=1);

namespace Solo\Repository\Internal;

/**
 * The message for a name a mapping does not have: it says which mapping was asked and, when one
 * of its names is a likely misspelling away, which one.
 *
 * @internal
 */
final class UnknownName
{
    /** Longer names are not compared: a name may come from outside, and none this long is a slip. */
    private const int COMPARED_LENGTH = 64;

    /**
     * @param string $kind What the name should have been, such as "column".
     * @param list<string> $known The names of that kind the mapping has.
     */
    public static function message(string $kind, string $name, string $table, array $known): string
    {
        $nearest = self::nearest($name, $known);

        return sprintf('Unknown mapped %s "%s" of "%s"', $kind, $name, $table)
            . ($nearest === null ? '.' : sprintf('; did you mean "%s"?', $nearest));
    }

    /**
     * The known name within a third of the name's length in edits, at least one; the closest wins,
     * and of equally close ones the first.
     *
     * @param list<string> $known
     */
    private static function nearest(string $name, array $known): ?string
    {
        if ($name === '' || strlen($name) > self::COMPARED_LENGTH) {
            return null;
        }

        $name = strtolower($name);
        $nearest = null;
        $distance = max(1, intdiv(strlen($name), 3)) + 1;
        foreach ($known as $candidate) {
            if (strlen($candidate) > self::COMPARED_LENGTH) {
                continue;
            }
            $edits = self::distance($name, strtolower($candidate));
            if ($edits < $distance) {
                [$nearest, $distance] = [$candidate, $edits];
            }
        }

        return $nearest;
    }

    /** A single swap of adjacent letters counts as one typo. */
    private static function distance(string $name, string $candidate): int
    {
        $edits = levenshtein($name, $candidate);
        if ($edits !== 2 || strlen($name) !== strlen($candidate)) {
            return $edits;
        }

        $i = 0;
        while ($name[$i] === $candidate[$i]) {
            ++$i;
        }
        [$candidate[$i], $candidate[$i + 1]] = [$candidate[$i + 1], $candidate[$i]];

        return $name === $candidate ? 1 : 2;
    }
}
