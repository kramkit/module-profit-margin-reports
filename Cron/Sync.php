<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Cron;

use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Runner;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use Psr\Log\LoggerInterface;

/** Refresh closed days independently of checkout and Admin requests. */
class Sync
{
    /**
     * Isolate provider failures and keep credentials and raw payloads out of logs.
     *
     * @param Settings $settings
     * @param Journal $journal
     * @param Runner $runner
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Journal $journal,
        private readonly Runner $runner,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * A second explicit flag is required for unattended ledger writes.
     */
    public function execute(): void
    {
        foreach ($this->settings->enabled() as $connection) {
            if (!$connection['automatic']) {
                continue;
            }
            $store = $connection['store_id'];
            $provider = $connection['provider'];
            try {
                $config = $this->settings->get($store, $provider);
                $last = $this->settings->lastDay($config);
                foreach ($this->journal->due($store, $provider, $config, $last) as $day) {
                    $result = $this->runner->run($store, $provider, $day, true);
                    if ($result['held_count'] > 0) {
                        $this->logger->warning('Provider costs require reconciliation.', [
                            'store' => $store, 'provider' => $provider, 'day' => $day,
                            'held_count' => $result['held_count']
                        ]);
                    }
                }
            } catch (\Throwable) {
                $this->logger->error('Cost synchronization failed. Inspect the connection and retry.', [
                    'store' => $store, 'provider' => $provider
                ]);
            }
        }
    }
}
