<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use KramKit\ProfitMarginReports\Model\Calculator;
use KramKit\ProfitMarginReports\Model\ContributionBridge;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class ContributionBridgeTest extends TestCase
{
    /**
     * Verify signed effects across SKUs, including settlement changes and fractional costs.
     */
    public function testMixedSkusReconcileEveryDriver(): void
    {
        $prior = [
            $this->line(['sku' => 'A', 'qty' => '3', 'subtotal' => '30', 'discount' => '1',
                'unit_cost' => '0.3333', 'shipping_income' => '2', 'adjustments' => '1',
                'shipping_cost' => '3', 'payment_cost' => '1', 'returns_cost' => '0.5', 'advertising_cost' => '2']),
            $this->line(['sku' => 'B', 'qty' => '2', 'subtotal' => '20', 'unit_cost' => '5'])
        ];
        $current = [
            $this->line(['sku' => 'A', 'qty' => '4', 'subtotal' => '48', 'discount' => '2',
                'unit_cost' => '0.4444', 'shipping_income' => '3', 'adjustments' => '-1',
                'shipping_cost' => '4', 'payment_cost' => '0.5', 'returns_cost' => '1', 'advertising_cost' => '3']),
            $this->line(['sku' => 'B', 'qty' => '1', 'subtotal' => '8', 'unit_cost' => '6'])
        ];
        $result = $this->compare($prior, $current)['USD'];
        $rows = array_column($result['rows'], null, 'key');
        self::assertSame('13.22230000', $rows['A']['comparison']['delta']);
        self::assertSame('-8.00000000', $rows['B']['comparison']['delta']);
        self::assertSame('5.22230000', $result['comparison']['delta']);
        self::assertSame([
            'volume' => '4.66670000', 'price' => '6.00000000', 'discount' => '-1.00000000',
            'unit_cost' => '-1.44440000', 'refunds' => '0.00000000', 'shipping_income' => '1.00000000',
            'adjustments' => '-2.00000000', 'shipping_cost' => '-1.00000000', 'payment_cost' => '0.50000000',
            'returns_cost' => '-0.50000000', 'advertising_cost' => '-1.00000000'
        ], $result['comparison']['drivers']);
        $this->assertReconciles($result);
    }

    /**
     * Retain division remainders in price and cost effects.
     */
    public function testRepeatingUnitRatesReconcileAtEightPlaces(): void
    {
        $result = $this->compare(
            [
                $this->line(['qty' => '1', 'subtotal' => '4', 'unit_cost' => '0.3703']),
                $this->line(['row_id' => 2, 'qty' => '2', 'subtotal' => '6', 'unit_cost' => '0.3704'])
            ],
            [$this->line(['qty' => '2', 'subtotal' => '9', 'unit_cost' => '0.4444'])]
        )['USD'];
        self::assertSame('-0.77770000', $result['comparison']['delta']);
        self::assertSame('-2.96296667', $result['comparison']['drivers']['volume']);
        self::assertSame('2.33333333', $result['comparison']['drivers']['price']);
        self::assertSame('-0.14806666', $result['comparison']['drivers']['unit_cost']);
        $this->assertReconciles($result);
    }

    /**
     * Preserve prior-only currencies, new SKUs and header adjustments.
     */
    public function testAbsentActivityAndHeaderRows(): void
    {
        $result = $this->compare(
            [$this->line(['currency' => 'EUR']), $this->line(['sku' => 'OLD'])],
            [$this->line(['sku' => 'NEW']), $this->line([
                'sku' => '', 'kind' => 'creditmemo', 'row_id' => 0, 'qty' => '0', 'subtotal' => '0',
                'unit_cost' => '0', 'adjustments' => '-3'
            ])]
        );
        self::assertSame(['EUR', 'USD'], array_keys($result));
        self::assertSame('previous_only', $result['EUR']['comparison']['activity']);
        self::assertSame('-5.00000000', $result['EUR']['comparison']['delta']);
        $rows = array_column($result['USD']['rows'], null, 'key');
        self::assertSame('previous_only', $rows['OLD']['comparison']['activity']);
        self::assertSame('new', $rows['NEW']['comparison']['activity']);
        self::assertSame('-3.00000000', $rows['']['comparison']['drivers']['adjustments']);
        foreach ($result as $currency) {
            $this->assertReconciles($currency);
        }
    }

    /**
     * Apply actual partial recovery, retained cost and full reversal consistently.
     */
    public function testRefundPoliciesAndPartialRecovery(): void
    {
        $sale = $this->line(['qty' => '2', 'subtotal' => '40', 'unit_cost' => '4']);
        $credit = $this->line(['kind' => 'creditmemo', 'row_id' => 2, 'qty' => '2', 'subtotal' => '20',
            'unit_cost' => '4', 'recovered_qty' => '0.5']);
        foreach (['actual' => '-18.00000000', 'retain' => '-20.00000000', 'reverse' => '-12.00000000'] as $mode => $delta) {
            $result = $this->compare([$sale], [$sale, $credit], $mode)['USD'];
            self::assertSame($delta, $result['comparison']['delta']);
            self::assertSame($delta, $result['comparison']['drivers']['refunds']);
            $this->assertReconciles($result);
        }
    }

    /**
     * Missing prior evidence and provider review suppress impacts.
     */
    public function testIncompletePriorAndReview(): void
    {
        $prior = [$this->line(['unit_cost' => null])];
        $current = [$this->line([])];
        $incomplete = $this->compare($prior, $current)['USD'];
        self::assertSame('incomplete', $incomplete['comparison']['state']);
        self::assertSame(1, $incomplete['comparison']['previous_missing']);
        self::assertNull($incomplete['comparison']['delta']);
        self::assertSame([], $incomplete['comparison']['drivers']);
        $review = $this->compare($current, $current, 'reverse', true)['USD'];
        self::assertSame('review', $review['comparison']['state']);
        self::assertNull($review['rows'][0]['comparison']['delta']);
        self::assertSame([], $review['comparison']['drivers']);
    }

    /**
     * Reject independently corrupted currency totals even when SKU rows reconcile.
     */
    public function testRejectsCorruptedTotals(): void
    {
        $summary = (new Calculator())->summarize([$this->line([])], 'bridge', 'reverse');
        $corrupt = $summary;
        $corrupt['USD']['totals']['contribution'] = '6.00000000';
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Contribution changes do not reconcile.');
        (new ContributionBridge())->compare($summary, $corrupt);
    }

    /**
     * Summarize and compare source lines.
     *
     * @param array $prior
     * @param array $current
     * @param string $mode
     * @param bool $review
     * @return array
     */
    private function compare(array $prior, array $current, string $mode = 'reverse', bool $review = false): array
    {
        $calculator = new Calculator();
        return (new ContributionBridge())->compare(
            $calculator->summarize($prior, 'bridge', $mode),
            $calculator->summarize($current, 'bridge', $mode),
            $review
        );
    }

    /**
     * Check both row and currency driver balances.
     *
     * @param array $currency
     * @return void
     */
    private function assertReconciles(array $currency): void
    {
        foreach (array_merge([$currency['comparison']], array_column($currency['rows'], 'comparison')) as $comparison) {
            $sum = '0';
            foreach ($comparison['drivers'] as $impact) {
                $sum = bcadd($sum, $impact, 8);
            }
            self::assertSame($comparison['delta'], $sum);
        }
    }

    /**
     * Build a line with complete cost evidence.
     *
     * @param array $values
     * @return array
     */
    private function line(array $values): array
    {
        return $values + [
            'kind' => 'invoice', 'row_id' => 1, 'sku' => 'SKU', 'currency' => 'USD', 'order' => '10001',
            'date' => '2026-01-15', 'qty' => '1', 'subtotal' => '10', 'discount' => '0',
            'compensation' => '0', 'unit_cost' => '5', 'missing_costs' => []
        ];
    }
}
