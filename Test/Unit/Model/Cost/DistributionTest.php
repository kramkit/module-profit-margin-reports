<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Cost;

use KramKit\ProfitMarginReports\Model\Calculator;
use KramKit\ProfitMarginReports\Model\Cost\Allocator;
use KramKit\ProfitMarginReports\Model\Cost\Distribution;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DistributionTest extends TestCase
{
    private function event(string $category, string $amount, int $target = 0, bool $active = true): array
    {
        return [
            'category' => $category, 'amount' => $amount, 'line_id' => $target, 'order_id' => 5,
            'currency' => 'EUR', 'allocation' => 'sales', 'active' => $active, 'reference' => 'Partner'
        ];
    }

    private function line(int $id, string $subtotal = '50'): array
    {
        return [
            'row_id' => $id, 'currency' => 'EUR', 'kind' => 'invoice', 'sku' => 'A' . $id,
            'qty' => '1.0000', 'weight' => null, 'subtotal' => $subtotal, 'discount' => '0',
            'compensation' => '0', 'unit_cost' => '15.0000', 'source' => 'item_order', 'reason' => ''
        ];
    }

    private function calculate(array $items, array $lines, array $events): array
    {
        $resolved = (new Distribution(new Allocator()))->apply($items, $lines, $events);
        return (new Calculator())->summarize($resolved, 'line', 'actual')['EUR'];
    }

    public function testCustomerShippingDiscountProviderRebateAndExplicitZero(): void
    {
        $items = [[
            'kind' => 'invoice', 'order_id' => 5, 'shipping' => '10', 'header_discount' => '-7',
            'discount' => '4', 'shipping_compensation' => '0.5'
        ]];
        $lines = [['discount' => '4'] + $this->line(1, '54')];
        $events = [
            $this->event('shipping', '6'), $this->event('payment', '3'), $this->event('payment', '-1'),
            $this->event('advertising', '9', 0, false)
        ];
        $data = $this->calculate($items, $lines, $events);
        self::assertSame('7.5000', $data['totals']['shipping_income']);
        self::assertSame('57.5000', $data['totals']['revenue']);
        self::assertSame('35.00000000', $data['totals']['profit']);
        self::assertSame('34.50000000', $data['totals']['after_fulfillment']);
        self::assertNull($data['totals']['contribution']);
        self::assertSame('advertising', $data['totals']['missing_costs']);
        self::assertCount(4, $data['rows'][0]['cost_events']);
        $events[] = $this->event('advertising', '0');
        $total = $this->calculate($items, $lines, $events)['totals'];
        self::assertSame('34.50000000', $total['contribution']);
        self::assertSame('60.00', $total['contribution_margin']);
        self::assertSame(0, $total['unsettled']);
    }

    public function testDirectCostsDoNotCoverOtherItems(): void
    {
        $data = $this->calculate([['kind' => 'invoice', 'order_id' => 5]], [$this->line(1), $this->line(2)], [
            $this->event('shipping', '2.0001'), $this->event('payment', '3', 1),
            $this->event('advertising', '0')
        ]);
        self::assertSame('30.99990000', $data['rows'][0]['contribution']);
        self::assertSame('direct', $data['rows'][0]['cost_events'][1]['method']);
        self::assertSame('payment', $data['rows'][1]['missing_costs']);
        self::assertNull($data['totals']['after_fulfillment']);
        self::assertSame(1, $data['totals']['unsettled']);
        self::assertSame('2.0001', $data['totals']['shipping_cost']);
    }

    public function testNoRecoveryRequiresEvidenceAndCanResolveAnUnknownUnitCost(): void
    {
        $items = [['kind' => 'creditmemo', 'order_id' => 5]];
        $lines = [['kind' => 'creditmemo', 'unit_cost' => null, 'reason' => 'missing'] + $this->line(1)];
        $events = [$this->event('payment', '-2'), $this->event('returns', '4')];
        $unknown = $this->calculate($items, $lines, $events);
        self::assertSame('recovery', $unknown['rows'][0]['reason']);
        self::assertNull($unknown['totals']['profit']);
        $events[] = $this->event('recovery', '0', 1);
        $data = $this->calculate($items, $lines, $events);
        self::assertSame('0.00000000', $data['totals']['cogs']);
        self::assertSame('-52.00000000', $data['totals']['contribution']);
        self::assertNull($data['totals']['contribution_margin']);
        self::assertNull($data['totals']['credit_cost']);
    }

    #[DataProvider('invalidEvents')]
    public function testRejectsInconsistentSettlementTargets(array $changes): void
    {
        $this->expectException(LocalizedException::class);
        $this->calculate(
            [['order_id' => 5, 'kind' => 'creditmemo']],
            [['kind' => 'creditmemo'] + $this->line(1)],
            [$changes + $this->event('recovery', '1', 1)]
        );
    }

    public static function invalidEvents(): array
    {
        return [
            [['line_id' => 99]], [['line_id' => 0]], [['currency' => 'USD']],
            [['order_id' => 6]], [['amount' => '1.0001']], [['amount' => '-1']]
        ];
    }
}
