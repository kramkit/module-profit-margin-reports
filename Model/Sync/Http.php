<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Utils;
use Magento\Framework\Exception\LocalizedException;

/** Restrict requests to the reporting and OAuth routes required by the adapters. */
class Http
{
    private const MAX_BYTES = 4194304;
    private const ROUTES = [
        'GET' => [
            '~^https://api\.easypost\.com/v2/shipments$~D',
            '~^https://api\.goshippo\.com/(transactions/|(?:rates|shipments)/[a-f0-9]{32}/?)$~D',
            '~^https://api\.stripe\.com/v1/balance_transactions$~D',
            '~^https://api-m\.paypal\.com/v1/reporting/transactions$~D',
            '~^https://graph\.facebook\.com/v[0-9]{1,3}\.0/act_[0-9]+/insights$~D'
        ],
        'POST' => [
            '~^https://api-m\.paypal\.com/v1/oauth2/token$~D',
            '~^https://oauth2\.googleapis\.com/token$~D',
            '~^https://googleads\.googleapis\.com/v[0-9]{1,3}/customers/[0-9]+/googleAds:search$~D'
        ]
    ];

    /**
     * Use a transport with no shared session or authentication state.
     *
     * @param Client $client
     */
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Return a bounded, complete JSON response without propagating sensitive exception details.
     *
     * @param string $method
     * @param string $url
     * @param array $headers
     * @param array $query
     * @param string|null $body
     */
    public function request(
        string $method,
        string $url,
        #[\SensitiveParameter] array $headers = [],
        array $query = [],
        #[\SensitiveParameter] ?string $body = null
    ): array {
        if (!array_filter(self::ROUTES[$method] ?? [], static fn ($rule) => preg_match($rule, $url))) {
            throw new LocalizedException(__('Unsupported cost API route.'));
        }
        try {
            $response = $this->client->request($method, $url, [
                'headers' => $headers + ['Accept' => 'application/json'],
                'query' => http_build_query($query, '', '&', PHP_QUERY_RFC3986),
                'body' => $body,
                'allow_redirects' => false,
                'verify' => true,
                'http_errors' => false,
                'debug' => false,
                'cookies' => false,
                'connect_timeout' => 5,
                'timeout' => 25,
                'read_timeout' => 10,
                'stream' => true
            ]);
            $stream = $response->getBody();
            try {
                $status = $response->getStatusCode();
                if ($status >= 200 && $status < 300) {
                    $json = Utils::copyToString($stream, self::MAX_BYTES + 1);
                    if (strlen($json) <= self::MAX_BYTES && str_starts_with(ltrim($json), '{')) {
                        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                        if (is_array($data) && !isset($data['error'])) {
                            return $data;
                        }
                    }
                }
            } finally {
                $stream->close();
            }
        } catch (\Throwable) {
            throw new LocalizedException(__('Cost API request failed. Check connectivity and response format.'));
        }
        throw new LocalizedException(__('Cost API returned an unusable response (HTTP %1).', $status));
    }
}
