<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Report\Filter;

/**
 * A number as a person types it, read before it reaches a numeric column.
 *
 * ⚠️ `12,5` used to go through as typed: a strict engine refused the cast (Informix -11026,
 * PostgreSQL « invalid input syntax for type numeric ») and a lenient one read 12 and kept the wrong
 * rows. Spaces, no-break spaces and apostrophes group thousands; with a comma AND a point, the last
 * one is the decimal separator; a single comma or a single point is decimal; several of the same
 * are thousands (`1.234.567`).
 *
 * ⚠️ Hence `1,234` is one point two three four, as a French or German reader writes it — an English
 * thousand is `1234` or `1,234.0`.
 */
final class NumericValue
{
    /**
     * @return numeric-string|null the number with a point and no grouping, null when unreadable
     */
    public static function decimal(mixed $typed): ?string
    {
        if (\is_int($typed)) {
            return (string) $typed;
        }

        if (\is_float($typed)) {
            return \is_finite($typed) ? self::checked(\rtrim(\rtrim(\sprintf('%.10F', $typed), '0'), '.')) : null;
        }

        if (!\is_string($typed)) {
            return null;
        }

        $value = \preg_replace("/[\\s\u{00A0}\u{202F}']/u", '', $typed);

        if (null === $value || '' === $value) {
            return null;
        }

        $commas = \substr_count($value, ',');
        $points = \substr_count($value, '.');

        if ($commas > 0 && $points > 0) {
            $decimalIsComma = \strrpos($value, ',') > \strrpos($value, '.');

            if (($decimalIsComma ? $commas : $points) > 1) {
                return null;
            }

            $value = $decimalIsComma
                ? \str_replace(['.', ','], ['', '.'], $value)
                : \str_replace(',', '', $value);
        } elseif ($commas > 1 || $points > 1) {
            $separator = $commas > 1 ? ',' : '.';

            if (1 !== \preg_match('/^[+-]?\d{1,3}(\\'.$separator.'\d{3})+$/', $value)) {
                return null;
            }

            $value = \str_replace($separator, '', $value);
        } else {
            $value = \str_replace(',', '.', $value);
        }

        return self::checked($value);
    }

    /**
     * A whole number, for an integer column: `12,0` is 12, `12,5` is unreadable — no integer equals
     * it, and a strict engine refuses to bind it.
     */
    public static function integer(mixed $typed): ?int
    {
        $decimal = self::decimal($typed);

        if (null === $decimal) {
            return null;
        }

        [$whole, $fraction] = \explode('.', $decimal.'.');

        if ('' !== \trim($fraction, '0')) {
            return null;
        }

        $integer = \filter_var($whole, \FILTER_VALIDATE_INT);

        return \is_int($integer) ? $integer : null;
    }

    /**
     * @return numeric-string|null
     */
    private static function checked(string $value): ?string
    {
        if (1 !== \preg_match('/^[+-]?\d+(\.\d+)?$/', $value)) {
            return null;
        }

        $value = \ltrim($value, '+');

        return \is_numeric($value) ? $value : null;
    }
}
