<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\MarginTarget;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use Magento\Framework\Exception\LocalizedException;
use SplHeap;

/** Rank all frozen SKU balances while retaining only a bounded number of actionable rows. */
class Priorities
{
    private const COUNTS = ['lines', 'missing', 'unsettled', 'credit_lines'];
    private const AMOUNTS = [
        'units', 'sales', 'refunds', 'net', 'shipping_income', 'adjustments', 'revenue', 'cogs',
        'shipping_cost', 'payment_cost', 'returns_cost', 'advertising_cost', 'profit',
        'after_fulfillment', 'contribution', 'covered_profit', 'exposure', 'credit_cost'
    ];
    private const NULLABLE = ['cogs', 'profit', 'after_fulfillment', 'contribution', 'credit_cost'];
    private const RANKINGS = ['evidence_gaps', 'contribution_losses', 'target_shortfalls'];

    /**
     * @param Book $book
     * @param Journal $journal
     * @param MarginTarget $margin
     */
    public function __construct(
        private readonly Book $book,
        private readonly Journal $journal,
        private readonly MarginTarget $margin
    ) {
    }

    /**
     * Scan every SKU exactly once and reconcile the complete scan before returning ranked decisions.
     *
     * @param int $store
     * @param int $id
     * @param string $target
     * @param int $limit
     */
    public function rank(int $store, int $id, string $target, int $limit = 20): array
    {
        if ($store < 1 || $store > 65535 || $id < 1 || $limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Provide a store, edition and ranking limit from 1 to 1000.');
        }
        $target = $this->margin->normalize($target);
        $edition = $this->book->header($store, $id);
        $closed = $edition['state'] === 'closed';
        $review = !$closed && (bool)$this->journal->latestIssue($store);
        $currencies = [];
        foreach ($edition['totals'] as $currency => $totals) {
            if (!is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
                $this->damaged();
            }
            $this->metrics($totals);
            $currencies[$currency] = $this->emptyCurrency($totals);
        }
        $cursor = $scanned = $lines = 0;
        foreach ($this->book->balances($store, $id) as $row) {
            $this->row($row, $cursor, $currencies);
            $cursor = $row['row_id'];
            ++$scanned;
            $lines += $row['lines'];
            $currency = &$currencies[$row['currency']];
            ++$currency['counts']['skus'];
            foreach ([...self::COUNTS, ...self::AMOUNTS] as $field) {
                $previous = $currency['reconciliation']['streamed'][$field];
                $value = $row[$field];
                $currency['reconciliation']['streamed'][$field] = in_array($field, self::COUNTS, true)
                    ? $previous + $value
                    : ($previous === null || $value === null ? null : bcadd($previous, $value, 8));
            }
            if ($row['contribution'] === null) {
                ++$currency['counts']['unknown_contribution'];
            } else {
                $currency['known_contribution_sum'] = bcadd(
                    $currency['known_contribution_sum'],
                    $row['contribution'],
                    8
                );
            }
            $assessment = $this->margin->assess($row, $target, $review);
            ++$currency['target_status_counts'][$assessment['target_status']];
            $row = array_replace($row, $assessment);
            if ($row['missing'] > 0 || $row['unsettled'] > 0 || $row['missing_costs'] !== '') {
                $this->retain($currency, 'evidence_gaps', $row, $row['exposure'], $limit);
            }
            if (!$review && $row['contribution'] !== null && $row['missing'] === 0
                && $row['unsettled'] === 0 && $row['missing_costs'] === ''
                && bccomp($row['contribution'], '0', 8) < 0
            ) {
                $this->retain($currency, 'contribution_losses', $row, ltrim($row['contribution'], '-'), $limit);
            }
            if ($assessment['target_status'] === 'below') {
                $this->retain($currency, 'target_shortfalls', $row, $assessment['price_gap'], $limit);
            }
            unset($currency);
        }
        if ($scanned !== $edition['sku_count'] || $lines !== $edition['lines']) {
            $this->damaged();
        }
        // A provider incident opened during a long scan also withholds every scenario decision.
        $latestReview = !$closed && (bool)$this->journal->latestIssue($store);
        $review = $review || $latestReview;
        $incomplete = false;
        foreach ($currencies as &$currency) {
            $this->reconcile($currency);
            $incomplete = $incomplete || $currency['counts']['unknown_contribution'] > 0
                || $currency['target_status_counts']['incomplete'] > 0;
            if ($review) {
                foreach (['contribution_losses', 'target_shortfalls'] as $name) {
                    $currency['rankings'][$name] = ['count' => 0, 'amount' => '0.00000000', 'heap' => $this->heap()];
                }
                $currency['target_status_counts'] = array_fill_keys(array_keys($currency['target_status_counts']), 0);
                $currency['target_status_counts']['review'] = $currency['counts']['skus'];
            }
            foreach ($currency['rankings'] as &$ranking) {
                $rows = [];
                while (!$ranking['heap']->isEmpty()) {
                    $record = $ranking['heap']->extract();
                    if ($review) {
                        $record['row'] = array_replace(
                            $record['row'],
                            $this->margin->assess($record['row'], $target, true)
                        );
                    }
                    $rows[] = ['rank_amount' => $record['score']] + $record['row'];
                }
                $ranking['rows'] = array_reverse($rows);
                $ranking['shown'] = count($rows);
                $ranking['omitted'] = $ranking['count'] - count($rows);
                unset($ranking['heap']);
            }
            unset($ranking);
        }
        unset($currency);
        ksort($currencies, SORT_STRING);
        return [
            'store_id' => $store, 'edition_id' => $id, 'from' => $edition['from_day'], 'to' => $edition['to_day'],
            'timezone' => $edition['timezone'], 'edition_state' => $edition['state'], 'digest' => $edition['digest'],
            'target' => $target, 'limit' => $limit, 'provider_review' => $review,
            'state' => $review ? 'review'
                : ($incomplete || $edition['state'] === 'incomplete' ? 'incomplete' : 'ready'),
            'basis' => [
                'currency' => 'base', 'returns' => 'actual', 'no_unknown_costs_assumed' => true,
                'scenario' => 'Fixed quantities and recorded historical costs; no demand or fee forecast.',
                'tie_order' => 'Rank amount descending, binary SKU ascending, row ID ascending.',
                'source' => 'Frozen SKU balances reconciled to edition additive totals; no live sales scan.'
            ],
            'reconciliation' => [
                'matched' => true, 'expected_skus' => $edition['sku_count'], 'scanned_skus' => $scanned,
                'expected_lines' => $edition['lines'], 'scanned_lines' => $lines
            ],
            'currencies' => $currencies
        ];
    }

    /**
     * Initialize fixed-size accumulators and three bounded heaps for a single source currency.
     *
     * @param array $totals
     */
    private function emptyCurrency(array $totals): array
    {
        $rankings = [];
        foreach (self::RANKINGS as $name) {
            $rankings[$name] = ['count' => 0, 'amount' => '0.00000000', 'heap' => $this->heap()];
        }
        return [
            'totals' => $totals, 'counts' => ['skus' => 0, 'unknown_contribution' => 0],
            'known_contribution_sum' => '0.00000000',
            'target_status_counts' => ['below' => 0, 'met' => 0, 'review' => 0, 'incomplete' => 0, 'ineligible' => 0],
            'rankings' => $rankings,
            'reconciliation' => ['streamed' => array_fill_keys(self::COUNTS, 0)
                + array_fill_keys(self::AMOUNTS, '0.00000000')]
        ];
    }

    /**
     * Keep all candidate counts and amounts while retaining at most limit complete rows.
     *
     * @param array $currency
     * @param string $name
     * @param array $row
     * @param string $amount
     * @param int $limit
     */
    private function retain(array &$currency, string $name, array $row, string $amount, int $limit): void
    {
        $ranking = &$currency['rankings'][$name];
        ++$ranking['count'];
        $ranking['amount'] = bcadd($ranking['amount'], $amount, 8);
        $ranking['heap']->insert(['score' => bcadd($amount, '0', 8), 'row' => $row]);
        if ($ranking['heap']->count() > $limit) {
            $ranking['heap']->extract();
        }
    }

    /**
     * Keep the worst selected candidate at the root for bounded replacement without float conversion.
     */
    private function heap(): SplHeap
    {
        return new class extends SplHeap {
            /**
             * Compare exact decimal amounts, then deterministic case-sensitive SKU and row identities.
             *
             * @param mixed $value1
             * @param mixed $value2
             */
            protected function compare(mixed $value1, mixed $value2): int
            {
                return bccomp($value2['score'], $value1['score'], 8)
                    ?: strcmp($value1['row']['key'], $value2['row']['key'])
                    ?: ($value1['row']['row_id'] <=> $value2['row']['row_id']);
            }
        };
    }

    /**
     * Reject invalid identities, unknown currencies and non-monotonic pagination instead of dropping rows.
     *
     * @param array $row
     * @param int $cursor
     * @param array $currencies
     */
    private function row(array $row, int $cursor, array $currencies): void
    {
        if (!is_int($row['row_id'] ?? null) || $row['row_id'] <= $cursor
            || !is_string($row['key'] ?? null) || mb_strlen($row['key']) > 255
            || !is_string($row['currency'] ?? null) || !isset($currencies[$row['currency']])
        ) {
            $this->damaged();
        }
        $this->metrics($row);
    }

    /**
     * Enforce exact numeric source contracts and preserve unknown financial values as null.
     *
     * @param array $row
     */
    private function metrics(array $row): void
    {
        foreach (self::COUNTS as $field) {
            if (!is_int($row[$field] ?? null) || $row[$field] < 0) {
                $this->damaged();
            }
        }
        if (!is_string($row['missing_costs'] ?? null)) {
            $this->damaged();
        }
        foreach (self::AMOUNTS as $field) {
            if (array_key_exists($field, $row) && $row[$field] === null
                && in_array($field, self::NULLABLE, true)
            ) {
                continue;
            }
            if (!is_string($row[$field] ?? null)
                || preg_match('/\A-?\d{1,40}(?:\.\d{1,8})?\z/', $row[$field]) !== 1
            ) {
                $this->damaged();
            }
        }
    }

    /**
     * Compare every additive field, including unknown propagation, against independently frozen totals.
     *
     * @param array $currency
     */
    private function reconcile(array &$currency): void
    {
        foreach ($currency['reconciliation']['streamed'] as $field => $value) {
            $expected = $currency['totals'][$field];
            if (($value === null) !== ($expected === null)
                || ($value !== null && bccomp((string)$value, (string)$expected, 8) !== 0)
            ) {
                $this->damaged();
            }
        }
        $currency['reconciliation']['matched'] = true;
    }

    /**
     * Never return a partial ranking with a mismatched source basis.
     */
    private function damaged(): never
    {
        throw new LocalizedException(
            __('Frozen SKU balances do not reconcile to this edition. Rebuild and review it.')
        );
    }
}
