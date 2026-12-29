<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

use InvalidArgumentException;

class MarginTarget
{
    /** Smallest positive adjusted revenue at report precision. */
    private const REVENUE_STEP = '0.0001';

    /**
     * Validate and normalize a contribution margin target expressed as a percent.
     *
     * @param string $target
     */
    public function normalize(string $target): string
    {
        if (strlen($target) > 12 || !preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', $target)
            || bccomp($target, '99.99', 2) > 0
        ) {
            throw new InvalidArgumentException(
                (string)__('Enter a contribution margin target from 0 to 99.99 with up to two decimal places.')
            );
        }
        return bcadd($target, '0', 2);
    }

    /**
     * Assess a totals row, holding quantities and historical costs fixed.
     *
     * @param array $row
     * @param string $target
     * @param bool $review
     */
    public function assess(array $row, string $target, bool $review = false): array
    {
        $unavailable = [
            'target_revenue' => null,
            'discount_room' => null,
            'price_gap' => null,
            'break_even_revenue' => null
        ];
        if ($review) {
            return ['target_status' => 'review'] + $unavailable;
        }
        $contribution = $row['contribution'] ?? null;
        if ($contribution === null || !empty($row['missing']) || !empty($row['missing_costs'])) {
            return ['target_status' => 'incomplete'] + $unavailable;
        }

        $revenue = $row['revenue'];
        $net = $row['net'];
        if (bccomp($revenue, '0', 4) <= 0 || bccomp($net, '0', 4) <= 0 || $row['credit_lines'] > 0) {
            return ['target_status' => 'ineligible'] + $unavailable;
        }

        $cost = bcsub($revenue, $contribution, 8);
        $targetRevenue = $this->requiredRevenue($cost, $target);
        // Compare against the unrounded margin rather than the displayed percentage.
        $below = bccomp(bcmul($contribution, '100', 8), bcmul($revenue, $target, 8), 8) < 0;

        $discountRoom = '0.0000';
        if (!$below) {
            $minimumRevenue = $targetRevenue === '0.0000' ? self::REVENUE_STEP : $targetRevenue;
            $discountRoom = bcsub($revenue, $minimumRevenue, 4);
            if (bccomp($discountRoom, $net, 4) > 0) {
                $discountRoom = bcadd($net, '0', 4);
            }
        }

        return [
            'target_status' => $below ? 'below' : 'met',
            'target_revenue' => $targetRevenue,
            'discount_room' => $discountRoom,
            'price_gap' => $below ? bcsub($targetRevenue, $revenue, 4) : '0.0000',
            'break_even_revenue' => $this->requiredRevenue($cost, '0.00')
        ];
    }

    /**
     * Round the revenue threshold up to the next qualifying amount.
     *
     * @param string $cost
     * @param string $target
     */
    private function requiredRevenue(string $cost, string $target): string
    {
        if (bccomp($cost, '0', 8) <= 0) {
            return '0.0000';
        }
        $numerator = bcmul($cost, '100', 8);
        $denominator = bcsub('100', $target, 2);
        $revenue = bcdiv($numerator, $denominator, 4);
        if (bccomp(bcmul($revenue, $denominator, 8), $numerator, 8) < 0) {
            return bcadd($revenue, self::REVENUE_STEP, 4);
        }
        return $revenue;
    }
}
