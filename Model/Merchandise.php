<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

use Generator;
use Magento\Framework\Exception\LocalizedException;

/** Resolve financial rows and order-time cost evidence before any SKU filtering. */
class Merchandise
{
    /**
     * Resolve financial rows and historical costs for one document.
     *
     * @param array $items
     * @param Period|null $period
     */
    public function resolve(array $items, ?Period $period = null): Generator
    {
        $header = $items[0];
        $currency = $header['currency'] ?: $header['order_currency'];
        if (!preg_match('/^[A-Z]{3}$/D', (string)$currency)
            || ($header['order_currency'] && $currency !== $header['order_currency'])
            || (string)$header['order_number'] === ''
        ) {
            throw new LocalizedException(__('Check document currency, order references and store assignments.'));
        }

        $parents = $children = $seen = [];
        $subtotal = '0';
        foreach ($items as $item) {
            if ($item['row_id'] === null) {
                continue;
            }
            if (!$item['item_id'] || $item['qty'] === null || bccomp($item['qty'], '0', 4) < 0) {
                throw new LocalizedException(__('Check quantities and order links on document %1.', $header['number']));
            }
            $subtotal = bcadd($subtotal, $item['subtotal'] ?? '0', 4);
            if (bccomp($item['qty'], '0', 4) === 0 && !$this->priced($item)) {
                continue;
            }
            if (isset($seen[$item['item_id']])) {
                throw new LocalizedException(__('Duplicate order item on document %1.', $header['number']));
            }
            $seen[$item['item_id']] = true;
            if ($item['parent_item_id']) {
                $children[$item['parent_item_id']][] = $item;
            } else {
                $parents[$item['item_id']] = $item;
            }
        }
        if (array_diff_key($children, $parents)
            || ($header['doc_subtotal'] !== null && bccomp($header['doc_subtotal'], $subtotal, 4) !== 0)
        ) {
            throw new LocalizedException(
                __('Item rows do not reconcile to document %1. Check its subtotal and parent items.', $header['number'])
            );
        }

        $context = [
            'currency' => $currency,
            'kind' => $header['kind'],
            'document' => $header['kind'] . ' #' . ($header['number'] ?? $header['doc_id']),
            'date' => $period?->localTime($header['created_at']) ?? $header['created_at'],
            'number' => (string)($header['number'] ?? ''),
            'document_id' => (int)($header['doc_id'] ?? 0),
            'order' => (string)$header['order_number']
        ];
        if (!$parents && $period !== null && isset($header['order_id'])) {
            // Shipping-only refunds and standalone adjustments have no SKU to absorb them.
            yield $context + [
                'row_id' => 0, 'sku' => '', 'qty' => '0.0000', 'weight' => null,
                'subtotal' => '0.0000', 'discount' => '0.0000', 'compensation' => '0.0000',
                'unit_cost' => '0.0000', 'source' => 'header', 'reason' => ''
            ];
        }
        foreach ($parents as $id => $item) {
            $parts = $children[$id] ?? [];
            if ($item['product_type'] === 'configurable' && count($parts) === 1 && !$this->priced($parts[0])) {
                // The child's dummy quantity can be the original ordered quantity on partial invoices.
                yield $context + $this->line($item, $parts[0], 'variant');
            } elseif ($item['product_type'] === 'bundle' && $parts && !$this->priced($item)
                && array_filter($parts, $this->priced(...))
            ) {
                foreach ($parts as $part) {
                    yield $context + $this->line($part, $part, 'component');
                }
            } elseif ($parts || in_array($item['product_type'], ['bundle', 'configurable'], true)) {
                if (array_filter($parts, $this->priced(...))) {
                    throw new LocalizedException(
                        __('Check parent and child amounts on document %1.', $header['number'])
                    );
                }
                // Do not guess how much component cost belongs to a fixed-price or incomplete composite.
                yield $context + $this->line($item, $item, 'unresolved');
            } else {
                yield $context + $this->line($item, $item, 'item');
            }
        }
    }

    /**
     * Check whether an item carries a financial amount.
     *
     * @param array $item
     */
    private function priced(array $item): bool
    {
        foreach (['subtotal', 'discount', 'compensation'] as $key) {
            if (bccomp($item[$key] ?? '0', '0', 4) !== 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Build a report line from financial and cost evidence.
     *
     * @param array $item
     * @param array $stock
     * @param string $role
     */
    private function line(array $item, array $stock, string $role): array
    {
        $sku = (string)$stock['sku'] === '' ? $stock['order_sku'] : $stock['sku'];
        if ((string)$sku === '' || $item['subtotal'] === null || bccomp($item['qty'], '0', 4) <= 0) {
            throw new LocalizedException(__('Check the SKU, quantity and amount on document %1.', $item['number']));
        }
        $cost = $stock['doc_cost'] ?? $stock['order_cost'];
        $reason = match (true) {
            $role === 'unresolved' => 'composite',
            $cost === null => 'missing',
            bccomp($cost, '0', 4) === 0 => 'zero',
            bccomp($cost, '0', 4) < 0 => 'negative',
            default => ''
        };
        return [
            'sku' => (string)$sku,
            'row_id' => (int)$item['row_id'],
            'qty' => $item['qty'],
            'weight' => $stock['weight'] ?? null,
            'subtotal' => $item['subtotal'],
            'discount' => $item['discount'] ?? '0.0000',
            'compensation' => $item['compensation'] ?? '0.0000',
            'unit_cost' => $reason === '' ? $cost : null,
            'source' => $role . ($stock['doc_cost'] === null ? '_order' : '_document'),
            'reason' => $reason
        ];
    }
}
