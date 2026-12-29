<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Block\Adminhtml;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use KramKit\ProfitMarginReports\Model\Sync\TransactionEvidenceLimitException;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

class Sync extends Template
{
    private const LABELS = [
        'easypost' => 'EasyPost',
        'shippo' => 'Shippo',
        'stripe' => 'Stripe',
        'paypal' => 'PayPal',
        'google_ads' => 'Google Ads',
        'meta_ads' => 'Meta Ads'
    ];

    /**
     * @param Context $context
     * @param Journal $journal
     * @param Settings $settings
     * @param Statement $statement
     * @param StoreAccess $storeAccess
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Journal $journal,
        private readonly Settings $settings,
        private readonly Statement $statement,
        private readonly StoreAccess $storeAccess,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Load only journal evidence and connection availability for the selected store.
     */
    public function screen(): array
    {
        $stores = $this->storeAccess->stores();
        try {
            $store = $this->storeAccess->select($this->getRequest()->getParam('store_id'));
        } catch (InvalidArgumentException | LocalizedException $error) {
            return [
                'stores' => $stores, 'providers' => self::LABELS, 'store_id' => 0,
                'provider' => Settings::PROVIDERS[0], 'day' => '', 'enabled' => false, 'automatic' => false,
                'days' => [], 'events' => [], 'statement' => ['error' => $error->getMessage()],
                'can_import' => false,
                'error' => $error->getMessage()
            ];
        }
        $enabled = [];
        $first = null;
        foreach ($this->settings->enabled() as $connection) {
            $id = (int)$connection['store_id'];
            $provider = $connection['provider'];
            if (isset($stores[$id]) && in_array($provider, Settings::PROVIDERS, true)) {
                $enabled[$id][$provider] = (bool)$connection['automatic'];
                $first ??= [$id, $provider];
            }
        }

        $requestedProvider = $this->parameter('provider');
        $provider = in_array($requestedProvider, Settings::PROVIDERS, true)
            ? $requestedProvider : (($first[0] ?? null) === $store ? $first[1] : Settings::PROVIDERS[0]);
        $day = $this->parameter('day');
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
        ) {
            $day = '';
        }

        $status = isset($stores[$store]) ? $this->journal->status($store, $provider, $day) : [
            'days' => [], 'events' => []
        ];
        return [
            'stores' => $stores,
            'providers' => self::LABELS,
            'store_id' => $store,
            'provider' => $provider,
            'day' => $day,
            'enabled' => isset($enabled[$store][$provider]),
            'automatic' => $enabled[$store][$provider] ?? false,
            'days' => $status['days'] ?? [],
            'events' => $status['events'] ?? [],
            'statement' => $this->comparison($store, $provider),
            'can_import' => $this->getAuthorization()->isAllowed('KramKit_ProfitMarginReports::import')
        ];
    }

    /**
     * Require an explicit POST selection. Never infer the account for a pasted statement.
     *
     * @param int $store
     * @param string $provider
     */
    private function comparison(int $store, string $provider): array
    {
        $request = $this->getRequest();
        if (!$request instanceof Http || !$request->isPost()) {
            return [];
        }
        $csv = $request->getPostValue('statement');
        if ($store < 1 || (string)$store !== $request->getPostValue('store_id')
            || $provider !== $request->getPostValue('provider') || !is_string($csv)
        ) {
            return ['error' => __('Check the store, provider and statement.')];
        }
        try {
            $this->storeAccess->requireStore($request->getPostValue('store_id'));
            return $this->statement->reconcile($store, $provider, $csv, true);
        } catch (InvalidArgumentException | LocalizedException | TransactionEvidenceLimitException $error) {
            return ['error' => $error->getMessage()];
        } catch (\Throwable) {
            return ['error' => __('Unable to compare the statement with the saved API journal.')];
        }
    }

    /**
     * Provide localized labels for transaction comparison issues.
     *
     * @param string $issue
     */
    public function statementIssue(string $issue): Phrase
    {
        return match ($issue) {
            'journal_day_missing' => __('No saved provider checkpoint'),
            'journal_day_failed' => __('The latest provider check failed'),
            'journal_day_incomplete' => __('The provider checkpoint needs review'),
            'journal_day_held' => __('The checkpoint contains held events'),
            'journal_event_count_mismatch' => __('The checkpoint event count differs from saved evidence'),
            'statement_event_missing' => __('Missing from the statement'),
            'journal_event_missing' => __('Missing from the saved journal'),
            'day_mismatch' => __('Provider dates differ'),
            'currency_mismatch' => __('Currencies differ'),
            'amount_variance' => __('Amounts differ'),
            'journal_total_mismatch' => __('Saved transactions do not add up to the daily checkpoint'),
            'allocation_mismatch' => __('Document shares do not add up to the posted amount'),
            'event_held' => __('Held event'),
            'event_unresolved' => __('No resolved document targets'),
            default => __('Review the saved evidence'),
        };
    }

    /**
     * Build a local status URL.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     */
    public function statusUrl(int $store, string $provider, string $day = ''): string
    {
        return $this->getUrl('kkprofit/sync/index', ['_query' => [
            'store_id' => $store, 'provider' => $provider, 'day' => $day
        ]]);
    }

    /**
     * Build the filter form action.
     */
    public function filterUrl(): string
    {
        return $this->getUrl('kkprofit/sync/index');
    }

    /**
     * Build a related Admin page URL.
     *
     * @param string $page
     */
    public function relatedUrl(string $page): string
    {
        return $this->getUrl($page === 'costs' ? 'kkprofit/costs/index' : 'kkprofit/report/index');
    }

    /**
     * Read a scalar query parameter.
     *
     * @param string $name
     */
    private function parameter(string $name): string
    {
        $value = $this->getRequest()->getParam($name, '');
        return is_string($value) || is_int($value) ? (string)$value : '';
    }
}
