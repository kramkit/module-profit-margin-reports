<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync\Provider;

use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\ProviderInterface;
use Magento\Framework\Exception\LocalizedException;

class GoogleAds implements ProviderInterface
{
    private const MAX_PAGES = 20;
    private const MAX_CAMPAIGNS = 500;

    /**
     * @param Http $http
     */
    public function __construct(private readonly Http $http)
    {
    }

    /**
     * Fetch one account reporting day in the account currency.
     *
     * @param array $config
     * @param string $day
     * @return array
     * @throws LocalizedException
     */
    public function fetch(#[\SensitiveParameter] array $config, string $day): array
    {
        $account = $config['account_id'] ?? null;
        $version = $config['version'] ?? 'v26';
        $manager = $config['login_customer_id'] ?? '';
        if (!$this->digits($account) || !is_string($version)
            || !preg_match('/\Av[1-9][0-9]{0,2}\z/', $version)
            || !is_string($manager) || ($manager !== '' && !$this->digits($manager))
            || !$this->validDay($day)
        ) {
            $this->fail();
        }
        foreach (['client_id', 'client_secret', 'refresh_token', 'developer_token'] as $key) {
            if (!$this->credential($config[$key] ?? null)) {
                $this->fail();
            }
        }

        $token = $this->http->request(
            'POST',
            'https://oauth2.googleapis.com/token',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            [],
            http_build_query([
                'grant_type' => 'refresh_token',
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'refresh_token' => $config['refresh_token'],
            ], '', '&', PHP_QUERY_RFC3986)
        );
        if (!$this->credential($token['access_token'] ?? null)) {
            $this->fail();
        }
        $headers = [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $token['access_token'],
            'developer-token' => $config['developer_token'],
        ];
        if ($manager !== '') {
            $headers['login-customer-id'] = $manager;
        }
        $url = 'https://googleads.googleapis.com/' . $version . '/customers/' . $account . '/googleAds:search';
        // Google Ads Query Language is sent to the reporting API.
        // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql
        $query = 'SELECT customer.id, customer.currency_code, campaign.id, segments.date, metrics.cost_micros'
            . " FROM campaign WHERE segments.date = '" . $day . "'";
        $events = [];
        $seen = [];
        $accountCurrency = null;
        $tokens = [];
        $pageToken = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $body = ['query' => $query];
            if ($pageToken !== null) {
                $body['pageToken'] = $pageToken;
            }
            $response = $this->http->request('POST', $url, $headers, [], json_encode($body, JSON_THROW_ON_ERROR));
            $rows = $response['results'] ?? null;
            if (!array_key_exists('results', $response) && isset($response['fieldMask'])
                && is_string($response['fieldMask']) && $response['fieldMask'] !== ''
            ) {
                $rows = [];
            }
            if (!is_array($rows) || !array_is_list($rows) || isset($response['error'])) {
                $this->fail();
            }
            foreach ($rows as $row) {
                $id = $row['campaign']['id'] ?? null;
                $customer = $row['customer']['id'] ?? null;
                $currency = $row['customer']['currencyCode'] ?? null;
                $date = $row['segments']['date'] ?? null;
                $micros = $row['metrics']['costMicros'] ?? null;
                if (!$this->digits($id) || (!is_string($customer) && !is_int($customer))
                    || (string)$customer !== $account
                    || !is_string($currency) || !preg_match('/\A[A-Z]{3}\z/', $currency)
                    || $date !== $day || (!is_string($micros) && !is_int($micros))
                    || !preg_match('/\A-?[0-9]{1,19}\z/', (string)$micros)
                    || isset($seen[$id]) || count($events) >= self::MAX_CAMPAIGNS
                ) {
                    $this->fail();
                }
                if ($accountCurrency !== null && $accountCurrency !== $currency) {
                    $this->fail();
                }
                $accountCurrency = $currency;
                $seen[$id] = true;
                $events[] = [
                    'id' => $id . ':' . $day,
                    'date' => $day,
                    'amount' => $this->majorUnits((string)$micros),
                    'currency' => $currency,
                    'category' => 'advertising',
                    'type' => 'invoice',
                    'campaign' => $id,
                ];
            }
            if (array_key_exists('nextPageToken', $response) && !is_string($response['nextPageToken'])) {
                $this->fail();
            }
            $pageToken = $response['nextPageToken'] ?? null;
            if ($pageToken === null || $pageToken === '') {
                return $events;
            }
            if (!$this->credential($pageToken) || strlen($pageToken) > 4096 || isset($tokens[$pageToken])) {
                $this->fail();
            }
            $tokens[$pageToken] = true;
        }
        $this->fail();
    }

    /**
     * Convert signed micros without floating point arithmetic.
     *
     * @param string $micros
     * @return string
     */
    private function majorUnits(string $micros): string
    {
        $negative = str_starts_with($micros, '-');
        $digits = ltrim($negative ? substr($micros, 1) : $micros, '0');
        $digits = str_pad($digits, 7, '0', STR_PAD_LEFT);
        $whole = ltrim(substr($digits, 0, -6), '0');
        $fraction = substr($digits, -6);
        return ($negative && $digits !== '0000000' ? '-' : '') . ($whole === '' ? '0' : $whole) . '.' . $fraction;
    }

    /**
     * Check a numeric ID.
     *
     * @param mixed $value
     * @return bool
     */
    private function digits(mixed $value): bool
    {
        return is_string($value) && (bool)preg_match('/\A[0-9]{1,20}\z/', $value);
    }

    /**
     * Check a credential or opaque token before sending it.
     *
     * @param mixed $value
     * @return bool
     */
    private function credential(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 8192 && (bool)preg_match('/\A[\x21-\x7e]+\z/', $value);
    }

    /**
     * Check a calendar date before constructing the query.
     *
     * @param string $day
     * @return bool
     */
    private function validDay(string $day): bool
    {
        return (bool)preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $day, $parts)
            && (int)$parts[1] >= 1000 && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]);
    }

    /**
     * Report a safe provider error.
     *
     * @return never
     * @throws LocalizedException
     */
    private function fail(): never
    {
        throw new LocalizedException(__('The Google Ads reporting configuration or response is invalid.'));
    }
}
