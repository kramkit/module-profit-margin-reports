<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync\Provider;

use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\Provider\Shippo;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class ShippoTest extends TestCase
{
    private const TRANSACTION = '11111111111111111111111111111111';
    private const RATE = '22222222222222222222222222222222';
    private const SHIPMENT = '33333333333333333333333333333333';

    public function testPurchasedLabelAndReturnScan(): void
    {
        $http = $this->createStub(Http::class);
        $http->method('request')->willReturnCallback(function ($method, $url, $headers, $query) {
            self::assertSame('GET', $method);
            self::assertSame('ShippoToken secret', $headers['Authorization']);
            if (str_ends_with($url, '/transactions/')) {
                self::assertSame('2026-01-02T00:00:00Z', $query['object_created_gte']);
                self::assertSame('2026-01-03T00:00:00Z', $query['object_created_lt']);
                return ['results' => [$this->transaction()], 'next' => null];
            }
            if (str_contains($url, '/shipments/')) {
                return ['object_id' => self::SHIPMENT, 'test' => false, 'extra' => ['is_return' => true]];
            }
            self::fail('Unexpected request.');
        });
        $events = (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02');
        self::assertCount(1, $events);
        self::assertSame('8.200000', $events[0]['amount']);
        self::assertSame('returns', $events[0]['category']);
        self::assertSame('creditmemo', $events[0]['type']);
        self::assertSame('1000001', $events[0]['document']);
        self::assertSame('', $events[0]['tracking']);
    }

    public function testUnusedReturnIsNotCharged(): void
    {
        $http = $this->createStub(Http::class);
        $http->method('request')->willReturnCallback(function ($method, $url) {
            return str_ends_with($url, '/transactions/')
                ? ['results' => [$this->transaction(['tracking_status' => 'PRE_TRANSIT'])], 'next' => null]
                : ['object_id' => self::SHIPMENT, 'extra' => ['is_return' => true]];
        });
        self::assertSame([], (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02'));
    }

    public function testRefundClearsOriginalAmount(): void
    {
        $http = $this->createStub(Http::class);
        $http->method('request')->willReturnCallback(function ($method, $url) {
            return str_ends_with($url, '/transactions/')
                ? ['results' => [$this->transaction(['status' => 'REFUNDED'])], 'next' => null]
                : ['object_id' => self::SHIPMENT, 'extra' => []];
        });
        $events = (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02');
        self::assertSame('0.000000', $events[0]['amount']);
    }

    public function testRejectsForeignPaginationUrl(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->willReturn([
            'results' => [],
            'next' => 'https://evil.example/transactions/?page=2',
        ]);
        $this->expectException(LocalizedException::class);
        (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02');
    }

    public function testPaginatesWithFixedEndpointAndResolvesRateId(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(4))->method('request')->willReturnCallback(
            function ($method, $url, $headers, $query) {
                if (str_ends_with($url, '/transactions/')) {
                    if ($query['page'] === 1) {
                        return [
                            'results' => [$this->transaction(['status' => 'ERROR'])],
                            'next' => 'https://api.goshippo.com/transactions/?page=2&results=100',
                        ];
                    }
                    self::assertSame('2', $query['page']);
                    return [
                        'results' => [$this->transaction(['object_id' => str_repeat('4', 32), 'rate' => self::RATE])],
                        'next' => null,
                    ];
                }
                if (str_contains($url, '/rates/')) {
                    return [
                        'object_id' => self::RATE,
                        'shipment' => self::SHIPMENT,
                        'amount' => '8.20',
                        'currency' => 'USD',
                    ];
                }
                return ['object_id' => self::SHIPMENT, 'extra' => []];
            }
        );
        $events = (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02');
        self::assertCount(1, $events);
        self::assertSame('shipping', $events[0]['category']);
    }

    public function testPaginatesWithOpaqueTokenWithoutFollowingProviderUrl(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(2))->method('request')->willReturnCallback(
            function ($method, $url, $headers, $query) {
                self::assertSame('https://api.goshippo.com/transactions/', $url);
                if ($query['page'] === 1) {
                    return [
                        'results' => [$this->transaction(['status' => 'ERROR'])],
                        'next' => 'https://api.goshippo.com/transactions/?page=cursor%2Bnext&results=1',
                    ];
                }
                self::assertSame('cursor+next', $query['page']);
                self::assertSame(100, $query['results']);
                return ['results' => [], 'next' => null];
            }
        );
        self::assertSame([], (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02'));
    }

    public function testRejectsDuplicateEncodedOrMalformedCursorsBeforeAnotherRequest(): void
    {
        foreach (['page=1', 'page=a&%70age=b', 'page=broken%2', 'page=%00'] as $query) {
            $http = $this->createMock(Http::class);
            $http->expects(self::once())->method('request')->willReturn([
                'results' => [$this->transaction(['status' => 'ERROR'])],
                'next' => 'https://api.goshippo.com/transactions/?' . $query
            ]);
            try {
                (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02');
                self::fail('Invalid page accepted.');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testRejectsRepeatedPaginationToken(): void
    {
        $http = $this->createStub(Http::class);
        $counter = 0;
        $http->method('request')->willReturnCallback(function () use (&$counter) {
            $counter++;
            return [
                'results' => [$this->transaction(['object_id' => str_repeat((string) $counter, 32), 'status' => 'ERROR'])],
                'next' => 'https://api.goshippo.com/transactions/?page=cursor',
            ];
        });
        $this->expectException(LocalizedException::class);
        (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02');
    }

    public function testRejectsExcessPrecision(): void
    {
        $http = $this->createStub(Http::class);
        $http->method('request')->willReturnCallback(function ($method, $url) {
            return str_ends_with($url, '/transactions/')
                ? ['results' => [$this->transaction(['rate' => [
                    'object_id' => self::RATE, 'shipment' => self::SHIPMENT,
                    'amount' => '1.1234567', 'currency' => 'USD',
                ]])], 'next' => null]
                : ['object_id' => self::SHIPMENT, 'extra' => []];
        });
        $this->expectException(LocalizedException::class);
        (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02');
    }

    public function testShipmentClassificationIsCachedOnlyWithinEachFetch(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(4))->method('request')->willReturnCallback(
            function ($method, $url, $headers) {
                if (str_ends_with($url, '/transactions/')) {
                    return ['results' => [
                        $this->transaction(),
                        $this->transaction(['object_id' => str_repeat('4', 32)]),
                    ], 'next' => null];
                }
                return [
                    'object_id' => self::SHIPMENT,
                    'extra' => ['is_return' => $headers['Authorization'] === 'ShippoToken first'],
                ];
            }
        );
        $provider = new Shippo($http);
        $first = $provider->fetch(['api_key' => 'first'], '2026-01-02');
        $second = $provider->fetch(['api_key' => 'second'], '2026-01-02');
        self::assertSame(['returns', 'returns'], array_column($first, 'category'));
        self::assertSame(['shipping', 'shipping'], array_column($second, 'category'));
    }

    public function testMissingShipmentInFetchedRateDoesNotRepeatRequest(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(2))->method('request')->willReturnCallback(function ($method, $url) {
            if (str_ends_with($url, '/transactions/')) {
                return ['results' => [$this->transaction(['rate' => self::RATE])], 'next' => null];
            }
            return ['object_id' => self::RATE];
        });
        $this->expectException(LocalizedException::class);
        (new Shippo($http))->fetch(['api_key' => 'secret'], '2026-01-02');
    }

    private function transaction(array $overrides = []): array
    {
        return $overrides + [
            'object_id' => self::TRANSACTION,
            'object_created' => '2026-01-02T10:00:00Z',
            'test' => false,
            'status' => 'SUCCESS',
            'tracking_status' => 'TRANSIT',
            'tracking_number' => 'TRACK',
            'metadata' => 'creditmemo:1000001',
            'rate' => [
                'object_id' => self::RATE,
                'shipment' => self::SHIPMENT,
                'amount' => '8.20',
                'currency' => 'USD',
            ],
        ];
    }
}
