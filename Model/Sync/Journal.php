<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProfitMarginReports\Model\Period;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Throwable;
use UnexpectedValueException;
use Zend_Db_Expr;

/** Persist checkpoints and unresolved provider events without storing raw responses or credentials. */
class Journal
{
    private const DAYS = 'kramkit_profit_sync_day';
    private const EVENTS = 'kramkit_profit_sync_event';
    private const TRANSACTION_EVENTS = 10000;
    private const INLINE_EVENTS = 1000;
    private const TARGET_BYTES = 2097152;
    private const EVENT_TARGET_BYTES = 65536;
    private const READ_BATCH = 250;

    /**
     * Use the ledger's transaction and connection.
     *
     * @param ResourceConnection $resources
     */
    public function __construct(private readonly ResourceConnection $resources)
    {
    }

    /**
     * Bind a store and provider to one stable account before checking any settlement.
     *
     * @param int $store
     * @param string $provider
     * @param string $account
     */
    public function checkAccount(int $store, string $provider, string $account): void
    {
        $db = $this->resources->getConnection('sales');
        $query = $db->select()->from($this->table(self::DAYS), ['store_id', 'account_id'])
            ->where('provider = ?', $provider)->where('totals IS NOT NULL')
            ->where($db->quoteInto('store_id = ?', $store) . $db->quoteInto(' OR account_id = ?', $account))
            ->distinct();
        foreach ($db->fetchAll($query) as $binding) {
            if ((int)$binding['store_id'] !== $store || $binding['account_id'] !== $account) {
                throw new LocalizedException(__('The account binding conflicts with previous cost imports.'));
            }
        }
    }

    /**
     * Fetch prior source state, including entries absent from a replay.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     * @param array $ids
     */
    public function previous(int $store, string $provider, string $day, array $ids = []): array
    {
        $db = $this->resources->getConnection('sales');
        $query = $this->select(self::EVENTS, $store, $provider);
        $condition = $db->quoteInto('report_day = ?', $day);
        if ($ids) {
            $keys = array_map(static fn ($id) => hash('sha256', (string)$id), $ids);
            $condition .= $db->quoteInto(' OR event_key IN (?)', $keys);
        }
        $result = [];
        foreach ($db->fetchAll($query->where($condition)->order('external_id')) as $row) {
            if ($row['report_day'] !== $day) {
                throw new LocalizedException(__('An existing cost event changed its provider date.'));
            }
            $row['targets'] = json_decode($row['targets'], true, 32, JSON_THROW_ON_ERROR);
            $result[$row['external_id']] = $row;
        }
        return $result;
    }

    /**
     * Store the accepted snapshot and its totals atomically with cost revisions.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     * @param string $account
     * @param array $result
     */
    public function save(int $store, string $provider, string $day, string $account, array $result): void
    {
        $db = $this->resources->getConnection('sales');
        $key = ['store_id' => $store, 'provider' => $provider, 'report_day' => $day];
        foreach ($result['events'] as $event) {
            $event['targets'] = json_encode($event['targets'], JSON_THROW_ON_ERROR);
            $event['event_key'] = hash('sha256', $event['external_id']);
            $db->insertOnDuplicate($this->table(self::EVENTS), $key + $event);
        }
        $db->insertOnDuplicate($this->table(self::DAYS), $key + [
            'account_id' => $account,
            'state' => $result['state'],
            'event_count' => count($result['events']),
            'held_count' => $result['held_count'],
            'totals' => json_encode($result['totals'], JSON_THROW_ON_ERROR),
            'checked_at' => gmdate('Y-m-d H:i:s')
        ]);
    }

    /**
     * Failures preserve prior evidence and never advance a successful checkpoint.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     * @param string $account
     */
    public function failed(int $store, string $provider, string $day, string $account): void
    {
        $db = $this->resources->getConnection('sales');
        $db->insertOnDuplicate($this->table(self::DAYS), [
            'store_id' => $store, 'provider' => $provider, 'report_day' => $day,
            'account_id' => $account, 'state' => 'failed', 'checked_at' => gmdate('Y-m-d H:i:s')
        ], ['state', 'checked_at']);
    }

    /**
     * Prefer new days, backfill missed days, then revisit recent days for late settlements.
     *
     * @param int $store
     * @param string $provider
     * @param array $config
     * @param string $last
     */
    public function due(int $store, string $provider, #[\SensitiveParameter] array $config, string $last): array
    {
        $first = $config['start_date'] ?? '';
        if (!is_string($first) || $first < '2000-01-01') {
            throw new LocalizedException(__('Set a valid start date for automatic cost imports.'));
        }
        new Period($first, $first, 'UTC');
        if ($first > $last) {
            return [];
        }
        $db = $this->resources->getConnection('sales');
        $query = $this->select(self::DAYS, $store, $provider)
            ->where('report_day >= ?', $first)->where('report_day <= ?', $last);
        $known = array_column($db->fetchAll($query), null, 'report_day');
        $end = new DateTimeImmutable($last, new DateTimeZone('UTC'));
        $recent = $end->modify('-' . ($config['lookback'] - 1) . ' days')->format('Y-m-d');
        $start = new DateTimeImmutable($first, new DateTimeZone('UTC'));
        $pending = $retry = $refresh = [];
        for ($day = $end; $day >= $start; $day = $day->modify('-1 day')) {
            $key = $day->format('Y-m-d');
            $record = $known[$key] ?? null;
            if (!$record) {
                $pending[] = $key;
            } elseif ($record['state'] === 'failed') {
                $retry[$key] = $record['checked_at'];
            } elseif ($key >= $recent && substr($record['checked_at'], 0, 10) < gmdate('Y-m-d')) {
                $refresh[] = $key;
            }
            if (count($pending) >= 3) {
                break;
            }
        }
        asort($retry);
        return array_slice([...$pending, ...$refresh, ...array_keys($retry)], 0, 3);
    }

    /**
     * A missing match can affect another document period. Flag any open issue for this store.
     *
     * @param int $store
     */
    public function latestIssue(int $store): array
    {
        $db = $this->resources->getConnection('sales');
        $query = $db->select()->from($this->table(self::DAYS), ['provider', 'report_day'])
            ->where('store_id = ?', $store)->where('state <> ?', 'complete')
            ->order(['report_day DESC', 'provider'])->limit(1);
        return $db->fetchRow($query) ?: [];
    }

    /**
     * Inspect the most recent checks and optional daily event breakdown without an API request.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     */
    public function status(int $store, string $provider, string $day = ''): array
    {
        if ($store < 1 || !in_array($provider, Settings::PROVIDERS, true)) {
            throw new LocalizedException(__('Select a store view and a supported provider.'));
        }
        $db = $this->resources->getConnection('sales');
        $query = $this->select(self::DAYS, $store, $provider)->order('report_day DESC')->limit(30);
        if ($day !== '') {
            new Period($day, $day, 'UTC');
            $query->where('report_day = ?', $day);
        }
        $days = $db->fetchAll($query);
        foreach ($days as $i => $row) {
            $days[$i]['totals'] = json_decode($row['totals'] ?? '[]', true, 32, JSON_THROW_ON_ERROR);
        }
        $events = $day === '' ? [] : array_values($this->previous($store, $provider, $day));
        return compact('days', 'events', 'day');
    }

    /**
     * Read saved totals for the requested provider days using one scoped lookup.
     *
     * @param int $store
     * @param string $provider
     * @param string[] $days Validated provider dates.
     * @return array<string, array>
     */
    public function dayTotals(int $store, string $provider, array $days): array
    {
        if ($days === []) {
            return [];
        }
        $db = $this->resources->getConnection('sales');
        $query = $this->select(self::DAYS, $store, $provider, ['report_day', 'state', 'held_count', 'totals'])
            ->where('report_day IN (?)', $days);
        $result = [];
        foreach ($db->fetchAll($query) as $row) {
            $row['totals'] = json_decode($row['totals'] ?? '[]', true, 32, JSON_THROW_ON_ERROR);
            $result[$row['report_day']] = $row;
        }
        return $result;
    }

    /**
     * Read the scoped checkpoint and event evidence in one sales transaction.
     *
     * @param int $store
     * @param string $provider
     * @param array $days
     * @param array $ids
     * @param bool $inline
     */
    public function transactionEvidence(int $store, string $provider, array $days, array $ids, bool $inline): array
    {
        $db = $this->resources->getConnection('sales');
        if ($db->getTransactionLevel() > 0) {
            return $this->readTransactionEvidence($db, $store, $provider, $days, $ids, $inline);
        }

        $db->beginTransaction();
        try {
            $evidence = $this->readTransactionEvidence($db, $store, $provider, $days, $ids, $inline);
            $db->commit();
            return $evidence;
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * Load only safely bounded target JSON after checking row counts and byte lengths.
     *
     * @param AdapterInterface $db
     * @param int $store
     * @param string $provider
     * @param array $days
     * @param array $ids
     * @param bool $inline
     */
    private function readTransactionEvidence(
        AdapterInterface $db,
        int $store,
        string $provider,
        array $days,
        array $ids,
        bool $inline
    ): array {
        $maxEvents = $inline ? self::INLINE_EVENTS : self::TRANSACTION_EVENTS;
        $dayQuery = $this->select(self::DAYS, $store, $provider, [
            'report_day', 'account_id', 'state', 'event_count', 'held_count', 'totals',
        ])->where('report_day IN (?)', $days);
        $checkpoints = array_column($db->fetchAll($dayQuery), null, 'report_day');

        $eventQuery = $this->select(self::EVENTS, $store, $provider, [
            'event_key', 'report_day', 'external_id', 'category', 'kind', 'currency', 'observed', 'posted',
            'rule', 'reason', 'target_bytes' => new Zend_Db_Expr('OCTET_LENGTH(targets)'),
        ]);
        $localQuery = (clone $eventQuery)->where('report_day IN (?)', $days)->limit($maxEvents + 1);
        $events = array_column($db->fetchAll($localQuery), null, 'event_key');
        $this->assertEventLimit($events, $maxEvents);

        $keys = array_map(static fn (string $id): string => hash('sha256', $id), $ids);
        foreach (array_chunk(array_diff($keys, array_keys($events)), self::READ_BATCH) as $batch) {
            $query = (clone $eventQuery)->where('event_key IN (?)', $batch);
            $events += array_column($db->fetchAll($query), null, 'event_key');
            $this->assertEventLimit($events, $maxEvents);
        }

        $bytes = 0;
        foreach ($events as $event) {
            $length = (int)$event['target_bytes'];
            $bytes += $length;
            if ($length > self::EVENT_TARGET_BYTES || $bytes > self::TARGET_BYTES) {
                throw new TransactionEvidenceLimitException((string)__(
                    'Saved document targets exceed the comparison size limit. Compare fewer dates or inspect the day.'
                ));
            }
        }
        foreach (array_chunk($events, self::READ_BATCH, true) as $batch) {
            $maxBytes = max(array_column($batch, 'target_bytes'));
            $query = $this->select(self::EVENTS, $store, $provider, ['event_key', 'targets'])
                ->where('event_key IN (?)', array_keys($batch))->where('OCTET_LENGTH(targets) <= ?', (int)$maxBytes);
            $targets = $db->fetchPairs($query);
            foreach ($batch as $eventKey => $event) {
                if (!isset($targets[$eventKey]) || strlen($targets[$eventKey]) !== (int)$event['target_bytes']) {
                    throw new UnexpectedValueException('The saved transaction evidence changed during comparison.');
                }
                $events[$eventKey]['targets'] = json_decode($targets[$eventKey], true, 32, JSON_THROW_ON_ERROR);
            }
        }

        return compact('checkpoints', 'events');
    }

    /**
     * Reject an oversized database result before reading any document targets.
     *
     * @param array $events
     * @param int $maxEvents
     */
    private function assertEventLimit(array $events, int $maxEvents): void
    {
        if (count($events) > $maxEvents) {
            throw new TransactionEvidenceLimitException((string)__(
                'More than %1 saved events match this statement. Compare fewer dates.',
                $maxEvents
            ));
        }
    }

    /**
     * Always isolate source state by store and provider.
     *
     * @param string $name
     * @param int $store
     * @param string $provider
     * @param array $columns
     */
    private function select(string $name, int $store, string $provider, array $columns = ['*']): Select
    {
        return $this->resources->getConnection('sales')->select()->from($this->table($name), $columns)
            ->where('store_id = ?', $store)->where('provider = ?', $provider);
    }

    /**
     * Respect sales connection table prefixes.
     *
     * @param string $name
     */
    private function table(string $name): string
    {
        return $this->resources->getTableName($name, 'sales');
    }
}
