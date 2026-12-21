<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Tests\Report\Filter;

use Jul6Art\DataflowBundle\Report\Filter\NumericValue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A number as a person types it, read before it reaches a numeric column.
 *
 * ⚠️ `12,5` went through as typed: Informix refused it (-11026), PostgreSQL too (« invalid input
 * syntax for type numeric »), and MariaDB read it as 12 and matched the wrong rows.
 */
#[CoversClass(NumericValue::class)]
final class NumericValueTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function decimals(): iterable
    {
        yield 'a decimal comma' => ['12,5', '12.5'];
        yield 'a decimal point' => ['12.5', '12.5'];
        yield 'French thousands' => ['1 234,56', '1234.56'];
        yield 'a no-break space' => ["1\u{202F}234,56", '1234.56'];
        yield 'German thousands' => ['1.234,56', '1234.56'];
        yield 'English thousands' => ['1,234.56', '1234.56'];
        yield 'Swiss thousands' => ["1'234.56", '1234.56'];
        yield 'several thousands groups' => ['1.234.567', '1234567'];
        yield 'a sign' => ['-3', '-3'];
        yield 'an integer' => [42, '42'];
        yield 'a float' => [2.5, '2.5'];
    }

    #[DataProvider('decimals')]
    public function testADecimal(mixed $typed, string $read): void
    {
        self::assertSame($read, NumericValue::decimal($typed));
    }

    public function testAnIntegerColumnTakesAWholeNumber(): void
    {
        self::assertSame(12, NumericValue::integer('12'));
        self::assertSame(12, NumericValue::integer('12,0'));
        self::assertSame(1234, NumericValue::integer('1 234'));
    }

    public function testAnIntegerColumnRefusesAFraction(): void
    {
        self::assertNull(NumericValue::integer('12,5'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadable(): iterable
    {
        yield 'words' => ['twelve'];
        yield 'two commas and a point' => ['1,2,3.4.5'];
        yield 'a unit' => ['12 kg'];
        yield 'nothing' => [''];
        yield 'a list' => [['1']];
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableNumberIsNull(mixed $typed): void
    {
        self::assertNull(NumericValue::decimal($typed));
    }
}
