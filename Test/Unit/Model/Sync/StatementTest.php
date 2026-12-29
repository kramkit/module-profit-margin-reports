<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync;

use DateTimeImmutable;
use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StatementTest extends TestCase
{
    public function testParsesExampleAndPreservesExactSignedDecimals(): void
    {
        $model = new Statement($this->createStub(Journal::class));
        $example = file_get_contents(dirname(__DIR__, 4) . '/examples/statement.csv');
        self::assertSame([
            '2026-01-15' => ['EUR' => '3.750000', 'USD' => '2.350000'],
            '2026-01-16' => ['EUR' => '-0.125000'],
        ], $model->parse($example));
        self::assertSame(
            ['2024-02-29' => ['USD' => '0.000001', 'EUR' => '0.000000']],
            $model->parse("\xEF\xBB\xBFday,currency,amount\r\n"
                . '"2024-02-29","USD","+0.000001"' . "\r\n2024-02-29,EUR,-0.0")
        );
    }

    #[DataProvider('invalidCsv')]
    public function testRejectsInvalidCsv(string $csv): void
    {
        $model = new Statement($this->createStub(Journal::class));
        $this->expectException(InvalidArgumentException::class);
        $model->parse($csv);
    }

    public static function invalidCsv(): array
    {
        $header = "day,currency,amount\n";
        $row = '2026-12-01,USD,0';
        $dates = [];
        $day = new DateTimeImmutable('2026-01-01', new \DateTimeZone('UTC'));
        for ($index = 0; $index <= Statement::MAX_DAYS; $index++) {
            $dates[] = $day->modify('+' . $index . ' day')->format('Y-m-d') . ',USD,0';
        }
        return [
            'empty' => [''],
            'wrong header' => ["currency,day,amount\nUSD,2026-12-01,1"],
            'header only' => [$header],
            'duplicate' => [$header . $row . "\n" . $row],
            'date' => [$header . '2026-02-29,USD,0'],
            'lowercase' => [$header . '2026-12-01,usd,0'],
            'unknown currency' => [$header . '2026-12-01,ZZZ,0'],
            'fractional limit' => [$header . '2026-12-01,USD,0.0000001'],
            'integer limit' => [$header . '2026-12-01,USD,1000000000000000'],
            'exponent' => [$header . '2026-12-01,USD,1e-6'],
            'space' => [$header . '2026-12-01,USD, 0'],
            'extra column' => [$header . $row . ',extra'],
            'blank row' => [$header . "\n" . $row],
            'bad quoting' => [$header . '2026-12-01,USD,"0'],
            'quoted multiline' => [$header . "2026-12-01,USD,\"0\n0\""],
            'byte limit' => [$header . str_repeat('x', Statement::MAX_BYTES)],
            'record limit' => [$header . str_repeat($row . "\n", Statement::MAX_ROWS + 1)],
            'day limit' => [$header . implode("\n", $dates)],
        ];
    }

    public function testComparesAllThreeVariancesAndPreservesMissingEvidence(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::once())->method('dayTotals')->with(3, 'stripe', ['2026-12-01'])
            ->willReturn(['2026-12-01' => [
                'state' => 'complete',
                'held_count' => '0',
                'totals' => [
                    'USD' => ['observed' => '1.000001', 'posted' => '1.0000'],
                    'EUR' => ['observed' => '-2.000000', 'posted' => '-1.9000'],
                    'GBP' => ['observed' => '0.000000', 'posted' => '0.0000'],
                ],
            ]]);
        $model = new Statement($journal);
        $statement = $model->parse("day,currency,amount\n2026-12-01,USD,0.999999\n2026-12-01,CAD,0"
            . "\n2026-12-01,EUR,-2.050000\n");
        $result = $model->compare(3, 'stripe', $statement);
        self::assertSame('review', $result['state']);
        self::assertSame('review', $result['days'][0]['state']);
        $rows = array_column($result['days'][0]['currencies'], null, 'currency');
        self::assertSame([
            'currency' => 'USD',
            'statement' => '0.999999',
            'observed' => '1.000001',
            'posted' => '1.000000',
            'statement_observed_variance' => '-0.000002',
            'observed_posted_variance' => '0.000001',
            'statement_posted_variance' => '-0.000001',
            'issues' => ['amount_variance'],
        ], $rows['USD']);
        self::assertSame('-0.050000', $rows['EUR']['statement_observed_variance']);
        self::assertSame('-0.100000', $rows['EUR']['observed_posted_variance']);
        self::assertSame('-0.150000', $rows['EUR']['statement_posted_variance']);
        self::assertNull($rows['GBP']['statement']);
        self::assertSame('0.000000', $rows['GBP']['observed']);
        self::assertSame('0.000000', $rows['GBP']['posted']);
        self::assertSame('0.000000', $rows['GBP']['observed_posted_variance']);
        self::assertNull($rows['GBP']['statement_observed_variance']);
        self::assertNull($rows['GBP']['statement_posted_variance']);
        self::assertSame(['statement_currency_missing'], $rows['GBP']['issues']);
        self::assertSame('0.000000', $rows['CAD']['statement']);
        self::assertNull($rows['CAD']['observed']);
        self::assertNull($rows['CAD']['posted']);
        self::assertNull($rows['CAD']['statement_observed_variance']);
        self::assertNull($rows['CAD']['observed_posted_variance']);
        self::assertNull($rows['CAD']['statement_posted_variance']);
        self::assertSame(['journal_currency_missing'], $rows['CAD']['issues']);
    }

    public function testFailedHeldAndUnknownDaysCannotBalance(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::never())->method('status');
        $totals = ['totals' => ['EUR' => ['observed' => '-1.000000', 'posted' => '-1.0000']]];
        $journal->expects(self::once())->method('dayTotals')
            ->with(2, 'easypost', ['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'])
            ->willReturn([
                '2026-12-01' => ['state' => 'complete', 'held_count' => 0] + $totals,
                '2026-12-02' => ['state' => 'review', 'held_count' => 1] + $totals,
                '2026-12-03' => ['state' => 'failed', 'held_count' => 0] + $totals,
            ]);
        $model = new Statement($journal);
        $statement = $model->parse("day,currency,amount\n2026-12-04,EUR,0\n2026-12-02,EUR,-1\n"
            . "2026-12-03,EUR,-1\n2026-12-01,EUR,-1\n");
        $result = $model->compare(2, 'easypost', $statement);
        self::assertSame('review', $result['state']);
        self::assertSame(['balanced', 'review', 'review', 'review'], array_column($result['days'], 'state'));
        self::assertSame(['complete', 'review', 'failed', 'unknown'], array_column($result['days'], 'journal_state'));
        self::assertSame([0, 1, 0, null], array_column($result['days'], 'held_count'));
        self::assertSame('0.000000', $result['days'][2]['currencies'][0]['statement_posted_variance']);
        self::assertSame('-1.000000', $result['days'][2]['currencies'][0]['observed']);
        self::assertSame('0.000000', $result['days'][3]['currencies'][0]['statement']);
        self::assertNull($result['days'][3]['currencies'][0]['observed']);
    }
}
