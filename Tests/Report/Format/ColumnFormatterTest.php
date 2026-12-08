<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Tests\Report\Format;

use Jul6Art\DataflowBundle\Report\Format\ColumnFormat;
use Jul6Art\DataflowBundle\Report\Format\ColumnFormatter;
use Jul6Art\DataflowBundle\Report\Format\NumberFormatterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ColumnFormatter::class)]
final class ColumnFormatterTest extends TestCase
{
    public function testNoFormatLeavesTheValueUntouched(): void
    {
        $value = new \DateTimeImmutable('2026-01-15');

        self::assertSame($value, new ColumnFormatter()->format($value, null));
    }

    public function testANullValueStaysNullWhateverTheFormat(): void
    {
        self::assertNull(new ColumnFormatter()->format(null, ColumnFormat::number()));
    }

    public function testNumberDelegatesToTheBoundFormatter(): void
    {
        $numbers = $this->numbers();
        $formatter = new ColumnFormatter($numbers);

        self::assertSame('1234.5', $formatter->format(1234.5, ColumnFormat::number(1)));
    }

    public function testMoneyDelegatesWithItsCurrency(): void
    {
        $formatter = new ColumnFormatter($this->numbers());

        self::assertSame('100.00 CHF', $formatter->format(100, ColumnFormat::money('CHF')));
    }

    public function testPercentDelegatesWithItsDecimals(): void
    {
        $formatter = new ColumnFormatter($this->numbers());

        self::assertSame('42.0%', $formatter->format(42, ColumnFormat::percent(1)));
    }

    public function testADateIsFormattedWithTheConfiguredPattern(): void
    {
        $formatter = new ColumnFormatter(dateFormat: 'Y/m/d');

        self::assertSame('2026/01/15', $formatter->format(new \DateTimeImmutable('2026-01-15 14:30'), ColumnFormat::date()));
    }

    /**
     * ⚠️ The case that actually matters in production: {@see \Jul6Art\DataflowBundle\Report\ReportRunner}
     * hydrates with `HYDRATE_SCALAR`, and a Doctrine date column comes back as its ISO STRING, not a
     * `DateTimeImmutable` — verified empirically, not assumed. A formatter that only accepted the
     * object would silently do nothing on the one pipeline it exists for.
     */
    public function testAnIsoStringDateIsParsedAndReformatted(): void
    {
        $formatter = new ColumnFormatter(dateFormat: 'd/m/Y');

        self::assertSame('15/01/2026', $formatter->format('2026-01-15', ColumnFormat::date()));
    }

    public function testADateTimeIsFormattedWithItsOwnConfiguredPattern(): void
    {
        $formatter = new ColumnFormatter(dateTimeFormat: 'Y/m/d H:i');

        self::assertSame('2026/01/15 14:30', $formatter->format(new \DateTimeImmutable('2026-01-15 14:30'), ColumnFormat::dateTime()));
    }

    /**
     * ⚠️ A column asking for a date but holding something else — a string already, a null the
     * `null` guard above did not catch because this is testing the KIND branch specifically — is
     * left alone rather than made to look like a date it is not.
     */
    public function testADateFormatOnANonDateValueIsLeftAlone(): void
    {
        self::assertSame('not-a-date', new ColumnFormatter()->format('not-a-date', ColumnFormat::date()));
    }

    /**
     * ⚠️ **A stored date-time is shown in the application's time zone** (1.22): Doctrine writes in the process's zone
     * (UTC in a container), and a report showed 19:52 for an item a user in Luxembourg created at 20:52 — while every
     * other screen of the application said 20:52.
     */
    public function testADateTimeIsShownInTheDisplayTimezone(): void
    {
        $formatter = new ColumnFormatter(displayTimezone: 'Europe/Luxembourg', storageTimezone: 'UTC');

        self::assertSame('05/12/2026 20:52', $formatter->format('2026-12-05 19:52:53', ColumnFormat::dateTime()));
        self::assertSame('05/12/2026 20:52', $formatter->format(new \DateTimeImmutable('2026-12-05 19:52:53', new \DateTimeZone('UTC')), ColumnFormat::dateTime()));
    }

    /** A date-time shown as a date takes its date in the display zone: 23:30 UTC is already tomorrow in Luxembourg. */
    public function testADateTimeShownAsADateTakesTheDateOfTheDisplayTimezone(): void
    {
        $formatter = new ColumnFormatter(displayTimezone: 'Europe/Luxembourg', storageTimezone: 'UTC');

        self::assertSame('06/12/2026', $formatter->format('2026-12-05 23:30:00', ColumnFormat::date()));
    }

    /** ⚠️ A `date` column has no time of day: it is the same day everywhere, and never moves — even far west of UTC. */
    public function testADateWithoutATimeOfDayNeverShifts(): void
    {
        $formatter = new ColumnFormatter(displayTimezone: 'Pacific/Honolulu', storageTimezone: 'UTC');

        self::assertSame('05/12/2026', $formatter->format('2026-12-05', ColumnFormat::date()));
        self::assertSame('05/12/2026', $formatter->format(new \DateTimeImmutable('2026-12-05', new \DateTimeZone('UTC')), ColumnFormat::date()), 'Nor as an object at midnight.');
    }

    /** A zone PHP does not know is refused where it is used — once the container resolved it (1.22.1). */
    public function testAnUnknownDisplayTimezoneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('"Europe/Atlantis"');

        new ColumnFormatter(displayTimezone: 'Europe/Atlantis');
    }

    /** Without a display zone, nothing changes: what a report produced before 1.22, it still produces. */
    public function testWithoutADisplayTimezoneNothingShifts(): void
    {
        self::assertSame('05/12/2026 19:52', new ColumnFormatter(storageTimezone: 'UTC')->format('2026-12-05 19:52:53', ColumnFormat::dateTime()));
    }

    /** ⚠️ An amount stored in minor units (cents) is divided before it is formatted: 1234500 cents are 12345.00. */
    public function testADivisorTurnsMinorUnitsIntoTheAmount(): void
    {
        $formatter = new ColumnFormatter($this->numbers());

        self::assertSame('12345.00', $formatter->format(1234500, ColumnFormat::number(2, divisor: 100)));
        self::assertSame('12345.00 EUR', $formatter->format('1234500', ColumnFormat::money('EUR', 2, divisor: 100)));
        self::assertSame('1234500.00', $formatter->format(1234500, ColumnFormat::number(2)), 'No divisor, no division.');
    }

    private function numbers(): NumberFormatterInterface
    {
        return new class implements NumberFormatterInterface {
            #[\Override]
            public function format(int|float|string|null $value, ?int $decimals = null): string
            {
                return number_format((float) $value, $decimals ?? 2, '.', '');
            }

            #[\Override]
            public function formatMoney(int|float|string|null $value, string $currency, ?int $decimals = null): string
            {
                return $this->format($value, $decimals ?? 2).' '.$currency;
            }

            #[\Override]
            public function formatPercent(int|float|string|null $value, int $decimals = 0): string
            {
                return $this->format($value, $decimals).'%';
            }
        };
    }
}
