<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Console;

use KramKit\ProfitMarginReports\Console\Command\StatementCommand;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use KramKit\ProfitMarginReports\Model\Sync\TransactionEvidenceLimitException;
use PHPUnit\Framework\Attributes\DataProvider;
use KramKit\ProfitMarginReports\Console\LocalCsv;
use PHPUnit\Framework\TestCase;
use Magento\Framework\Filesystem\Driver\File;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class StatementCommandTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    #[DataProvider('states')]
    public function testEmitsJsonAndDistinctExitCodes(
        string $journalState,
        string $observed,
        string $resultState,
        int $exitCode
    ): void {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::never())->method('save');
        $journal->expects(self::never())->method('failed');
        $journal->expects(self::never())->method('status');
        $journal->expects(self::once())->method('dayTotals')->with(1, 'stripe', ['2026-12-01'])
            ->willReturn(['2026-12-01' => [
                'state' => $journalState,
                'held_count' => 0,
                'account_id' => 'private account',
                'totals' => ['EUR' => ['observed' => $observed, 'posted' => '3.7500']],
            ]]);
        $tester = new CommandTester(new StatementCommand(new Statement($journal), new LocalCsv(new File())));
        $file = $this->csvFile("day,currency,amount\n2026-12-01,EUR,3.75\n");
        self::assertSame($exitCode, $tester->execute(['--store' => '1', '--provider' => 'stripe', '--file' => $file]));
        $json = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $json['store_id']);
        self::assertSame('stripe', $json['provider']);
        self::assertSame($resultState, $json['state']);
        self::assertSame($journalState, $json['days'][0]['journal_state']);
        self::assertSame($observed, $json['days'][0]['currencies'][0]['observed']);
        self::assertStringNotContainsString('private', $tester->getDisplay());
    }

    public static function states(): array
    {
        return [
            'balanced' => ['complete', '3.750000', 'balanced', Command::SUCCESS],
            'one millionth' => ['complete', '3.750001', 'review', 3],
            'unsuccessful refresh' => ['failed', '3.750000', 'review', 3],
        ];
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidOptionsWithoutReadingJournal(array $options): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::never())->method('dayTotals');
        $tester = new CommandTester(new StatementCommand(new Statement($journal), new LocalCsv(new File())));
        self::assertSame(Command::INVALID, $tester->execute($options + [
            '--store' => '1',
            '--provider' => 'stripe',
            '--file' => __DIR__,
        ]));
        self::assertArrayHasKey('error', json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    public static function invalidOptions(): array
    {
        return [
            'directory' => [[]],
            'store' => [['--store' => '65536']],
            'provider' => [['--provider' => 'Stripe']],
            'network' => [['--file' => 'https://example.com/statement.csv']],
            'wrapper' => [['--file' => 'file:///statement.csv']],
            'network share' => [['--file' => '\\\\server\\statement.csv']],
            'null byte' => [['--file' => "statement.csv\0"]],
        ];
    }

    public function testRejectsBadCsvBeforeJournalRead(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::never())->method('dayTotals');
        $tester = new CommandTester(new StatementCommand(new Statement($journal), new LocalCsv(new File())));
        $file = $this->csvFile("day,currency,amount\n2026-12-01,EUR,3.7500001\n");
        self::assertSame(Command::INVALID, $tester->execute([
            '--store' => '1', '--provider' => 'stripe', '--file' => $file,
        ]));
        self::assertArrayHasKey('error', json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testHidesOperationalFailureDetails(): void
    {
        $journal = $this->createStub(Journal::class);
        $journal->method('dayTotals')->willThrowException(new RuntimeException('private database detail'));
        $tester = new CommandTester(new StatementCommand(new Statement($journal), new LocalCsv(new File())));
        $file = $this->csvFile("day,currency,amount\n2026-12-01,EUR,3.75\n");
        self::assertSame(Command::FAILURE, $tester->execute([
            '--store' => '1', '--provider' => 'stripe', '--file' => $file,
        ]));
        self::assertArrayHasKey('error', json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('private', $tester->getDisplay());
    }

    public function testAutoDetectsTransactionCsvAndReportsMissingEvidence(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::never())->method('dayTotals');
        $journal->expects(self::once())->method('transactionEvidence')
            ->with(1, 'stripe', ['2026-12-01'], ['0001'], false)
            ->willReturn(['checkpoints' => [], 'events' => []]);
        $tester = new CommandTester(new StatementCommand(new Statement($journal), new LocalCsv(new File())));
        $file = $this->csvFile("day,currency,amount,external_id\n2026-12-01,EUR,0,0001\n");
        self::assertSame(3, $tester->execute(['--store' => '1', '--provider' => 'stripe', '--file' => $file]));
        $result = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('transactions', $result['mode']);
        self::assertSame('0001', $result['days'][0]['events'][0]['external_id']);
        self::assertSame(['journal_event_missing'], $result['days'][0]['events'][0]['issues']);
    }

    public function testReportsSavedEvidenceOverflowAsAnOperationalFailure(): void
    {
        $journal = $this->createStub(Journal::class);
        $journal->method('transactionEvidence')->willThrowException(new TransactionEvidenceLimitException(
            'Saved document targets exceed the comparison size limit.'
        ));
        $tester = new CommandTester(new StatementCommand(new Statement($journal), new LocalCsv(new File())));
        $file = $this->csvFile("day,currency,amount,external_id\n2026-12-01,EUR,0,0001\n");
        self::assertSame(Command::FAILURE, $tester->execute([
            '--store' => '1', '--provider' => 'stripe', '--file' => $file,
        ]));
        self::assertStringContainsString('exceed the comparison size limit', $tester->getDisplay());
    }

    private function csvFile(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'statement-test-');
        self::assertIsString($file);
        $this->file = $file;
        file_put_contents($file, $contents);
        return $file;
    }
}
