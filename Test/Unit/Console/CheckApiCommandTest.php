<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Console;

use KramKit\ProfitMarginReports\Console\Command\CheckApiCommand;
use KramKit\ProfitMarginReports\Console\LocalCsv;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Runner;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

class CheckApiCommandTest extends TestCase
{
    private const HEADER = "day,currency,amount,external_id\n";
    private const OPTIONS = ['--store' => '1', '--provider' => 'stripe', '--file' => 'provider.csv'];

    public function testChecksExactIdsAndMicrosWithoutPrintingFinancialRecords(): void
    {
        $csv = self::HEADER . "2026-01-02,USD,0.000002,0001\n2026-01-02,EUR,-3.2,1\n";
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::once())->method('readSource')->with(1, 'stripe', '2026-01-02')->willReturn([
            1 => ['id' => '1', 'currency' => 'EUR', 'observed' => '-3.200000'],
            '0001' => ['id' => '0001', 'currency' => 'USD', 'observed' => '0.000002']
        ]);
        $test = $this->command($csv, $runner);
        self::assertSame(0, $test->execute(self::OPTIONS));
        $data = json_decode($test->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('matched', $data['state']);
        self::assertSame(2, $data['matched_count']);
        self::assertSame(hash('sha256', $csv), $data['statement_sha256']);
        self::assertStringNotContainsString('-3.2', $test->getDisplay());
    }

    public function testOffsettingErrorsExtraItemsAbsencesAndCurrencyChangesCannotPass(): void
    {
        $csv = self::HEADER . "2026-01-02,EUR,2,txn_A\n2026-01-02,EUR,3,txn_B\n"
            . "2026-01-02,EUR,5,txn_C\n2026-01-02,EUR,1,txn_D\n";
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::once())->method('readSource')->willReturn([
            'txn_A' => ['id' => 'txn_A', 'currency' => 'EUR', 'observed' => '2.000001'],
            'txn_B' => ['id' => 'txn_B', 'currency' => 'EUR', 'observed' => '2.999999'],
            'txn_C' => ['id' => 'txn_C', 'currency' => 'USD', 'observed' => '5.000000'],
            'txn_d' => ['id' => 'txn_d', 'currency' => 'EUR', 'observed' => '1.000000']
        ]);
        $test = $this->command($csv, $runner);
        self::assertSame(3, $test->execute(self::OPTIONS));
        $data = json_decode($test->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('review', $data['state']);
        self::assertSame([2, 3], $data['wrong_amount_rows']);
        self::assertSame([4], $data['wrong_currency_rows']);
        self::assertSame([5], $data['missing_from_api_rows']);
        self::assertSame(1, $data['api_only_count']);
        self::assertStringNotContainsString('txn_', $test->getDisplay());
    }

    #[DataProvider('invalidFiles')]
    public function testInvalidFileNeverSendsAnApiRequest(string $csv): void
    {
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::never())->method('readSource');
        $test = $this->command($csv, $runner);
        self::assertSame(2, $test->execute(self::OPTIONS));
    }

    public static function invalidFiles(): array
    {
        $line = "2026-01-02,USD,2,txn_A\n";
        $large = self::HEADER;
        for ($n = 0; $n <= 500; $n++) {
            $large .= "2026-01-02,USD,2,item-$n\n";
        }
        return [
            'empty' => [self::HEADER],
            'totals' => ["day,currency,amount\n2026-01-02,USD,2\n"],
            'mixed dates' => [self::HEADER . $line . "2026-01-01,USD,1,txn_B\n"],
            'duplicate' => [self::HEADER . $line . $line],
            'too many' => [$large]
        ];
    }

    public function testEmptySourceAndTransportErrorAreDistinctFailures(): void
    {
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::exactly(2))->method('readSource')->willReturnOnConsecutiveCalls(
            [],
            self::throwException(new RuntimeException('private identifier'))
        );
        $test = $this->command(self::HEADER . "2026-01-02,EUR,1,id\n", $runner);
        self::assertSame(3, $test->execute(self::OPTIONS));
        self::assertSame(1, $test->execute(self::OPTIONS));
        self::assertStringNotContainsString('private identifier', $test->getDisplay());
    }

    private function command(string $csv, Runner $runner): CommandTester
    {
        $files = $this->createStub(LocalCsv::class);
        $files->method('read')->willReturn($csv);
        $runner->expects(self::never())->method('run');
        $statement = new Statement($this->createStub(Journal::class));
        return new CommandTester(new CheckApiCommand($files, $statement, $runner));
    }
}
