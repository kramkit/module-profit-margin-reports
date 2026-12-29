<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Console;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Console\Command\CostsCommand;
use KramKit\ProfitMarginReports\Model\Cost\Input;
use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use Magento\Framework\Filesystem\Driver\File;
use PHPUnit\Framework\Attributes\DataProvider;
use KramKit\ProfitMarginReports\Console\LocalCsv;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class CostsCommandTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null && is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    /**
     * Verify preview and apply forward normalized records and return JSON.
     *
     * @param bool $apply
     */
    #[DataProvider('modes')]
    public function testProcessesFile(bool $apply): void
    {
        $file = $this->csvFile();
        $rows = (new Input())->parse((string)file_get_contents($file));
        $result = ['applied' => $apply, 'rows' => [], 'valid' => true];
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('process')->with(2, $rows, $apply, 'cli')->willReturn($result);
        $tester = new CommandTester(new CostsCommand(new Input(), $ledger, new LocalCsv(new File())));
        $options = ['--store' => '2', '--file' => $file, '--format' => 'json'];
        if ($apply) {
            $options['--apply'] = true;
        }
        self::assertSame(Command::SUCCESS, $tester->execute($options));
        self::assertSame($result, json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Supply preview and apply modes.
     *
     * @return array
     */
    public static function modes(): array
    {
        return [[false], [true]];
    }

    /**
     * Reject remote paths, wrappers and invalid options without calling the ledger.
     *
     * @param array $options
     */
    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidOptions(array $options): void
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::never())->method('process');
        $tester = new CommandTester(new CostsCommand(new Input(), $ledger, new LocalCsv(new File())));
        self::assertSame(Command::INVALID, $tester->execute($options));
        self::assertNotSame('', $tester->getDisplay());
    }

    /**
     * Supply unsafe paths and invalid options.
     *
     * @return array
     */
    public static function invalidOptions(): array
    {
        return [
            [[]],
            [['--store' => '0', '--file' => 'costs.csv']],
            [['--store' => str_repeat('9', 30), '--file' => 'costs.csv']],
            [['--store' => '1', '--file' => 'https://example.com/file']],
            [['--store' => '1', '--file' => 'php://filter/resource=secret']],
            [['--store' => '1', '--file' => 'file:///etc/passwd']],
            [['--store' => '1', '--file' => '/missing-cost-file', '--format' => 'xml']],
        ];
    }

    /**
     * Check invalid data and unexpected failures do not expose private details.
     */
    public function testErrorsAreSafe(): void
    {
        $file = $this->csvFile();
        foreach ([
            [new InvalidArgumentException('private store detail'), Command::INVALID],
            [new RuntimeException('private database detail'), Command::FAILURE],
        ] as [$error, $code]) {
            $ledger = $this->createStub(Ledger::class);
            $ledger->method('process')->willThrowException($error);
            $tester = new CommandTester(new CostsCommand(new Input(), $ledger, new LocalCsv(new File())));
            self::assertSame($code, $tester->execute(['--store' => '2', '--file' => $file, '--format' => 'json']));
            self::assertArrayHasKey('error', json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('private', $tester->getDisplay());
        }
    }

    /**
     * Create a valid temporary CSV.
     *
     * @return string
     */
    private function csvFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'cost-test-');
        self::assertIsString($file);
        $this->file = $file;
        $row = array_replace(array_fill_keys(Input::COLUMNS, ''), [
            'type' => 'invoice', 'document' => '001', 'category' => 'shipping', 'amount' => '0',
            'currency' => 'USD', 'source' => 'carrier', 'reference' => 'ref', 'date' => '2026-01-01',
        ]);
        file_put_contents($file, implode(',', Input::COLUMNS) . "\n" . implode(',', $row) . "\n");
        return $file;
    }
}
