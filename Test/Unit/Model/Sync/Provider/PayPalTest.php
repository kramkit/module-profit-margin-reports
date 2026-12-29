<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync\Provider;

use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\Provider\PayPal;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class PayPalTest extends TestCase
{
    public function testOAuthPaginationAndSignedFees(): void
    {
        $http = $this->createMock(Http::class);
        $calls = 0;
        $http->expects(self::exactly(3))->method('request')->willReturnCallback(
            function ($method, $url, $headers, $query, $body = null) use (&$calls): array {
                if (++$calls === 1) {
                    self::assertSame('POST', $method);
                    self::assertSame('https://api-m.paypal.com/v1/oauth2/token', $url);
                    self::assertSame('Basic ' . base64_encode('client:secret'), $headers['Authorization']);
                    self::assertSame('grant_type=client_credentials', $body);
                    return ['access_token' => 'token123'];
                }
                self::assertSame('GET', $method);
                self::assertSame('https://api-m.paypal.com/v1/reporting/transactions', $url);
                self::assertSame('Bearer token123', $headers['Authorization']);
                self::assertSame('2026-01-15T00:00:00Z', $query['start_date']);
                self::assertSame('2026-01-16T00:00:00Z', $query['end_date']);
                self::assertSame($calls - 1, $query['page']);
                if ($calls === 2) {
                    return $this->page(1, [
                        $this->row('PAY1', 'T0006', '100.00', '-2.35'),
                        $this->row('OUT1', 'T0006', '-10.00', '-0.30'),
                    ], 4);
                }
                return $this->page(2, [
                    $this->row('REF1', 'T1107', '-20.00', '0.40'),
                    $this->row('REF2', 'T1107', '-10.00', '-0.10'),
                ], 4);
            }
        );
        $events = (new PayPal($http))->fetch(['client_id' => 'client', 'client_secret' => 'secret'], '2026-01-15');
        self::assertCount(3, $events);
        self::assertSame('2.350000', $events[0]['amount']);
        self::assertSame('-0.400000', $events[1]['amount']);
        self::assertSame('creditmemo', $events[1]['type']);
        self::assertSame(['REF1'], $events[1]['transactions']);
        self::assertSame('0.100000', $events[2]['amount']);
    }

    public function testRejectsIncompletePagination(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(3))->method('request')->willReturnOnConsecutiveCalls(
            ['access_token' => 'token'],
            $this->page(1, [$this->row('PAY1', 'T0006', '100', '-2')], 2),
            $this->page(2, [], 2)
        );
        $this->expectException(LocalizedException::class);
        (new PayPal($http))->fetch(['client_id' => 'client', 'client_secret' => 'secret'], '2026-01-15');
    }

    public function testRejectsMalformedToken(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->willReturn(['access_token' => "token\nInjected"]);
        $this->expectException(LocalizedException::class);
        (new PayPal($http))->fetch(['client_id' => 'client', 'client_secret' => 'secret'], '2026-01-15');
    }

    public function testSkipsMissingFeesAndFiltersUtcDate(): void
    {
        $missing = $this->row('PAY1', 'T0006', '100', '-2');
        unset($missing['transaction_info']['fee_amount']);
        $outside = $this->row('PAY2', 'T0006', '100', '-2');
        $outside['transaction_info']['transaction_initiation_date'] = '2026-01-15T00:30:00+01:00';
        $zero = $this->row('PAY3', 'T0006', '100', '0');
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(2))->method('request')->willReturnOnConsecutiveCalls(
            ['access_token' => 'token'],
            ['page' => 1, 'total_pages' => 1, 'total_items' => 3, 'transaction_details' => [$missing, $outside, $zero]]
        );
        $events = (new PayPal($http))->fetch(['client_id' => 'client', 'client_secret' => 'secret'], '2026-01-15');
        self::assertCount(1, $events);
        self::assertSame('0.000000', $events[0]['amount']);
    }

    private function row(string $id, string $code, string $gross, string $fee): array
    {
        return ['transaction_info' => [
            'transaction_id' => $id,
            'transaction_event_code' => $code,
            'transaction_status' => 'S',
            'transaction_initiation_date' => '2026-01-15T12:00:00Z',
            'transaction_amount' => ['currency_code' => 'USD', 'value' => $gross],
            'fee_amount' => ['currency_code' => 'USD', 'value' => $fee],
        ]];
    }

    private function page(int $page, array $rows, int $total): array
    {
        return ['page' => $page, 'total_pages' => 2, 'total_items' => $total, 'transaction_details' => $rows];
    }
}
