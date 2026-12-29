<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync\Provider;

use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\ProviderInterface;
use Magento\Framework\Exception\LocalizedException;

class MetaAds implements ProviderInterface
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
        $version = $config['version'] ?? 'v27.0';
        $token = $config['access_token'] ?? null;
        if (!$this->digits($account) || !is_string($version)
            || !preg_match('/\Av[1-9][0-9]{0,2}\.0\z/', $version)
            || !$this->opaque($token) || !$this->validDay($day)
        ) {
            $this->fail();
        }

        $url = 'https://graph.facebook.com/' . $version . '/act_' . $account . '/insights';
        $headers = ['Authorization' => 'Bearer ' . $token];
        $query = [
            'fields' => 'account_id,account_currency,campaign_id,spend,date_start,date_stop',
            'level' => 'campaign',
            'time_range' => json_encode(['since' => $day, 'until' => $day], JSON_THROW_ON_ERROR),
            'time_increment' => '1',
            'limit' => '100',
        ];
        $events = [];
        $seen = [];
        $accountCurrency = null;
        $cursors = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->http->request('GET', $url, $headers, $query);
            $rows = $response['data'] ?? null;
            if (!is_array($rows) || !array_is_list($rows) || isset($response['error'])) {
                $this->fail();
            }
            foreach ($rows as $row) {
                $id = $row['campaign_id'] ?? null;
                $currency = $row['account_currency'] ?? null;
                $spend = $row['spend'] ?? null;
                if (!$this->digits($id) || ($row['account_id'] ?? null) !== $account
                    || ($row['date_start'] ?? null) !== $day || ($row['date_stop'] ?? null) !== $day
                    || !is_string($currency) || !preg_match('/\A[A-Z]{3}\z/', $currency)
                    || !is_string($spend) || !preg_match('/\A-?[0-9]{1,12}(?:\.[0-9]{1,6})?\z/', $spend)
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
                    'amount' => $spend,
                    'currency' => $currency,
                    'category' => 'advertising',
                    'type' => 'invoice',
                    'campaign' => $id,
                ];
            }
            $paging = array_key_exists('paging', $response) ? $response['paging'] : [];
            if (!is_array($paging)) {
                $this->fail();
            }
            if (!array_key_exists('next', $paging)) {
                return $events;
            }
            // Only the cursor is reused. The provider-supplied URL can contain credentials.
            $cursor = $paging['cursors']['after'] ?? null;
            if (!is_string($paging['next']) || $paging['next'] === '' || !$this->opaque($cursor)
                || strlen($cursor) > 4096 || isset($cursors[$cursor])
            ) {
                $this->fail();
            }
            $cursors[$cursor] = true;
            $query['after'] = $cursor;
        }
        $this->fail();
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
    private function opaque(mixed $value): bool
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
        throw new LocalizedException(__('The Meta Ads reporting configuration or response is invalid.'));
    }
}
