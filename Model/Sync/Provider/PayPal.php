<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync\Provider;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\ProviderInterface;
use Magento\Framework\Exception\LocalizedException;
use Throwable;

class PayPal implements ProviderInterface
{
    private const TOKEN_URL = 'https://api-m.paypal.com/v1/oauth2/token';
    private const SEARCH_URL = 'https://api-m.paypal.com/v1/reporting/transactions';
    private const PAYMENTS = ['T0000', 'T0002', 'T0003', 'T0005', 'T0006', 'T0007', 'T0011', 'T0012', 'T0019'];
    private const REFUNDS = ['T1107', 'T1120'];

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
        $client = $config['client_id'] ?? null;
        $secret = $config['client_secret'] ?? null;
        if (!is_string($client) || !is_string($secret) || $client === '' || $secret === ''
            || str_contains($client, ':')) {
            throw $this->invalid();
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) {
            throw $this->invalid();
        }
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
        if (!$start || $start->format('Y-m-d') !== $day) {
            throw $this->invalid();
        }
        $tokenResponse = $this->http->request('POST', self::TOKEN_URL, [
            'Authorization' => 'Basic ' . base64_encode($client . ':' . $secret),
            'Content-Type' => 'application/x-www-form-urlencoded',
        ], [], 'grant_type=client_credentials');
        $token = $tokenResponse['access_token'] ?? null;
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9._~+\/-]+=*$/D', $token)) {
            throw $this->invalid();
        }
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'PayPal-Enforce-ISO8601-Format' => 'true',
        ];
        $query = [
            'start_date' => $start->format('Y-m-d\TH:i:s\Z'),
            'end_date' => $start->modify('+1 day')->format('Y-m-d\TH:i:s\Z'),
            'fields' => 'transaction_info',
            'balance_affecting_records_only' => 'Y',
            'page_size' => 100,
        ];
        $events = [];
        $seen = [];
        $expectedPages = null;
        $expectedItems = null;
        $received = 0;
        for ($page = 1; $page <= 20; ++$page) {
            $query['page'] = $page;
            $response = $this->http->request('GET', self::SEARCH_URL, $headers, $query);
            $pages = $this->countValue($response['total_pages'] ?? null);
            $current = $this->countValue($response['page'] ?? null);
            $items = $this->countValue($response['total_items'] ?? null);
            $rows = $response['transaction_details'] ?? null;
            if ($pages > 20 || $current !== $page || !is_array($rows) || !array_is_list($rows)
                || count($rows) > 100 || ($expectedPages !== null && $expectedPages !== $pages)
                || ($expectedItems !== null && $expectedItems !== $items)
                || ($pages === 0 && ($items !== 0 || $rows !== []))) {
                throw $this->invalid();
            }
            $expectedPages = $pages;
            $expectedItems = $items;
            $received += count($rows);
            foreach ($rows as $row) {
                if (!is_array($row) || !is_array($row['transaction_info'] ?? null)) {
                    throw $this->invalid();
                }
                $info = $row['transaction_info'];
                $event = $this->event($info, $day);
                if ($event === null) {
                    continue;
                }
                if (isset($seen[$event['id']])) {
                    throw $this->invalid();
                }
                $seen[$event['id']] = true;
                $events[] = $event;
                if (count($events) > 500) {
                    throw $this->invalid();
                }
            }
            if ($page >= $pages) {
                if ($received !== $items) {
                    throw $this->invalid();
                }
                return $events;
            }
            if ($rows === []) {
                throw $this->invalid();
            }
        }
        throw $this->invalid();
    }

    /**
     * Convert a completed provider record into a fee event.
     *
     * @param array $info
     * @param string $day
     */
    private function event(array $info, string $day): ?array
    {
        $code = $info['transaction_event_code'] ?? null;
        $status = $info['transaction_status'] ?? null;
        if (!is_string($code) || !is_string($status)) {
            throw $this->invalid();
        }
        $refund = in_array($code, self::REFUNDS, true);
        if ((!$refund && !in_array($code, self::PAYMENTS, true)) || $status !== 'S') {
            return null;
        }
        if (!isset($info['fee_amount'])) {
            return null;
        }
        $fee = $info['fee_amount'];
        $gross = $info['transaction_amount']['value'] ?? null;
        $date = $info['transaction_initiation_date'] ?? null;
        $id = $info['transaction_id'] ?? null;
        if (!is_array($fee) || !is_string($fee['value'] ?? null)
            || !preg_match('/^-?[0-9]{1,24}(?:\.[0-9]{1,6})?$/D', $fee['value'])
            || !is_string($fee['currency_code'] ?? null) || !preg_match('/^[A-Z]{3}$/D', $fee['currency_code'])
            || !is_string($gross) || !preg_match('/^-?[0-9]{1,24}(?:\.[0-9]{1,6})?$/D', $gross)
            || !is_string($date)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/D', $date)
            || !is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,180}$/D', $id)) {
            throw $this->invalid();
        }
        try {
            $utcDate = (new DateTimeImmutable($date))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
            $errors = DateTimeImmutable::getLastErrors();
        } catch (Throwable) {
            throw $this->invalid();
        }
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
            throw $this->invalid();
        }
        if ($utcDate !== $day) {
            return null;
        }
        // A seller receives a positive payment and sends a negative refund.
        if (($refund && bccomp($gross, '0', 6) >= 0) || (!$refund && bccomp($gross, '0', 6) <= 0)) {
            return null;
        }
        return [
            'id' => $id,
            'date' => $day,
            'amount' => bcsub('0', $fee['value'], 6),
            'currency' => $fee['currency_code'],
            'type' => $refund ? 'creditmemo' : 'invoice',
            'category' => 'payment',
            'transactions' => [$id],
        ];
    }

    /**
     * Read a bounded pagination count.
     *
     * @param mixed $value
     */
    private function countValue(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]{1,8}$/D', (string)$value)) {
            throw $this->invalid();
        }
        return (int)$value;
    }

    /**
     * Return a sanitized validation error.
     */
    private function invalid(): LocalizedException
    {
        return new LocalizedException(
            __('The PayPal fee response or configuration is invalid or exceeds the sync limits.')
        );
    }
}
