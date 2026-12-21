<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Report\Filter;

/**
 * A date as a person types it in a filter: a PERIOD, or a PATTERN.
 *
 * ## A period
 *
 * Every complete or partial date is the span of time it names, `[start, end)`: `1984` is the year,
 * `1984-10` the month, `1984-10-01` the day, `1984-10-01 13:45` the minute. A filter compares
 * against the span, which is what a person means: `= 1984-10` is October, `<= 1984-10-31` keeps the
 * evening of the 31st on a datetime column, `> 1984-10-15` starts on the 16th. Written day first as
 * well (`01/10/1984`, `1.10.1984`, `10/1984`), and relative to today (`today`, `hier`, `-7d`,
 * `+1 mois`), so that a saved report runs on the day it is opened. An ISO instant with its zone
 * (`2026-05-21T22:00:00.000Z`, what a datatable sends an export) is read exactly.
 *
 * ## A pattern
 *
 * A date with a wildcard (`%`, `*`, `_`, `?`, `x`) in a place a period cannot express: `%-07-29` or
 * `--07-29` or `29/07` is every 29th of July — the birthdays of a list of people —, `1984-%-29`
 * every 29th of 1984. A wildcard at the END is still a period: `1984-10-%` is October 1984.
 *
 * ⚠️ **Unreadable is `null`, never a guess.** `194-10-30` (a year lost a digit) used to reach the
 * database, which refused the cast (-11106, a 500 in production) or, on a lenient engine, read it as
 * the year 194 and returned nothing. A year has four digits here, and a date has to exist.
 */
final readonly class DateCriterion
{
    /**
     * @var array<string, int> a word for a day, and its distance from today
     */
    private const array DAYS = [
        'today' => 0, "aujourd'hui" => 0, 'aujourdhui' => 0, 'auj' => 0, 'heute' => 0, 'haut' => 0, 'hoje' => 0,
        'yesterday' => -1, 'hier' => -1, 'gestern' => -1, 'gëschter' => -1, 'ontem' => -1,
        'tomorrow' => 1, 'demain' => 1, 'morgen' => 1, 'muer' => 1, 'amanhã' => 1, 'amanha' => 1,
    ];

    /**
     * @var array<string, 'day'|'week'|'month'|'year'> a unit of `-7d`, `+2 semaines`, `-1 an`
     */
    private const array UNITS = [
        'd' => 'day', 'j' => 'day', 't' => 'day', 'day' => 'day', 'days' => 'day', 'jour' => 'day', 'jours' => 'day',
        'tag' => 'day', 'tage' => 'day', 'dag' => 'day', 'deeg' => 'day', 'dia' => 'day', 'dias' => 'day',
        'w' => 'week', 's' => 'week', 'week' => 'week', 'weeks' => 'week', 'sem' => 'week', 'semaine' => 'week',
        'semaines' => 'week', 'woche' => 'week', 'wochen' => 'week', 'woch' => 'week', 'semana' => 'week', 'semanas' => 'week',
        'm' => 'month', 'mo' => 'month', 'month' => 'month', 'months' => 'month', 'mois' => 'month', 'monat' => 'month',
        'monate' => 'month', 'mount' => 'month', 'méint' => 'month', 'mes' => 'month', 'meses' => 'month',
        'y' => 'year', 'a' => 'year', 'year' => 'year', 'years' => 'year', 'an' => 'year', 'ans' => 'year',
        'année' => 'year', 'années' => 'year', 'annee' => 'year', 'annees' => 'year', 'jahr' => 'year', 'jahre' => 'year',
        'joer' => 'year', 'ano' => 'year', 'anos' => 'year',
    ];

    private const string WILDCARD = '/^[%*_?x]+$/';

    private function __construct(
        /** The first instant of the period; null for a pattern. */
        public ?\DateTimeImmutable $start,
        /** The first instant AFTER the period; null for a pattern, or for a time of day that runs past midnight. */
        public ?\DateTimeImmutable $end,
        public ?int $year = null,
        public ?int $month = null,
        public ?int $day = null,
    ) {
    }

    /**
     * @param \DateTimeImmutable $now today, for a relative value; its timezone is the period's
     */
    public static function parse(string $typed, \DateTimeImmutable $now): ?self
    {
        $value = \preg_replace('/\s+/u', ' ', \str_replace('’', "'", \mb_strtolower(\trim($typed))));

        if (null === $value || '' === $value) {
            return null;
        }

        $today = $now->setTime(0, 0);

        if (isset(self::DAYS[$value])) {
            return self::day($today->modify(\sprintf('%+d days', self::DAYS[$value])));
        }

        if (1 === \preg_match('/^([+-]) ?(\d{1,4}) ?(\p{L}+\.?)$/u', $value, $offset)) {
            $unit = self::UNITS[\rtrim($offset[3], '.')] ?? null;

            return null === $unit ? null : self::day(self::shift($today, ('-' === $offset[1] ? -1 : 1) * (int) $offset[2], $unit));
        }

        return self::instant($value, $now) ?? self::date($value, $now);
    }

    /**
     * A time of day, `13:45` or `13h45` or `13:45:10`, as the minute or the second it names.
     */
    public static function parseTime(string $typed, \DateTimeImmutable $now): ?self
    {
        if (1 !== \preg_match('/^(\d{1,2})[:h](\d{2})(?::(\d{2}))?$/', \mb_strtolower(\trim($typed)), $time)) {
            return null;
        }

        [$hour, $minute, $second] = [(int) $time[1], (int) $time[2], (int) ($time[3] ?? 0)];

        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $start = $now->setDate(1970, 1, 1)->setTime($hour, $minute, $second);
        $end = $start->modify(isset($time[3]) ? '+1 second' : '+1 minute');

        // ⚠️ 23:59 runs to midnight, which a time column reads as 00:00 — the START of the day. An
        // upper bound there would keep nothing, so the period stays open at the end.
        return new self($start, '1970-01-01' === $end->format('Y-m-d') ? $end : null);
    }

    public function isPattern(): bool
    {
        return !$this->start instanceof \DateTimeImmutable;
    }

    /**
     * The same period on a column that holds days only: a minute widens to its day, or the range
     * `[13:45, 13:46)` would hold no date at all.
     */
    public function toDays(): self
    {
        if (!$this->start instanceof \DateTimeImmutable || !$this->end instanceof \DateTimeImmutable) {
            return $this;
        }

        $end = $this->end->setTime(0, 0);

        return new self($this->start->setTime(0, 0), $end == $this->end ? $end : $end->modify('+1 day'));
    }

    /**
     * An ISO 8601 instant WITH its zone (`2026-05-21T22:00:00.000Z`, `…+02:00`), read exactly and
     * moved into the zone of `$now`: the span is its last written unit, a minute, a second or a
     * millisecond.
     *
     * ⚠️ What a datatable's range filter sends an export for a datetime column — the local day's
     * bounds in UTC —, so `before` (`…T21:59:59.999Z`) ends exactly at local midnight.
     */
    private static function instant(string $value, \DateTimeImmutable $now): ?self
    {
        if (1 !== \preg_match('/^\d{4}-\d{2}-\d{2}t\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(z|[+-]\d{2}:?\d{2})$/', $value, $match)) {
            return null;
        }

        try {
            $start = new \DateTimeImmutable(\strtoupper($value))->setTimezone($now->getTimezone());
        } catch (\Exception) {
            return null;
        }

        $unit = match (true) {
            '' !== ($match[2] ?? '') => '+1 millisecond',
            '' !== ($match[1] ?? '') => '+1 second',
            default => '+1 minute',
        };

        return new self($start, $start->modify($unit));
    }

    private static function date(string $value, \DateTimeImmutable $now): ?self
    {
        $token = '([0-9]{1,4}|[%*_?x]+)';

        if (1 !== \preg_match('/^(--)?'.$token.'(?:([-\/.])'.$token.'(?:\3'.$token.')?)?(?:[ t](\d{1,2})[:h](\d{2})(?::(\d{2}))?)?$/', $value, $match)) {
            return null;
        }

        $parts = self::parts($match);

        if (null === $parts) {
            return null;
        }

        [$year, $month, $day] = $parts;
        $time = isset($match[6]) && '' !== $match[6] ? [(int) $match[6], (int) $match[7], '' !== ($match[8] ?? '') ? (int) $match[8] : null] : null;

        // A period: what is fixed is a prefix of year, month, day — the rest is left open.
        if (null !== $year && (null !== $month || null === $day)) {
            return self::period($now, $year, $month, $day, $time);
        }

        // A pattern: no time, and a day that exists in that month in SOME year (29 February does).
        if (null !== $time || (null !== $month && null !== $day && !\checkdate($month, $day, 2000))) {
            return null;
        }

        return new self(null, null, $year, $month, $day);
    }

    /**
     * Reads the date tokens in the order their shape gives away.
     *
     * - three: a four-digit FIRST is year-month-day (`1984-10-01`); a four-digit LAST is day-month-year
     *   (`01/10/1984`); otherwise dashes are ISO (`%-07-29`), slashes and dots day first (`29/07/%`);
     * - two: `1984-10` is a month, `10/1984` too; `07-29` and `--07-29` are month-day, `29/07` day-month;
     * - one: a year (`1984`), or a wildcard alone.
     *
     * @param array<int, string> $match
     *
     * @return array{int|null, int|null, int|null}|null year, month, day — null for a wildcard or an absent part
     */
    private static function parts(array $match): ?array
    {
        $tokens = \array_values(\array_filter([$match[2], $match[4] ?? '', $match[5] ?? ''], static fn (string $token): bool => '' !== $token));
        $dashed = '-' === ($match[3] ?? '-');
        $year = static fn (string $token): bool => 1 === \preg_match('/^\d{4}$/', $token);
        $wild = static fn (string $token): bool => 1 === \preg_match(self::WILDCARD, $token);

        $ordered = match (\count($tokens)) {
            3 => $year($tokens[0]) || (!$year($tokens[2]) && $dashed) ? $tokens : [$tokens[2], $tokens[1], $tokens[0]],
            2 => match (true) {
                '--' === $match[1] => ['%', $tokens[0], $tokens[1]],
                $year($tokens[0]) || ($dashed && $wild($tokens[0])) => [$tokens[0], $tokens[1], '%'],
                $year($tokens[1]) => [$tokens[1], $tokens[0], '%'],
                $dashed => ['%', $tokens[0], $tokens[1]],
                default => ['%', $tokens[1], $tokens[0]],
            },
            default => [$tokens[0], '%', '%'],
        };

        if ('--' === $match[1] && 2 !== \count($tokens)) {
            return null;
        }

        $read = [];

        foreach ([[1000, 9999, 4], [1, 12, 2], [1, 31, 2]] as $index => [$min, $max, $digits]) {
            $token = $ordered[$index];

            if ($wild($token)) {
                $read[] = null;

                continue;
            }

            // ⚠️ The year is four digits or it is unreadable: `194` is a typo, not the year 194.
            if (4 === $digits ? !$year($token) : \strlen($token) > $digits) {
                return null;
            }

            $number = (int) $token;

            if ($number < $min || $number > $max) {
                return null;
            }

            $read[] = $number;
        }

        return [$read[0], $read[1], $read[2]];
    }

    /**
     * @param array{int, int, int|null}|null $time
     */
    private static function period(\DateTimeImmutable $now, int $year, ?int $month, ?int $day, ?array $time): ?self
    {
        if (null === $month) {
            $start = $now->setDate($year, 1, 1)->setTime(0, 0);

            return null === $time ? new self($start, $start->modify('+1 year')) : null;
        }

        if (null === $day) {
            $start = $now->setDate($year, $month, 1)->setTime(0, 0);

            return null === $time ? new self($start, $start->modify('+1 month')) : null;
        }

        if (!\checkdate($month, $day, $year)) {
            return null;
        }

        if (null === $time) {
            return self::day($now->setDate($year, $month, $day));
        }

        [$hour, $minute, $second] = $time;

        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $start = $now->setDate($year, $month, $day)->setTime($hour, $minute, $second ?? 0);

        return new self($start, $start->modify(null === $second ? '+1 minute' : '+1 second'));
    }

    private static function day(\DateTimeImmutable $day): self
    {
        $start = $day->setTime(0, 0);

        return new self($start, $start->modify('+1 day'));
    }

    /**
     * ⚠️ A month or a year from the 31st lands on the last day of the target month, not past it:
     * PHP's `modify('-1 month')` reads 31 December as 31 November, which is 1 December.
     *
     * @param 'day'|'week'|'month'|'year' $unit
     */
    private static function shift(\DateTimeImmutable $today, int $count, string $unit): \DateTimeImmutable
    {
        if ('day' === $unit || 'week' === $unit) {
            return $today->modify(\sprintf('%+d days', 'week' === $unit ? 7 * $count : $count));
        }

        $months = 'year' === $unit ? 12 * $count : $count;
        $first = $today->modify('first day of this month')->modify(\sprintf('%+d months', $months));

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), \min((int) $today->format('j'), (int) $first->format('t')));
    }
}
