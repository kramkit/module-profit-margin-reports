<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Cost;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Cost\Input;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InputTest extends TestCase
{
    /**
     * Check CSV quoting, BOM, exact decimals and defaults.
     */
    public function testParseNormalizesRecords(): void
    {
        $row = $this->row();
        $row['reference'] = 'Résumé, "North"';
        $row['amount'] = '-12.34';
        $row['order'] = '000123';
        $csv = "\xEF\xBB\xBF" . implode(',', Input::COLUMNS) . "\r\n" . $this->record($row) . "\r\n";
        $result = (new Input())->parse($csv);
        self::assertCount(1, $result);
        self::assertSame(2, $result[0]['row']);
        self::assertSame('000123', $result[0]['order']);
        self::assertSame('Résumé, "North"', $result[0]['reference']);
        self::assertSame('-12.3400', $result[0]['amount']);
        self::assertSame('1', $result[0]['revision']);
        self::assertSame('sales', $result[0]['allocation']);
        self::assertSame('post', $result[0]['action']);
        self::assertSame('', $result[0]['line']);
    }

    /**
     * Check invalid manual fields report only the row and a safe message.
     *
     * @param array $changes
     */
    #[DataProvider('invalidRows')]
    public function testRejectsInvalidRows(array $changes): void
    {
        try {
            (new Input())->normalize(array_replace($this->row(), $changes), 17);
            self::fail('Expected invalid input.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('17', $exception->getMessage());
            self::assertStringNotContainsString('sensitive', $exception->getMessage());
        }
    }

    /**
     * Invalid field cases.
     *
     * @return array
     */
    public static function invalidRows(): array
    {
        return [
            [['type' => 'other']],
            [['order' => '', 'document' => '', 'shipment' => '', 'transaction' => '']],
            [['amount' => '1e3']],
            [['amount' => '1234567890123']],
            [['amount' => '1.12345']],
            [['amount' => 1]],
            [['reference' => null]],
            [['reference' => "sensitive\n"]],
            [['reference' => str_repeat('é', 97)]],
            [['reference' => "\xFF"]],
            [['currency' => 'usd']],
            [['source' => '../bad']],
            [['revision' => '0']],
            [['revision' => '1000000000']],
            [['allocation' => 'other']],
            [['line' => '4294967296']],
            [['category' => 'recovery', 'line' => '1']],
            [['category' => 'recovery', 'type' => 'creditmemo', 'line' => '']],
            [['category' => 'recovery', 'type' => 'creditmemo', 'line' => '1', 'amount' => '-1']],
            [['date' => '2026-02-29']],
            [['date' => '0999-01-01']],
            [['transaction' => str_repeat('a', 256)]],
            [['shipment' => str_repeat('b', 51)]],
            [['action' => 'void', 'amount' => '1']],
            [['extra' => 'sensitive']],
        ];
    }

    /**
     * Check zero, maximum values and recovery.
     */
    public function testValidBoundaryValues(): void
    {
        $input = new Input();
        $row = array_replace($this->row(), [
            'type' => 'creditmemo', 'category' => 'recovery', 'line' => '4294967295',
            'amount' => '999999999999.9999', 'revision' => '999999999', 'date' => '2024-02-29',
        ]);
        self::assertSame('999999999999.9999', $input->normalize($row)['amount']);
        $row['amount'] = '0';
        $row['action'] = 'void';
        self::assertSame('0.0000', $input->normalize($row)['amount']);
    }

    /**
     * Check malformed CSV and size limits.
     *
     * @param string $csv
     */
    #[DataProvider('invalidCsv')]
    public function testRejectsInvalidCsv(string $csv): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Input())->parse($csv);
    }

    /**
     * Invalid CSV cases.
     *
     * @return array
     */
    public static function invalidCsv(): array
    {
        $header = implode(',', Input::COLUMNS);
        return [
            [''],
            ['document,type'],
            [$header],
            [$header . "\n" . str_repeat(',', 500000)],
            [$header . "\nshort,row"],
            [$header . "\n\"unterminated"],
            [$header . "\nabc\"def"],
            [$header . "\n\"abc\"x"],
            [$header . "\rbroken"],
            [$header . "\n\xFF"],
            [str_repeat('x', Input::MAX_BYTES + 1)],
            [$header . "\n" . str_repeat("x\n", Input::MAX_RECORDS + 1)],
        ];
    }

    /**
     * Return a valid record.
     *
     * @return array
     */
    private function row(): array
    {
        return array_replace(array_fill_keys(Input::COLUMNS, ''), [
            'type' => 'invoice', 'order' => '1001', 'category' => 'shipping', 'amount' => '1',
            'currency' => 'USD', 'source' => 'carrier', 'reference' => 'ref', 'date' => '2026-01-01',
        ]);
    }

    /**
     * Encode a record using RFC-style quoting.
     *
     * @param array $row
     * @return string
     */
    private function record(array $row): string
    {
        return implode(',', array_map(static fn (string $value): string => '"' . str_replace('"', '""', $value) . '"', $row));
    }
}
