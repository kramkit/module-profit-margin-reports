<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use KramKit\ProfitMarginReports\Model\Calculator;
use KramKit\ProfitMarginReports\Model\Totals;
use PHPUnit\Framework\TestCase;

class CalculatorTest extends TestCase
{
    public function testDiscountCompensationAndRefundPolicies(): void
    {
        $lines = [
            $this->line(['qty' => '2.0000', 'subtotal' => '100.0000', 'discount' => '10.0000',
                'compensation' => '2.0000', 'unit_cost' => '30.0000']),
            $this->line(['kind' => 'creditmemo', 'row_id' => 2, 'qty' => '1.0000', 'subtotal' => '50.0000',
                'discount' => '5.0000', 'compensation' => '1.0000', 'unit_cost' => '30.0000']),
        ];
        $calculator = new Calculator();
        $reverse = $calculator->summarize($lines, 'sku', 'reverse')['USD']['totals'];
        self::assertSame('92.0000', $reverse['sales']);
        self::assertSame('46.0000', $reverse['refunds']);
        self::assertSame('46.0000', $reverse['net']);
        self::assertSame('1.0000', $reverse['units']);
        self::assertSame('30.00000000', $reverse['cogs']);
        self::assertSame('16.00000000', $reverse['profit']);
        self::assertSame('34.78', $reverse['margin']);
        $retain = $calculator->summarize($lines, 'line', 'retain')['USD'];
        self::assertSame('60.00000000', $retain['totals']['cogs']);
        self::assertSame('-14.00000000', $retain['totals']['profit']);
        self::assertSame('-30.43', $retain['totals']['margin']);
        self::assertSame('retained', $retain['rows'][1]['source']);
        self::assertSame('', $retain['rows'][1]['reason']);
    }

    public function testMissingCostsKeepKnownProfitAndAbsoluteExposure(): void
    {
        $lines = [
            $this->line(['subtotal' => '100.0000', 'unit_cost' => '60.0000']),
            $this->line(['row_id' => 2, 'subtotal' => '80.0000', 'unit_cost' => null]),
            $this->line(['kind' => 'creditmemo', 'row_id' => 3, 'subtotal' => '20.0000', 'unit_cost' => null]),
        ];
        $total = (new Calculator())->summarize($lines, 'sku', 'reverse')['USD']['totals'];
        self::assertSame(3, $total['lines']);
        self::assertSame(2, $total['missing']);
        self::assertNull($total['cogs']);
        self::assertNull($total['profit']);
        self::assertNull($total['margin']);
        self::assertSame('40.00000000', $total['covered_profit']);
        self::assertSame('100.0000', $total['exposure']);
        self::assertSame('33.33', $total['coverage']);
    }

    public function testDecimalPrecisionAndWeightedMargins(): void
    {
        $calculator = new Calculator();
        $precise = $calculator->summarize([$this->line([
            'qty' => '0.5678', 'subtotal' => '0.1000', 'unit_cost' => '0.1234',
        ])], 'sku', 'reverse')['USD']['totals'];
        self::assertSame('0.07006652', $precise['cogs']);
        self::assertSame('0.02993348', $precise['profit']);
        self::assertSame('29.93', $precise['margin']);
        $weighted = $calculator->summarize([
            $this->line(['subtotal' => '100.0000', 'unit_cost' => '50.0000']),
            $this->line(['row_id' => 2, 'subtotal' => '10.0000', 'unit_cost' => '20.0000']),
        ], 'sku', 'reverse')['USD']['totals'];
        self::assertSame('40.00000000', $weighted['profit']);
        self::assertSame('36.36', $weighted['margin']);
        $negative = $calculator->summarize([
            $this->line(['subtotal' => '10.0000', 'unit_cost' => '20.0000']),
        ], 'sku', 'reverse')['USD']['totals'];
        self::assertSame('-100.00', $negative['margin']);
        $zero = new Totals();
        $zero->add('1', '10', '5', false);
        $zero->add('1', '10', '5', true);
        self::assertNull($zero->metrics()['margin']);
        $zero->add('1', '10', '5', true);
        self::assertNull($zero->metrics()['margin']);
    }

    public function testValueCoverageAndMissingCreditCostUnderBothPolicies(): void
    {
        $lines = [$this->line(['kind' => 'creditmemo', 'unit_cost' => null, 'subtotal' => '900.0000'])];
        for ($i = 1; $i <= 9; ++$i) {
            $lines[] = $this->line(['row_id' => $i]);
        }
        $calculator = new Calculator();
        $reverse = $calculator->summarize($lines, 'day', 'reverse')['USD']['totals'];
        self::assertSame('90.00', $reverse['coverage']);
        self::assertSame('9.09', $reverse['value_coverage']);
        self::assertNull($reverse['credit_cost']);
        self::assertNull($reverse['profit']);
        $retain = $calculator->summarize($lines, 'day', 'retain')['USD']['totals'];
        self::assertSame('100.00', $retain['value_coverage']);
        self::assertNull($retain['credit_cost']);
        self::assertSame('-855.00000000', $retain['profit']);
        self::assertNull($retain['margin']);
    }

    public function testNoChargeItemKeepsItsCostAndHasNoValueDenominator(): void
    {
        $result = (new Calculator())->summarize([$this->line(['subtotal' => '0.0000'])], 'sku', 'reverse');
        $totals = $result['USD']['totals'];
        self::assertSame('-5.00000000', $totals['profit']);
        self::assertNull($totals['margin']);
        self::assertNull($totals['value_coverage']);
    }

    public function testCurrenciesAndExactUnicodeSkuFiltersStaySeparate(): void
    {
        $lines = [
            $this->line(['sku' => 'Café-東京', 'currency' => 'USD']),
            $this->line(['sku' => 'Café-東京', 'currency' => 'EUR', 'row_id' => 2]),
            $this->line(['sku' => 'café-東京', 'currency' => 'USD', 'row_id' => 3]),
        ];
        $calculator = new Calculator();
        $result = $calculator->summarize($lines, 'sku', 'reverse', 'Café-東京');
        self::assertSame(['EUR', 'USD'], array_keys($result));
        self::assertSame(1, $result['USD']['totals']['lines']);
        self::assertSame('Café-東京', $result['EUR']['rows'][0]['key']);
        self::assertSame([], $calculator->summarize($lines, 'sku', 'reverse', 'Café'));
    }

    private function line(array $values): array
    {
        return $values + [
            'kind' => 'invoice', 'row_id' => 1, 'sku' => 'SKU', 'currency' => 'USD', 'order' => '10001',
            'date' => '2026-01-15 12:00:00 +00:00', 'qty' => '1.0000', 'subtotal' => '10.0000',
            'discount' => '0.0000', 'compensation' => '0.0000', 'unit_cost' => '5.0000',
        ];
    }
}
