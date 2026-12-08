<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Report\Catalog;

use Jul6Art\DataflowBundle\Report\Format\ColumnFormat;

/**
 * How a field reads when the report did not say (1.22).
 *
 * The report builder sends columns without a format, and a column without one stays raw — ISO for a date-time in the
 * zone it was stored in, the integer of an amount kept in cents. An application that implements this says ONCE how its
 * fields read for a person — its `datetime_immutable` as a date-time, its `*Cents` as an amount — and every column
 * that arrives without a format takes it. A column whose spec carries its own format keeps it: this only fills a gap.
 *
 * ⚠️ It only FORMATS. Which fields a report may select is still the catalogue's decision.
 */
interface FieldFormatResolverInterface
{
    /**
     * @param ReportField $field the catalogue's field: its dotted path and its Doctrine type
     *
     * @return ColumnFormat|null the format of a column of this field, or null to keep it raw
     */
    public function formatFor(ReportField $field): ?ColumnFormat;
}
