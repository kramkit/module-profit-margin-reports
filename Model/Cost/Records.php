<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Cost;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Records
{
    private const MAX_REVISIONS = 20000;

    /**
     * Initialize the revision reader.
     *
     * @param ResourceConnection $resources
     */
    public function __construct(private readonly ResourceConnection $resources)
    {
    }

    /**
     * Read all matching revisions together. Only the newest non-voided state contributes.
     *
     * @param int $storeId
     * @param array $ids
     * @param bool $history
     */
    public function load(int $storeId, array $ids, bool $history = true): array
    {
        $documents = $this->read($storeId, $ids, $history, false);
        if ($documents === null) {
            throw new LocalizedException(__('Too many cost revisions. Shorten the period or select one order.'));
        }
        return $documents;
    }

    /**
     * Read a streaming batch with evidence for every revision. A null result requires a smaller batch.
     *
     * @param int $storeId
     * @param string $type
     * @param int[] $ids
     * @return array|null
     */
    public function loadBatch(int $storeId, string $type, array $ids): ?array
    {
        return $ids ? $this->read($storeId, [$type => $ids], false, true) : [];
    }

    /**
     * Group the bounded revision set by document and mark the current state of each event.
     *
     * @param int $storeId
     * @param array $ids
     * @param bool $history
     * @param bool $evidence
     * @return array|null
     */
    private function read(int $storeId, array $ids, bool $history, bool $evidence): ?array
    {
        if (!$ids) {
            return [];
        }
        $db = $this->resources->getConnection('sales');
        $targets = [];
        foreach ($ids as $type => $values) {
            $targets[] = '(' . $db->quoteInto('document_type = ?', $type)
                . ' AND ' . $db->quoteInto('document_id IN (?)', array_values($values)) . ')';
        }
        $columns = $history ? '*' : [
            'document_type', 'document_id', 'line_id', 'category', 'order_id', 'currency',
            'allocation', 'amount', 'event_key', 'action', 'note'
        ];
        if ($evidence) {
            $columns = array_merge($columns, ['entry_id', 'source', 'cost_date']);
        }
        $query = $db->select()->from($this->resources->getTableName('kramkit_profit_cost', 'sales'), $columns)
            ->where('store_id = ?', $storeId)->where(implode(' OR ', $targets))
            ->order(['revision DESC', 'entry_id DESC'])->limit(self::MAX_REVISIONS + 1);
        $rows = $db->query($query);
        $seen = $documents = [];
        $count = 0;
        try {
            while ($row = $rows->fetch(\PDO::FETCH_ASSOC)) {
                if (++$count > self::MAX_REVISIONS) {
                    return null;
                }
                $row['active'] = !isset($seen[$row['event_key']]) && $row['action'] === 'post';
                $seen[$row['event_key']] = true;
                $documents[$row['document_type'] . '-' . $row['document_id']][] = $row;
            }
        } finally {
            $rows->closeCursor();
        }
        return $documents;
    }
}
