<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

use Generator;
use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Cost\Distribution;
use KramKit\ProfitMarginReports\Model\Cost\Records;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;

/** Read and reconcile historical Magento sales documents. */
class DocumentReader
{
    private const MAX_ITEMS = 10000;
    private const MAX_ALLOCATIONS = 60000;

    /**
     * Initialize the document reader.
     *
     * @param ResourceConnection $resources
     * @param Merchandise $merchandise
     * @param Records $records
     * @param Distribution $distribution
     */
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly Merchandise $merchandise,
        private readonly Records $records,
        private readonly Distribution $distribution
    ) {
    }

    /**
     * Read and resolve paid invoices and refunded credit memos.
     *
     * @param int $storeId
     * @param Period $period
     * @param string $order
     * @param bool $history
     * @param string $sku
     */
    public function lines(
        int $storeId,
        Period $period,
        string $order,
        bool $history = true,
        string $sku = ''
    ): Generator {
        $db = $this->resources->getConnection('sales');
        $queries = [];
        foreach (['invoice', 'creditmemo'] as $type) {
            $select = $this->select($storeId, $type)
                ->where('d.created_at >= ?', $period->startUtc)
                ->where('d.created_at < ?', $period->endUtc);
            if ($order !== '') {
                $select->where('o.increment_id = ?', $order)->where('CAST(o.increment_id AS BINARY) = ?', $order);
            }
            if ($sku !== '' && $order === '') {
                // Keep every sibling for shipping, bundle resolution and allocation, even for a single SKU.
                $matching = $db->select()->from(
                    ['source_doc' => $this->table('sales_' . $type)],
                    ['entity_id']
                )->joinInner(
                    ['candidate' => $this->table('sales_' . $type . '_item')],
                    'candidate.parent_id = source_doc.entity_id',
                    []
                )->joinLeft(
                    ['stock' => $this->table('sales_order_item')],
                    'stock.item_id = candidate.order_item_id AND stock.order_id = source_doc.order_id',
                    []
                )->where('source_doc.store_id = ?', $storeId)
                    ->where('source_doc.created_at >= ?', $period->startUtc)
                    ->where('source_doc.created_at < ?', $period->endUtc)
                    ->where('CAST(IF(LENGTH(candidate.sku) > 0, candidate.sku, stock.sku) AS BINARY) = ?', $sku)
                    ->distinct();
                $select->joinInner(['matched' => $matching], 'matched.entity_id = d.entity_id', []);
            }
            $queries[] = "(" . $select->limit(self::MAX_ITEMS + 1)->assemble() . ")";
        }
        $query = $db->select();
        $query->union($queries, Select::SQL_UNION_ALL)
            ->order(['created_at DESC', 'kind', 'doc_id', 'row_id'])->limit(self::MAX_ITEMS + 1);
        $documents = $ids = [];
        foreach ($this->fetch($query) as $row) {
            $documents[$row['kind'] . '-' . $row['doc_id']][] = $row;
            $ids[$row['kind']][$row['doc_id']] = (int)$row['doc_id'];
        }
        $records = $this->records->load($storeId, $ids, $history);
        unset($ids);
        $budget = self::MAX_ALLOCATIONS;
        foreach (array_keys($documents) as $key) {
            $items = $documents[$key];
            $events = $records[$key] ?? [];
            unset($documents[$key], $records[$key]);
            $lines = iterator_to_array($this->merchandise->resolve($items, $period), false);
            $budget -= $this->allocationCount($events, count($lines));
            if ($budget < 0) {
                throw new LocalizedException(__('Too many cost allocations. Shorten the period or select one order.'));
            }
            yield from $this->distribution->apply($items, $lines, $events, $history);
        }
    }

    /**
     * Stream complete documents from an existing consistent sales database snapshot.
     *
     * Documents are ordered by type (invoices followed by credit memos) and ascending entity ID.
     * Each document's first line carries its revision IDs and referenced provider days.
     *
     * @param int $storeId
     * @param Period $period
     * @param int $batchSize
     * @return Generator
     */
    public function batches(int $storeId, Period $period, int $batchSize = 500): Generator
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException((string)__('Batch size must be at least one document.'));
        }
        $batchSize = min($batchSize, self::MAX_ITEMS);
        $db = $this->resources->getConnection('sales');
        foreach (['invoice', 'creditmemo'] as $type) {
            $page = $this->documentQuery($storeId, $type, ['entity_id'])
                ->where('d.created_at >= ?', $period->startUtc)
                ->where('d.created_at < ?', $period->endUtc)
                ->order('d.entity_id ASC')->limit($batchSize);
            $cursor = 0;
            do {
                $query = clone $page;
                $ids = $db->fetchCol($query->where('d.entity_id > ?', $cursor));
                if ($ids) {
                    $cursor = (int)$ids[array_key_last($ids)];
                    foreach ($this->documentBatches($storeId, $period, $type, $ids) as $batch) {
                        yield $batch;
                    }
                }
            } while (count($ids) === $batchSize);
        }
    }

    /**
     * Group stable ID ranges so inserting or losing a document cannot shift every later group.
     *
     * The ordered projection includes all sales inputs even when their parent timestamp is unchanged.
     *
     * @param int $storeId
     * @param Period $period
     */
    public function parts(int $storeId, Period $period): Generator
    {
        $db = $this->resources->getConnection('sales');
        foreach (['invoice', 'creditmemo'] as $type) {
            $page = $this->documentQuery($storeId, $type, ['entity_id'])
                ->where('d.created_at >= ?', $period->startUtc)
                ->where('d.created_at < ?', $period->endUtc)
                ->order('d.entity_id ASC')->limit(2000);
            $cursor = 0;
            $group = [];
            do {
                $query = clone $page;
                $ids = $db->fetchCol($query->where('d.entity_id > ?', $cursor));
                foreach ($ids as $id) {
                    $id = (int)$id;
                    if ($group && intdiv($id, 100) !== intdiv($cursor, 100)) {
                        yield from $this->documentBatches($storeId, $period, $type, $group, true);
                        $group = [];
                    }
                    $group[] = $cursor = $id;
                }
            } while (count($ids) === 2000);
            if ($group) {
                yield from $this->documentBatches($storeId, $period, $type, $group, true);
            }
        }
    }

    /**
     * Read a bounded set of whole documents and split oversized batches on document boundaries.
     *
     * @param int $storeId
     * @param Period $period
     * @param string $type
     * @param array $ids
     * @param bool $parts
     * @return Generator
     */
    private function documentBatches(
        int $storeId,
        Period $period,
        string $type,
        array $ids,
        bool $parts = false
    ): Generator {
        $query = $this->select($storeId, $type)->where('d.entity_id IN (?)', $ids)
            ->order(['d.entity_id ASC', 'i.entity_id ASC'])->limit(self::MAX_ITEMS + 1);
        $items = $this->resources->getConnection('sales')->fetchAll($query);
        $records = count($items) > self::MAX_ITEMS ? null : $this->records->loadBatch($storeId, $type, $ids);
        if ($records === null) {
            if (count($ids) === 1) {
                $message = count($items) > self::MAX_ITEMS
                    ? __('More than 10,000 source rows on %1 %2.', $type, $ids[0])
                    : __('More than 20,000 cost revisions on %1 %2.', $type, $ids[0]);
                throw new LocalizedException($message);
            }
            unset($items);
            $middle = intdiv(count($ids), 2);
            yield from $this->documentBatches($storeId, $period, $type, array_slice($ids, 0, $middle), $parts);
            yield from $this->documentBatches($storeId, $period, $type, array_slice($ids, $middle), $parts);
            return;
        }

        $documents = [];
        foreach ($items as $item) {
            $documents[$item['doc_id']][] = $item;
        }
        if ($parts) {
            $hash = hash_init('sha256');
            foreach ($items as $row) {
                hash_update($hash, json_encode(array_values($row), JSON_THROW_ON_ERROR));
            }
            unset($items);
            hash_update($hash, json_encode($records, JSON_THROW_ON_ERROR));
            yield [
                'kind' => $type, 'first_id' => $ids[0], 'signature' => hash_final($hash),
                'batches' => $this->allocatedBatches($period, $type, $documents, $records)
            ];
            return;
        }
        yield from $this->allocatedBatches($period, $type, $documents, $records);
    }

    /**
     * Apply the report rules and bound the allocation work of every yielded batch.
     *
     * @param Period $period
     * @param string $type
     * @param array $documents
     * @param array $records
     * @return Generator
     */
    private function allocatedBatches(Period $period, string $type, array $documents, array $records): Generator
    {
        $batch = [];
        $budget = self::MAX_ALLOCATIONS;
        foreach (array_keys($documents) as $id) {
            $items = $documents[$id];
            $key = $type . '-' . $id;
            $events = $records[$key] ?? [];
            $lines = iterator_to_array($this->merchandise->resolve($items, $period), false);
            $shares = $this->allocationCount($events, count($lines));
            if ($shares > self::MAX_ALLOCATIONS) {
                throw new LocalizedException(__('More than 60,000 cost allocations on %1 %2.', $type, $id));
            }
            if ($shares > $budget) {
                yield $batch;
                $batch = [];
                $budget = self::MAX_ALLOCATIONS;
            }
            $budget -= $shares;
            $allocated = $this->distribution->apply($items, $lines, $events, false);
            $allocated[array_key_first($allocated)] += $this->evidence($events);
            foreach ($allocated as $line) {
                $batch[] = $line;
            }
        }
        if ($batch) {
            yield $batch;
        }
    }

    /**
     * Count all potential shares, including inactive revisions, as in the raw report.
     *
     * @param array $events
     * @param int $lineCount
     * @return int
     */
    private function allocationCount(array $events, int $lineCount): int
    {
        $shares = 0;
        foreach ($events as $event) {
            $shares += $event['line_id'] ? 1 : $lineCount;
        }
        return $shares;
    }

    /**
     * Identify all matching ledger revisions and their unique provider days.
     *
     * @param array $events
     * @return array
     */
    private function evidence(array $events): array
    {
        $revisions = $days = [];
        foreach ($events as $event) {
            $revisions[] = (int)$event['entry_id'];
            if (str_starts_with($event['source'], 'api.')) {
                $provider = substr($event['source'], 4);
                $day = $event['cost_date'];
                $days[$provider . "\0" . $day] = ['provider' => $provider, 'day' => $day];
            }
        }
        sort($revisions, SORT_NUMERIC);
        ksort($days, SORT_STRING);
        return ['revision_ids' => $revisions, 'provider_days' => array_values($days)];
    }

    /**
     * Expose only paid merchandise for daily ad allocation, without applying the cost ledger recursively.
     *
     * @param int $storeId
     * @param Period $period
     */
    public function invoiceSales(int $storeId, Period $period): array
    {
        $query = $this->select($storeId, 'invoice');
        $query->where('d.created_at >= ?', $period->startUtc)
            ->where('d.created_at < ?', $period->endUtc)->limit(self::MAX_ITEMS + 1);
        $items = $result = [];
        foreach ($this->fetch($query) as $item) {
            $items[(int)$item['doc_id']][] = $item;
        }
        foreach ($items as $id => $document) {
            $sales = '0';
            foreach ($this->merchandise->resolve($document) as $line) {
                $net = bcsub($line['subtotal'], $line['discount'], 4);
                $sales = bcadd($sales, bcadd($net, $line['compensation'], 4), 4);
                $result[$id] = [
                    'number' => $line['number'], 'currency' => $line['currency'],
                    'sales' => $sales, 'coupon' => (string)$document[0]['coupon_code']
                ];
            }
        }
        return $result;
    }

    /**
     * Validate direct postings against financial rows only.
     *
     * @param int $storeId
     * @param string $type
     * @param int $id
     */
    public function financialLines(int $storeId, string $type, int $id): array
    {
        $query = $this->select($storeId, $type);
        $query->where('d.entity_id = ?', $id)->limit(self::MAX_ITEMS + 1);
        $items = $this->fetch($query);
        if (!$items) {
            throw new LocalizedException(__('This document is no longer eligible.'));
        }
        return array_column(iterator_to_array($this->merchandise->resolve($items), false), null, 'row_id');
    }

    /**
     * Reject partial documents before calculating any totals.
     *
     * @param Select $query
     */
    private function fetch(Select $query): array
    {
        $items = $this->resources->getConnection('sales')->fetchAll($query);
        if (count($items) > self::MAX_ITEMS) {
            throw new LocalizedException(__('More than 10,000 source rows. Shorten the period or select one order.'));
        }
        return $items;
    }

    /**
     * Read the historical financial amounts and order links.
     *
     * @param int $storeId
     * @param string $type
     */
    private function select(int $storeId, string $type): Select
    {
        $db = $this->resources->getConnection('sales');
        $invoice = $type === 'invoice';
        $type = $invoice ? 'invoice' : 'creditmemo';
        $table = 'sales_' . $type;
        return $this->documentQuery($storeId, $type, [
            'kind' => new \Zend_Db_Expr($db->quote($type)),
            'doc_id' => 'entity_id', 'number' => 'increment_id', 'created_at',
            'currency' => 'base_currency_code', 'doc_subtotal' => 'base_subtotal', 'order_id',
            'shipping' => 'base_shipping_amount', 'header_discount' => 'base_discount_amount',
            'shipping_compensation' => 'base_shipping_discount_tax_compensation_amnt',
            'adjustment_positive' => $invoice ? new \Zend_Db_Expr('0') : 'base_adjustment_positive',
            'adjustment_negative' => $invoice ? new \Zend_Db_Expr('0') : 'base_adjustment_negative'
        ])->joinLeft(
            ['o' => $this->table('sales_order')],
            'o.entity_id = d.order_id AND o.store_id = d.store_id',
            ['order_number' => 'increment_id', 'order_currency' => 'base_currency_code', 'coupon_code']
        )->joinLeft(
            ['i' => $this->table($table . '_item')],
            'i.parent_id = d.entity_id',
            [
                'row_id' => 'entity_id', 'qty', 'subtotal' => 'base_row_total',
                'discount' => 'base_discount_amount', 'compensation' => 'base_discount_tax_compensation_amount',
                'doc_cost' => 'base_cost', 'sku'
            ]
        )->joinLeft(
            ['oi' => $this->table('sales_order_item')],
            'oi.item_id = i.order_item_id AND oi.order_id = o.entity_id',
            ['item_id', 'parent_item_id', 'product_type', 'weight', 'order_sku' => 'sku', 'order_cost' => 'base_cost']
        );
    }

    /**
     * Scope a sales document query to the report's eligible state and store.
     *
     * @param int $storeId
     * @param string $type
     * @param array $columns
     * @return Select
     */
    private function documentQuery(int $storeId, string $type, array $columns): Select
    {
        $state = $type === 'invoice' ? Invoice::STATE_PAID : Creditmemo::STATE_REFUNDED;
        return $this->resources->getConnection('sales')->select()
            ->from(['d' => $this->table('sales_' . $type)], $columns)
            ->where('d.store_id = ?', $storeId)->where('d.state = ?', $state);
    }

    /**
     * Resolve a sales table name.
     *
     * @param string $name
     */
    private function table(string $name): string
    {
        return $this->resources->getTableName($name, 'sales');
    }
}
