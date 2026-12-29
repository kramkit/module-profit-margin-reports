<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Cost;

use Magento\Framework\Exception\LocalizedException;

/** Assign customer shipping, refund adjustments and external settlement evidence before filtering by SKU. */
class Distribution
{
    public const EXPENSES = ['shipping', 'payment', 'advertising', 'returns'];

    /**
     * Use the same precision and rounding rules for all allocations.
     *
     * @param Allocator $allocator
     */
    public function __construct(private readonly Allocator $allocator)
    {
    }

    /**
     * Reconcile each event with its full document and keep inactive revisions for inspection.
     *
     * @param array $items
     * @param array $lines
     * @param array $events
     * @param bool $history
     */
    public function apply(array $items, array $lines, array $events, bool $history = true): array
    {
        $header = $items[0];
        $credit = $header['kind'] === 'creditmemo';
        $required = $credit ? ['returns', 'payment'] : ['shipping', 'payment', 'advertising'];
        $adjustment = bcsub($header['adjustment_negative'] ?? '0', $header['adjustment_positive'] ?? '0', 4);
        $split = count($lines) === 1 && $lines[0]['row_id'] === 0
            ? static fn (string $amount): array => ['method' => 'header', 'shares' => [0 => $amount]]
            : $this->allocator->forDocument($lines);
        $income = $this->headerShares($this->shipping($items), $split);
        $adjustments = $this->headerShares($adjustment, $split);
        $result = [];
        foreach ($lines as $line) {
            $id = $line['row_id'];
            $line['shipping_income'] = $income[$id] ?? '0.0000';
            $line['adjustments'] = $adjustments[$id] ?? '0.0000';
            $line['cost_events'] = [];
            $line['recovered_qty'] = null;
            $line['missing_costs'] = array_fill_keys($required, true);
            foreach (self::EXPENSES as $name) {
                $line[$name . '_cost'] = '0.0000';
            }
            $result[$id] = $line;
        }
        foreach ($events as $event) {
            $this->post($result, $split, $event, (int)$header['order_id'], $history);
        }
        foreach ($result as $id => $line) {
            $result[$id]['missing_costs'] = array_keys($line['missing_costs']);
        }
        return $result;
    }

    /**
     * A credit memo reverses customer revenue. Provider settlements already carry their own sign.
     *
     * @param array $items
     */
    private function shipping(array $items): string
    {
        $header = $items[0];
        $discount = $header['header_discount'] ?? '0';
        foreach ($items as $item) {
            $discount = bcadd($discount, $item['discount'] ?? '0', 4);
        }
        $amount = bcadd($header['shipping'] ?? '0', $header['shipping_compensation'] ?? '0', 4);
        if (bccomp($discount, '0', 4) < 0) {
            $amount = bcadd($amount, $discount, 4);
        }
        return $header['kind'] === 'creditmemo' ? bcsub('0', $amount, 4) : $amount;
    }

    /**
     * Header zeroes have no allocation evidence to retain.
     *
     * @param string $amount
     * @param \Closure $split
     */
    private function headerShares(string $amount, \Closure $split): array
    {
        return bccomp($amount, '0', 4) === 0 ? [] : $split($amount, 'sales')['shares'];
    }

    /**
     * Apply a charge or a physical recovery directly or across all financial lines.
     *
     * @param array $result
     * @param \Closure $allocate
     * @param array $event
     * @param int $orderId
     * @param bool $history
     */
    private function post(
        array &$result,
        \Closure $allocate,
        array $event,
        int $orderId,
        bool $history
    ): void {
        $target = (int)$event['line_id'];
        $category = $event['category'];
        if ((int)$event['order_id'] !== $orderId || $event['currency'] !== $result[array_key_first($result)]['currency']
            || ($target && !isset($result[$target]))
            || !in_array($category, [...self::EXPENSES, 'recovery', 'unit_cost'], true)
        ) {
            throw new LocalizedException(__('Check the target and currency of the recorded costs on this document.'));
        }
        if (!$history && !$event['active']) {
            return;
        }
        $split = $target ? ['method' => 'direct', 'shares' => [$target => $event['amount']]]
            : $allocate($event['amount'], $event['allocation']);
        $details = $history ? array_intersect_key($event, array_flip([
            'category', 'source', 'reference', 'revision', 'cost_date', 'action', 'active', 'amount',
            'actor', 'recorded_at', 'allocation', 'line_id', 'note'
        ])) : [];
        foreach ($split['shares'] as $id => $share) {
            if ($history) {
                $result[$id]['cost_events'][] = $details + ['method' => $split['method'], 'share' => $share];
            }
            if (!$event['active']) {
                continue;
            }
            if ($category === 'unit_cost') {
                $this->correctUnit($result[$id], $event);
            } elseif ($category === 'recovery') {
                if (!$target || $result[$id]['kind'] !== 'creditmemo' || $result[$id]['recovered_qty'] !== null
                    || bccomp($share, '0', 4) < 0 || bccomp($share, $result[$id]['qty'], 4) > 0
                ) {
                    throw new LocalizedException(__('Check recovered quantities against the credit memo.'));
                }
                $result[$id]['recovered_qty'] = $share;
            } else {
                $field = $category . '_cost';
                $result[$id][$field] = bcadd($result[$id][$field], $share, 4);
                unset($result[$id]['missing_costs'][$category]);
            }
        }
    }

    /**
     * Replace only the historical cost on the selected financial line, before applying the return policy.
     *
     * @param array $line
     * @param array $event
     */
    private function correctUnit(array &$line, array $event): void
    {
        $cost = $event['amount'];
        if (!$event['line_id'] || $line['source'] === 'correction' || trim($event['note'] ?? '') === ''
            || bccomp($cost, '0', 4) < 0 || (bccomp($cost, '0', 4) === 0) !== ($event['allocation'] === 'free')
        ) {
            throw new LocalizedException(__('Check the unit cost correction and its evidence.'));
        }
        $line['original_unit_cost'] = $line['unit_cost'];
        $line['original_source'] = $line['source'];
        $line['original_reason'] = $line['reason'];
        $line['unit_cost'] = $cost;
        $line['source'] = 'correction';
        $line['reason'] = '';
    }
}
