<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Tests\Report\Filter;

use Jul6Art\DataflowBundle\Report\Filter\DateCriterion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a person types in a date filter, read as a period or as a pattern.
 *
 * ⚠️ The value used to reach the query as typed. `%-07-29` — every birthday of a 29th of July — was
 * bound against a DATE column: Informix refused the cast (-11106) and the report answered 500,
 * PostgreSQL refused it too, and MariaDB matched nothing without a word. `194-10-30`, a typo for a
 * year, did the same three things.
 */
#[CoversClass(DateCriterion::class)]
final class DateCriterionTest extends TestCase
{
    private const string NOW = '2026-12-21 15:30:00';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function periods(): iterable
    {
        yield 'a year' => ['1984', '1984-01-01 00:00:00', '1985-01-01 00:00:00'];
        yield 'a month' => ['1984-10', '1984-10-01 00:00:00', '1984-11-01 00:00:00'];
        yield 'a day' => ['1984-10-01', '1984-10-01 00:00:00', '1984-10-02 00:00:00'];
        yield 'a minute' => ['1984-10-01 13:45', '1984-10-01 13:45:00', '1984-10-01 13:46:00'];
        yield 'a second' => ['1984-10-01T13:45:10', '1984-10-01 13:45:10', '1984-10-01 13:45:11'];
        yield 'a day, written day first' => ['01/10/1984', '1984-10-01 00:00:00', '1984-10-02 00:00:00'];
        yield 'a day, with dots' => ['1.10.1984', '1984-10-01 00:00:00', '1984-10-02 00:00:00'];
        yield 'a month, written month first' => ['10/1984', '1984-10-01 00:00:00', '1984-11-01 00:00:00'];
        yield 'a trailing wildcard is a month' => ['1984-10-%', '1984-10-01 00:00:00', '1984-11-01 00:00:00'];
        yield 'two trailing wildcards are a year' => ['1984-*-*', '1984-01-01 00:00:00', '1985-01-01 00:00:00'];
        yield 'today' => ['today', '2026-12-21 00:00:00', '2026-12-22 00:00:00'];
        yield "aujourd'hui" => ["Aujourd'hui", '2026-12-21 00:00:00', '2026-12-22 00:00:00'];
        yield 'hier' => ['hier', '2026-12-20 00:00:00', '2026-12-21 00:00:00'];
        yield 'seven days ago' => ['-7d', '2026-12-14 00:00:00', '2026-12-15 00:00:00'];
        yield 'in a month, in French' => ['+1 mois', '2027-01-21 00:00:00', '2027-01-22 00:00:00'];
        yield 'two weeks ago, in French' => ['-2 semaines', '2026-12-07 00:00:00', '2026-12-08 00:00:00'];
        yield 'a year ago' => ['-1y', '2025-12-21 00:00:00', '2025-12-22 00:00:00'];
    }

    #[DataProvider('periods')]
    public function testAPeriod(string $typed, string $start, string $end): void
    {
        $criterion = DateCriterion::parse($typed, new \DateTimeImmutable(self::NOW));

        self::assertInstanceOf(DateCriterion::class, $criterion);
        self::assertFalse($criterion->isPattern());
        self::assertSame($start, $criterion->start?->format('Y-m-d H:i:s'));
        self::assertSame($end, $criterion->end?->format('Y-m-d H:i:s'));
    }

    /**
     * @return iterable<string, array{string, int|null, int|null, int|null}>
     */
    public static function patterns(): iterable
    {
        yield 'every 29th of July (the production report)' => ['%-07-29', null, 7, 29];
        yield 'the same, in ISO 8601' => ['--07-29', null, 7, 29];
        yield 'the same, day first' => ['29/07', null, 7, 29];
        yield 'the same, day first with a wildcard year' => ['29/07/*', null, 7, 29];
        yield 'every October' => ['%-10-%', null, 10, null];
        yield 'every 29th of 1984' => ['1984-%-29', 1984, null, 29];
        yield 'xx stands for a wildcard' => ['xxxx-07-xx', null, 7, null];
    }

    #[DataProvider('patterns')]
    public function testAPattern(string $typed, ?int $year, ?int $month, ?int $day): void
    {
        $criterion = DateCriterion::parse($typed, new \DateTimeImmutable(self::NOW));

        self::assertInstanceOf(DateCriterion::class, $criterion);
        self::assertTrue($criterion->isPattern());
        self::assertSame([$year, $month, $day], [$criterion->year, $criterion->month, $criterion->day]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadable(): iterable
    {
        yield 'a three-digit year (the typo of the report)' => ['194-10-30'];
        yield 'a thirteenth month' => ['1984-13-01'];
        yield 'a thirtieth of February' => ['1984-02-30'];
        yield 'words' => ['last summer'];
        yield 'a time on a pattern' => ['%-07-29 12:00'];
        yield 'an hour past 23' => ['1984-10-01 24:10'];
        yield 'nothing' => ['   '];
        yield 'an unknown unit' => ['-3 lunes'];
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableValueIsNull(string $typed): void
    {
        self::assertNull(DateCriterion::parse($typed, new \DateTimeImmutable(self::NOW)));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function instants(): iterable
    {
        // What datatable-bundle sends for a datetime column: the local day's bounds, in UTC.
        yield 'the start of a Paris day' => ['2026-05-21T22:00:00.000Z', '2026-05-22 00:00:00.000', '2026-05-22 00:00:00.001'];
        yield 'the end of a Paris day' => ['2026-05-22T21:59:59.999Z', '2026-05-22 23:59:59.999', '2026-05-23 00:00:00.000'];
        yield 'an offset' => ['2026-05-22T10:00:00+02:00', '2026-05-22 10:00:00.000', '2026-05-22 10:00:01.000'];
        yield 'a minute in UTC' => ['2026-05-22T08:15Z', '2026-05-22 10:15:00.000', '2026-05-22 10:16:00.000'];
    }

    /**
     * ⚠️ An ISO 8601 instant, with its zone, is the one value read EXACTLY rather than as a span: it
     * is what a datatable's range filter sends an export (`?createdAt[after]=…Z`), and refusing it
     * would fail every export of a filtered table.
     */
    #[DataProvider('instants')]
    public function testAnInstantIsReadInTheZoneOfNow(string $typed, string $start, string $end): void
    {
        $criterion = DateCriterion::parse($typed, new \DateTimeImmutable(self::NOW, new \DateTimeZone('Europe/Paris')));

        self::assertInstanceOf(DateCriterion::class, $criterion);
        self::assertSame($start, $criterion->start?->format('Y-m-d H:i:s.v'));
        self::assertSame($end, $criterion->end?->format('Y-m-d H:i:s.v'));
        self::assertSame('Europe/Paris', $criterion->start->getTimezone()->getName());
    }

    /**
     * A `date` column holds no time: a period shorter than a day widens to its day, or a minute
     * written on a date would be a range that holds no date at all.
     */
    public function testAPeriodWidensToTheDayOfADateColumn(): void
    {
        $criterion = DateCriterion::parse('1984-10-01 13:45', new \DateTimeImmutable(self::NOW));
        self::assertInstanceOf(DateCriterion::class, $criterion);
        $day = $criterion->toDays();

        self::assertSame('1984-10-01 00:00:00', $day->start?->format('Y-m-d H:i:s'));
        self::assertSame('1984-10-02 00:00:00', $day->end?->format('Y-m-d H:i:s'));
    }
}
