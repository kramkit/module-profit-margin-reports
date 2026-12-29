<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

class Calculator
{
    public const DETAIL_GROUPS = ['line', 'issues', 'loss'];

    /**
     * Aggregate merchandise lines by currency and the selected grouping.
     *
     * @param iterable $lines
     * @param string $group
     * @param string $returns
     * @param string $sku
     */
    public function summarize(iterable $lines, string $group, string $returns, string $sku = ''): array
    {
        $totals = $buckets = $details = $invoices = [];
        $detail = in_array($group, self::DETAIL_GROUPS, true);
        foreach ($lines as $line) {
            if ($sku !== '' && $sku !== $line['sku']) {
                continue;
            }
            $currency = $line['currency'];
            $args = $this->arguments($line, $returns);
            [, , $cost, $refund, , $line] = $args;
            $key = match ($group) {
                'sku', 'bridge' => $line['sku'],
                'order' => $line['order'],
                'day' => substr($line['date'], 0, 10),
                'line', 'issues', 'loss' => $line['kind'] . '-' . ($line['row_id'] ?: 'header-' . $line['document_id']),
                default => throw new \InvalidArgumentException((string)__('Choose a valid grouping.'))
            };
            if ($detail) {
                $single = new Totals();
                $single->add(...$args);
                $metrics = $single->metrics();
                if ($group === 'issues' && !$metrics['missing'] && !$metrics['unsettled']) {
                    continue;
                }
                if ($group === 'loss' && ($refund || !$line['row_id'] || $metrics['contribution'] === null
                    || bccomp($metrics['contribution'], '0', 8) >= 0)
                ) {
                    continue;
                }
                if (!$refund && $line['row_id'] && $metrics['contribution'] !== null
                    && bccomp($metrics['contribution'], '0', 8) < 0
                ) {
                    $metrics['loss_stage'] = match (true) {
                        bccomp($metrics['profit'], '0', 8) < 0 => 'merchandise',
                        bccomp($metrics['after_fulfillment'], '0', 8) < 0 => 'fulfillment',
                        default => 'advertising'
                    };
                }
                $details[$currency][] = ['key' => (string)$key] + $metrics + $line;
            } else {
                if ($group === 'bridge' && !$refund) {
                    $previous = $invoices[$currency][$key] ?? [];
                    $invoices[$currency][$key] = [
                        'qty' => bcadd($previous['qty'] ?? '0', $line['qty'], 4),
                        'subtotal' => bcadd($previous['subtotal'] ?? '0', $line['subtotal'], 4),
                        'cost' => bcadd($previous['cost'] ?? '0', $cost ?? '0', 8)
                    ];
                }
                $buckets[$currency][$key] ??= new Totals();
                $buckets[$currency][$key]->add(...$args);
            }
            $totals[$currency] ??= new Totals();
            $totals[$currency]->add(...$args);
        }

        $output = [];
        ksort($totals);
        foreach ($totals as $currency => $total) {
            $rows = $details[$currency] ?? [];
            foreach ($buckets[$currency] ?? [] as $key => $bucket) {
                $row = ['key' => (string)$key] + $bucket->metrics();
                if ($group === 'bridge') {
                    $row['invoice_basis'] = $invoices[$currency][$key] ?? [];
                }
                $rows[] = $row;
            }
            if ($group === 'issues') {
                usort($rows, static fn (array $a, array $b): int =>
                    bccomp(ltrim($b['revenue'], '-'), ltrim($a['revenue'], '-'), 4) ?: strcmp($a['key'], $b['key']));
            } elseif ($group === 'loss') {
                usort($rows, static fn (array $a, array $b): int =>
                    bccomp($a['contribution'], $b['contribution'], 8) ?: strcmp($a['key'], $b['key']));
            }
            if ($group === 'sku' || $group === 'order') {
                // Prioritize unresolved COGS, then rank by the deepest available profit measure.
                usort($rows, static function (array $a, array $b): int {
                    return (($b['missing'] > 0) <=> ($a['missing'] > 0))
                        ?: bccomp($b['exposure'], $a['exposure'], 4)
                        ?: bccomp(
                            $a['contribution'] ?? $a['after_fulfillment'] ?? $a['profit'] ?? '0',
                            $b['contribution'] ?? $b['after_fulfillment'] ?? $b['profit'] ?? '0',
                            8
                        )
                        ?: strcmp($a['key'], $b['key']);
                });
            }
            $output[$currency] = ['totals' => $total->metrics(), 'rows' => $rows];
        }
        return $output;
    }

    /**
     * Apply the same credit policy and precision to live and indexed calculations.
     *
     * @param array $line
     * @param string $returns
     */
    public function arguments(array $line, string $returns): array
    {
        $refund = $line['kind'] === 'creditmemo';
        $amount = bcadd(bcsub($line['subtotal'], $line['discount'], 4), $line['compensation'], 4);
        $cost = $line['unit_cost'] === null ? null : bcmul($line['unit_cost'], $line['qty'], 8);
        if ($refund && $returns === 'actual' && $line['row_id'] !== 0) {
            if (!isset($line['recovered_qty'])) {
                $line['reason'] = 'recovery';
                $line['missing_costs'][] = 'recovery';
            } elseif (bccomp($line['recovered_qty'], '0', 4) === 0) {
                $line['source'] = 'retained';
                $line['reason'] = '';
            }
        } elseif ($refund && $returns === 'retain' && $line['row_id'] !== 0) {
            $line['source'] = 'retained';
            $line['reason'] = '';
        }
        return [$line['qty'], $amount, $cost, $refund, $returns === 'retain', $line, $returns === 'actual'];
    }
}
