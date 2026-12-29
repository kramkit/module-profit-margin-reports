<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Cost;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Cost\Allocator;
use PHPUnit\Framework\TestCase;

class AllocatorTest extends TestCase
{
    public function testSalesUsesDiscountAndCompensationAndClampsNegativeValues(): void
    {
        $lines = [
            $this->line(3, ['subtotal' => '2', 'discount' => '5']),
            $this->line(2, ['subtotal' => '6', 'discount' => '2']),
            $this->line(1, ['subtotal' => '2', 'compensation' => '2']),
        ];
        $result = (new Allocator())->split('1.0001', $lines, 'sales');
        self::assertSame('sales', $result['method']);
        self::assertSame([1 => '0.5001', 2 => '0.5000', 3 => '0.0000'], $result['shares']);
        self::assertSame('1.0001', $this->sum($result['shares']));
    }

    public function testSignedCreditsAndTiesAreIndependentOfInputOrder(): void
    {
        $lines = [$this->line(10), $this->line(2), $this->line(7)];
        $allocator = new Allocator();
        $expected = [2 => '-0.0002', 7 => '-0.0001', 10 => '-0.0001'];
        foreach ([$lines, array_reverse($lines), [$lines[1], $lines[0], $lines[2]]] as $permutation) {
            $result = $allocator->split('-0.0004', $permutation, 'qty');
            self::assertSame('qty', $result['method']);
            self::assertSame($expected, $result['shares']);
            self::assertSame('-0.0004', $this->sum($result['shares']));
        }
        self::assertSame([2 => '0.0002', 7 => '0.0001', 10 => '0.0001'], $allocator->split('0.0004', $lines, 'qty')['shares']);
    }

    public function testDocumentWeightsDoNotLeakAcrossMethodsAmountsOrDocuments(): void
    {
        $allocator = new Allocator();
        $lines = [
            $this->line(2, ['qty' => '1.5', 'weight' => '3', 'subtotal' => '10']),
            $this->line(1, ['qty' => '2', 'weight' => '0.8', 'subtotal' => '20'])
        ];
        $split = $allocator->forDocument($lines);
        $other = $allocator->forDocument([$this->line(5)]);
        foreach (['sales', 'weight', 'qty', 'sales', 'qty'] as $method) {
            foreach (['-0.0001', '0', '1.2345', '600.1999'] as $amount) {
                self::assertSame($allocator->split($amount, $lines, $method), $split($amount, $method));
                self::assertSame([5 => bcadd($amount, '0', 4)], $other($amount, $method)['shares']);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $split('1.00001', 'sales');
    }

    public function testWeightUsesUnitWeightTimesFractionalQuantity(): void
    {
        $lines = [
            $this->line(1, ['qty' => '0.5', 'weight' => '0.25']),
            $this->line(2, ['qty' => '1.5', 'weight' => '0.25']),
            $this->line(3, ['qty' => '0', 'weight' => null]),
        ];
        $result = (new Allocator())->split('8', $lines, 'weight');
        self::assertSame('weight', $result['method']);
        self::assertSame([1 => '2.0000', 2 => '6.0000', 3 => '0.0000'], $result['shares']);
    }

    public function testFallbacksUseQuantityThenEqual(): void
    {
        $allocator = new Allocator();
        $lines = [
            $this->line(1, ['qty' => '1', 'subtotal' => '0', 'weight' => '3']),
            $this->line(2, ['qty' => '3', 'subtotal' => '-1', 'weight' => null]),
        ];
        foreach (['sales', 'weight'] as $method) {
            $result = $allocator->split('4', $lines, $method);
            self::assertSame('qty', $result['method']);
            self::assertSame([1 => '1.0000', 2 => '3.0000'], $result['shares']);
        }
        $zero = [$this->line(2, ['qty' => '0', 'subtotal' => '0']), $this->line(1, ['qty' => '0', 'subtotal' => '0'])];
        foreach (['sales', 'qty', 'weight'] as $method) {
            $result = $allocator->split('0.0003', $zero, $method);
            self::assertSame('equal', $result['method']);
            self::assertSame([1 => '0.0002', 2 => '0.0001'], $result['shares']);
        }
    }

    public function testLargeAmountsAndHighPrecisionWeightsConserveExactly(): void
    {
        $lines = [
            $this->line(1, ['qty' => '0.00000000000000000001', 'weight' => '1.00000000000000000001']),
            $this->line(2, ['qty' => '0.00000000000000000001', 'weight' => '1.00000000000000000002']),
        ];
        $amount = '-999999999999999999999999999999.9999';
        $result = (new Allocator())->split($amount, $lines, 'weight');
        self::assertSame('weight', $result['method']);
        self::assertSame($amount, $this->sum($result['shares']));
        self::assertSame($result, (new Allocator())->split($amount, array_reverse($lines), 'weight'));
        self::assertSame([1 => '0.0000', 2 => '0.0001'], (new Allocator())->split('0.0001', $lines, 'weight')['shares']);
    }

    public function testZeroAmountKeepsEffectiveMethod(): void
    {
        $result = (new Allocator())->split('0', [$this->line(1)], 'sales');
        self::assertSame(['method' => 'sales', 'shares' => [1 => '0.0000']], $result);
    }

    public function testSingleLineKeepsEffectiveMethodAndSignedAmount(): void
    {
        $allocator = new Allocator();
        $cases = [
            ['sales', [], 'sales'],
            ['sales', ['subtotal' => '0'], 'qty'],
            ['sales', ['subtotal' => '0', 'qty' => '0'], 'equal'],
            ['sales', ['qty' => '0'], 'sales'],
            ['weight', [], 'weight'],
            ['weight', ['weight' => null], 'qty'],
            ['weight', ['weight' => '-1'], 'qty'],
            ['weight', ['qty' => '0'], 'equal'],
            ['qty', ['qty' => '0.00000000000000000001'], 'qty'],
            ['qty', ['qty' => '0'], 'equal'],
        ];
        foreach ($cases as [$method, $values, $effective]) {
            foreach (['-12345678901234567890.1234' => '-12345678901234567890.1234', '0' => '0.0000', '+2' => '2.0000'] as $amount => $share) {
                self::assertSame(
                    ['method' => $effective, 'shares' => [7 => $share]],
                    $allocator->split((string)$amount, [$this->line(7, $values)], $method)
                );
            }
        }
    }

    public function testExactAndZeroSharesRemainSortedWithEffectiveMethod(): void
    {
        $allocator = new Allocator();
        $lines = [$this->line(8, ['qty' => '3']), $this->line(2, ['qty' => '1'])];
        self::assertSame(
            ['method' => 'qty', 'shares' => [2 => '-1.0000', 8 => '-3.0000']],
            $allocator->split('-4', $lines, 'qty')
        );
        self::assertSame(
            ['method' => 'weight', 'shares' => [2 => '0.0000', 8 => '0.0000']],
            $allocator->split('-0.0000', $lines, 'weight')
        );
    }

    public function testRejectsInvalidInputs(): void
    {
        $cases = [
            ['1', [], 'sales'],
            ['1', [$this->line(1)], 'unknown'],
            ['1', [$this->line(1), $this->line(1)], 'qty'],
            ['1', [$this->line(0)], 'qty'],
            ['1.00001', [$this->line(1)], 'qty'],
            ['1e2', [$this->line(1)], 'qty'],
            ['1', [$this->line(1, ['qty' => '-1'])], 'qty'],
            ['1', [$this->line(1, ['weight' => 'invalid'])], 'weight'],
            ['0', [$this->line(1, ['weight' => 'invalid'])], 'sales'],
            ['0', [$this->line(1, ['discount' => null])], 'qty'],
            ['0', [$this->line(1, ['qty' => '-0.00000000000001'])], 'sales'],
            ['0', [$this->line(1), $this->line(1)], 'sales'],
        ];
        foreach ($cases as [$amount, $lines, $method]) {
            try {
                (new Allocator())->split($amount, $lines, $method);
                self::fail('Expected invalid input to be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    private function line(int $id, array $values = []): array
    {
        return $values + [
            'row_id' => $id,
            'qty' => '1',
            'subtotal' => '10',
            'discount' => '0',
            'compensation' => '0',
            'weight' => '1',
        ];
    }

    private function sum(array $shares): string
    {
        $total = '0.0000';
        foreach ($shares as $share) {
            $total = bcadd($total, $share, 4);
        }
        return $total;
    }
}
