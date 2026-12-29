<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Cost;

use InvalidArgumentException;

/** Allocate a base-currency amount using exact decimal arithmetic. */
class Allocator
{
    /**
     * Split an amount into four-place shares keyed by row ID.
     *
     * @param string $amount
     * @param array $lines
     * @param string $method
     * @return array
     * @throws InvalidArgumentException
     */
    public function split(string $amount, array $lines, string $method): array
    {
        return $this->allocate($amount, $this->plan($lines, $method));
    }

    /**
     * Reuse weights within one document only. Each amount still receives its own rounding residual.
     *
     * @param array $lines
     */
    public function forDocument(array $lines): \Closure
    {
        $plans = [];
        return function (string $amount, string $method) use ($lines, &$plans): array {
            $plans[$method] ??= $this->plan($lines, $method);
            return $this->allocate($amount, $plans[$method]);
        };
    }

    /**
     * Validate the financial rows and select the effective allocation method.
     *
     * @param array $lines
     * @param string $method
     */
    private function plan(array $lines, string $method): array
    {
        if (!$lines || !in_array($method, ['sales', 'qty', 'weight'], true)) {
            throw new InvalidArgumentException('A nonempty line list and a supported method are required.');
        }
        $rows = [];
        $salesScale = 0;
        $qtyScale = 0;
        $weightScale = 0;
        foreach ($lines as $line) {
            $id = $line['row_id'] ?? null;
            if (!is_int($id) || $id <= 0 || isset($rows[$id])) {
                throw new InvalidArgumentException('Row IDs must be distinct positive integers.');
            }
            foreach (['qty', 'subtotal', 'discount', 'compensation'] as $field) {
                if (!isset($line[$field])
                    || (!is_string($line[$field]) && !($field === 'qty' && is_int($line[$field])))
                ) {
                    throw new InvalidArgumentException('A decimal value is required for each line field.');
                }
                $line[$field] = (string)$line[$field];
                $this->validateDecimal($line[$field]);
            }
            if (bccomp($line['qty'], '0', $this->scale($line['qty'])) < 0) {
                throw new InvalidArgumentException('Quantity cannot be negative.');
            }
            if (!array_key_exists('weight', $line) || ($line['weight'] !== null && !is_string($line['weight']))) {
                throw new InvalidArgumentException('Unit weight must be a decimal string or null.');
            }
            if ($line['weight'] !== null) {
                $this->validateDecimal($line['weight']);
            }
            $salesScale = max(
                $salesScale,
                $this->scale($line['subtotal']),
                $this->scale($line['discount']),
                $this->scale($line['compensation'])
            );
            $qtyScale = max($qtyScale, $this->scale($line['qty']));
            $weightScale = max($weightScale, $this->scale($line['weight'] ?? '0'));
            $rows[$id] = $line;
        }

        // Validation still applies to every field, even when one row receives the entire amount.
        if (count($rows) === 1) {
            $id = array_key_first($rows);
            $line = $rows[$id];
            $hasQty = bccomp($line['qty'], '0', $qtyScale) > 0;
            $hasWeight = $line['weight'] !== null && bccomp($line['weight'], '0', $weightScale) > 0;
            $hasSales = $method === 'sales' && bccomp(
                bcadd(bcsub($line['subtotal'], $line['discount'], $salesScale), $line['compensation'], $salesScale),
                '0',
                $salesScale
            ) > 0;
            if (($method === 'sales' && !$hasSales) || ($method === 'weight' && (!$hasQty || !$hasWeight))) {
                $method = 'qty';
            }
            if ($method === 'qty' && !$hasQty) {
                $method = 'equal';
            }
            return [$method, [$id => '1'], '1'];
        }

        // Use a common integer scale for each set of weights.
        $weights = [];
        $missingWeight = false;
        foreach ($rows as $id => $line) {
            $qty = $this->integer($line['qty'], $qtyScale);
            if ($method === 'sales') {
                $sales = bcadd(
                    bcsub($line['subtotal'], $line['discount'], $salesScale),
                    $line['compensation'],
                    $salesScale
                );
                $weights[$id] = bccomp($sales, '0', $salesScale) > 0 ? $this->integer($sales, $salesScale) : '0';
            } elseif ($method === 'weight') {
                $unit = $this->integer($line['weight'] ?? '0', $weightScale);
                if (bccomp($qty, '0', 0) > 0 && bccomp($unit, '0', 0) <= 0) {
                    $missingWeight = true;
                }
                $weights[$id] = bccomp($unit, '0', 0) > 0 ? bcmul($qty, $unit, 0) : '0';
            } else {
                $weights[$id] = $qty;
            }
        }

        $total = $missingWeight ? '0' : $this->sum($weights);
        if ($total === '0') {
            $method = 'qty';
            foreach ($rows as $id => $line) {
                $weights[$id] = $this->integer($line['qty'], $qtyScale);
            }
            $total = $this->sum($weights);
        }
        if ($total === '0') {
            $method = 'equal';
            $weights = array_fill_keys(array_keys($rows), '1');
            $total = (string)count($weights);
        }
        return [$method, $weights, $total];
    }

    /**
     * Assign a signed amount using validated integer weights.
     *
     * @param string $amount
     * @param array $plan
     */
    private function allocate(string $amount, array $plan): array
    {
        $this->validateDecimal($amount);
        if ($this->scale($amount) > 4) {
            throw new InvalidArgumentException('The amount may have at most four decimal places.');
        }
        [$method, $weights, $total] = $plan;
        if (count($weights) === 1) {
            return ['method' => $method, 'shares' => [array_key_first($weights) => bcadd($amount, '0', 4)]];
        }
        if (bccomp($amount, '0', 4) === 0) {
            $shares = array_fill_keys(array_keys($weights), '0.0000');
            ksort($shares, SORT_REGULAR);
            return ['method' => $method, 'shares' => $shares];
        }

        $negative = bccomp($amount, '0', 4) < 0;
        $units = $this->integer(ltrim($amount, '+-'), 4);
        $allocated = '0';
        $shares = [];
        $remainders = [];
        foreach ($weights as $id => $weight) {
            $product = bcmul($units, $weight, 0);
            $shares[$id] = bcdiv($product, $total, 0);
            $remainders[$id] = bcmod($product, $total, 0);
            $allocated = bcadd($allocated, $shares[$id], 0);
        }

        $remaining = (int)bcsub($units, $allocated, 0);
        if ($remaining > 0) {
            // The remaining units go to the largest fractional shares, then the lowest row IDs.
            $ids = array_keys($weights);
            usort($ids, static function (int $left, int $right) use ($remainders): int {
                return bccomp($remainders[$right], $remainders[$left], 0) ?: ($left <=> $right);
            });
            for ($i = 0; $i < $remaining; ++$i) {
                $id = $ids[$i];
                $shares[$id] = bcadd($shares[$id], '1', 0);
            }
        }

        ksort($shares, SORT_REGULAR);
        foreach ($shares as $id => $share) {
            $shares[$id] = bcdiv($negative ? bcsub('0', $share, 0) : $share, '10000', 4);
        }
        return ['method' => $method, 'shares' => $shares];
    }

    /**
     * Check decimal syntax accepted by BCMath.
     *
     * @param string $value
     * @throws InvalidArgumentException
     */
    private function validateDecimal(string $value): void
    {
        if (!preg_match('/^[+-]?[0-9]+(?:\.[0-9]+)?$/D', $value)) {
            throw new InvalidArgumentException('Invalid decimal value.');
        }
    }

    /**
     * Return the number of fractional digits.
     *
     * @param string $value
     */
    private function scale(string $value): int
    {
        $point = strpos($value, '.');
        return $point === false ? 0 : strlen($value) - $point - 1;
    }

    /**
     * Convert a decimal to an integer at the specified scale.
     *
     * @param string $value
     * @param int $scale
     */
    private function integer(string $value, int $scale): string
    {
        return bcmul($value, '1' . str_repeat('0', $scale), 0);
    }

    /**
     * Sum nonnegative integer weights.
     *
     * @param array $weights
     */
    private function sum(array $weights): string
    {
        $total = '0';
        foreach ($weights as $weight) {
            $total = bcadd($total, $weight, 0);
        }
        return $total;
    }
}
