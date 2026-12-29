<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

use SplTempFileObject;

/** Consistent exports for the Admin download and the CLI. */
class Csv
{
    public const METRICS = [
        'lines', 'missing', 'units', 'sales', 'refunds', 'net', 'covered_profit',
        'exposure', 'coverage', 'value_coverage', 'credit_lines', 'credit_cost', 'cogs', 'profit', 'margin',
        'shipping_income', 'adjustments', 'revenue', 'shipping_cost', 'payment_cost', 'returns_cost',
        'after_fulfillment', 'advertising_cost', 'contribution', 'contribution_margin', 'unsettled', 'missing_costs',
    ];

    private const CHANGE = [
        'activity', 'previous_contribution', 'previous_margin', 'previous_revenue', 'previous_missing',
        'previous_missing_costs', 'delta', 'margin_points'
    ];

    public const DETAILS = [
        'document', 'date', 'order', 'sku', 'reason', 'source', 'unit_cost', 'subtotal', 'discount', 'compensation',
        'row_id', 'recovered_qty', 'cost_events', 'original_unit_cost', 'original_source', 'original_reason',
        'loss_stage',
    ];

    /**
     * Render one total and zero or more detail rows per currency.
     *
     * @param array $result
     */
    public function render(array $result): string
    {
        $context = array_intersect_key($result, array_flip(['store_id', 'from', 'to', 'timezone', 'group', 'returns']));
        $context['filter_sku'] = $result['sku'];
        $context['filter_order'] = $result['order'];
        $context['provider_review'] = !empty($result['provider_review']) ? '1' : '0';
        $context['target'] = $result['target'] ?? '';
        $columns = [
            'currency', 'row_type', 'key', ...array_keys($context), ...self::DETAILS, ...self::METRICS,
            'target_status', 'break_even_revenue', 'target_revenue', 'discount_room', 'price_gap'
        ];
        $numeric = array_fill_keys([
            ...self::METRICS, ...self::CHANGE, 'unit_cost', 'subtotal', 'discount', 'compensation'
        ], true);
        if (isset($result['baseline'])) {
            $context['baseline_from'] = $result['baseline']['from'];
            $context['baseline_to'] = $result['baseline']['to'];
            array_push($columns, 'baseline_from', 'baseline_to', 'comparison_state', ...self::CHANGE);
            foreach (ContributionBridge::DRIVERS as $driver) {
                $columns[] = 'impact_' . $driver;
                $numeric['impact_' . $driver] = true;
            }
        }
        $file = new SplTempFileObject(-1);
        $file->fputcsv($columns, ',', '"', '');
        foreach ($result['currencies'] as $currency => $data) {
            $common = ['currency' => $currency] + $context;
            $total = ['row_type' => 'total', 'key' => 'Total'] + $data['totals'];
            if (isset($data['comparison'])) {
                $total['comparison'] = $data['comparison'];
            }
            $this->write($file, $columns, $numeric, $common + $total);
            foreach ($data['rows'] as $row) {
                $this->write($file, $columns, $numeric, $common + ['row_type' => 'row'] + $row);
            }
        }
        $bytes = $file->ftell();
        $file->rewind();
        return $file->fread($bytes);
    }

    /**
     * Prefix formula-like text while keeping signed numbers in calculated columns numeric.
     *
     * @param SplTempFileObject $file
     * @param array $columns
     * @param array $numeric
     * @param array $row
     */
    private function write(SplTempFileObject $file, array $columns, array $numeric, array $row): void
    {
        if (isset($row['comparison'])) {
            $row += $row['comparison'];
            $row['comparison_state'] = $row['comparison']['state'];
            foreach ($row['comparison']['drivers'] as $field => $amount) {
                $row['impact_' . $field] = $amount;
            }
        }
        $cells = [];
        foreach ($columns as $column) {
            $cell = $row[$column] ?? '';
            $value = is_array($cell) ? json_encode($cell, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : (string)$cell;
            if ($value !== '' && preg_match('/\A(?:[\t\r\n]|[\s\p{C}\p{Z}]*[=+@＝＋＠－-])/u', $value)
                && !(isset($numeric[$column]) && preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/', $value))
            ) {
                $value = "'" . $value;
            }
            $cells[] = $value;
        }
        $file->fputcsv($cells, ',', '"', '');
    }
}
