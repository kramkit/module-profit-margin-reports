<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync\Provider;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Psr7\Query;
use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\ProviderInterface;
use Magento\Framework\Exception\LocalizedException;

class Shippo implements ProviderInterface
{
    private const URL = 'https://api.goshippo.com';

    /**
     * Inject the read-only API transport.
     *
     * @param Http $http
     */
    public function __construct(private readonly Http $http)
    {
    }

    /**
     * Return purchased labels created on the UTC day.
     *
     * @param array $config
     * @param string $day
     */
    public function fetch(#[\SensitiveParameter] array $config, string $day): array
    {
        $key = $config['api_key'] ?? null;
        if (!is_string($key) || $key === '' || preg_match('/[\r\n]/', $key)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)
        ) {
            throw $this->invalid();
        }
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
        if (!$start || $start->format('Y-m-d') !== $day) {
            throw $this->invalid();
        }
        $headers = [
            'Authorization' => 'ShippoToken ' . $key,
            'SHIPPO-API-VERSION' => '2018-02-08',
        ];
        $query = [
            'results' => 100,
            'object_created_gte' => $day . 'T00:00:00Z',
            'object_created_lt' => $start->modify('+1 day')->format('Y-m-d\T00:00:00\Z'),
        ];
        $events = [];
        $seen = [];
        $pageTokens = ['1' => true];
        $returnsByShipment = [];
        $requests = 0;
        $query['page'] = 1;
        for ($page = 1; $page <= 20; $page++) {
            $response = $this->get(self::URL . '/transactions/', $headers, $requests, $query);
            if (!isset($response['results']) || !is_array($response['results'])
                || !array_is_list($response['results']) || !array_key_exists('next', $response)
            ) {
                throw $this->invalid();
            }
            foreach ($response['results'] as $transaction) {
                if (!is_array($transaction) || !$this->id($transaction['object_id'] ?? null)
                    || isset($seen[$transaction['object_id']]) || !is_bool($transaction['test'] ?? null)
                ) {
                    throw $this->invalid();
                }
                $seen[$transaction['object_id']] = true;
                if ($transaction['test']) {
                    continue;
                }
                if ($this->date($transaction['object_created'] ?? null) !== $day) {
                    throw $this->invalid();
                }
                $event = $this->event($transaction, $day, $headers, $requests, $returnsByShipment);
                if ($event !== null) {
                    $events[] = $event;
                    if (count($events) > 500) {
                        throw $this->invalid();
                    }
                }
            }
            if ($response['next'] === null) {
                return $events;
            }
            // Never send credentials to a URL supplied by the API.
            $token = $this->nextToken($response['next']);
            if (isset($pageTokens[$token])) {
                throw $this->invalid();
            }
            $pageTokens[$token] = true;
            $query['page'] = $token;
            if (!$response['results']) {
                throw $this->invalid();
            }
        }
        throw $this->invalid();
    }

    /**
     * Resolve the purchased rate and shipment classification.
     *
     * @param array $transaction
     * @param string $day
     * @param array $headers
     * @param int $requests
     * @param array $returnsByShipment
     */
    private function event(
        array $transaction,
        string $day,
        array $headers,
        int &$requests,
        array &$returnsByShipment
    ): ?array {
        $status = $transaction['status'] ?? null;
        if (in_array($status, ['WAITING', 'QUEUED', 'ERROR'], true)) {
            return null;
        }
        if (!in_array($status, ['SUCCESS', 'REFUNDED', 'REFUNDPENDING', 'REFUNDREJECTED'], true)) {
            throw $this->invalid();
        }
        $rate = $transaction['rate'] ?? null;
        $rateFetched = false;
        if (is_string($rate)) {
            if (!$this->id($rate)) {
                throw $this->invalid();
            }
            $rateId = $rate;
            $rate = $this->get(self::URL . '/rates/' . $rateId, $headers, $requests);
            $rateFetched = true;
            if (($rate['object_id'] ?? null) !== $rateId) {
                throw $this->invalid();
            }
        }
        if (!is_array($rate) || !$this->id($rate['object_id'] ?? null)) {
            throw $this->invalid();
        }
        if (!isset($rate['shipment']) && !$rateFetched) {
            $rateId = $rate['object_id'];
            $rate = $this->get(self::URL . '/rates/' . $rateId, $headers, $requests);
            if (($rate['object_id'] ?? null) !== $rateId) {
                throw $this->invalid();
            }
        }
        if (($rate['test'] ?? false) === true || !$this->id($rate['shipment'] ?? null)) {
            throw $this->invalid();
        }
        $shipmentId = $rate['shipment'];
        if (!array_key_exists($shipmentId, $returnsByShipment)) {
            $shipment = $this->get(self::URL . '/shipments/' . $shipmentId, $headers, $requests);
            if (($shipment['object_id'] ?? null) !== $shipmentId || ($shipment['test'] ?? false) === true) {
                throw $this->invalid();
            }
            $extra = $shipment['extra'] ?? [];
            if (!is_array($extra) || (isset($extra['is_return']) && !is_bool($extra['is_return']))) {
                throw $this->invalid();
            }
            $returnsByShipment[$shipmentId] = $extra['is_return'] ?? false;
        }
        $return = $returnsByShipment[$shipmentId];
        $scan = $transaction['tracking_status'] ?? 'UNKNOWN';
        // A scan provides evidence of use for scan-based return labels.
        if ($return && $status !== 'REFUNDED' && !in_array($scan, ['TRANSIT', 'DELIVERED', 'RETURNED'], true)) {
            return null;
        }
        $amount = $rate['amount'] ?? null;
        $currency = $rate['currency'] ?? null;
        if (!is_string($amount) || !preg_match('/^\d{1,18}(?:\.\d{1,6})?$/D', $amount)
            || !is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency)
        ) {
            throw $this->invalid();
        }
        $tracking = $transaction['tracking_number'] ?? '';
        $reference = $transaction['metadata'] ?? '';
        if (!is_string($tracking) || !is_string($reference)) {
            throw $this->invalid();
        }
        $event = [
            'id' => $transaction['object_id'],
            'date' => $day,
            'amount' => $status === 'REFUNDED' ? '0.000000' : bcadd($amount, '0', 6),
            'currency' => $currency,
            'category' => $return ? 'returns' : 'shipping',
            'type' => $return ? 'creditmemo' : 'invoice',
            'tracking' => $tracking,
        ];
        if (preg_match('/^(order|shipment|invoice|creditmemo):([a-zA-Z0-9_-]{1,64})$/D', $reference, $match)) {
            $event['tracking'] = '';
            if (in_array($match[1], ['invoice', 'creditmemo'], true)) {
                if ($event['type'] === $match[1]) {
                    $event['document'] = $match[2];
                }
            } else {
                $event[$match[1]] = $match[2];
            }
        }
        return $event;
    }

    /**
     * Bound all requests for the current fetch.
     *
     * @param string $url
     * @param array $headers
     * @param int $requests
     * @param array $query
     */
    private function get(string $url, array $headers, int &$requests, array $query = []): array
    {
        if (++$requests > 100) {
            throw $this->invalid();
        }
        return $this->http->request('GET', $url, $headers, $query);
    }

    /**
     * Validate the next page without following its URL.
     *
     * @param mixed $next
     */
    private function nextToken(mixed $next): string
    {
        if (!is_string($next)) {
            throw $this->invalid();
        }
        if (strlen($next) > 4096
            || !preg_match('~^https://api\.goshippo\.com/transactions/?\?([^#\s]+)$~D', $next, $parts)
            || preg_match('/%(?![a-fA-F0-9]{2})/', $parts[1])
        ) {
            throw $this->invalid();
        }
        $token = Query::parse($parts[1], PHP_QUERY_RFC3986)['page'] ?? null;
        if (!is_string($token) || $token === '' || strlen($token) > 512 || preg_match('/[\x00-\x1f\x7f]/', $token)) {
            throw $this->invalid();
        }
        return $token;
    }

    /**
     * Check the provider object identifier format.
     *
     * @param mixed $value
     */
    private function id(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^[a-f0-9]{32}$/D', $value);
    }

    /**
     * Validate and normalize an API timestamp to UTC.
     *
     * @param mixed $value
     */
    private function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',
            $value
        )) {
            throw $this->invalid();
        }
        try {
            $date = new DateTimeImmutable($value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
                throw $this->invalid();
            }
            return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        } catch (\Exception $exception) {
            throw $this->invalid();
        }
    }

    /**
     * Create a sanitized provider response error.
     */
    private function invalid(): LocalizedException
    {
        return new LocalizedException(__('The shipping provider returned unsafe or incomplete data.'));
    }
}
