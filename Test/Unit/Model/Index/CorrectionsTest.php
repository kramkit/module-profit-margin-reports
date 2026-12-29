<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Index;

use Generator;
use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Calculator;
use KramKit\ProfitMarginReports\Model\Index\Book;
use KramKit\ProfitMarginReports\Model\Index\CorrectionSource;
use KramKit\ProfitMarginReports\Model\Index\Corrections;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CorrectionsTest extends TestCase
{
    public function testFinancialAndEvidenceChangesRemainVisibleBelowMateriality(): void
    {
        $old = $this->line(1, 10);
        $new = ['payment_cost' => '3', 'revision_ids' => [2]] + $old;
        $rows = iterator_to_array($this->register([$old], [$new])->rows(1, 1, 2, 'document', '5'));
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame('changed', $row['change']);
        self::assertSame('5.00000000', $row['materiality']);
        self::assertSame('3.00000000', $row['deltas']['payment_cost']);
        self::assertSame('-3.00000000', $row['contribution_delta']);
        self::assertFalse($row['material']);
        self::assertTrue($row['ledger_evidence_changed']);
        self::assertSame([1], $row['old']['revision_ids']);
        self::assertSame([2], $row['new']['revision_ids']);
    }

    public function testLateAdditionsRemovalsAndReorderedCompositeLinesKeepIdentity(): void
    {
        $old = [$this->line(1, 12), $this->line(1, 10), $this->line(3, 30)];
        $new = [$this->line(1, 10), $this->line(1, 12), $this->line(2, 20)];
        $rows = iterator_to_array($this->register($old, $new)->rows(1, 1, 2, 'line'));
        self::assertSame(['added', 'removed'], array_column($rows, 'change'));
        self::assertSame([2, 3], array_column($rows, 'document_id'));
        self::assertSame([20, 30], array_column($rows, 'row_id'));
        self::assertSame('80.00000000', $rows[0]['contribution_delta']);
        self::assertSame('-80.00000000', $rows[1]['contribution_delta']);
        self::assertNull($rows[0]['old']);
        self::assertNull($rows[1]['new']);
    }

    public function testEvidenceOnlyChangeAndMissingContributionAreNotSuppressed(): void
    {
        $line = $this->line(1, 10);
        $row = iterator_to_array($this->register([$line], [['revision_ids' => [9]] + $line])->rows(1, 1, 2))[0];
        self::assertSame('0.00000000', $row['contribution_delta']);
        self::assertFalse($row['material']);
        self::assertTrue($row['ledger_evidence_changed']);
        $row = iterator_to_array($this->register([$line], [['unit_cost' => null] + $line])->rows(1, 1, 2))[0];
        self::assertNull($row['contribution_delta']);
        self::assertNull($row['material']);
    }

    public function testCurrencyChangeDoesNotSubtractIncommensurateAmounts(): void
    {
        $line = $this->line(1, 10);
        $row = iterator_to_array($this->register([$line], [['currency' => 'USD'] + $line])->rows(1, 1, 2))[0];
        self::assertTrue($row['currency_changed']);
        self::assertSame(array_fill_keys(Corrections::CATEGORIES, null), $row['deltas']);
        self::assertNull($row['material']);
    }

    public function testPartialTraceFailureNeverExposesEvenEarlierChanges(): void
    {
        $book = $this->book();
        $book->method('trace')->willReturnCallback(function (int $store, int $id): Generator {
            yield json_encode($this->line(1, 10), JSON_THROW_ON_ERROR) . "\n";
            yield json_encode($this->line(2, 20), JSON_THROW_ON_ERROR) . "\n";
            if ($id === 2) {
                throw new RuntimeException('Late checksum failure');
            }
        });
        $register = new Corrections($book, new CorrectionSource(new Calculator()));
        $emitted = [];
        try {
            foreach ($register->export(1, 1, 2) as $bytes) {
                $emitted[] = $bytes;
            }
            self::fail('A partial trace must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Late checksum failure', $error->getMessage());
        }
        self::assertSame([], $emitted);
    }

    public function testInvalidScopeAndInputsFailBeforeReadingEvidence(): void
    {
        $book = $this->createMock(Book::class);
        $book->expects(self::never())->method('trace');
        $book->method('header')->willReturnCallback(function (int $store, int $id): array {
            return ['timezone' => $id === 1 ? 'UTC' : 'Europe/Paris'] + $this->header($id);
        });
        $register = new Corrections($book, new CorrectionSource(new Calculator()));
        foreach ([['line', '-1'], ['bad', '0'], ['line', '0.000000001'], ['line', '1e2']] as [$level, $threshold]) {
            try {
                iterator_to_array($register->rows(1, 1, 2, $level, $threshold));
                self::fail('Invalid options must fail.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('Check the store', $error->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('same store, local period and timezone');
        iterator_to_array($register->rows(1, 1, 2));
    }

    public function testSplitChunksAndCsvFormulaSafety(): void
    {
        $line = ['number' => "\t=2+2", 'sku' => '=SUM(1,2)'] + $this->line(1, 10);
        $csv = implode('', iterator_to_array($this->register([], [$line])->export(1, 1, 2, 'line', '0', 'csv')));
        $file = new \SplTempFileObject();
        $file->fwrite($csv);
        $file->rewind();
        $headers = $file->fgetcsv(',', '"', '');
        $row = array_combine($headers, $file->fgetcsv(',', '"', ''));
        self::assertSame('added', $row['change']);
        self::assertStringContainsString('=SUM(1,2)', $row['new']);
        self::assertSame(1, json_decode($row['new'], true, 64, JSON_THROW_ON_ERROR)['source']['document_id']);
        self::assertStringStartsWith('{', $row['new']);
    }

    public function testNegativeContributionExportsAsAnExactSignedAmount(): void
    {
        $line = $this->line(1, 10);
        $changed = ['payment_cost' => '3'] + $line;
        $register = $this->register([$line], [$changed]);
        $file = new \SplTempFileObject();
        foreach ($register->export(1, 1, 2, 'line', '0', 'csv') as $bytes) {
            $file->fwrite($bytes);
        }
        $file->rewind();
        $columns = $file->fgetcsv(',', '"', '');
        $row = array_combine($columns, $file->fgetcsv(',', '"', ''));
        self::assertSame('-3.00000000', $row['contribution_delta']);
        self::assertSame($row['contribution_delta'], json_decode($row['deltas'], true)['contribution']);
    }

    public function testMalformedDuplicateAndOutOfOrderSourcesFailClosed(): void
    {
        foreach ([
            [$this->line(2, 20), $this->line(1, 10)],
            [$this->line(1, 10), $this->line(1, 10)],
            [['subtotal' => '1e10'] + $this->line(1, 10)],
            [['payment_cost' => null] + $this->line(1, 10)]
        ] as $lines) {
            $emitted = [];
            try {
                foreach ($this->register([], $lines)->rows(1, 1, 2) as $row) {
                    $emitted[] = $row;
                }
                self::fail('Invalid source must fail.');
            } catch (LocalizedException $error) {
                self::assertStringContainsString('not valid', $error->getMessage());
            }
            self::assertSame([], $emitted);
        }
    }

    public function testLargePeriodIsFullyVerifiedBeforeFirstYieldWithBoundedMemory(): void
    {
        $book = $this->book();
        $read = [1 => 0, 2 => 0];
        $book->method('trace')->willReturnCallback(function (int $store, int $id) use (&$read): Generator {
            for ($document = 1; $document <= 5000; ++$document) {
                ++$read[$id];
                $line = ['payment_cost' => (string)$id] + $this->line($document, $document);
                yield json_encode($line, JSON_THROW_ON_ERROR) . "\n";
            }
        });
        $register = new Corrections($book, new CorrectionSource(new Calculator()));
        $before = memory_get_usage(true);
        $count = 0;
        foreach ($register->rows(1, 1, 2) as $row) {
            ++$count;
            if ($count === 1) {
                self::assertSame([1 => 5000, 2 => 5000], $read);
                self::assertLessThan(8388608, memory_get_usage(true) - $before);
            }
            self::assertSame('-1.00000000', $row['contribution_delta']);
        }
        self::assertSame(5000, $count);
    }

    public function testEmptyCsvRetainsHeaderAndIdenticalEditionsHaveNoCorrections(): void
    {
        $line = $this->line(1, 10);
        self::assertSame([], iterator_to_array($this->register([$line], [$line])->rows(1, 1, 2)));
        $csv = implode('', iterator_to_array($this->register([], [])->export(1, 1, 2, 'document', '0', 'csv')));
        self::assertStringStartsWith('store_id,original,against,', $csv);
        self::assertSame(1, substr_count($csv, "\n"));
    }

    public function testUnterminatedAndInvalidJsonNeverProduceCorrections(): void
    {
        foreach (['{"kind":', json_encode($this->line(1, 10), JSON_THROW_ON_ERROR)] as $bad) {
            $book = $this->book();
            $book->method('trace')->willReturnCallback(static function () use ($bad): Generator {
                yield $bad;
            });
            $register = new Corrections($book, new CorrectionSource(new Calculator()));
            try {
                iterator_to_array($register->rows(1, 1, 2));
                self::fail('An unterminated trace must fail.');
            } catch (LocalizedException $error) {
                self::assertStringContainsString('not valid', $error->getMessage());
            }
        }
    }

    private function register(array $old, array $new): Corrections
    {
        $book = $this->book();
        $book->method('trace')->willReturnCallback(static function (int $store, int $id) use ($old, $new): Generator {
            foreach ($id === 1 ? $old : $new as $line) {
                $bytes = json_encode($line, JSON_THROW_ON_ERROR) . "\n";
                yield substr($bytes, 0, 17);
                yield substr($bytes, 17);
            }
        });
        return new Corrections($book, new CorrectionSource(new Calculator()));
    }

    private function book(): Book
    {
        $book = $this->createStub(Book::class);
        $book->method('header')->willReturnCallback(fn (int $store, int $id): array => $this->header($id));
        return $book;
    }

    private function header(int $id): array
    {
        return [
            'edition_id' => $id, 'store_id' => 1, 'from_day' => '2026-01-01', 'to_day' => '2026-01-31',
            'timezone' => 'UTC', 'digest' => str_repeat((string)$id, 64), 'state' => 'ready', 'ledger_id' => $id
        ];
    }

    private function line(int $document, int $row): array
    {
        return [
            'kind' => 'invoice', 'document_id' => $document, 'row_id' => $row, 'currency' => 'EUR',
            'number' => (string)$document, 'order' => '100', 'sku' => 'Café-世界', 'date' => '2026-01-01 10:00:00',
            'source' => 'item', 'reason' => '', 'qty' => '1.0000', 'subtotal' => '100.0000',
            'discount' => '0.0000', 'compensation' => '0.0000', 'unit_cost' => '20.0000',
            'shipping_income' => '0.0000', 'adjustments' => '0.0000', 'shipping_cost' => '0.0000',
            'payment_cost' => '0.0000', 'advertising_cost' => '0.0000', 'returns_cost' => '0.0000',
            'recovered_qty' => null, 'missing_costs' => [], 'revision_ids' => [1], 'provider_days' => []
        ];
    }
}
