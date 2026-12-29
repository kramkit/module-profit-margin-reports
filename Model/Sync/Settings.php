<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Connections live in deployment configuration, outside cacheable Admin forms and exportable store settings. */
class Settings
{
    public const PROVIDERS = ['easypost', 'shippo', 'stripe', 'paypal', 'google_ads', 'meta_ads'];
    public const ADS = ['google_ads', 'meta_ads'];
    private const REQUIRED = [
        'easypost' => ['api_key'],
        'shippo' => ['api_key'],
        'stripe' => ['api_key'],
        'paypal' => ['client_id', 'client_secret'],
        'google_ads' => ['client_id', 'client_secret', 'refresh_token', 'developer_token'],
        'meta_ads' => ['access_token']
    ];

    /**
     * Resolve deployment-only connections.
     *
     * @param DeploymentConfig $deployment
     * @param StoreManagerInterface $stores
     * @param ScopeConfigInterface $scope
     */
    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $scope
    ) {
    }

    /**
     * Enumerate enabled identifiers without credentials.
     */
    public function enabled(): array
    {
        $result = [];
        foreach ($this->connections() as $store => $providers) {
            foreach (self::PROVIDERS as $provider) {
                $options = $providers[$provider] ?? null;
                if (($options['enabled'] ?? false) === true && is_int($store) && $store > 0) {
                    $result[] = [
                        'store_id' => $store,
                        'provider' => $provider,
                        'automatic' => ($options['automatic'] ?? false) === true
                    ];
                }
            }
        }
        return $result;
    }

    /**
     * Check opt-in, store ownership, credentials and account identity before any network access.
     *
     * @param int $store
     * @param string $provider
     */
    public function get(int $store, string $provider): array
    {
        $connections = $this->connections();
        $config = $connections[$store][$provider] ?? [];
        if (!isset($this->stores->getStores()[$store]) || !in_array($provider, self::PROVIDERS, true)
            || ($config['enabled'] ?? false) !== true
        ) {
            throw new LocalizedException(__('Enable the selected cost connection for an existing store view.'));
        }
        $account = $config['account_id'] ?? null;
        if (!is_string($account) || !preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D', $account)) {
            throw new LocalizedException(__('Configure a stable provider account ID.'));
        }
        foreach (self::REQUIRED[$provider] as $key) {
            $value = $config[$key] ?? null;
            if (!is_string($value) || $value === '' || preg_match('/[\x00-\x20\x7f]/', $value)) {
                throw new LocalizedException(__('Check the credentials for this cost connection.'));
            }
        }
        foreach ($connections as $id => $profiles) {
            $other = $profiles[$provider] ?? [];
            if ($id === $store || ($other['enabled'] ?? false) !== true) {
                continue;
            }
            $key = $provider === 'paypal' ? 'client_id' : 'api_key';
            if (($other['account_id'] ?? '') === $account
                || (isset($config[$key]) && ($other[$key] ?? '') === $config[$key])
            ) {
                throw new LocalizedException(__('Assign each provider account to only one store view.'));
            }
        }
        $config += [
            'automatic' => false, 'lookback' => 7, 'lag_days' => 1, 'matches' => [],
            'campaigns' => [], 'ad_rule' => 'hold', 'allocation' => 'sales'
        ];
        if (!is_int($config['lookback']) || $config['lookback'] < 1 || $config['lookback'] > 31
            || !is_int($config['lag_days']) || $config['lag_days'] < 1 || $config['lag_days'] > 30
            || !is_array($config['matches']) || !is_array($config['campaigns'])
            || !in_array($config['allocation'], ['sales', 'qty', 'weight'], true)
            || !in_array($config['ad_rule'], ['hold', 'store'], true)
        ) {
            throw new LocalizedException(__('Check the cost synchronization rules.'));
        }
        $config['timezone'] = 'UTC';
        if (in_array($provider, self::ADS, true)) {
            $config['version'] ??= $provider === 'google_ads' ? 'v26' : 'v27.0';
            $config['timezone'] = (string)$this->scope->getValue(
                'general/locale/timezone',
                ScopeInterface::SCOPE_STORE,
                $store
            );
            if (($config['account_timezone'] ?? '') !== $config['timezone']) {
                throw new LocalizedException(__('Align the advertising account timezone with the store view.'));
            }
        }
        return $config;
    }

    /**
     * Only closed reporting days are eligible.
     *
     * @param array $config
     */
    public function lastDay(#[\SensitiveParameter] array $config): string
    {
        return (new DateTimeImmutable('today', new DateTimeZone($config['timezone'])))
            ->modify('-' . $config['lag_days'] . ' days')->format('Y-m-d');
    }

    /**
     * Load nested configuration without exposing credentials.
     */
    private function connections(): array
    {
        $value = $this->deployment->getConfigData('kramkit_profit_sync');
        return is_array($value) ? $value : [];
    }
}
