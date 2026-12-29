<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Console;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Console\Command\ReportCommand;
use KramKit\ProfitMarginReports\Model\Csv;
use KramKit\ProfitMarginReports\Model\Report;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class ReportCommandTest extends TestCase
{
    public function testJsonIsTheUnmodifiedReportAndOptionsAreForwarded(): void
    {
        $result = $this->reportResult();
        $report = $this->createMock(Report::class);
        $report->expects(self::once())->method('run')
            ->with(2, '2026-01-01', '2026-01-31', 'line', 'retain', 'SKU-1', '10001', '23.50')
            ->willReturn($result);
        $tester = new CommandTester(new ReportCommand($report, new Csv()));
        self::assertSame(Command::SUCCESS, $tester->execute([
            '--store' => '2', '--from' => '2026-01-01', '--to' => '2026-01-31', '--group' => 'line',
            '--returns' => 'retain', '--sku' => 'SKU-1', '--order' => '10001', '--target' => '23.50', '--format' => 'json',
        ]));
        self::assertSame($result, json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalidOptions')]
    public function testRequiredOptionsAndFormatAreCheckedBeforeRunning(array $options): void
    {
        $report = $this->createMock(Report::class);
        $report->expects(self::never())->method('run');
        $tester = new CommandTester(new ReportCommand($report, new Csv()));
        self::assertSame(Command::INVALID, $tester->execute($options));
        self::assertNotSame('', $tester->getDisplay());
    }

    public static function invalidOptions(): array
    {
        $valid = ['--store' => '2', '--from' => '2026-01-01', '--to' => '2026-01-31'];
        return [
            'missing store' => [['--from' => '2026-01-01', '--to' => '2026-01-31']],
            'zero store' => [array_replace($valid, ['--store' => '0'])],
            'negative store' => [array_replace($valid, ['--store' => '-2'])],
            'overflow store' => [array_replace($valid, ['--store' => str_repeat('9', 40)])],
            'missing from' => [array_diff_key($valid, ['--from' => true])],
            'missing to' => [array_diff_key($valid, ['--to' => true])],
            'invalid format' => [array_replace($valid, ['--format' => 'xml'])],
        ];
    }

    public function testCsvProtectsTextAndPreservesNegativeNumbers(): void
    {
        $result = $this->reportResult();
        $result['currencies']['USD']['rows'][0]['key'] = '=HYPERLINK("x")';
        $result['currencies']['USD']['rows'][0]['sku'] = "\t+SUM(A1)";
        $report = $this->createMock(Report::class);
        $report->expects(self::once())->method('run')
            ->with(2, '2026-01-01', '2026-01-31', 'sku', 'reverse', '', '')->willReturn($result);
        $tester = new CommandTester(new ReportCommand($report, new Csv()));
        self::assertSame(Command::SUCCESS, $tester->execute([
            '--store' => '2', '--from' => '2026-01-01', '--to' => '2026-01-31', '--format' => 'csv',
        ]));
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $tester->getDisplay());
        rewind($stream);
        $headers = fgetcsv($stream, 0, ',', '"', '');
        $total = array_combine($headers, fgetcsv($stream, 0, ',', '"', ''));
        $row = array_combine($headers, fgetcsv($stream, 0, ',', '"', ''));
        fclose($stream);
        self::assertSame('total', $total['row_type']);
        self::assertSame('row', $row['row_type']);
        self::assertSame('\'=HYPERLINK("x")', $row['key']);
        self::assertSame("'\t+SUM(A1)", $row['sku']);
        self::assertSame('-12.5000', $row['profit']);
        self::assertSame('', $row['margin']);
    }

    public function testTableDoesNotRenderControlSequencesOrMarkup(): void
    {
        $result = $this->reportResult();
        $result['group'] = 'line';
        $result['currencies']['USD']['rows'][0]['key'] = "<error>item</error>\033[31m";
        $report = $this->createStub(Report::class);
        $report->method('run')->willReturn($result);
        $tester = new CommandTester(new ReportCommand($report, new Csv()));
        self::assertSame(Command::SUCCESS, $tester->execute([
            '--store' => '2', '--from' => '2026-01-01', '--to' => '2026-01-31',
        ]));
        self::assertStringContainsString('Currency: USD', $tester->getDisplay());
        self::assertStringContainsString('<error>item</error>', $tester->getDisplay());
        self::assertStringNotContainsString("\033", $tester->getDisplay());
    }

    public function testValidationAndUnexpectedFailuresHaveSafeExitCodes(): void
    {
        foreach ([
            [new InvalidArgumentException("Invalid date.\033[31m"), Command::INVALID, 'Invalid date.'],
            [new LocalizedException(new Phrase('Report capacity exceeded.')), Command::FAILURE, 'Report capacity exceeded.'],
            [new RuntimeException('private database detail'), Command::FAILURE, 'Unable to generate'],
        ] as [$exception, $status, $message]) {
            $report = $this->createStub(Report::class);
            $report->method('run')->willThrowException($exception);
            $tester = new CommandTester(new ReportCommand($report, new Csv()));
            self::assertSame($status, $tester->execute([
                '--store' => '2', '--from' => '2026-01-01', '--to' => '2026-01-31',
            ]));
            self::assertStringContainsString($message, $tester->getDisplay());
            self::assertStringNotContainsString('private database detail', $tester->getDisplay());
            self::assertStringNotContainsString("\033", $tester->getDisplay());
        }
    }

    private function reportResult(): array
    {
        $metrics = [
            'lines' => 1, 'missing' => 0, 'units' => '1.0000', 'sales' => '20.0000', 'refunds' => '0.0000',
            'net' => '20.0000', 'covered_profit' => '-12.5000', 'exposure' => '0.0000', 'coverage' => '100.0000',
            'cogs' => '32.5000', 'profit' => '-12.5000', 'margin' => null,
        ];
        return [
            'store_id' => 2, 'timezone' => 'UTC', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'group' => 'sku', 'returns' => 'reverse', 'sku' => '', 'order' => '',
            'currencies' => ['USD' => ['totals' => $metrics, 'rows' => [['key' => 'SKU-1', 'sku' => 'SKU-1'] + $metrics]]],
        ];
    }
}
