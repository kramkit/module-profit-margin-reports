<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync\Provider;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\ProviderInterface;
use Magento\Framework\Exception\LocalizedException;

class EasyPost implements ProviderInterface
{
    private const URL = 'https://api.easypost.com/v2/shipments';

    /**
     * Inject the read-only API transport.
     *
     * @param Http $http
     */
    public function __construct(private readonly Http $http)
    {
    }

    /**
     * Return charged postage for shipments created on the UTC day.
     *
     * @param array $config
     * @param string $day
     */
    public function fetch(#[\SensitiveParameter] array $config, string $day): array
    {
        $key = $config['api_key'] ?? null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) {
            throw $this->invalid();
        }
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
        if (!is_string($key) || $key === '' || preg_match('/[\r\n]/', $key)
            || !$start || $start->format('Y-m-d') !== $day
        ) {
            throw $this->invalid();
        }
        $headers = ['Authorization' => 'Basic ' . base64_encode($key . ':')];
        $query = [
            'page_size' => 100,
            'start_datetime' => $start->format('Y-m-d\TH:i:s\Z'),
            'end_datetime' => $start->modify('+1 day')->format('Y-m-d\TH:i:s\Z'),
        ];
        $events = [];
        $seen = [];
        for ($page = 0; $page < 20; $page++) {
            $response = $this->http->request('GET', self::URL, $headers, $query);
            if (!isset($response['shipments'], $response['has_more'])
                || !is_array($response['shipments']) || !array_is_list($response['shipments'])
                || !is_bool($response['has_more'])
            ) {
                throw $this->invalid();
            }
            $lastId = null;
            foreach ($response['shipments'] as $shipment) {
                if (!is_array($shipment) || !is_string($shipment['id'] ?? null)
                    || !preg_match('/^shp_[a-zA-Z0-9]{1,100}$/D', $shipment['id'])
                    || isset($seen[$shipment['id']])
                ) {
                    throw $this->invalid();
                }
                $lastId = $shipment['id'];
                $seen[$lastId] = true;
                if (!in_array($shipment['mode'] ?? null, ['test', 'production'], true)) {
                    throw $this->invalid();
                }
                if ($shipment['mode'] === 'test') {
                    continue;
                }
                $date = $this->date($shipment['created_at'] ?? null);
                if ($date !== $day) {
                    if ($date === $start->modify('+1 day')->format('Y-m-d')) {
                        continue;
                    }
                    throw $this->invalid();
                }
                $event = $this->event($shipment, $day);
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
            if ($lastId === null) {
                throw $this->invalid();
            }
            $query['before_id'] = $lastId;
        }
        throw $this->invalid();
    }

    /**
     * Extract charged fees, including confirmed refunds.
     *
     * @param array $shipment
     * @param string $day
     */
    private function event(array $shipment, string $day): ?array
    {
        $fees = $shipment['fees'] ?? null;
        if (!is_array($fees) || !array_is_list($fees)) {
            throw $this->invalid();
        }
        $amount = '0';
        $insurance = '0.000000';
        $postage = false;
        foreach ($fees as $fee) {
            if (!is_array($fee) || !is_string($fee['type'] ?? null)
                || !is_bool($fee['charged'] ?? null) || !is_bool($fee['refunded'] ?? null)
            ) {
                throw $this->invalid();
            }
            if ($fee['type'] === 'PostageFee' && ($fee['charged'] || $fee['refunded'])) {
                $postage = true;
            }
            if ($fee['charged'] && in_array($fee['type'], ['PostageFee', 'InsuranceFee'], true)) {
                $value = $fee['amount'] ?? null;
                if (!is_string($value) || !preg_match('/^\d{1,18}(?:\.\d{1,6})?$/D', $value)) {
                    throw $this->invalid();
                }
                if (!$fee['refunded']) {
                    $amount = bcadd($amount, $value, 6);
                    if ($fee['type'] === 'InsuranceFee') {
                        $insurance = bcadd($insurance, $value, 6);
                    }
                }
            }
        }
        // Carrier-billed postage has no PostageFee and cannot be priced from a quote.
        if (!$postage) {
            return null;
        }
        $refund = $shipment['refund_status'] ?? null;
        if (!in_array($refund, [null, 'submitted', 'refunded', 'rejected', 'not_applicable'], true)) {
            throw $this->invalid();
        }
        if ($refund === 'refunded') {
            // Insurance carries its own refund evidence.
            $amount = $insurance;
        }
        if (!is_bool($shipment['is_return'] ?? null)) {
            throw $this->invalid();
        }
        $return = $shipment['is_return'];
        $tracking = $shipment['tracking_code'] ?? '';
        $reference = $shipment['reference'] ?? '';
        if (!is_string($tracking) || !is_string($reference)) {
            throw $this->invalid();
        }
        $event = [
            'id' => $shipment['id'],
            'date' => $day,
            'amount' => $amount,
            'currency' => 'USD',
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
     * Validate and normalize an API timestamp to UTC.
     *
     * @param mixed $value
     */
    private function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match(
            '/^(\d{4}-\d{2}-\d{2})T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',
            $value,
            $match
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
