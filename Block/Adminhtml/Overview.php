<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Block\Adminhtml;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Report;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

class Overview extends Template
{
    public const PAGE_SIZE = 50;
    private const ROUTE = 'kkprofit/report/index';

    /**
     * Initialize the report view.
     *
     * @param Context $context
     * @param Report $report
     * @param Journal $journal
     * @param StoreAccess $storeAccess
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Report $report,
        private readonly Journal $journal,
        private readonly StoreAccess $storeAccess,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Prepare the store filters and report for display.
     */
    public function screen(): array
    {
        $stores = $this->storeAccess->stores();
        $store = '';
        $today = $this->_localeDate->date();
        $filters = [
            'store_id' => $store,
            'from' => $this->parameter('from', (clone $today)->modify('-29 days')->format('Y-m-d')),
            'to' => $this->parameter('to', $today->format('Y-m-d')),
            'group' => $this->parameter('group', 'sku'),
            'returns' => $this->parameter('returns', 'actual'),
            'sku' => $this->parameter('sku', ''),
            'order' => $this->parameter('order', ''),
            'target' => $this->parameter('target', '')
        ];
        try {
            $store = $this->storeAccess->select($this->getRequest()->getParam('store_id'));
            $filters['store_id'] = (string)$store;
            $today = $this->_localeDate->scopeDate($stores[$store]);
            $filters['from'] = $this->parameter('from', (clone $today)->modify('-29 days')->format('Y-m-d'));
            $filters['to'] = $this->parameter('to', $today->format('Y-m-d'));
            foreach (array_keys($filters) as $name) {
                if (is_array($this->getRequest()->getParam($name))) {
                    throw new InvalidArgumentException((string)__('Check the report filters.'));
                }
            }
            $data = $this->report->run(
                (int)$store,
                $filters['from'],
                $filters['to'],
                $filters['group'],
                $filters['returns'],
                $filters['sku'],
                $filters['order'],
                $filters['target']
            );
            $issue = $data['provider_review'] ? $this->journal->latestIssue((int)$store) : [];
            return compact('stores', 'filters', 'data', 'issue');
        } catch (InvalidArgumentException | LocalizedException $error) {
            return compact('stores', 'filters') + ['error' => $error->getMessage()];
        } catch (\Throwable $error) {
            $this->_logger->error('Profit report failed.', ['exception' => $error]);
            return compact('stores', 'filters') + [
                'error' => __('Unable to generate this report. Check the application logs.')
            ];
        }
    }

    /**
     * Link to a recorded checkpoint only for readers with the extra permission.
     *
     * @param array $filters
     * @param array $issue
     */
    public function syncUrl(array $filters, array $issue = []): ?string
    {
        if (!$this->getAuthorization()->isAllowed('KramKit_ProfitMarginReports::sync')) {
            return null;
        }
        return $this->getUrl('kkprofit/sync/index', ['_query' => [
            'store_id' => $filters['store_id'], 'provider' => $issue['provider'] ?? '',
            'day' => $issue['report_day'] ?? ''
        ]]);
    }

    /**
     * Open the versioned report reader for this store.
     *
     * @param string $store
     */
    public function bookUrl(string $store): string
    {
        return $this->getUrl('kkprofit/book/index', ['_query' => ['store_id' => $store]]);
    }

    /**
     * Build a report URL with the supplied filters.
     *
     * @param array $filters
     */
    public function reportUrl(array $filters = []): string
    {
        return $this->getUrl(self::ROUTE, ['_query' => $filters]);
    }

    /**
     * Build an export URL for authorized users.
     *
     * @param array $filters
     */
    public function exportUrl(array $filters): ?string
    {
        if (!$this->getAuthorization()->isAllowed('KramKit_ProfitMarginReports::export')) {
            return null;
        }
        return $this->getUrl('kkprofit/report/export', ['_query' => $filters]);
    }

    /**
     * Open an empty or document-specific entry form without putting financial amounts in the URL.
     *
     * @param array $filters
     * @param array $line
     * @param bool $recovery
     * @param bool $unit
     */
    public function costsUrl(array $filters, array $line = [], bool $recovery = false, bool $unit = false): ?string
    {
        if (!$this->getAuthorization()->isAllowed('KramKit_ProfitMarginReports::import')) {
            return null;
        }
        $query = ['store_id' => $filters['store_id']];
        if ($line) {
            $query += [
                'type' => $line['kind'], 'document' => $line['number'], 'currency' => $line['currency'],
                'category' => $line['kind'] === 'creditmemo' ? 'returns' : 'shipping'
            ];
            if ($recovery || $unit) {
                $query['category'] = $unit ? 'unit_cost' : 'recovery';
                $query['line'] = $line['row_id'];
            }
        }
        return $this->getUrl('kkprofit/costs/index', ['_query' => $query]);
    }

    /**
     * Display cost types in the merchant's language.
     *
     * @param string $category
     */
    public function category(string $category): Phrase
    {
        return match ($category) {
            'shipping' => __('Delivery'),
            'payment' => __('Payment fees'),
            'returns' => __('Returns'),
            'unit_cost' => __('Historical unit cost'),
            'advertising' => __('Advertising'),
            default => __('Recovered units')
        };
    }

    /**
     * Describe missing evidence on the selected lines.
     *
     * @param string $fields
     */
    public function gaps(string $fields): string
    {
        return implode(', ', array_map($this->category(...), explode(', ', $fields)));
    }

    /**
     * Describe the source amount, effective split and revision state together.
     *
     * @param array $event
     */
    public function event(array $event): Phrase
    {
        $state = $event['active'] ? __('Active')
            : ($event['action'] === 'void' ? __('Void') : __('Superseded'));
        $method = match ($event['method']) {
            'sales' => __('Net sales'),
            'weight' => __('Weight'),
            'qty' => __('Quantity'),
            'equal' => __('Equal'),
            'header' => __('Document only'),
            default => __('Direct')
        };
        return __(
            '%1 · %2 · %3 · %4 / %5 · Revision %6 · %7 of %8 · %9 · Recorded by %10 at %11 UTC',
            $state,
            $event['cost_date'],
            $this->category($event['category']),
            $event['source'],
            $event['reference'],
            $event['revision'],
            $this->amount($event['share']),
            $this->amount($event['amount']),
            $method,
            $event['actor'],
            $event['recorded_at']
        );
    }

    /**
     * Open the underlying lines for a grouped row.
     *
     * @param array $filters
     * @param string $key
     */
    public function traceUrl(array $filters, string $key): string
    {
        $slice = $filters['group'] === 'day' ? ['from' => $key, 'to' => $key] : [$filters['group'] => $key];
        return $this->reportUrl(['group' => 'line'] + $slice + $filters);
    }

    /**
     * Resolve the current page for a currency.
     *
     * @param string $currency
     * @param int $count
     */
    public function page(string $currency, int $count): int
    {
        return min((int)ceil($count / self::PAGE_SIZE), max(1, (int)$this->parameter('page_' . $currency, '1')));
    }

    /**
     * Format a decimal amount for display.
     *
     * @param ?string $number
     */
    public function amount(?string $number): string
    {
        if ($number === null) {
            return '—';
        }
        [$integer, $fraction] = array_pad(explode('.', $number, 2), 2, '');
        $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $integer);
        return $integer . '.' . str_pad(rtrim($fraction, '0'), 2, '0');
    }

    /**
     * Render comparison results using the already filtered, paginated report.
     *
     * @param array $filters
     * @param array $baseline
     * @param string $currency
     * @param array $dataset
     * @param int $offset
     */
    public function comparisonHtml(
        array $filters,
        array $baseline,
        string $currency,
        array $dataset,
        int $offset
    ): string {
        $this->setData('period_comparison', compact('filters', 'baseline', 'currency', 'dataset', 'offset'));
        return $this->fetchView($this->getTemplateFile('KramKit_ProfitMarginReports::comparison.phtml'));
    }

    /**
     * Format a change without reducing precision or presenting a missing change as zero.
     *
     * @param string|null $number
     */
    public function signed(?string $number): string
    {
        return ($number !== null && bccomp($number, '0', 8) > 0 ? '+' : '') . $this->amount($number);
    }

    /**
     * Describe the historical cost evidence.
     *
     * @param array $row
     */
    public function evidence(array $row): Phrase
    {
        if ($row['reason'] !== '') {
            return match ($row['reason']) {
                'recovery' => __('Enter recovered units'),
                'zero' => __('Verify zero cost'),
                'negative' => __('Verify negative cost'),
                'composite' => __('Check component allocation'),
                default => __('Missing historical cost')
            };
        }
        return match ($row['source']) {
            'header' => __('Document only'),
            'correction' => __('Reviewed unit cost'),
            'retained' => __('No cost reversal'),
            'variant_order' => __('Variant on order'),
            'variant_document' => __('Variant on document'),
            'component_order' => __('Component on order'),
            'component_document' => __('Component on document'),
            'item_order' => __('Order item'),
            default => __('Document item')
        };
    }

    /**
     * Identify the first negative subtotal in report calculation order.
     *
     * @param string $stage
     */
    public function lossStage(string $stage): Phrase
    {
        return match ($stage) {
            'merchandise' => __('Gross loss'),
            'fulfillment' => __('Loss before advertising'),
            default => __('Loss after advertising')
        };
    }

    /**
     * Describe the fixed-cost scenario for one grouping in the selected base currency.
     *
     * @param array $row
     */
    public function scenario(array $row): Phrase
    {
        return match ($row['target_status']) {
            'review' => __('Review provider costs'),
            'incomplete' => __('Missing costs'),
            'ineligible' => __('Requires positive sales without credits'),
            'below' => __('Additional revenue needed %1', $this->amount($row['price_gap'])),
            default => __('Discount room %1', $this->amount($row['discount_room']))
        };
    }

    /**
     * Read a scalar request parameter.
     *
     * @param string $name
     * @param string $default
     */
    private function parameter(string $name, string $default): string
    {
        $value = $this->getRequest()->getParam($name, $default);
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        return (string)$value;
    }
}
