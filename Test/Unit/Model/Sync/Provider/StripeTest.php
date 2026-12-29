<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync\Provider;

use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\Provider\Stripe;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class StripeTest extends TestCase
{
    public function testPagesAndNormalizesFeesWithoutMatchingRefundsToCharges(): void
    {
        $http = $this->createMock(Http::class);
        $calls = 0;
        $http->expects(self::exactly(2))->method('request')->willReturnCallback(
            function ($method, $url, $headers, $query) use (&$calls): array {
                self::assertSame('GET', $method);
                self::assertSame('https://api.stripe.com/v1/balance_transactions', $url);
                self::assertSame('Bearer sk_live_abc', $headers['Authorization']);
                self::assertSame(['data.source'], $query['expand']);
                self::assertSame(['gte' => 1768435200, 'lt' => 1768521600], $query['created']);
                if (++$calls === 1) {
                    return ['has_more' => true, 'data' => [
                        $this->row('txn_a', 'charge', 123, 'usd', [
                            'id' => 'ch_a', 'payment_intent' => 'pi_a', 'status' => 'succeeded',
                        ]),
                        $this->row('txn_b', 'transfer', 100, 'usd', 'tr_a'),
                    ]];
                }
                self::assertSame('txn_b', $query['starting_after']);
                return ['has_more' => false, 'data' => [
                    $this->row('txn_c', 'refund', -20, 'jpy', ['id' => 're_a', 'charge' => 'ch_a']),
                    $this->row('txn_d', 'charge', 0, 'isk', 'ch_b'),
                    $this->row('txn_e', 'refund', 15, 'usd', 're_b'),
                    $this->row('txn_f', 'refund', 0, 'usd', ['id' => 're_c', 'status' => 'pending']),
                ]];
            }
        );
        $events = (new Stripe($http))->fetch(['api_key' => 'sk_live_abc'], '2026-01-15');
        self::assertCount(4, $events);
        self::assertSame(['ch_a', 'pi_a'], $events[0]['transactions']);
        self::assertSame('1.230000', $events[0]['amount']);
        self::assertSame('creditmemo', $events[1]['type']);
        self::assertSame(['re_a'], $events[1]['transactions']);
        self::assertSame('-20.000000', $events[1]['amount']);
        self::assertSame('JPY', $events[1]['currency']);
        self::assertSame('0.000000', $events[2]['amount']);
        self::assertSame('0.150000', $events[3]['amount']);
    }

    public function testPendingBalanceIncludesCompletedPaymentAndLegacyCurrencyScale(): void
    {
        $http = $this->createStub(Http::class);
        $http->method('request')->willReturn(['has_more' => false, 'data' => [
            ['status' => 'pending'] + $this->row('txn_a', 'charge', 100, 'usd', [
                'id' => 'ch_first', 'status' => 'succeeded',
            ]),
            ['status' => 'available'] + $this->row('txn_b', 'charge', 500, 'ugx', 'ch_second'),
        ]]);
        $events = (new Stripe($http))->fetch(['api_key' => 'rk_live_abc'], '2026-01-15');
        self::assertSame(['1.000000', '5.000000'], array_column($events, 'amount'));
    }

    public function testRejectsUnknownBalanceStatus(): void
    {
        $http = $this->createStub(Http::class);
        $http->method('request')->willReturn(['has_more' => false, 'data' => [
            ['status' => 'unexpected'] + $this->row('txn_a', 'charge', 100, 'usd', 'ch_first'),
        ]]);
        $this->expectException(LocalizedException::class);
        (new Stripe($http))->fetch(['api_key' => 'rk_live_abc'], '2026-01-15');
    }

    public function testRejectsTestKeyWithoutRequest(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::never())->method('request');
        $this->expectException(LocalizedException::class);
        (new Stripe($http))->fetch(['api_key' => 'sk_test_abc'], '2026-01-15');
    }

    public function testRejectsRepeatedPage(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(2))->method('request')->willReturn([
            'has_more' => true, 'data' => [$this->row('txn_a', 'charge', 100, 'usd', 'ch_a')],
        ]);
        $this->expectException(LocalizedException::class);
        (new Stripe($http))->fetch(['api_key' => 'sk_live_abc'], '2026-01-15');
    }

    public function testRejectsMalformedFeeAndSkipsAbsentFee(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->willReturn([
            'has_more' => false, 'data' => [
                $this->row('txn_a', 'charge', null, 'usd', 'ch_a'),
                $this->row('txn_b', 'charge', '1.5', 'usd', 'ch_b'),
            ],
        ]);
        $this->expectException(LocalizedException::class);
        (new Stripe($http))->fetch(['api_key' => 'sk_live_abc'], '2026-01-15');
    }

    private function row(string $id, string $type, mixed $fee, string $currency, mixed $source): array
    {
        return [
            'id' => $id, 'type' => $type, 'fee' => $fee, 'currency' => $currency,
            'source' => $source, 'created' => 1768435200,
        ];
    }
}
