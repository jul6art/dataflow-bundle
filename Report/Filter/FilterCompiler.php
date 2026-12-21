<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Report\Filter;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Jul6Art\CoreBundle\Util\Clock;
use Jul6Art\DataflowBundle\Report\Spec\FilterOperator;
use Jul6Art\DataflowBundle\Report\Spec\ReportFilter;

/**
 * Writes one filter into a report's query, from the family of its field ({@see FieldKind}).
 *
 * ## What it does with a value
 *
 * ⚠️ **Nothing reaches the query as typed.** A date is read as a period or a pattern
 * ({@see DateCriterion}) and bound as a date of the column's own type, so the platform formats it —
 * a string bound against a DATE is cast by the driver, and `%-07-29` or `194-10-30` failed that
 * cast in production (Informix -11106, a 500). A number is read with a comma or a point
 * ({@see NumericValue}), a yes/no in five languages. What cannot be read is refused BEFORE the query
 * ({@see InvalidFilterValueException}), with the field named.
 *
 * ## What a person means, rather than what SQL says
 *
 * - a date is the span it names: `= 1984-10` is October, `<= 1984-10-31` keeps the evening of the
 *   31st on a datetime, `> 1984-10-15` starts on the 16th; `between` swaps reversed bounds and stays
 *   open on an empty one;
 * - `contains` never anchors: `%` and `*` glue two pieces, `_` is a letter; `starts`/`ends` anchor;
 * - `≠`, `not in`, `does not contain` keep the EMPTY rows, which SQL would drop;
 * - `is empty` on a text is null OR blank;
 * - a value left empty narrows nothing: a filter added but not filled no longer empties the report.
 *
 * ⚠️ A saved report keeps working: `contains` on a number, a yes/no or a time reads as `=`, as it
 * would have matched on a lenient database. Any other operator its family does not offer is refused.
 */
final readonly class FilterCompiler
{
    /**
     * The escape of a LIKE pattern. ⚠️ Not a backslash: MySQL reads one inside a string literal, so
     * `ESCAPE '\'` is a syntax error there and `'\\'` one everywhere else.
     */
    private const string ESCAPE = '!';

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now today, for `today` or `-7d`; the core bundle's clock by default
     */
    public function __construct(private ?\Closure $now = null)
    {
    }

    /**
     * @param string      $expression the DQL expression of the field (`a2.issuedAt`)
     * @param string|null $fieldType  the Doctrine type of the field, from the field catalogue
     * @param int         $parameters mutated: the number of parameters bound so far
     *
     * @throws InvalidFilterValueException
     */
    public function apply(QueryBuilder $qb, string $expression, ReportFilter $filter, ?string $fieldType, int &$parameters): void
    {
        $kind = FieldKind::of($fieldType);
        $operator = $this->understood($filter->operator, $kind);

        if (!\in_array($operator, $kind->operators(), true)) {
            throw InvalidFilterValueException::operator($filter->path, $kind, $filter->operator);
        }

        if (0 === $operator->arity()) {
            $qb->andWhere($this->emptiness($expression, $operator, $kind));

            return;
        }

        if (self::blank($filter->value) && (2 !== $operator->arity() || self::blank($filter->secondValue))) {
            return;
        }

        $bind = static function (mixed $value, ArrayParameterType|ParameterType|string|null $type = null) use ($qb, &$parameters): string {
            $name = 'p'.(++$parameters);
            $qb->setParameter($name, $value, $type);

            return ':'.$name;
        };

        $condition = match (true) {
            $kind->isTemporal() => $this->temporal($expression, $operator, $filter, $kind, $fieldType, $bind, $qb),
            $kind->isNumeric() => $this->numeric($expression, $operator, $filter, $kind, $bind),
            FieldKind::Boolean === $kind => $this->boolean($expression, $operator, $filter, $bind),
            default => $this->text($expression, $operator, $filter, $bind),
        };

        $qb->andWhere($operator->keepsEmpty() ? \sprintf('(%s IS NULL OR %s)', $expression, $condition) : $condition);
    }

    /**
     * `contains` on a family that has no text to search reads as `=`, and its negation as `≠`: what a
     * lenient database answered, so that a report saved that way keeps its rows.
     */
    private function understood(FilterOperator $operator, FieldKind $kind): FilterOperator
    {
        if (\in_array($kind, [FieldKind::Text, FieldKind::Date, FieldKind::DateTime, FieldKind::LargeObject], true)) {
            return $operator;
        }

        return match ($operator) {
            FilterOperator::Contains => FilterOperator::Equals,
            FilterOperator::NotContains => FilterOperator::NotEquals,
            default => $operator,
        };
    }

    private function emptiness(string $expression, FilterOperator $operator, FieldKind $kind): string
    {
        // ⚠️ A text left blank and a text never filled read alike on a screen: « is empty » finds both.
        if (FieldKind::Text === $kind) {
            return FilterOperator::IsNull === $operator
                ? \sprintf("(%s IS NULL OR %s = '')", $expression, $expression)
                : \sprintf("(%s IS NOT NULL AND %s <> '')", $expression, $expression);
        }

        return \sprintf('%s IS %sNULL', $expression, FilterOperator::IsNotNull === $operator ? 'NOT ' : '');
    }

    /**
     * @param \Closure(mixed, ArrayParameterType|ParameterType|string|null=): string $bind
     */
    private function temporal(string $x, FilterOperator $operator, ReportFilter $filter, FieldKind $kind, ?string $fieldType, \Closure $bind, QueryBuilder $qb): string
    {
        $type = self::temporalType($fieldType, $kind);
        $patterns = FilterOperator::Equals === $operator || FilterOperator::NotEquals === $operator
            || FilterOperator::Contains === $operator || FilterOperator::NotContains === $operator || $operator->takesList();

        if (FilterOperator::Between === $operator) {
            $from = self::blank($filter->value) ? null : $this->criterion($filter, $filter->value, $kind, false);
            $to = self::blank($filter->secondValue) ? null : $this->criterion($filter, $filter->secondValue, $kind, false);

            if ($from instanceof DateCriterion && $to instanceof DateCriterion && $to->start < $from->start) {
                [$from, $to] = [$to, $from];
            }

            return \implode(' AND ', \array_filter([
                null !== $from?->start ? $x.' >= '.$bind($from->start, $type) : '',
                null !== $to?->end ? $x.' < '.$bind($to->end, $type) : '',
            ])) ?: $x.' IS NOT NULL';
        }

        if ($operator->takesList()) {
            $matches = \array_map(fn (string $value): string => $this->matches($x, $this->criterion($filter, $value, $kind, true), $type, $bind, $qb), self::list($filter->value));

            return FilterOperator::NotIn === $operator ? 'NOT ('.\implode(' OR ', $matches).')' : '('.\implode(' OR ', $matches).')';
        }

        $criterion = $this->criterion($filter, $filter->value, $kind, $patterns);

        if ($patterns) {
            $matches = $this->matches($x, $criterion, $type, $bind, $qb);

            return FilterOperator::Equals === $operator || FilterOperator::Contains === $operator ? $matches : 'NOT '.$matches;
        }

        // Not a pattern: `criterion()` refuses one where a comparison is asked.
        $start = $criterion->start ?? throw InvalidFilterValueException::value($filter->path, $kind, $filter->value);

        // ⚠️ A period that runs past midnight on a time column has no end: nothing comes after it.
        return match ($operator) {
            FilterOperator::GreaterThan => null === $criterion->end ? $x.' IS NULL AND '.$x.' IS NOT NULL' : $x.' >= '.$bind($criterion->end, $type),
            FilterOperator::GreaterThanOrEqual => $x.' >= '.$bind($start, $type),
            FilterOperator::LessThan => $x.' < '.$bind($start, $type),
            FilterOperator::LessThanOrEqual => null === $criterion->end ? $x.' IS NOT NULL' : $x.' < '.$bind($criterion->end, $type),
            default => throw InvalidFilterValueException::operator($filter->path, $kind, $filter->operator),
        };
    }

    /**
     * The condition of « is this period » or « fits this pattern », in parentheses.
     *
     * @param \Closure(mixed, ArrayParameterType|ParameterType|string|null=): string $bind
     */
    private function matches(string $x, DateCriterion $criterion, string $type, \Closure $bind, QueryBuilder $qb): string
    {
        if (!$criterion->isPattern()) {
            return null === $criterion->end
                ? '('.$x.' >= '.$bind($criterion->start, $type).')'
                : '('.$x.' >= '.$bind($criterion->start, $type).' AND '.$x.' < '.$bind($criterion->end, $type).')';
        }

        $configuration = $qb->getEntityManager()->getConfiguration();

        if (null === $configuration->getCustomNumericFunction(DatePartFunction::NAME)) {
            $configuration->addCustomNumericFunction(DatePartFunction::NAME, DatePartFunction::class);
        }

        $parts = [];

        foreach (['year' => $criterion->year, 'month' => $criterion->month, 'day' => $criterion->day] as $part => $value) {
            if (null !== $value) {
                $parts[] = \sprintf("%s('%s', %s) = %s", DatePartFunction::NAME, $part, $x, $bind($value, ParameterType::INTEGER));
            }
        }

        return [] === $parts ? '('.$x.' IS NOT NULL)' : '('.\implode(' AND ', $parts).')';
    }

    private function criterion(ReportFilter $filter, mixed $value, FieldKind $kind, bool $patterns): DateCriterion
    {
        $now = null === $this->now ? Clock::now() : ($this->now)();
        $criterion = \is_string($value) || \is_int($value)
            ? (FieldKind::Time === $kind ? DateCriterion::parseTime((string) $value, $now) : DateCriterion::parse((string) $value, $now))
            : null;

        // ⚠️ A pattern says « any year »: it can be equal to a date, never greater than one.
        if (null === $criterion || null === $criterion->start && !$patterns) {
            throw InvalidFilterValueException::value($filter->path, $kind, $value);
        }

        return FieldKind::Date === $kind ? $criterion->toDays() : $criterion;
    }

    /**
     * @param \Closure(mixed, ArrayParameterType|ParameterType|string|null=): string $bind
     */
    private function numeric(string $x, FilterOperator $operator, ReportFilter $filter, FieldKind $kind, \Closure $bind): string
    {
        $read = function (mixed $value) use ($filter, $kind): int|string {
            $number = FieldKind::Integer === $kind ? NumericValue::integer($value) : NumericValue::decimal($value);

            return $number ?? throw InvalidFilterValueException::value($filter->path, $kind, $value);
        };
        $type = FieldKind::Integer === $kind ? ParameterType::INTEGER : ParameterType::STRING;

        if ($operator->takesList()) {
            return \sprintf(
                '%s %s (%s)',
                $x,
                FilterOperator::NotIn === $operator ? 'NOT IN' : 'IN',
                $bind(\array_map($read, self::list($filter->value)), FieldKind::Integer === $kind ? ArrayParameterType::INTEGER : ArrayParameterType::STRING),
            );
        }

        if (FilterOperator::Between === $operator) {
            $from = self::blank($filter->value) ? null : $read($filter->value);
            $to = self::blank($filter->secondValue) ? null : $read($filter->secondValue);

            if (null !== $from && null !== $to && (float) $to < (float) $from) {
                [$from, $to] = [$to, $from];
            }

            return \implode(' AND ', \array_filter([
                null !== $from ? $x.' >= '.$bind($from, $type) : '',
                null !== $to ? $x.' <= '.$bind($to, $type) : '',
            ]));
        }

        return $x.' '.self::comparison($operator).' '.$bind($read($filter->value), $type);
    }

    /**
     * @param \Closure(mixed, ArrayParameterType|ParameterType|string|null=): string $bind
     */
    private function boolean(string $x, FilterOperator $operator, ReportFilter $filter, \Closure $bind): string
    {
        $value = \is_bool($filter->value) ? $filter->value : self::yesOrNo($filter->value);

        if (null === $value) {
            throw InvalidFilterValueException::value($filter->path, FieldKind::Boolean, $filter->value);
        }

        return $x.' '.self::comparison($operator).' '.$bind($value, ParameterType::BOOLEAN);
    }

    /**
     * @param \Closure(mixed, ArrayParameterType|ParameterType|string|null=): string $bind
     */
    private function text(string $x, FilterOperator $operator, ReportFilter $filter, \Closure $bind): string
    {
        if ($operator->takesList()) {
            return \sprintf('%s %s (%s)', $x, FilterOperator::NotIn === $operator ? 'NOT IN' : 'IN', $bind(self::list($filter->value), ArrayParameterType::STRING));
        }

        $read = static fn (mixed $value): string => \is_scalar($value)
            ? (string) $value
            : throw InvalidFilterValueException::value($filter->path, FieldKind::Text, $value);

        if (FilterOperator::Between === $operator) {
            return \implode(' AND ', \array_filter([
                self::blank($filter->value) ? '' : $x.' >= '.$bind($read($filter->value)),
                self::blank($filter->secondValue) ? '' : $x.' <= '.$bind($read($filter->secondValue)),
            ]));
        }

        $pattern = match ($operator) {
            FilterOperator::Contains, FilterOperator::NotContains => '%'.self::pattern($read($filter->value)).'%',
            FilterOperator::StartsWith => self::pattern($read($filter->value)).'%',
            FilterOperator::EndsWith => '%'.self::pattern($read($filter->value)),
            default => null,
        };

        if (null === $pattern) {
            return $x.' '.self::comparison($operator).' '.$bind($read($filter->value));
        }

        // ⚠️ Lowered on both sides: a strict engine binds a long VARCHAR parameter only through a
        // function (Informix -11116 on a bare `x LIKE ?`), and the case of a name is never the point.
        return \sprintf(
            "LOWER(%s) %sLIKE LOWER(%s) ESCAPE '%s'",
            $x,
            FilterOperator::NotContains === $operator ? 'NOT ' : '',
            $bind(\preg_replace('/%+/', '%', $pattern)),
            self::ESCAPE,
        );
    }

    /**
     * What a person typed, as the inside of a LIKE pattern: `_` and `!` are letters, `%` and `*` glue
     * two pieces — the only wildcard a person reaches for, typed as SQL writes it or as a shell does.
     */
    private static function pattern(string $typed): string
    {
        $escaped = \str_replace([self::ESCAPE, '_'], [self::ESCAPE.self::ESCAPE, self::ESCAPE.'_'], $typed);

        return \str_replace('*', '%', $escaped);
    }

    /**
     * ⚠️ A `match` with no default arm: an operator the runner forgets is a static-analysis error,
     * not a branch that fails in front of whoever opened the report.
     */
    private static function comparison(FilterOperator $operator): string
    {
        return match ($operator) {
            FilterOperator::Equals => '=',
            FilterOperator::NotEquals => '<>',
            FilterOperator::GreaterThan => '>',
            FilterOperator::GreaterThanOrEqual => '>=',
            FilterOperator::LessThan => '<',
            FilterOperator::LessThanOrEqual => '<=',
            FilterOperator::Contains,
            FilterOperator::NotContains,
            FilterOperator::StartsWith,
            FilterOperator::EndsWith,
            FilterOperator::In,
            FilterOperator::NotIn,
            FilterOperator::Between,
            FilterOperator::IsNull,
            FilterOperator::IsNotNull => throw new \LogicException('Handled before this point.'),
        };
    }

    /**
     * The type a period is bound with: the column's own, immutable, so Doctrine converts a
     * `\DateTimeImmutable` whatever the mapping says.
     */
    private static function temporalType(?string $fieldType, FieldKind $kind): string
    {
        return match ($fieldType) {
            Types::DATETIMETZ_MUTABLE, Types::DATETIMETZ_IMMUTABLE => Types::DATETIMETZ_IMMUTABLE,
            default => match ($kind) {
                FieldKind::Date => Types::DATE_IMMUTABLE,
                FieldKind::Time => Types::TIME_IMMUTABLE,
                default => Types::DATETIME_IMMUTABLE,
            },
        };
    }

    /**
     * Yes or no, in the languages of the screens that send it — and what a checkbox or a query
     * string sends (`1`, `true`, `on`).
     */
    private static function yesOrNo(mixed $value): ?bool
    {
        if (\is_int($value)) {
            return 1 === $value ? true : (0 === $value ? false : null);
        }

        if (!\is_string($value)) {
            return null;
        }

        return match (\mb_strtolower(\trim($value))) {
            '1', 'true', 'yes', 'y', 'on', 'oui', 'o', 'vrai', 'ja', 'j', 'jo', 'sim', 's', 'verdadeiro' => true,
            '0', 'false', 'no', 'n', 'off', 'non', 'faux', 'nein', 'nee', 'não', 'nao', 'falso' => false,
            default => null,
        };
    }

    /**
     * A list operator's values: a list, or a string a form joined with commas.
     *
     * @return list<string>
     */
    private static function list(mixed $value): array
    {
        $values = \is_array($value) ? $value : (\is_scalar($value) ? \explode(',', (string) $value) : []);

        return \array_values(\array_filter(
            \array_map(static fn (mixed $item): string => \is_scalar($item) ? \trim((string) $item) : '', $values),
            static fn (string $item): bool => '' !== $item,
        ));
    }

    private static function blank(mixed $value): bool
    {
        if (\is_array($value)) {
            return [] === self::list($value);
        }

        return null === $value || (\is_string($value) && '' === \trim($value));
    }
}
