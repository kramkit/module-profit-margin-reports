<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

/** Four-place document amounts and four-place quantities can produce eight-place extended costs. */
class Totals
{
    /**
     * Number of source lines.
     *
     * @var int
     */
    private int $lines = 0;

    /**
     * Number of lines without usable cost evidence.
     *
     * @var int
     */
    private int $missing = 0;

    /**
     * Net units after refunds.
     *
     * @var string
     */
    private string $units = '0';

    /**
     * Sales excluding tax.
     *
     * @var string
     */
    private string $sales = '0.0000';

    /**
     * Refunded merchandise amounts.
     *
     * @var string
     */
    private string $refunds = '0.0000';

    /**
     * Extended costs for lines with evidence.
     *
     * @var string
     */
    private string $knownCost = '0.00000000';

    /**
     * Net revenue for lines with cost evidence.
     *
     * @var string
     */
    private string $knownNet = '0.0000';

    /**
     * Absolute amount without cost evidence.
     *
     * @var string
     */
    private string $exposure = '0.0000';

    /**
     * Absolute sales and refund amounts.
     *
     * @var string
     */
    private string $activity = '0.0000';

    /**
     * Recorded cost on credit memo lines.
     *
     * @var ?string
     */
    private ?string $creditCost = '0.00000000';

    /**
     * Number of credit memo lines.
     *
     * @var int
     */
    private int $creditLines = 0;

    /** @var array Amounts recorded to date, including provider rebates. */
    private array $settlements = [
        'shipping_income' => '0.0000', 'adjustments' => '0.0000', 'shipping_cost' => '0.0000',
        'payment_cost' => '0.0000', 'returns_cost' => '0.0000', 'advertising_cost' => '0.0000'
    ];

    /** @var array Required inputs still missing on at least one included line. */
    private array $gaps = [];

    /** @var int Lines missing a required settlement. */
    private int $unsettled = 0;

    /**
     * Accumulate a sale or refund with its cost evidence.
     *
     * @param string $units
     * @param string $amount
     * @param ?string $cost
     * @param bool $refund
     * @param bool $retain
     * @param array $line
     * @param bool $actual
     */
    public function add(
        string $units,
        string $amount,
        ?string $cost,
        bool $refund,
        bool $retain = false,
        array $line = [],
        bool $actual = false
    ): void {
        ++$this->lines;
        foreach ($this->settlements as $field => $sum) {
            $settlement = $line[$field] ?? '0.0000';
            if ($settlement !== '0.0000') {
                $this->settlements[$field] = bcadd($sum, $settlement, 4);
            }
        }
        $missing = $line['missing_costs']
            ?? ($refund ? ['returns', 'payment'] : ['shipping', 'payment', 'advertising']);
        if ($missing) {
            ++$this->unsettled;
            $this->gaps += array_fill_keys($missing, true);
        }
        $this->activity = bcadd($this->activity, ltrim($amount, '-'), 4);
        if ($refund) {
            ++$this->creditLines;
            $this->creditCost = $cost !== null && $this->creditCost !== null
                ? bcadd($this->creditCost, $cost, 8) : null;
            if ($retain) {
                $cost = '0';
            } elseif ($actual && $line['row_id'] !== 0) {
                $recovered = $line['recovered_qty'] ?? null;
                $cost = match (true) {
                    $recovered === null => null,
                    bccomp($recovered, '0', 4) === 0 => '0',
                    $line['unit_cost'] === null => null,
                    default => bcmul($line['unit_cost'], $recovered, 8)
                };
            }
            $this->units = bcsub($this->units, $units, 4);
            $this->refunds = bcadd($this->refunds, $amount, 4);
        } else {
            $this->units = bcadd($this->units, $units, 4);
            $this->sales = bcadd($this->sales, $amount, 4);
        }
        if ($cost === null) {
            ++$this->missing;
            $this->exposure = bcadd($this->exposure, ltrim($amount, '-'), 4);
            return;
        }
        $this->knownCost = $refund ? bcsub($this->knownCost, $cost, 8) : bcadd($this->knownCost, $cost, 8);
        $this->knownNet = $refund ? bcsub($this->knownNet, $amount, 4) : bcadd($this->knownNet, $amount, 4);
    }

    /**
     * Preserve unrounded components for merging batches with disjoint document sets.
     */
    public function components(): array
    {
        return get_object_vars($this);
    }

    /**
     * Include a previous batch. Missing credit cost and missing evidence propagate.
     *
     * @param array $earlier
     */
    public function merge(array $earlier): void
    {
        foreach (['lines', 'missing', 'unsettled', 'creditLines'] as $field) {
            $this->$field += $earlier[$field];
        }
        foreach (['units', 'sales', 'refunds', 'knownNet', 'exposure', 'activity'] as $field) {
            $this->$field = bcadd($this->$field, $earlier[$field], 4);
        }
        $this->knownCost = bcadd($this->knownCost, $earlier['knownCost'], 8);
        $this->creditCost = $this->creditCost !== null && $earlier['creditCost'] !== null
            ? bcadd($this->creditCost, $earlier['creditCost'], 8) : null;
        foreach ($this->settlements as $field => $amount) {
            $this->settlements[$field] = bcadd($earlier['settlements'][$field], $amount, 4);
        }
        $this->gaps = $earlier['gaps'] + $this->gaps;
    }

    /**
     * Return totals and cost coverage metrics.
     */
    public function metrics(): array
    {
        $net = bcsub($this->sales, $this->refunds, 4);
        $profit = bcsub($this->knownNet, $this->knownCost, 8);
        $income = bcadd($this->settlements['shipping_income'], $this->settlements['adjustments'], 4);
        $revenue = bcadd($net, $income, 4);
        $beforeAds = $contribution = null;
        if (!$this->missing && !array_diff_key($this->gaps, ['advertising' => true])) {
            $beforeAds = bcadd($profit, $income, 8);
            foreach (['shipping_cost', 'payment_cost', 'returns_cost'] as $field) {
                $beforeAds = bcsub($beforeAds, $this->settlements[$field], 8);
            }
            if (!$this->gaps) {
                $contribution = bcsub($beforeAds, $this->settlements['advertising_cost'], 8);
            }
        }
        return $this->settlements + [
            'unsettled' => $this->unsettled,
            'missing_costs' => implode(', ', array_keys($this->gaps)),
            'revenue' => $revenue,
            'after_fulfillment' => $beforeAds,
            'contribution' => $contribution,
            'contribution_margin' => $contribution !== null && bccomp($revenue, '0', 4) > 0
                ? $this->percent($contribution, $revenue) : null,
            'lines' => $this->lines,
            'missing' => $this->missing,
            'units' => $this->units,
            'sales' => $this->sales,
            'refunds' => $this->refunds,
            'net' => $net,
            'cogs' => $this->missing ? null : $this->knownCost,
            'profit' => $this->missing ? null : $profit,
            'margin' => !$this->missing && bccomp($net, '0', 4) > 0 ? $this->percent($profit, $net) : null,
            'covered_profit' => $profit,
            'exposure' => $this->exposure,
            'credit_lines' => $this->creditLines,
            'credit_cost' => $this->creditCost,
            'value_coverage' => bccomp($this->activity, '0', 4) === 0 ? null
                : $this->percent(bcsub($this->activity, $this->exposure, 4), $this->activity),
            'coverage' => $this->lines === 0 ? null
                : $this->percent((string)($this->lines - $this->missing), (string)$this->lines)
        ];
    }

    /**
     * Calculate a percentage rounded to two decimal places.
     *
     * @param string $numerator
     * @param string $denominator
     */
    private function percent(string $numerator, string $denominator): string
    {
        $percent = bcdiv(bcmul($numerator, '100', 8), $denominator, 3);
        return bcadd($percent, str_starts_with($percent, '-') ? '-0.005' : '0.005', 2);
    }
}
