<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Jul6Art\AclBundle\Contract\AclUserInterface;
use Jul6Art\AclBundle\Security\PermissionDecisionService;
use Jul6Art\CoreBundle\Test\ClockTestTrait;
use Jul6Art\DataflowBundle\Report\Catalog\EntityCatalog;
use Jul6Art\DataflowBundle\Report\Catalog\FieldCatalog;
use Jul6Art\DataflowBundle\Report\Catalog\ReportableEntity;
use Jul6Art\DataflowBundle\Report\Catalog\ReportableEntityProviderInterface;
use Jul6Art\DataflowBundle\Report\Filter\DatePartFunction;
use Jul6Art\DataflowBundle\Report\Filter\FilterCompiler;
use Jul6Art\DataflowBundle\Report\Filter\InvalidFilterValueException;
use Jul6Art\DataflowBundle\Report\ReportRunner;
use Jul6Art\DataflowBundle\Report\Spec\FilterOperator;
use Jul6Art\DataflowBundle\Report\Spec\ReportColumn;
use Jul6Art\DataflowBundle\Report\Spec\ReportFilter;
use Jul6Art\DataflowBundle\Report\Spec\ReportSpec;
use Jul6Art\DataflowBundle\Tests\Fixtures\Entity\Customer;
use Jul6Art\DataflowBundle\Tests\Fixtures\Entity\Invoice;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every filter a person can write, against a real database.
 *
 * ## The reports this exists for (2026-12-21)
 *
 * ⚠️ A filter's value reached the query as typed. On a date: `contains 1984-10-%` was refused by a
 * strictly typed database (« Routine (lower) ambiguous »), `equals %-07-29` failed the cast
 * (-11106) and answered 500 in production, `between 1984-10-01 and 194-10-30` did the same on its
 * typo — and a lenient database answered all three with no row at all, which is worse. On a number,
 * `12,5` failed or matched 12. On a text, `%` and `_` typed by the person were read as SQL
 * wildcards half by accident.
 *
 * Four invoices, chosen so that each filter below has rows to keep and rows to drop.
 */
#[CoversClass(FilterCompiler::class)]
#[CoversClass(DatePartFunction::class)]
#[CoversClass(InvalidFilterValueException::class)]
final class ReportFilterTest extends AbstractFunctionalTestCase
{
    use ClockTestTrait;

    private ?EntityManagerInterface $entityManager = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::freezeClock('2026-12-21 15:30:00');
    }

    /**
     * @return iterable<string, array{non-empty-string, FilterOperator, mixed, mixed, list<string>}>
     */
    public static function filters(): iterable
    {
        // A date column.
        yield 'a date contains a month, written as a pattern' => ['issuedAt', FilterOperator::Contains, '1984-10-%', null, ['A', 'C']];
        yield 'a date equals a month' => ['issuedAt', FilterOperator::Equals, '1984-10', null, ['A', 'C']];
        yield 'a date equals a day and a month of any year' => ['issuedAt', FilterOperator::Equals, '%-07-29', null, ['B']];
        yield 'a date contains a day and a month, day first' => ['issuedAt', FilterOperator::Contains, '29/07', null, ['B']];
        yield 'a date equals a day written day first' => ['issuedAt', FilterOperator::Equals, '15/10/1984', null, ['A']];
        yield 'a date after a day' => ['issuedAt', FilterOperator::GreaterThan, '1984-10-15', null, ['B', 'C', 'D']];
        yield 'a date from a day' => ['issuedAt', FilterOperator::GreaterThanOrEqual, '1984-10-15', null, ['A', 'B', 'C', 'D']];
        yield 'a date before a month' => ['issuedAt', FilterOperator::LessThan, '1984-11', null, ['A', 'C']];
        yield 'a date up to a month, the whole month' => ['issuedAt', FilterOperator::LessThanOrEqual, '1984-10', null, ['A', 'C']];
        yield 'a date between two days, both included' => ['issuedAt', FilterOperator::Between, '1984-10-15', '1984-10-31', ['A', 'C']];
        yield 'a date between bounds typed the wrong way round' => ['issuedAt', FilterOperator::Between, '1990', '1984', ['A', 'B', 'C']];
        yield 'a date between a day and nothing' => ['issuedAt', FilterOperator::Between, '1990-01-01', '', ['B', 'D']];
        yield 'a date different from a month, empty ones kept' => ['issuedAt', FilterOperator::NotEquals, '1984-10', null, ['B', 'D']];
        yield 'a date in a list of days' => ['issuedAt', FilterOperator::In, '1984-10-15, 1990-07-29', null, ['A', 'B']];
        yield 'a date of today, by the clock' => ['issuedAt', FilterOperator::Equals, "aujourd'hui", null, ['D']];
        yield 'a date of the last seven days' => ['issuedAt', FilterOperator::GreaterThanOrEqual, '-7d', null, ['D']];
        // A datetime column: a day is the whole day, not its midnight.
        yield 'a datetime equals a day' => ['createdAt', FilterOperator::Equals, '1984-10-15', null, ['A']];
        yield 'a datetime after a day' => ['createdAt', FilterOperator::GreaterThan, '1984-10-15', null, ['B', 'C', 'D']];
        yield 'a datetime up to a day, that day included' => ['createdAt', FilterOperator::LessThanOrEqual, '1984-10-31', null, ['A', 'C']];
        yield 'a datetime equals a minute' => ['createdAt', FilterOperator::Equals, '1984-10-15 13:45', null, ['A']];
        yield 'a datetime of any 29th of July' => ['createdAt', FilterOperator::Equals, '%-07-29', null, ['B']];
        // A decimal column.
        yield 'a decimal with a comma' => ['total', FilterOperator::Equals, '12,5', null, ['A']];
        yield 'a decimal with thousands' => ['total', FilterOperator::GreaterThan, '1 000', null, ['C']];
        yield 'a decimal between bounds the wrong way round' => ['total', FilterOperator::Between, '20', '3', ['A', 'B']];
        yield 'a decimal "contains" reads as an equality' => ['total', FilterOperator::Contains, '3', null, ['B']];
        // A boolean column.
        yield 'a boolean in French' => ['paid', FilterOperator::Equals, 'oui', null, ['A']];
        yield 'a boolean, the other way' => ['paid', FilterOperator::NotEquals, 'vrai', null, ['B', 'C', 'D']];
        // A string column.
        yield 'a string contains, wildcards typed by the person' => ['number', FilterOperator::Contains, '%nv-b%', null, ['B']];
        yield 'a string starts with' => ['number', FilterOperator::StartsWith, 'inv-', null, ['A', 'B', 'C', 'D']];
        yield 'a string ends with' => ['number', FilterOperator::EndsWith, '-c', null, ['C']];
        yield 'a string with a star' => ['number', FilterOperator::Contains, 'i*-d', null, ['D']];
        // A long text column: `_` is a letter, `%` and `*` glue two pieces, and "contains" never anchors.
        yield 'a text contains an underscore, read as a letter' => ['memo', FilterOperator::Contains, 'code_a1', null, ['A']];
        yield 'a text contains two pieces glued by a wildcard' => ['memo', FilterOperator::Contains, 'paid%50', null, ['A']];
        yield 'a text contains a piece followed by a wildcard' => ['memo', FilterOperator::Contains, '50%', null, ['A']];
        yield 'a text does not contain, empty ones kept' => ['memo', FilterOperator::NotContains, 'code', null, ['B', 'C']];
        yield 'a text is empty: null or blank' => ['memo', FilterOperator::IsNull, null, null, ['B', 'C']];
        yield 'a text is not empty' => ['memo', FilterOperator::IsNotNull, null, null, ['A', 'D']];
        // Across a relation.
        yield 'a relation different from a value, orphans kept' => ['customer.name', FilterOperator::NotEquals, 'Client A', null, ['B', 'C', 'D']];
        // A filter left empty on the screen narrows nothing.
        yield 'an empty value narrows nothing' => ['issuedAt', FilterOperator::Equals, '', null, ['A', 'B', 'C', 'D']];
        yield 'an empty list narrows nothing' => ['total', FilterOperator::In, [], null, ['A', 'B', 'C', 'D']];
    }

    /**
     * @param non-empty-string $path
     * @param list<string>     $expected the invoice letters the filter keeps
     */
    #[DataProvider('filters')]
    public function testAFilter(string $path, FilterOperator $operator, mixed $value, mixed $secondValue, array $expected): void
    {
        $this->seed();

        self::assertSame($expected, $this->numbers(new ReportFilter($path, $operator, $value, $secondValue)));
    }

    /**
     * The other filter on the same column: an AND of two bounds, the shape a person builds when
     * the screen offers no between.
     */
    public function testTwoFiltersOnTheSameDate(): void
    {
        $this->seed();

        self::assertSame(['A', 'C'], $this->numbers(
            new ReportFilter('issuedAt', FilterOperator::GreaterThan, '1984-10-01'),
            new ReportFilter('issuedAt', FilterOperator::LessThan, '1984-11-01'),
        ));
    }

    /**
     * @return iterable<string, array{non-empty-string, FilterOperator, mixed, mixed}>
     */
    public static function refusals(): iterable
    {
        yield 'a three-digit year' => ['issuedAt', FilterOperator::Between, '1984-10-01', '194-10-30'];
        yield 'a date that is no date' => ['issuedAt', FilterOperator::Equals, 'yesterday-ish', null];
        yield 'a pattern compared' => ['issuedAt', FilterOperator::GreaterThan, '%-07-29', null];
        yield 'a number that is no number' => ['total', FilterOperator::Equals, 'twelve', null];
        yield 'a boolean that is no boolean' => ['paid', FilterOperator::Equals, 'maybe', null];
        yield 'a boolean compared' => ['paid', FilterOperator::GreaterThan, '1', null];
        yield 'a number that starts with' => ['total', FilterOperator::StartsWith, '1', null];
    }

    /**
     * ⚠️ Refused before the query, with the field and the value named — not left to the database,
     * which answers 500 on a strict engine and an empty report on a lenient one. Caught as a
     * `\DomainException`, as every caller already catches the runner's refusals to answer 4xx.
     *
     * @param non-empty-string $path
     */
    #[DataProvider('refusals')]
    public function testAnUnreadableValueIsRefusedBeforeTheQuery(string $path, FilterOperator $operator, mixed $value, mixed $secondValue): void
    {
        $this->seed();

        try {
            $this->numbers(new ReportFilter($path, $operator, $value, $secondValue));
            self::fail('The filter should have been refused.');
        } catch (\DomainException $refusal) {
            self::assertInstanceOf(InvalidFilterValueException::class, $refusal);
            self::assertSame($path, $refusal->path);
        }
    }

    /**
     * @return list<string> the letters of the invoices the filters keep, in order
     */
    private function numbers(ReportFilter ...$filters): array
    {
        $spec = new ReportSpec(Invoice::class, [new ReportColumn('number', 'Number', 'asc')], array_values($filters));

        return array_map(
            static fn (array $row): string => substr((string) $row['number'], 4),
            iterator_to_array($this->runner()->run($spec, $this->actor())->rows(), false),
        );
    }

    private function seed(): void
    {
        $entityManager = $this->entityManager();
        new SchemaTool($entityManager)->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $client = new Customer();
        $client->name = 'Client A';
        $entityManager->persist($client);

        $rows = [
            ['A', '12.50', '1984-10-15', '1984-10-15 13:45:00', true, 'Paid by code_A1, 50% upfront', $client],
            ['B', '3.00', '1990-07-29', '1990-07-29 08:00:00', false, null, null],
            ['C', '1234.56', '1984-10-31', '1984-10-31 23:59:59', false, '', null],
            ['D', '0.00', '2026-12-21', '2026-12-21 09:00:00', false, 'codeXA1', null],
        ];

        foreach ($rows as [$letter, $total, $issuedAt, $createdAt, $paid, $memo, $customer]) {
            $invoice = new Invoice();
            $invoice->number = 'INV-'.$letter;
            $invoice->total = $total;
            $invoice->issuedAt = new \DateTimeImmutable($issuedAt);
            $invoice->createdAt = new \DateTimeImmutable($createdAt);
            $invoice->paid = $paid;
            $invoice->memo = $memo;
            $invoice->customer = $customer;
            $entityManager->persist($invoice);
        }

        $entityManager->flush();
    }

    private function runner(): ReportRunner
    {
        $entityManager = $this->entityManager();

        $permissions = self::createStub(PermissionDecisionService::class);
        $permissions->method('isGranted')->willReturn(true);

        $entities = new EntityCatalog($permissions, null, [
            new class implements ReportableEntityProviderInterface {
                public function entities(): array
                {
                    return [Invoice::class => new ReportableEntity('invoice', 'invoice:read')];
                }
            },
        ]);

        return new ReportRunner($entityManager, $entities, new FieldCatalog($entityManager, $entities));
    }

    private function entityManager(): EntityManagerInterface
    {
        if ($this->entityManager instanceof EntityManagerInterface) {
            return $this->entityManager;
        }

        $entityManager = $this->boot(withOrm: true)->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $this->entityManager = $entityManager;
    }

    private function actor(): AclUserInterface
    {
        $actor = self::createStub(AclUserInterface::class);
        $actor->method('getId')->willReturn(1);
        $actor->method('isActive')->willReturn(true);
        $actor->method('isSuperAdmin')->willReturn(false);
        $actor->method('getRoles')->willReturn(['ROLE_USER']);

        return $actor;
    }
}
