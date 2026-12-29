<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync\Provider;

use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\Provider\GoogleAds;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GoogleAdsTest extends TestCase
{
    /**
     * Check OAuth, the scoped query, pagination and exact decimal conversion.
     */
    public function testFetchesCompleteDay(): void
    {
        $http = $this->createMock(Http::class);
        $calls = [];
        $responses = [
            ['access_token' => 'access'],
            ['results' => [$this->row('123', '1234567')], 'nextPageToken' => 'next-token'],
            ['results' => [$this->row('124', '-1'), $this->row('125', '0')]],
        ];
        $http->expects(self::exactly(3))->method('request')->willReturnCallback(
            static function (...$args) use (&$calls, &$responses): array {
                $calls[] = $args;
                return array_shift($responses);
            }
        );
        $events = (new GoogleAds($http))->fetch($this->config(), '2026-12-28');
        self::assertSame(['1.234567', '-0.000001', '0.000000'], array_column($events, 'amount'));
        self::assertSame(['123', '124', '125'], array_column($events, 'campaign'));
        self::assertSame([
            'id' => '123:2026-12-28', 'date' => '2026-12-28', 'amount' => '1.234567',
            'currency' => 'EUR', 'category' => 'advertising', 'type' => 'invoice', 'campaign' => '123',
        ], $events[0]);
        self::assertSame('https://oauth2.googleapis.com/token', $calls[0][1]);
        parse_str($calls[0][4], $form);
        self::assertSame('refresh_token', $form['grant_type']);
        self::assertSame('secret+value', $form['client_secret']);
        self::assertSame('https://googleads.googleapis.com/v26/customers/456/googleAds:search', $calls[1][1]);
        self::assertSame('Bearer access', $calls[1][2]['Authorization']);
        self::assertSame('789', $calls[1][2]['login-customer-id']);
        $first = json_decode($calls[1][4], true, 512, JSON_THROW_ON_ERROR);
        $second = json_decode($calls[2][4], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString("segments.date = '2026-12-28'", $first['query']);
        self::assertStringContainsString('metrics.cost_micros', $first['query']);
        self::assertSame('next-token', $second['pageToken']);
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
        (new GoogleAds($http))->fetch(array_replace($this->config(), $changes), $day);
    }

    /**
     * @return array
     */
    public static function invalidConfig(): array
    {
        return [
            [['account_id' => '../123'], '2026-12-28'],
            [['version' => 'v26/other'], '2026-12-28'],
            [['login_customer_id' => '123-456'], '2026-12-28'],
            [['developer_token' => "secret\r\nHeader"], '2026-12-28'],
            [['refresh_token' => ''], '2026-12-28'],
            [[], '2026-02-29'],
            [[], "2026-12-28' OR 1=1"],
        ];
    }

    /**
     * Reject malformed, mismatched and duplicate rows without exposing the response.
     *
     * @param array $response
     */
    #[DataProvider('invalidResponses')]
    public function testRejectsInvalidResponse(array $response): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(2))->method('request')
            ->willReturnOnConsecutiveCalls(['access_token' => 'secret'], $response);
        try {
            (new GoogleAds($http))->fetch($this->config(), '2026-12-28');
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
            'campaign' => ['id' => '123'],
            'customer' => ['id' => '456', 'currencyCode' => 'EUR'],
            'segments' => ['date' => '2026-12-28'],
            'metrics' => ['costMicros' => '1000000'],
        ];
        $wrong = $row;
        $wrong['customer']['id'] = '999';
        $missing = $row;
        unset($missing['metrics']['costMicros']);
        return [
            [[]],
            [['results' => [$wrong]]],
            [['results' => [$missing]]],
            [['results' => [$row, $row]]],
            [['results' => [], 'nextPageToken' => "bad\nsecret"]],
        ];
    }

    /**
     * Check that an empty report remains empty.
     */
    public function testEmptyReport(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::exactly(2))->method('request')
            ->willReturnOnConsecutiveCalls(['access_token' => 'access'], ['fieldMask' => 'campaign.id']);
        self::assertSame([], (new GoogleAds($http))->fetch($this->config(), '2026-12-28'));
    }

    /**
     * @return array
     */
    private function config(): array
    {
        return [
            'account_id' => '456', 'login_customer_id' => '789', 'client_id' => 'client',
            'client_secret' => 'secret+value', 'refresh_token' => 'refresh', 'developer_token' => 'developer',
        ];
    }

    /**
     * @param string $id
     * @param string $micros
     * @return array
     */
    private function row(string $id, string $micros): array
    {
        return [
            'campaign' => ['id' => $id], 'customer' => ['id' => '456', 'currencyCode' => 'EUR'],
            'segments' => ['date' => '2026-12-28'], 'metrics' => ['costMicros' => $micros],
        ];
    }
}
