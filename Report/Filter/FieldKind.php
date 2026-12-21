<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Report\Filter;

use Doctrine\DBAL\Types\Types;
use Jul6Art\DataflowBundle\Report\Spec\FilterOperator;

/**
 * The family of a field, as a filter sees it: what its values look like and which operators mean
 * something on it.
 *
 * ## Why a family and not the Doctrine type
 *
 * ⚠️ A screen used to offer the twelve operators on every field and send what was typed. `contains`
 * on a date, `starts with` on an amount, `greater than` on a yes/no: each went to the database as
 * written, which refused it (a strict engine: 500) or answered nothing (a lenient one). Twenty-odd
 * Doctrine types fall into eight families, and the family is what both the screen and the runner
 * decide from — the screen to offer, the runner to refuse.
 *
 * It travels in the field catalogue's wire shape ({@see \Jul6Art\DataflowBundle\Report\Catalog\ReportField::toArray()}),
 * with {@see self::operators()}, so no screen keeps its own copy of this table.
 */
enum FieldKind: string
{
    case Text = 'text';
    case LargeObject = 'blob';
    case Integer = 'integer';
    case Number = 'number';
    case Date = 'date';
    case DateTime = 'datetime';
    case Time = 'time';
    case Boolean = 'boolean';

    /**
     * ⚠️ An unknown type is TEXT: a custom type (an encrypted string, an enum) is almost always a
     * string underneath, and text is the family that refuses the least.
     */
    public static function of(?string $type): self
    {
        return match ($type) {
            Types::BLOB, Types::BINARY, Types::JSON, 'jsonb', 'jsonb_object', 'json_object' => self::LargeObject,
            Types::SMALLINT, Types::INTEGER, Types::BIGINT => self::Integer,
            Types::DECIMAL, Types::FLOAT, Types::SMALLFLOAT, 'number' => self::Number,
            Types::DATE_MUTABLE, Types::DATE_IMMUTABLE => self::Date,
            Types::DATETIME_MUTABLE, Types::DATETIME_IMMUTABLE, Types::DATETIMETZ_MUTABLE, Types::DATETIMETZ_IMMUTABLE => self::DateTime,
            Types::TIME_MUTABLE, Types::TIME_IMMUTABLE => self::Time,
            Types::BOOLEAN => self::Boolean,
            default => self::Text,
        };
    }

    /**
     * The operators that mean something on this family, the one a new filter starts with first.
     *
     * @return list<FilterOperator>
     */
    public function operators(): array
    {
        return match ($this) {
            self::Text => [
                FilterOperator::Contains, FilterOperator::NotContains, FilterOperator::StartsWith, FilterOperator::EndsWith,
                FilterOperator::Equals, FilterOperator::NotEquals, FilterOperator::In, FilterOperator::NotIn,
                FilterOperator::GreaterThan, FilterOperator::GreaterThanOrEqual, FilterOperator::LessThan, FilterOperator::LessThanOrEqual,
                FilterOperator::Between, FilterOperator::IsNull, FilterOperator::IsNotNull,
            ],
            self::Integer, self::Number => [
                FilterOperator::Equals, FilterOperator::NotEquals,
                FilterOperator::GreaterThan, FilterOperator::GreaterThanOrEqual, FilterOperator::LessThan, FilterOperator::LessThanOrEqual,
                FilterOperator::Between, FilterOperator::In, FilterOperator::NotIn, FilterOperator::IsNull, FilterOperator::IsNotNull,
            ],
            self::Date, self::DateTime => [
                FilterOperator::Equals, FilterOperator::NotEquals,
                FilterOperator::GreaterThan, FilterOperator::GreaterThanOrEqual, FilterOperator::LessThan, FilterOperator::LessThanOrEqual,
                FilterOperator::Between, FilterOperator::Contains, FilterOperator::NotContains,
                FilterOperator::In, FilterOperator::NotIn, FilterOperator::IsNull, FilterOperator::IsNotNull,
            ],
            self::Time => [
                FilterOperator::Equals, FilterOperator::NotEquals,
                FilterOperator::GreaterThan, FilterOperator::GreaterThanOrEqual, FilterOperator::LessThan, FilterOperator::LessThanOrEqual,
                FilterOperator::Between, FilterOperator::IsNull, FilterOperator::IsNotNull,
            ],
            self::Boolean => [FilterOperator::Equals, FilterOperator::NotEquals, FilterOperator::IsNull, FilterOperator::IsNotNull],
            self::LargeObject => [FilterOperator::IsNull, FilterOperator::IsNotNull],
        };
    }

    /**
     * Whether a value of this family is a period of time.
     */
    public function isTemporal(): bool
    {
        return self::Date === $this || self::DateTime === $this || self::Time === $this;
    }

    public function isNumeric(): bool
    {
        return self::Integer === $this || self::Number === $this;
    }
}
