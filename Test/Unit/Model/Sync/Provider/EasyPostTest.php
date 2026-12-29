<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync\Provider;

use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\Provider\EasyPost;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class EasyPostTest extends TestCase
{
    public function testFetchUsesChargedFeesAndPaginates(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(2))->method('request')->willReturnCallback(
            function ($method, $url, $headers, $query) {
                self::assertSame('GET', $method);
                self::assertSame('https://api.easypost.com/v2/shipments', $url);
                self::assertSame('Basic ' . base64_encode('secret:'), $headers['Authorization']);
                self::assertSame('2026-01-02T00:00:00Z', $query['start_datetime']);
                self::assertSame('2026-01-03T00:00:00Z', $query['end_datetime']);
                if (!isset($query['before_id'])) {
                    return ['shipments' => [$this->shipment()], 'has_more' => true];
                }
                self::assertSame('shp_first', $query['before_id']);
                return [
                    'shipments' => [
                        $this->shipment(['id' => 'shp_refund', 'refund_status' => 'refunded', 'is_return' => true]),
                        $this->shipment(['id' => 'shp_test', 'mode' => 'test']),
                        $this->shipment(['id' => 'shp_unpaid', 'fees' => []]),
                    ],
                    'has_more' => false,
                ];
            }
        );
        $events = (new EasyPost($http))->fetch(['api_key' => 'secret'], '2026-01-02');
        self::assertCount(2, $events);
        self::assertSame('12.345670', $events[0]['amount']);
        self::assertSame('1000001', $events[0]['shipment']);
        self::assertSame('', $events[0]['tracking']);
        self::assertSame('shipping', $events[0]['category']);
        self::assertSame('0.000000', $events[1]['amount']);
        self::assertSame('returns', $events[1]['category']);
    }

    public function testPostageRefundKeepsAnUnrefundedInsuranceFee(): void
    {
        $http = $this->createStub(Http::class);
        $http->method('request')->willReturn(['has_more' => false, 'shipments' => [
            $this->shipment(['refund_status' => 'refunded', 'fees' => [
                ['type' => 'PostageFee', 'amount' => '10', 'charged' => true, 'refunded' => true],
                ['type' => 'InsuranceFee', 'amount' => '3.75', 'charged' => true, 'refunded' => false],
            ]])
        ]]);
        $events = (new EasyPost($http))->fetch(['api_key' => 'fixture'], '2026-01-02');
        self::assertSame('3.750000', $events[0]['amount']);
    }

    public function testRejectsRepeatedPage(): void
    {
        $http = $this->createStub(Http::class);
        $http->method('request')->willReturn(['shipments' => [$this->shipment()], 'has_more' => true]);
        $this->expectException(LocalizedException::class);
        (new EasyPost($http))->fetch(['api_key' => 'secret'], '2026-01-02');
    }

    public function testRejectsMalformedFeePrecision(): void
    {
        $http = $this->createStub(Http::class);
        $http->method('request')->willReturn([
            'shipments' => [$this->shipment(['fees' => [
                ['type' => 'PostageFee', 'amount' => '1.0000001', 'charged' => true, 'refunded' => false],
            ]])],
            'has_more' => false,
        ]);
        $this->expectException(LocalizedException::class);
        (new EasyPost($http))->fetch(['api_key' => 'secret'], '2026-01-02');
    }

    public function testRejectsInvalidDateBeforeRequest(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::never())->method('request');
        $this->expectException(LocalizedException::class);
        (new EasyPost($http))->fetch(['api_key' => 'secret'], '2026-02-30');
    }

    private function shipment(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'shp_first',
            'mode' => 'production',
            'created_at' => '2026-01-02T10:00:00Z',
            'is_return' => false,
            'reference' => 'shipment:1000001',
            'tracking_code' => 'TRACK',
            'refund_status' => null,
            'fees' => [
                ['type' => 'PostageFee', 'amount' => '12.34567', 'charged' => true, 'refunded' => false],
                ['type' => 'InsuranceFee', 'amount' => '2', 'charged' => false, 'refunded' => false],
            ],
        ];
    }
}
