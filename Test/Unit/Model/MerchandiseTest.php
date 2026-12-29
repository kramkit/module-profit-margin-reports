<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use KramKit\ProfitMarginReports\Model\Merchandise;
use KramKit\ProfitMarginReports\Model\Period;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MerchandiseTest extends TestCase
{
    #[DataProvider('costs')]
    public function testMissingZeroAndNegativeCostsAreUnresolved(?string $documentCost, ?string $orderCost, string $reason): void
    {
        $item = $this->item(['doc_cost' => $documentCost, 'order_cost' => $orderCost]);
        $line = $this->resolve([$item])[0];
        self::assertNull($line['unit_cost']);
        self::assertSame($reason, $line['reason']);
    }

    public static function costs(): array
    {
        return [
            'missing' => [null, null, 'missing'],
            'zero document cost is authoritative' => ['0.0000', '10.0000', 'zero'],
            'negative document cost is authoritative' => ['-2.0000', '10.0000', 'negative'],
            'zero order cost' => [null, '0.0000', 'zero'],
            'negative order cost' => [null, '-2.0000', 'negative'],
        ];
    }

    public function testConfigurableUsesFinancialParentQuantityAndVariantCost(): void
    {
        $parent = $this->item(['product_type' => 'configurable', 'qty' => '2.0000', 'sku' => 'PARENT']);
        $child = $this->item([
            'row_id' => 2, 'item_id' => 12, 'parent_item_id' => 11, 'product_type' => 'simple',
            'qty' => '10.0000', 'subtotal' => '0.0000', 'sku' => 'Café-東京',
            'doc_cost' => null, 'order_cost' => '3.2500',
        ]);
        $lines = $this->resolve([$parent, $child]);
        self::assertCount(1, $lines);
        self::assertSame('2.0000', $lines[0]['qty']);
        self::assertSame('Café-東京', $lines[0]['sku']);
        self::assertSame('3.2500', $lines[0]['unit_cost']);
        self::assertSame('variant_order', $lines[0]['source']);
    }

    public function testFixedPriceBundleIsHeldForReview(): void
    {
        $parent = $this->item(['product_type' => 'bundle', 'sku' => 'BUNDLE']);
        $child = $this->item(['row_id' => 2, 'item_id' => 12, 'parent_item_id' => 11,
            'product_type' => 'simple', 'subtotal' => '0.0000', 'sku' => 'PART']);
        $lines = $this->resolve([$parent, $child]);
        self::assertCount(1, $lines);
        self::assertSame('BUNDLE', $lines[0]['sku']);
        self::assertSame('composite', $lines[0]['reason']);
        self::assertNull($lines[0]['unit_cost']);
    }

    public function testDynamicBundleUsesComponentAmountsAndQuantities(): void
    {
        $parent = $this->item(['product_type' => 'bundle', 'subtotal' => '0.0000', 'doc_subtotal' => '30.0000']);
        $first = $this->item(['row_id' => 2, 'item_id' => 12, 'parent_item_id' => 11,
            'product_type' => 'simple', 'subtotal' => '10.0000', 'qty' => '2.0000', 'sku' => 'A']);
        $second = $this->item(['row_id' => 3, 'item_id' => 13, 'parent_item_id' => 11,
            'product_type' => 'simple', 'subtotal' => '20.0000', 'qty' => '4.0000', 'sku' => 'B']);
        $lines = $this->resolve([$parent, $first, $second]);
        self::assertCount(2, $lines);
        self::assertSame(['A', 'B'], array_column($lines, 'sku'));
        self::assertSame(['2.0000', '4.0000'], array_column($lines, 'qty'));
        self::assertSame(['component_document', 'component_document'], array_column($lines, 'source'));
    }

    public function testUnreconciledSubtotalIsRejectedBeforeFiltering(): void
    {
        $this->expectException(LocalizedException::class);
        $this->resolve([$this->item(['doc_subtotal' => '11.0000'])]);
    }

    public function testPricedParentAndChildAreRejected(): void
    {
        $parent = $this->item(['product_type' => 'bundle', 'doc_subtotal' => '20.0000']);
        $child = $this->item(['row_id' => 2, 'item_id' => 12, 'parent_item_id' => 11, 'product_type' => 'simple']);
        $this->expectException(LocalizedException::class);
        $this->resolve([$parent, $child]);
    }

    private function resolve(array $items): array
    {
        return iterator_to_array((new Merchandise())->resolve($items, new Period('2026-01-01', '2026-01-31', 'UTC')));
    }

    private function item(array $values): array
    {
        return $values + [
            'kind' => 'invoice', 'doc_id' => 1, 'number' => '1001', 'created_at' => '2026-01-15 12:00:00',
            'currency' => 'USD', 'order_currency' => 'USD', 'order_number' => '10001', 'doc_subtotal' => '10.0000',
            'row_id' => 1, 'item_id' => 11, 'parent_item_id' => null, 'product_type' => 'simple', 'sku' => 'SKU',
            'order_sku' => 'SKU', 'qty' => '1.0000', 'subtotal' => '10.0000', 'discount' => '0.0000',
            'compensation' => '0.0000', 'doc_cost' => '5.0000', 'order_cost' => '4.0000',
        ];
    }
}
