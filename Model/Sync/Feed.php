<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use Magento\Framework\Exception\LocalizedException;

/** Enforce one complete, unambiguous source snapshot per provider day. */
class Feed
{
    /**
     * Inject only the six built-in adapters.
     *
     * @param ProviderInterface[] $providers
     */
    public function __construct(private readonly array $providers)
    {
    }

    /**
     * Retain all source decimals and round once at the ledger boundary.
     *
     * @param string $provider
     * @param array $config
     * @param string $day
     */
    public function read(string $provider, #[\SensitiveParameter] array $config, string $day): array
    {
        if (!isset($this->providers[$provider])) {
            throw new LocalizedException(__('Unsupported cost provider.'));
        }
        $events = $this->providers[$provider]->fetch($config, $day);
        if (count($events) > 500) {
            throw new LocalizedException(__('The daily provider event limit was exceeded.'));
        }
        $result = [];
        foreach ($events as $entry) {
            $id = $entry['id'] ?? '';
            $value = $entry['amount'] ?? '';
            $category = $entry['category'] ?? '';
            $allowed = match ($provider) {
                'stripe', 'paypal' => ['payment'],
                'shippo', 'easypost' => ['shipping', 'returns'],
                default => ['advertising']
            };
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_.:-]{1,180}$/D', $id)
                || !is_string($value) || !preg_match('/^-?[0-9]{1,12}(?:\.[0-9]{1,6})?$/D', $value)
                || !preg_match('/^[A-Z]{3}$/D', $entry['currency'] ?? '')
                || !in_array($category, $allowed, true) || ($entry['date'] ?? '') !== $day
                || !in_array($entry['type'] ?? '', ['invoice', 'creditmemo'], true)
                || isset($result[$id])
            ) {
                throw new LocalizedException(__('The provider returned duplicate or invalid cost evidence.'));
            }
            $entry['observed'] = bcadd($value, '0', 6);
            $entry['amount'] = bcadd($value, str_starts_with($value, '-') ? '-0.00005' : '0.00005', 4);
            if (bccomp(ltrim($entry['amount'], '-'), '1000000000000', 4) >= 0) {
                throw new LocalizedException(__('The rounded cost exceeds the ledger limit.'));
            }
            $result[$id] = $entry;
        }
        return $result;
    }
}
