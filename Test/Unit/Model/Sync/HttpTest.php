<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use KramKit\ProfitMarginReports\Model\Sync\Http;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HttpTest extends TestCase
{
    private const URL = 'https://googleads.googleapis.com/v26/customers/123/googleAds:search';

    /**
     * Verify JSON decoding, request options and query encoding using a mock transport.
     */
    public function testRequestsBoundedJson(): void
    {
        $history = [];
        $http = $this->transport([
            new Response(200, [], '{"id":9223372036854775808,"value":"ok"}'),
        ], $history);
        $result = $http->request('POST', self::URL, ['Authorization' => 'Bearer secret'], ['page' => 'a b'], '{}');
        self::assertSame(['id' => '9223372036854775808', 'value' => 'ok'], $result);
        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('page=a%20b', $request->getUri()->getQuery());
        self::assertSame('Bearer secret', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertSame('{}', (string)$request->getBody());
        self::assertFalse($history[0]['options']['allow_redirects']);
        self::assertTrue($history[0]['options']['verify']);
    }

    /**
     * Reject routes before invoking the transport.
     *
     * @param string $method
     * @param string $url
     */
    #[DataProvider('invalidRoutes')]
    public function testRejectsUnlistedRoute(string $method, string $url): void
    {
        $history = [];
        $http = $this->transport([], $history);
        try {
            $http->request($method, $url);
            self::fail('Expected a route error.');
        } catch (LocalizedException $exception) {
            self::assertStringNotContainsString('secret', $exception->getMessage());
            self::assertSame([], $history);
        }
    }

    /**
     * @return array
     */
    public static function invalidRoutes(): array
    {
        return [
            ['GET', self::URL],
            ['POST', 'http://googleads.googleapis.com/v26/customers/123/googleAds:search'],
            ['POST', 'https://googleads.googleapis.com.evil.example/v26/customers/123/googleAds:search'],
            ['POST', self::URL . '?token=secret'],
            ['POST', 'https://googleads.googleapis.com/v26/customers/../googleAds:search'],
            ['GET', 'https://graph.facebook.com/v27.0/act_123/insights/other'],
        ];
    }

    /**
     * HTTP failures, redirects and malformed payloads never disclose credentials or response text.
     *
     * @param int $status
     * @param string $body
     */
    #[DataProvider('badResponses')]
    public function testRejectsResponseWithoutLeakingSecrets(int $status, string $body): void
    {
        $history = [];
        if ($body === 'oversized') {
            $body = '{"secret":"' . str_repeat('x', 4194304) . '"}';
        }
        $response = new Response($status, ['Location' => 'https://example.com/secret'], $body);
        $http = $this->transport([$response], $history);
        try {
            $http->request('POST', self::URL, ['Authorization' => 'Bearer secret'], [], 'secret');
            self::fail('Expected a response error.');
        } catch (LocalizedException $exception) {
            self::assertStringNotContainsString('secret', $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertCount(1, $history);
        }
    }

    /**
     * @return array
     */
    public static function badResponses(): array
    {
        return [
            [401, '{"error":"secret"}'],
            [302, 'secret'],
            [200, '{"error":"secret"}'],
            [200, '{"secret":'],
            [200, '["secret"]'],
            [200, 'oversized'],
        ];
    }

    /**
     * Transport exceptions must not propagate their messages or previous exceptions.
     */
    public function testRedactsTransportException(): void
    {
        $history = [];
        $failure = new ConnectException('secret', new Request('POST', self::URL));
        $http = $this->transport([$failure], $history);
        try {
            $http->request('POST', self::URL, ['Authorization' => 'Bearer secret'], [], 'secret');
            self::fail('Expected a transport error.');
        } catch (LocalizedException $exception) {
            self::assertStringNotContainsString('secret', $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertCount(1, $history);
        }
    }

    /**
     * Construct a client that cannot make network requests.
     *
     * @param array $responses
     * @param array $history
     * @return Http
     */
    private function transport(array $responses, array &$history): Http
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        return new Http(new Client(['handler' => $stack]));
    }
}
