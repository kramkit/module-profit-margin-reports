<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync\Provider;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\ProviderInterface;
use Magento\Framework\Exception\LocalizedException;

class Stripe implements ProviderInterface
{
    private const URL = 'https://api.stripe.com/v1/balance_transactions';
    private const ZERO_DECIMAL = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    /**
     * @param Http $http
     */
    public function __construct(private readonly Http $http)
    {
    }

    /**
     * @inheritdoc
     */
    public function fetch(#[\SensitiveParameter] array $config, string $day): array
    {
        $key = $config['api_key'] ?? null;
        if (!is_string($key) || !preg_match('/^(?:sk|rk)_live_[A-Za-z0-9]+$/D', $key)) {
            throw $this->invalid();
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) {
            throw $this->invalid();
        }
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
        if (!$start || $start->format('Y-m-d') !== $day) {
            throw $this->invalid();
        }
        $end = $start->modify('+1 day')->getTimestamp();
        $startTime = $start->getTimestamp();
        $query = [
            'limit' => 100,
            'created' => ['gte' => $startTime, 'lt' => $end],
            'expand' => ['data.source'],
        ];
        $headers = ['Authorization' => 'Bearer ' . $key];
        $events = [];
        $seen = [];
        for ($page = 0; $page < 20; ++$page) {
            $response = $this->http->request('GET', self::URL, $headers, $query);
            if (!isset($response['data'], $response['has_more']) || !is_array($response['data'])
                || !array_is_list($response['data']) || !is_bool($response['has_more'])
                || count($response['data']) > 100) {
                throw $this->invalid();
            }
            $last = null;
            foreach ($response['data'] as $row) {
                if (!is_array($row) || !is_string($row['id'] ?? null)
                    || !preg_match('/^txn_[A-Za-z0-9_]{1,176}$/D', $row['id'])
                    || isset($seen[$row['id']])) {
                    throw $this->invalid();
                }
                $last = $row['id'];
                $seen[$last] = true;
                $event = $this->event($row, $day, $startTime, $end);
                if ($event !== null) {
                    $events[] = $event;
                    if (count($events) > 500) {
                        throw $this->invalid();
                    }
                }
            }
            if (!$response['has_more']) {
                return $events;
            }
            if ($last === null) {
                throw $this->invalid();
            }
            $query['starting_after'] = $last;
        }
        throw $this->invalid();
    }

    /**
     * Convert a completed provider record into a fee event.
     *
     * @param array $row
     * @param string $day
     * @param int $start
     * @param int $end
     */
    private function event(array $row, string $day, int $start, int $end): ?array
    {
        $type = $row['type'] ?? null;
        if (!is_string($type)) {
            throw $this->invalid();
        }
        if (!in_array($type, ['charge', 'payment', 'refund', 'payment_refund'], true)) {
            return null;
        }
        if (isset($row['status']) && !in_array($row['status'], ['available', 'pending'], true)) {
            throw $this->invalid();
        }
        if (isset($row['livemode']) && $row['livemode'] !== true) {
            return null;
        }
        $created = $row['created'] ?? null;
        if ((!is_int($created) && !is_string($created)) || !preg_match('/^[0-9]{1,12}$/D', (string)$created)
            || (int)$created < $start || (int)$created >= $end) {
            throw $this->invalid();
        }
        if (!array_key_exists('fee', $row) || $row['fee'] === null) {
            return null;
        }
        $fee = $row['fee'];
        $currency = $row['currency'] ?? null;
        if ((!is_int($fee) && !is_string($fee)) || !preg_match('/^-?[0-9]{1,18}$/D', (string)$fee)
            || !is_string($currency) || !preg_match('/^[a-zA-Z]{3}$/D', $currency)) {
            throw $this->invalid();
        }
        $source = $row['source'] ?? null;
        $refund = in_array($type, ['refund', 'payment_refund'], true);
        if (is_array($source)) {
            if ((isset($source['livemode']) && $source['livemode'] !== true)
                || (isset($source['status']) && $source['status'] !== 'succeeded')) {
                return null;
            }
            $sourceId = $source['id'] ?? null;
        } else {
            $sourceId = $source;
        }
        if (!is_string($sourceId) || !preg_match(
            $refund ? '/^(?:re|pyr)_[A-Za-z0-9_]{1,175}$/D' : '/^(?:ch|py|pi)_[A-Za-z0-9_]{1,176}$/D',
            $sourceId
        )) {
            throw $this->invalid();
        }
        $transactions = [$sourceId];
        if (!$refund && is_array($source) && isset($source['payment_intent'])) {
            $intent = $source['payment_intent'];
            $intent = is_array($intent) ? ($intent['id'] ?? null) : $intent;
            if (!is_string($intent) || !preg_match('/^pi_[A-Za-z0-9_]{1,176}$/D', $intent)) {
                throw $this->invalid();
            }
            $transactions[] = $intent;
        }
        $currency = strtoupper($currency);
        $scale = in_array($currency, self::ZERO_DECIMAL, true) ? '1' : '100';
        if (in_array($currency, ['ISK', 'UGX'], true) && bcmod((string)$fee, '100') !== '0') {
            throw $this->invalid();
        }
        return [
            'id' => $row['id'],
            'date' => $day,
            'amount' => bcdiv((string)$fee, $scale, 6),
            'currency' => $currency,
            'type' => $refund ? 'creditmemo' : 'invoice',
            'category' => 'payment',
            'transactions' => array_values(array_unique($transactions)),
        ];
    }

    /**
     * Return a sanitized validation error.
     */
    private function invalid(): LocalizedException
    {
        return new LocalizedException(
            __('The Stripe fee response or configuration is invalid or exceeds the sync limits.')
        );
    }
}
