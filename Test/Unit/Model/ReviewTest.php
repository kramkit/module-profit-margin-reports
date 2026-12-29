<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Calculator;
use KramKit\ProfitMarginReports\Model\Cost\Input;
use KramKit\ProfitMarginReports\Model\MarginTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReviewTest extends TestCase
{
    public function testQueueSortsByAbsoluteExposureAndTotalsOnlySelectedLines(): void
    {
        $lines = [
            $this->sale(1, '300', '50'),
            $this->sale(2, '42', '10', ['payment']),
            $this->sale(3, '900', null),
            ['kind' => 'creditmemo'] + $this->sale(4, '87', null)
        ];
        $result = (new Calculator())->summarize($lines, 'issues', 'reverse')['EUR'];
        self::assertSame(['invoice-3', 'creditmemo-4', 'invoice-2'], array_column($result['rows'], 'key'));
        self::assertSame(3, $result['totals']['lines']);
        self::assertSame('855.0000', $result['totals']['net']);
        self::assertSame('987.0000', $result['totals']['exposure']);
        self::assertSame(1, $result['totals']['unsettled']);
        self::assertNull($result['totals']['contribution']);
        $retain = (new Calculator())->summarize($lines, 'issues', 'retain')['EUR'];
        self::assertSame(['invoice-3', 'invoice-2'], array_column($retain['rows'], 'key'));
    }

    public function testLossViewExcludesCreditsAndUnknownsAndSortsByRealizedContribution(): void
    {
        $lines = [
            $this->sale(1, '100', '50'),
            $this->sale(2, '5', '8'),
            $this->sale(3, '12', '40', ['shipping']),
            ['kind' => 'creditmemo'] + $this->sale(4, '120', '10'),
            ['advertising_cost' => '16.1000'] + $this->sale(5, '70', '60'),
            $this->sale(6, '70', null)
        ];
        $result = (new Calculator())->summarize($lines, 'loss', 'reverse')['EUR'];
        self::assertSame(['invoice-5', 'invoice-2'], array_column($result['rows'], 'key'));
        self::assertSame(['advertising', 'merchandise'], array_column($result['rows'], 'loss_stage'));
        self::assertSame(2, $result['totals']['lines']);
        self::assertSame('7.00000000', $result['totals']['profit']);
        self::assertSame('-9.10000000', $result['totals']['contribution']);
        self::assertSame([], (new Calculator())->summarize($lines, 'loss', 'actual', 'SKU-3'));
    }

    public function testExplicitFreeUnitAndQuotedEvidence(): void
    {
        $header = implode(',', Input::FIELDS);
        $csv = "invoice,INV-01,,,,unit_cost,0,EUR,erp,bill-12,1,free,5,2026-01-11,post,\"Gift, sample lot 45\"";
        $row = (new Input())->parse($header . "\n" . $csv)[0];
        self::assertSame('Gift, sample lot 45', $row['note']);
        self::assertSame('0.0000', $row['amount']);
        self::assertSame('free', $row['allocation']);
    }

    #[DataProvider('badCorrections')]
    public function testRejectUnconfirmedCorrections(array $change): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Input())->normalize($change + [
            'type' => 'invoice', 'document' => 'INV-10', 'category' => 'unit_cost', 'line' => '55',
            'currency' => 'EUR', 'amount' => '12', 'source' => 'erp', 'reference' => 'bill-12',
            'note' => 'Supplier receipt 123', 'date' => '2026-01-01'
        ]);
    }

    public static function badCorrections(): array
    {
        return [
            [['line' => '']], [['note' => '']], [['amount' => '0']], [['amount' => '-1']],
            [['note' => str_repeat('a', 256)]], [['allocation' => 'free']], [['allocation' => 'qty']],
            [['category' => 'shipping', 'allocation' => 'free']]
        ];
    }

    public function testOpenProviderDayWithholdsAdviceEvenOnCompleteLines(): void
    {
        $result = (new MarginTarget())->assess([
            'credit_lines' => 0, 'revenue' => '100', 'net' => '100', 'contribution' => '50'
        ], '20.00', true);
        self::assertSame('review', $result['target_status']);
        self::assertNull($result['discount_room']);
        self::assertNull($result['price_gap']);
    }

    private function sale(int $id, string $subtotal, ?string $cost, array $missing = []): array
    {
        return [
            'sku' => 'SKU-' . $id, 'kind' => 'invoice', 'row_id' => $id, 'qty' => '1',
            'subtotal' => $subtotal, 'unit_cost' => $cost, 'discount' => '0', 'compensation' => '0',
            'currency' => 'EUR', 'missing_costs' => $missing
        ];
    }
}
