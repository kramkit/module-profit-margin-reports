<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use KramKit\ProfitMarginReports\Model\Period;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Runner
{
    /**
     * Use a provider lock across fetch and apply, but never keep SQL locks open during a network call.
     *
     * @param Settings $settings
     * @param Feed $feed
     * @param Reconciler $reconciler
     * @param Journal $journal
     * @param ResourceConnection $resources
     * @param LockManagerInterface $locks
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Feed $feed,
        private readonly Reconciler $reconciler,
        private readonly Journal $journal,
        private readonly ResourceConnection $resources,
        private readonly LockManagerInterface $locks
    ) {
    }

    /**
     * Preview is side-effect free. A failed refresh keeps the last successful postings.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     * @param bool $apply
     */
    public function run(int $store, string $provider, string $day, bool $apply = false): array
    {
        return $this->fetch($store, $provider, $day, $apply, false);
    }

    /**
     * Read one supported API day before matching Magento documents or writing any journal entries.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     */
    public function readSource(int $store, string $provider, string $day): array
    {
        return $this->fetch($store, $provider, $day, false, true);
    }

    /**
     * Share the connection, date, account and lock checks across all API reads.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     * @param bool $apply
     * @param bool $sourceOnly
     */
    private function fetch(int $store, string $provider, string $day, bool $apply, bool $sourceOnly): array
    {
        $config = $this->settings->get($store, $provider);
        new Period($day, $day, 'UTC');
        if ($day < '2000-01-01' || $day > $this->settings->lastDay($config)) {
            throw new LocalizedException(__('Select a closed provider day within the configured reporting delay.'));
        }
        $lock = 'kkprofit_' . $provider . '_' . $store;
        if (!$this->locks->lock($lock, 0)) {
            throw new LocalizedException(__('Another synchronization is running for this connection.'));
        }
        try {
            $this->journal->checkAccount($store, $provider, $config['account_id']);
            try {
                $events = $this->feed->read($provider, $config, $day);
                if ($sourceOnly) {
                    return $events;
                }
                if ($apply) {
                    $result = $this->apply($store, $provider, $day, $config, $events);
                } else {
                    $result = $this->reconciler->reconcile($store, $provider, $day, $config, $events, false);
                }
                return ['store_id' => $store, 'provider' => $provider, 'day' => $day, 'applied' => $apply] + $result;
            } catch (\Throwable $error) {
                if ($apply) {
                    $this->journal->failed($store, $provider, $day, $config['account_id']);
                }
                if ($error instanceof LocalizedException) {
                    throw $error;
                }
                throw new LocalizedException(__('Cost synchronization failed. No partial day was applied.'));
            }
        } finally {
            $this->locks->unlock($lock);
        }
    }

    /**
     * Serialize with the manual writer. Journal and ledger share one sales connection.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     * @param array $config
     * @param array $events
     */
    private function apply(
        int $store,
        string $provider,
        string $day,
        #[\SensitiveParameter] array $config,
        array $events
    ): array {
        $db = $this->resources->getConnection('sales');
        $db->beginTransaction();
        try {
            $lock = $this->resources->getTableName('kramkit_profit_cost_lock', 'sales');
            $db->insertOnDuplicate($lock, ['store_id' => $store], ['store_id']);
            $result = $this->reconciler->reconcile($store, $provider, $day, $config, $events, true);
            $this->journal->save($store, $provider, $day, $config['account_id'], $result);
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
