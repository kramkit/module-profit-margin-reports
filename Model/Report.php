<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

use KramKit\ProfitMarginReports\Model\Sync\Journal;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Report
{
    /**
     * Initialize the store-scoped report service.
     *
     * @param StoreManagerInterface $stores
     * @param ScopeConfigInterface $config
     * @param DocumentReader $reader
     * @param Calculator $calculator
     * @param Journal $journal
     * @param MarginTarget $margin
     * @param ComparisonPeriod $calendar
     * @param ContributionBridge $bridge
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly DocumentReader $reader,
        private readonly Calculator $calculator,
        private readonly Journal $journal,
        private readonly MarginTarget $margin,
        private readonly ComparisonPeriod $calendar,
        private readonly ContributionBridge $bridge
    ) {
    }

    /**
     * Validate filters and calculate the report.
     *
     * @param int $storeId
     * @param string $from
     * @param string $to
     * @param string $group
     * @param string $returns
     * @param string $sku
     * @param string $order
     * @param string $target
     */
    public function run(
        int $storeId,
        string $from,
        string $to,
        string $group = 'sku',
        string $returns = 'reverse',
        string $sku = '',
        string $order = '',
        string $target = ''
    ): array {
        if ($storeId < 1 || !isset($this->stores->getStores()[$storeId])) {
            throw new \InvalidArgumentException((string)__('Select an existing store view.'));
        }
        $timezone = (string)$this->config->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, $storeId);
        $period = new Period($from, $to, $timezone);
        if (!in_array($group, ['sku', 'order', 'day', 'previous', 'year', ...Calculator::DETAIL_GROUPS], true)
            || !in_array($returns, ['reverse', 'retain', 'actual'], true)
        ) {
            throw new \InvalidArgumentException((string)__('Choose a valid grouping and refund cost policy.'));
        }
        foreach ([[$sku, 255], [$order, 50]] as [$value, $limit]) {
            if (mb_strlen((string)$value) > $limit || preg_match('/[[:cntrl:]]/u', (string)$value) !== 0) {
                throw new \InvalidArgumentException((string)__('Check the SKU and order number filters.'));
            }
        }
        if ($target !== '') {
            $target = $this->margin->normalize($target);
        }
        $extra = $prior = [];
        $comparison = in_array($group, ['previous', 'year'], true);
        if ($comparison) {
            $dates = $this->calendar->resolve($from, $to, $timezone, $group);
            $extra['baseline'] = $dates;
            $earlier = new Period($dates['from'], $dates['to'], $timezone);
            $prior = $this->calculator->summarize(
                $this->reader->lines($storeId, $earlier, $order, false, $sku),
                'bridge',
                $returns,
                $sku
            );
        }
        $detail = in_array($group, Calculator::DETAIL_GROUPS, true);
        $lines = $this->reader->lines($storeId, $period, $order, $detail, $sku);
        $currencies = $this->calculator->summarize($lines, $comparison ? 'bridge' : $group, $returns, $sku);
        $review = (bool)$this->journal->latestIssue($storeId);
        if ($comparison) {
            $currencies = $this->bridge->compare($prior, $currencies, $review);
        }
        if ($target !== '') {
            foreach ($currencies as &$dataset) {
                $dataset['totals'] += $this->margin->assess($dataset['totals'], $target, $review);
                foreach ($dataset['rows'] as &$row) {
                    $row += $this->margin->assess($row, $target, $review);
                }
                unset($row);
            }
            unset($dataset);
        }
        return ['store_id' => $storeId, 'provider_review' => $review]
            + $extra + compact('timezone', 'from', 'to', 'group', 'returns', 'sku', 'order', 'target', 'currencies');
    }
}
