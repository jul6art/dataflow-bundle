<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Report\Catalog;

use Jul6Art\DataflowBundle\Report\Filter\FieldKind;
use Jul6Art\DataflowBundle\Report\Spec\FilterOperator;

/**
 * One field a report may select: its dotted path, a label, its Doctrine type.
 *
 * ⚠️ `$type` is the DOCTRINE type (`string`, `decimal`, `date_immutable`), not a PHP one. It is
 * what a caller needs to decide a filter widget or a column format — and it is the truth, where a
 * renderer chosen by hand is only what someone wrote. Eleven columns of one application carried the
 * wrong renderer for exactly that reason.
 */
final readonly class ReportField
{
    /**
     * ⚠️ `$path` is a plain `string`, not a `non-empty-string`, and the difference is deliberate:
     * it is built from Doctrine's field names, which static analysis cannot prove non-empty, and
     * the promise carried nothing here. {@see \Jul6Art\DataflowBundle\Report\Spec\ReportColumn}
     * keeps the stronger type, because there the interpreter genuinely guarantees it.
     *
     * @param string $type      the Doctrine field type
     * @param bool   $traversed whether the path crosses at least one relation
     */
    public function __construct(
        /** Dotted path from the root entity. */
        public string $path,
        public string $label,
        public string $type,
        public bool $traversed = false,
    ) {
    }

    /**
     * The wire shape the report builder's JavaScript reads.
     *
     * ⚠️ **This method exists because the two halves of this bundle disagreed.** The catalogue
     * produced `traversed` and the shipped controller read `relation` — a name inherited from the
     * application the controller was extracted from — so its field sort silently compared
     * `undefined` to `undefined` and every relation column landed among the plain ones. Nothing
     * caught it: no test crossed the boundary, and a missing JavaScript property is not an error.
     *
     * ⚠️ So a consumer's `fields` endpoint must serialise through HERE rather than hand-rolling the
     * array. Hand-rolling is what let the names drift in the first place, and the endpoint is
     * project code the bundle's tests cannot see.
     *
     * ⚠️ `kind` and `operators` (1.23) say what a filter on this field can be: its family, and the
     * operators that mean something on it, the default first. A screen offers those and no other, and
     * picks its value widget from the family — rather than offering `contains` on a date and letting
     * the database refuse it.
     *
     * @return array{path: string, label: string, type: string, traversed: bool, kind: string, operators: list<string>}
     */
    public function toArray(): array
    {
        $kind = FieldKind::of($this->type);

        return [
            'path' => $this->path,
            'label' => $this->label,
            'type' => $this->type,
            'traversed' => $this->traversed,
            'kind' => $kind->value,
            'operators' => \array_map(static fn (FilterOperator $operator): string => $operator->value, $kind->operators()),
        ];
    }
}
