<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Report\Filter;

use Jul6Art\DataflowBundle\Report\Spec\FilterOperator;

/**
 * A filter the runner refuses before the query: a value its field cannot hold, or an operator that
 * means nothing on it.
 *
 * ⚠️ **A `\DomainException`, on purpose.** Every caller already answers a `\DomainException` of the
 * runner with a 4xx; a value that is no date is the person's to fix, not a server fault — and left to
 * the database, it was a 500 on a strict engine and an empty report on a lenient one. A caller that
 * wants to say WHICH filter catches this class: it names the field, its family and the value.
 */
final class InvalidFilterValueException extends \DomainException
{
    public const string VALUE = 'value';
    public const string OPERATOR = 'operator';

    private function __construct(
        public readonly string $path,
        public readonly FieldKind $kind,
        /** {@see self::VALUE} or {@see self::OPERATOR}. */
        public readonly string $reason,
        public readonly string $value,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function value(string $path, FieldKind $kind, mixed $value): self
    {
        $printed = \is_scalar($value) ? (string) $value : (\json_encode($value) ?: \get_debug_type($value));

        return new self($path, $kind, self::VALUE, $printed, \sprintf('"%s" is not a %s value for "%s".', $printed, $kind->value, $path));
    }

    public static function operator(string $path, FieldKind $kind, FilterOperator $operator): self
    {
        return new self($path, $kind, self::OPERATOR, $operator->value, \sprintf('"%s" is a %s field: "%s" cannot filter it.', $path, $kind->value, $operator->value));
    }
}
