<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

use Magento\Framework\Exception\LocalizedException;

/** Explain changes in contribution using each SKU's previous invoice economics. */
class ContributionBridge
{
    public const DRIVERS = [
        'volume', 'price', 'discount', 'unit_cost', 'refunds', 'shipping_income', 'adjustments',
        'shipping_cost', 'payment_cost', 'returns_cost', 'advertising_cost'
    ];

    /**
     * Align currencies and SKUs. Absence means zero activity, missing evidence never does.
     *
     * @param array $prior
     * @param array $current
     * @param bool $review
     */
    public function compare(array $prior, array $current, bool $review = false): array
    {
        $empty = (new Totals())->metrics();
        $output = [];
        foreach (array_keys($prior + $current) as $currency) {
            $old = array_column($prior[$currency]['rows'] ?? [], null, 'key');
            $new = array_column($current[$currency]['rows'] ?? [], null, 'key');
            $rows = [];
            $sum = array_fill_keys(self::DRIVERS, '0.00000000');
            foreach (array_keys($old + $new) as $key) {
                $previous = $old[$key] ?? $empty;
                $row = $new[$key] ?? ['key' => (string)$key] + $empty;
                $row['comparison'] = $this->change($previous, $row, $review);
                foreach ($row['comparison']['drivers'] as $field => $amount) {
                    $sum[$field] = bcadd($sum[$field], $amount, 8);
                }
                unset($row['invoice_basis']);
                $rows[] = $row;
            }
            usort($rows, static function (array $a, array $b): int {
                $left = $a['comparison']['delta'];
                $right = $b['comparison']['delta'];
                return (($left !== null) <=> ($right !== null))
                    ?: bccomp($left ?? '0', $right ?? '0', 8)
                    ?: strcmp($a['key'], $b['key']);
            });
            $totals = $current[$currency]['totals'] ?? $empty;
            $comparison = $this->change($prior[$currency]['totals'] ?? $empty, $totals, $review, $sum);
            $output[$currency] = compact('totals', 'comparison', 'rows');
        }
        ksort($output);
        return $output;
    }

    /**
     * Verify both each SKU and the sum of SKU impacts against independently aggregated contributions.
     *
     * @param array $old
     * @param array $new
     * @param bool $review
     * @param array|null $sum
     */
    private function change(array $old, array $new, bool $review, ?array $sum = null): array
    {
        $state = match (true) {
            $review => 'review',
            $old['contribution'] === null || $new['contribution'] === null => 'incomplete',
            default => 'complete'
        };
        $delta = $points = null;
        $drivers = [];
        if ($state === 'complete') {
            $delta = bcsub($new['contribution'], $old['contribution'], 8);
            if ($old['contribution_margin'] !== null && $new['contribution_margin'] !== null) {
                $points = bcsub($new['contribution_margin'], $old['contribution_margin'], 2);
            }
            $drivers = $sum ?? $this->impacts($old, $new);
            $balance = $delta;
            foreach ($drivers as $impact) {
                $balance = bcsub($balance, $impact, 8);
            }
            if (bccomp($balance, '0', 8) !== 0) {
                throw new LocalizedException(__('Contribution changes do not reconcile. Check the source documents.'));
            }
        }
        return [
            'state' => $state,
            'activity' => !$old['lines'] ? 'new' : (!$new['lines'] ? 'previous_only' : 'both'),
            'previous_contribution' => $old['contribution'],
            'previous_margin' => $old['contribution_margin'],
            'previous_revenue' => $old['revenue'],
            'previous_missing' => $old['missing'],
            'previous_missing_costs' => $old['missing_costs'],
            'delta' => $delta,
            'margin_points' => $points,
            'drivers' => $drivers
        ];
    }

    /**
     * Value the quantity change at previous gross prices and costs. Keep division remainders in rate effects.
     *
     * @param array $old
     * @param array $new
     */
    private function impacts(array $old, array $new): array
    {
        $zero = ['qty' => '0', 'subtotal' => '0', 'cost' => '0'];
        $before = ($old['invoice_basis'] ?? []) + $zero;
        $after = ($new['invoice_basis'] ?? []) + $zero;
        $qty = bcsub($after['qty'], $before['qty'], 4);
        $sales = bcsub($after['subtotal'], $before['subtotal'], 8);
        $cost = bcsub($after['cost'], $before['cost'], 8);
        $volumeSales = $sales;
        $volumeCost = $cost;
        if (bccomp($before['qty'], '0', 4) > 0) {
            $volumeSales = bcdiv(bcmul($qty, $before['subtotal'], 12), $before['qty'], 8);
            $volumeCost = bcdiv(bcmul($qty, $before['cost'], 12), $before['qty'], 8);
        }
        $change = static fn (string $field): string => bcsub($new[$field], $old[$field], 8);
        $effects = [
            'volume' => bcsub($volumeSales, $volumeCost, 8),
            'price' => bcsub($sales, $volumeSales, 8),
            'discount' => bcsub($change('sales'), $sales, 8),
            'unit_cost' => bcsub($volumeCost, $cost, 8),
            'refunds' => bcsub(bcsub($cost, $change('cogs'), 8), $change('refunds'), 8),
            'shipping_income' => $change('shipping_income'),
            'adjustments' => $change('adjustments')
        ];
        foreach (['shipping_cost', 'payment_cost', 'returns_cost', 'advertising_cost'] as $field) {
            $effects[$field] = bcsub($old[$field], $new[$field], 8);
        }
        return $effects;
    }
}
