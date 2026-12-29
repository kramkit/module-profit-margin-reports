<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Period;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use KramKit\ProfitMarginReports\Model\Sync\TransactionEvidenceLimitException;
use Magento\Framework\Exception\LocalizedException;

/** Require fresh matching evidence for enabled calendars, archived checks and late costs. */
class Coverage
{
    /**
     * @param Storage $storage
     * @param Settings $settings
     * @param Journal $journal
     * @param Statement $statement
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Settings $settings,
        private readonly Journal $journal,
        private readonly Statement $statement
    ) {
    }

    /**
     * Include provider days that overlap local dates plus all referenced settlements, even outside the window.
     *
     * @param int $store
     * @param string $from
     * @param string $to
     * @param Period $period
     * @param array $required
     */
    public function calendar(int $store, string $from, string $to, Period $period, array $required): array
    {
        $utc = new DateTimeZone('UTC');
        $start = substr($period->startUtc, 0, 10);
        $end = (new DateTimeImmutable($period->endUtc, $utc))->modify('-1 second')->format('Y-m-d');
        $db = $this->storage->db();
        $saved = $db->select()->from($this->storage->table('sync_day'), ['provider', 'report_day'])
            ->where('store_id = ?', $store)->where('report_day >= ?', min($from, $start))
            ->where('report_day <= ?', max($to, $end));
        foreach ($db->fetchAll($saved) as $row) {
            $ads = in_array($row['provider'], Settings::ADS, true);
            $day = $row['report_day'];
            if ($day >= ($ads ? $from : $start) && $day <= ($ads ? $to : $end)) {
                $required[$row['provider']][$day] = true;
            }
        }
        foreach ($this->settings->enabled() as $connection) {
            if ((int)$connection['store_id'] !== $store) {
                continue;
            }
            $provider = $connection['provider'];
            $ads = in_array($provider, Settings::ADS, true);
            $first = $ads ? $from : $start;
            $last = $ads ? $to : $end;
            $date = new DateTimeImmutable($first, $utc);
            while ($date->format('Y-m-d') <= $last) {
                $required[$provider][$date->format('Y-m-d')] = true;
                $date = $date->modify('+1 day');
            }
        }
        ksort($required);
        foreach ($required as $provider => $days) {
            ksort($days);
            $required[$provider] = array_keys($days);
        }
        return $required;
    }

    /**
     * Save only a successful full transaction comparison. A daily total cannot issue a receipt.
     *
     * @param int $store
     * @param string $provider
     * @param string $csv
     * @param string $actor
     */
    public function verify(int $store, string $provider, string $csv, string $actor): array
    {
        $this->storage->timezone($store);
        if (!in_array($provider, Settings::PROVIDERS, true)) {
            throw new InvalidArgumentException((string)__('Choose a supported provider.'));
        }
        $this->operator($actor);
        return $this->storage->atomic(function () use ($store, $provider, $csv, $actor): array {
            $check = $this->statement->verifyTransactions($store, $provider, $csv);
            if ($check['state'] !== 'balanced') {
                // A new independent exception cancels any earlier clearance for the affected day.
                $db = $this->storage->db();
                foreach ($check['days'] as $day) {
                    if ($day['state'] !== 'balanced') {
                        $db->delete($this->storage->table('receipt'), [
                            'store_id = ?' => $store, 'provider = ?' => $provider, 'report_day = ?' => $day['day']
                        ]);
                    }
                }
                return $check;
            }
            $rows = [];
            $file = hash('sha256', $csv);
            foreach ($check['days'] as $day) {
                $rows[] = [
                    'store_id' => $store, 'provider' => $provider, 'report_day' => $day['day'],
                    'fingerprint' => $day['fingerprint'], 'file_digest' => $file,
                    'verified_by' => $actor, 'verified_at' => gmdate('Y-m-d H:i:s')
                ];
            }
            $this->storage->db()->insertOnDuplicate(
                $this->storage->table('receipt'),
                $rows,
                ['fingerprint', 'file_digest', 'verified_by', 'verified_at']
            );
            return ['state' => 'balanced', 'receipts' => $rows];
        }, $store);
    }

    /**
     * Resolve the exact provider evidence at approval time.
     *
     * @param int $store
     * @param array $required
     */
    public function proofs(int $store, array $required): array
    {
        if ($this->journal->latestIssue($store)) {
            throw new LocalizedException(__('Resolve held or failed provider days for this store before closing.'));
        }
        $db = $this->storage->db();
        $proofs = [];
        foreach ($required as $provider => $days) {
            if (!in_array($provider, Settings::PROVIDERS, true)) {
                throw new LocalizedException(__('Check the provider on recorded ledger entries.'));
            }
            $checkpoints = $db->select()->from($this->storage->table('sync_day'), [
                'report_day', 'state', 'held_count', 'event_count', 'account_id', 'totals'
            ])->where('store_id = ?', $store)->where('provider = ?', $provider)->where('report_day IN (?)', $days);
            $records = array_column($db->fetchAll($checkpoints), null, 'report_day');
            $query = $db->select()->from($this->storage->table('receipt'))
                ->where('store_id = ?', $store)->where('provider = ?', $provider)->where('report_day IN (?)', $days);
            $receipts = array_column($db->fetchAll($query), null, 'report_day');
            $empty = $active = [];
            $account = null;
            foreach ($days as $day) {
                $record = $records[$day] ?? [];
                $account ??= $record['account_id'] ?? '';
                if (($record['state'] ?? '') !== 'complete' || (int)$record['held_count'] !== 0
                    || $account === '' || $account !== $record['account_id']
                ) {
                    throw new LocalizedException(__('Check the account and complete %1 for %2.', $provider, $day));
                }
                if ((int)$record['event_count'] === 0) {
                    $empty[] = $day;
                    $summary = json_decode($record['totals'] ?? 'null', true, 8, JSON_THROW_ON_ERROR);
                    if ($summary !== []) {
                        throw new LocalizedException(__('Check the empty %1 checkpoint on %2.', $provider, $day));
                    }
                    $proofs[$provider][$day] = ['empty' => true, 'account' => hash('sha256', $account)];
                    continue;
                }
                if (!isset($receipts[$day])) {
                    throw new LocalizedException(__('Verify the transactions for %1 on %2.', $provider, $day));
                }
                $active[] = $day;
                $proofs[$provider][$day] = $receipts[$day] + ['account' => hash('sha256', $account)];
            }
            if ($empty) {
                $unexpected = $db->fetchOne($db->select()->from($this->storage->table('sync_event'), ['report_day'])
                    ->where('store_id = ?', $store)->where('provider = ?', $provider)
                    ->where('report_day IN (?)', $empty)->limit(1));
                if ($unexpected) {
                    throw new LocalizedException(__('Check the empty %1 checkpoint on %2.', $provider, $unexpected));
                }
            }
            foreach (array_chunk($active, Statement::MAX_DAYS) as $batch) {
                $this->validateReceipts($store, $provider, $batch, $receipts);
            }
        }
        return $proofs;
    }

    /**
     * Read several dates together. Split busy windows without weakening any single-day evidence checks.
     *
     * @param int $store
     * @param string $provider
     * @param array $days
     * @param array $receipts
     */
    private function validateReceipts(int $store, string $provider, array $days, array $receipts): void
    {
        try {
            $current = $this->statement->transactionFingerprints($store, $provider, $days);
        } catch (TransactionEvidenceLimitException $error) {
            if (count($days) === 1) {
                throw $error;
            }
            $middle = intdiv(count($days), 2);
            $this->validateReceipts($store, $provider, array_slice($days, 0, $middle), $receipts);
            $this->validateReceipts($store, $provider, array_slice($days, $middle), $receipts);
            return;
        }
        foreach ($days as $day) {
            if (!hash_equals($receipts[$day]['fingerprint'], $current[$day])) {
                throw new LocalizedException(__('Verify the transactions for %1 on %2.', $provider, $day));
            }
        }
    }

    /**
     * Require an explicit operator reference without control characters.
     *
     * @param string $actor
     */
    public function operator(string $actor): void
    {
        if (!preg_match('/\A(?:admin:[1-9][0-9]*|cli:[a-zA-Z0-9._@-]+)\z/', $actor) || strlen($actor) > 80) {
            throw new InvalidArgumentException((string)__('Identify the operator with a short account reference.'));
        }
    }
}
