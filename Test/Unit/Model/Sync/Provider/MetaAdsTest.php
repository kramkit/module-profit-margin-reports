<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync\Provider;

use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\Provider\MetaAds;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MetaAdsTest extends TestCase
{
    /**
     * Check campaign reporting and cursor pagination without following a response URL.
     */
    public function testFetchesCompleteDay(): void
    {
        $http = $this->createMock(Http::class);
        $calls = [];
        $responses = [
            [
                'data' => [$this->row('123', '1.234567')],
                'paging' => [
                    'next' => 'https://untrusted.example/?access_token=secret',
                    'cursors' => ['after' => 'cursor='],
                ],
            ],
            ['data' => [$this->row('124', '0'), $this->row('125', '-1.50')]],
        ];
        $http->expects(self::exactly(2))->method('request')->willReturnCallback(
            static function (...$args) use (&$calls, &$responses): array {
                $calls[] = $args;
                return array_shift($responses);
            }
        );
        $events = (new MetaAds($http))->fetch($this->config(), '2026-12-28');
        self::assertSame(['1.234567', '0', '-1.50'], array_column($events, 'amount'));
        self::assertSame([
            'id' => '123:2026-12-28', 'date' => '2026-12-28', 'amount' => '1.234567',
            'currency' => 'EUR', 'category' => 'advertising', 'type' => 'invoice', 'campaign' => '123',
        ], $events[0]);
        self::assertSame('https://graph.facebook.com/v27.0/act_456/insights', $calls[0][1]);
        self::assertSame($calls[0][1], $calls[1][1]);
        self::assertSame('Bearer secret', $calls[0][2]['Authorization']);
        self::assertArrayNotHasKey('after', $calls[0][3]);
        self::assertSame('cursor=', $calls[1][3]['after']);
        self::assertSame('campaign', $calls[0][3]['level']);
        self::assertSame(
            ['since' => '2026-12-28', 'until' => '2026-12-28'],
            json_decode($calls[0][3]['time_range'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Reject unsafe configuration before making any request.
     *
     * @param array $changes
     * @param string $day
     */
    #[DataProvider('invalidConfig')]
    public function testRejectsInvalidConfig(array $changes, string $day): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::never())->method('request');
        $this->expectException(LocalizedException::class);
        (new MetaAds($http))->fetch(array_replace($this->config(), $changes), $day);
    }

    /**
     * @return array
     */
    public static function invalidConfig(): array
    {
        return [
            [['account_id' => 'act_456'], '2026-12-28'],
            [['account_id' => '../456'], '2026-12-28'],
            [['version' => 'v27.0/other'], '2026-12-28'],
            [['access_token' => "secret\nHeader"], '2026-12-28'],
            [['access_token' => ''], '2026-12-28'],
            [[], '2026-02-29'],
        ];
    }

    /**
     * Reject incomplete or inconsistent data.
     *
     * @param array $response
     */
    #[DataProvider('invalidResponses')]
    public function testRejectsInvalidResponse(array $response): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->willReturn($response);
        try {
            (new MetaAds($http))->fetch($this->config(), '2026-12-28');
            self::fail('Expected a provider error.');
        } catch (LocalizedException $exception) {
            self::assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    /**
     * @return array
     */
    public static function invalidResponses(): array
    {
        $row = [
            'account_id' => '456', 'campaign_id' => '123', 'account_currency' => 'EUR',
            'date_start' => '2026-12-28', 'date_stop' => '2026-12-28', 'spend' => '10.00',
        ];
        $wrong = $row;
        $wrong['account_id'] = '999';
        $missing = $row;
        unset($missing['spend']);
        $wrongDate = $row;
        $wrongDate['date_stop'] = '2026-12-29';
        return [
            [[]],
            [['data' => [$wrong]]],
            [['data' => [$missing]]],
            [['data' => [$wrongDate]]],
            [['data' => [$row, $row]]],
            [['data' => [], 'paging' => null]],
            [['data' => [], 'paging' => ['next' => 'secret']]],
        ];
    }

    /**
     * An empty page may still have a next page.
     */
    public function testContinuesAfterEmptyPage(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(2))->method('request')->willReturnOnConsecutiveCalls(
            ['data' => [], 'paging' => ['next' => 'next', 'cursors' => ['after' => 'cursor']]],
            ['data' => [$this->row('123', '10.00')]]
        );
        $events = (new MetaAds($http))->fetch($this->config(), '2026-12-28');
        self::assertSame(['123'], array_column($events, 'campaign'));
    }

    /**
     * Check that cursor loops fail rather than returning a partial report.
     */
    public function testRejectsRepeatedCursor(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(2))->method('request')->willReturn([
            'data' => [], 'paging' => ['next' => 'secret', 'cursors' => ['after' => 'cursor']],
        ]);
        $this->expectException(LocalizedException::class);
        (new MetaAds($http))->fetch($this->config(), '2026-12-28');
    }

    /**
     * Check that an empty report remains empty.
     */
    public function testEmptyReport(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->willReturn(['data' => []]);
        self::assertSame([], (new MetaAds($http))->fetch($this->config(), '2026-12-28'));
    }

    /**
     * @return array
     */
    private function config(): array
    {
        return ['account_id' => '456', 'access_token' => 'secret'];
    }

    /**
     * @param string $id
     * @param string $spend
     * @return array
     */
    private function row(string $id, string $spend): array
    {
        return [
            'account_id' => '456', 'campaign_id' => $id, 'account_currency' => 'EUR',
            'date_start' => '2026-12-28', 'date_stop' => '2026-12-28', 'spend' => $spend,
        ];
    }
}
