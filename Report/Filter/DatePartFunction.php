<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Report\Filter;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\QueryException;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * `DATAFLOW_DATE_PART('month', alias.field)`: the year, the month or the day of a date, as an integer.
 *
 * ## Why a function of its own
 *
 * ⚠️ DQL has no date part, and the engines spell it four ways: `EXTRACT(MONTH FROM x)` (MariaDB,
 * MySQL, PostgreSQL, Oracle), `MONTH(x)` (Informix, DB2), `DATEPART(month, x)` (SQL Server),
 * `STRFTIME('%m', x)` (SQLite). A pattern filter — every 29th of July, whatever the year — has no
 * other way to the query: no range of dates says « any year ».
 *
 * It is registered on the entity manager the query runs on, the first time a pattern needs it
 * ({@see FilterCompiler}), rather than in the application's Doctrine configuration: an application
 * with several entity managers would have to name it on each, and forgetting one would fail a
 * report at parse time.
 */
final class DatePartFunction extends FunctionNode
{
    public const string NAME = 'DATAFLOW_DATE_PART';

    private const array PARTS = ['year' => '%Y', 'month' => '%m', 'day' => '%d'];

    private string $part = 'year';

    private Node|string $date = '';

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $parser->match(TokenType::T_STRING);

        $part = \strtolower((string) $parser->getLexer()->token?->value);

        if (!isset(self::PARTS[$part])) {
            throw QueryException::syntaxError(\sprintf('%s() takes year, month or day, not "%s".', self::NAME, $part));
        }

        $this->part = $part;
        $parser->match(TokenType::T_COMMA);
        $this->date = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        $date = $sqlWalker->walkArithmeticPrimary($this->date);
        $platform = $sqlWalker->getConnection()->getDatabasePlatform();
        $part = \strtoupper($this->part);

        return match (true) {
            $platform instanceof SQLitePlatform => \sprintf("CAST(STRFTIME('%s', %s) AS INTEGER)", self::PARTS[$this->part], $date),
            $platform instanceof PostgreSQLPlatform => \sprintf('CAST(EXTRACT(%s FROM %s) AS INTEGER)', $part, $date),
            $platform instanceof AbstractMySQLPlatform, $platform instanceof OraclePlatform => \sprintf('EXTRACT(%s FROM %s)', $part, $date),
            $platform instanceof SQLServerPlatform => \sprintf('DATEPART(%s, %s)', $this->part, $date),
            default => \sprintf('%s(%s)', $part, $date),
        };
    }
}
