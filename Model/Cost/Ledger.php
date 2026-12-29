<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Cost;

use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Ledger
{
    /**
     * Construct a store-scoped settlement writer.
     *
     * @param ResourceConnection $resources
     * @param StoreManagerInterface $stores
     * @param Input $input
     * @param Matcher $matcher
     */
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly StoreManagerInterface $stores,
        private readonly Input $input,
        private readonly Matcher $matcher
    ) {
    }

    /**
     * Revalidate the whole batch on approval and never partially apply rejected data.
     *
     * @param int $storeId
     * @param array $rows
     * @param bool $apply
     * @param string $actor
     */
    public function process(int $storeId, array $rows, bool $apply, string $actor): array
    {
        if ($storeId < 1 || !isset($this->stores->getStores()[$storeId])) {
            throw new InvalidArgumentException((string)__('Select an existing store view.'));
        }
        if (!$rows || count($rows) > 500
            || !preg_match('/^(?:cli|admin:[1-9][0-9]*|sync:[a-z_]+)$/D', $actor)
        ) {
            throw new InvalidArgumentException((string)__('Check the operator and submit 1 to 500 cost records.'));
        }
        $db = $this->resources->getConnection('sales');
        if (!$apply) {
            return $this->prepare($storeId, $rows, $actor, false);
        }
        $db->beginTransaction();
        try {
            // Serialize only this store's ledger writers. No sales record is locked or updated.
            $lock = $this->resources->getTableName('kramkit_profit_cost_lock', 'sales');
            $db->insertOnDuplicate($lock, ['store_id' => $storeId], ['store_id']);
            $result = $this->prepare($storeId, $rows, $actor, true);
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * Resolve the complete batch before adding any immutable revisions.
     *
     * @param int $storeId
     * @param array $rows
     * @param string $actor
     * @param bool $apply
     */
    private function prepare(int $storeId, array $rows, string $actor, bool $apply): array
    {
        $table = $this->resources->getTableName('kramkit_profit_cost', 'sales');
        $db = $this->resources->getConnection('sales');
        $results = $pending = $submitted = $documents = $owners = [];
        $valid = true;
        $remaining = 60000;
        foreach ($rows as $record) {
            $row = $this->input->normalize(
                array_intersect_key($record, array_flip(Input::FIELDS)),
                (int)($record['row'] ?? 1)
            );
            $result = array_intersect_key($row, array_flip([
                'row', 'document', 'category', 'amount', 'currency', 'source', 'reference', 'revision', 'action',
                'line', 'note'
            ]));
            $result['revision'] = (int)$row['revision'];
            $result += ['document_id' => 0, 'current_revision' => 0, 'message' => '', 'status' => 'rejected'];
            try {
                $sync = str_starts_with($actor, 'sync:');
                $reserved = str_starts_with(strtolower($row['source']), 'api.');
                if ($sync ? $row['source'] !== 'api.' . substr($actor, 5) : $reserved && $row['action'] !== 'void') {
                    throw new LocalizedException(__('The api. source prefix is reserved for cost connections.'));
                }
                $document = $this->matcher->match($storeId, $row);
                $id = (int)$document['entity_id'];
                $result['document_id'] = $id;
                $result['document'] = (string)$document['increment_id'];
                $key = $row['type'] . '-' . $id;
                if (!isset($documents[$key])) {
                    $documents[$key] = $this->matcher->lines($storeId, $row['type'], $id);
                }
                $remaining -= $row['line'] === '' ? max(1, count($documents[$key])) : 1;
                if ($remaining < 0) {
                    throw new LocalizedException(__('Too many allocations in one batch. Split the import.'));
                }
                $line = (int)$row['line'];
                $financial = $documents[$key][$line] ?? [];
                $this->matcher->validateLine([$line => $financial['qty'] ?? null], $row);
                $entry = $this->entry($row, $document, $storeId, $actor);
                $event = $entry['event_key'];
                $prior = $db->fetchRow($db->select()->from($table)
                    ->where('store_id = ?', $storeId)->where('event_key = ?', $event)
                    ->order('revision DESC')->limit(1));
                // A manual source created before the prefix was reserved can still be retired.
                if (!$sync && $prior && str_starts_with($prior['actor'], 'sync:')) {
                    throw new LocalizedException(__('Correct a synchronized charge through its cost connection.'));
                }
                $this->checkOverlap($entry, $sync, $table);
                if ($sync) {
                    $this->synchronize($entry, $prior ?: []);
                    $result['revision'] = $entry['revision'];
                }
                $result['current_revision'] = (int)($prior['revision'] ?? 0);
                $result['previous_amount'] = $prior && $prior['action'] === 'post' ? $prior['amount'] : null;
                if ($row['category'] === 'unit_cost') {
                    $result['line_snapshot'] = array_intersect_key($financial, array_flip([
                        'sku', 'qty', 'unit_cost', 'source', 'reason', 'subtotal', 'discount', 'compensation'
                    ]));
                    $result['unit_before'] = $result['previous_amount'] ?? $financial['unit_cost'];
                    $result['unit_after'] = $entry['action'] === 'void' ? $financial['unit_cost'] : $entry['amount'];
                }
                if ($apply && str_starts_with($actor, 'admin:') && (
                    (int)($record['expected_id'] ?? 0) !== $id
                    || (int)($record['expected_revision'] ?? -1) !== $result['current_revision']
                    || ($record['expected_line'] ?? null) !== ($result['line_snapshot'] ?? null)
                )) {
                    throw new LocalizedException(__('The document or revision changed. Preview the batch again.'));
                }
                if (isset($submitted[$event]) && $submitted[$event] !== $entry) {
                    throw new LocalizedException(__('Submit one revision per source and reference in a batch.'));
                }
                $submitted[$event] = $entry;
                $status = $this->status($pending[$event] ?? ($prior ?: []), $entry);
                if (in_array($row['category'], ['recovery', 'unit_cost'], true)) {
                    $slot = $key . '-' . $line . '-' . $row['category'];
                    $owner = $owners[$slot] ?? $db->fetchOne($db->select()->from($table, 'event_key')
                        ->where('store_id = ?', $storeId)->where('document_type = ?', $row['type'])
                        ->where('document_id = ?', $id)->where('line_id = ?', $line)
                        ->where('category = ?', $row['category'])->limit(1));
                    if ($owner && $owner !== $event) {
                        throw new LocalizedException(__('Revise the original reference for this line and category.'));
                    }
                    $owners[$slot] = $event;
                }
                if ($status === 'new' || $status === 'revision') {
                    $pending[$event] = $entry;
                }
                if ($status === 'stale' && $row['category'] === 'unit_cost') {
                    $result['unit_after'] = $result['unit_before'];
                }
                $result['status'] = $status;
            } catch (LocalizedException $error) {
                $valid = false;
                $result['message'] = $error->getMessage();
            }
            $results[] = $result;
        }
        if ($apply && $valid && $pending) {
            $db->insertMultiple($table, array_values($pending));
        }
        return ['valid' => $valid, 'applied' => $apply && $valid, 'rows' => $results];
    }

    /**
     * Provider snapshots advance only when the evidence changes. Block overlapping manual costs.
     *
     * @param array $entry
     * @param array $prior
     */
    private function synchronize(array &$entry, array $prior): void
    {
        if ($prior) {
            $entry['revision'] = (int)$prior['revision'];
            foreach (['action', 'amount', 'cost_date', 'allocation'] as $field) {
                if ($prior[$field] !== $entry[$field]) {
                    ++$entry['revision'];
                    break;
                }
            }
        }
    }

    /**
     * Do not count both imported and synchronized costs for the same layer.
     *
     * @param array $entry
     * @param bool $sync
     * @param string $table
     */
    private function checkOverlap(array $entry, bool $sync, string $table): void
    {
        if ($entry['action'] === 'void' || in_array($entry['category'], ['recovery', 'unit_cost'], true)) {
            return;
        }
        $db = $this->resources->getConnection('sales');
        $overlap = $db->select()->from(['c' => $table], ['entry_id'])
            ->joinLeft(
                ['later' => $table],
                'later.store_id = c.store_id AND later.event_key = c.event_key AND later.revision > c.revision',
                []
            )->where('c.store_id = ?', $entry['store_id'])->where('c.document_type = ?', $entry['document_type'])
            ->where('c.document_id = ?', $entry['document_id'])->where('c.category = ?', $entry['category'])
            ->where($sync ? 'c.actor NOT LIKE ?' : 'c.actor LIKE ?', 'sync:%')->where('c.action = ?', 'post')
            ->where('later.entry_id IS NULL')->limit(1);
        if ($db->fetchOne($overlap)) {
            throw new LocalizedException(__('Manual and API costs overlap on this document and category.'));
        }
    }

    /**
     * Stable business identity is independent of the matching path.
     *
     * @param array $row
     * @param array $document
     * @param int $storeId
     * @param string $actor
     */
    private function entry(array $row, array $document, int $storeId, string $actor): array
    {
        return [
            'store_id' => $storeId,
            'event_key' => hash('sha256', $row['source'] . "\0" . $row['reference']),
            'source' => $row['source'],
            'reference' => $row['reference'],
            'revision' => (int)$row['revision'],
            'action' => $row['action'],
            'category' => $row['category'],
            'document_type' => $row['type'],
            'document_id' => (int)$document['entity_id'],
            'order_id' => (int)$document['order_id'],
            'line_id' => (int)$row['line'],
            'currency' => $row['currency'],
            'amount' => $row['amount'],
            'allocation' => $row['allocation'],
            'cost_date' => $row['date'],
            'note' => $row['note'] === '' ? null : $row['note'],
            'actor' => $actor
        ];
    }

    /**
     * A correction replaces a value on its original target. Old deliveries cannot regress the result.
     *
     * @param array $prior
     * @param array $entry
     */
    private function status(array $prior, array $entry): string
    {
        if (!$prior) {
            if ($entry['action'] === 'void') {
                throw new LocalizedException(__('Cannot void an unknown reference.'));
            }
            return 'new';
        }
        foreach (['document_type', 'document_id', 'line_id', 'order_id', 'currency', 'category'] as $field) {
            if ((string)$prior[$field] !== (string)$entry[$field]) {
                throw new LocalizedException(__('A reference cannot change its target, currency or category.'));
            }
        }
        if ($entry['revision'] < (int)$prior['revision']) {
            return 'stale';
        }
        if ($entry['revision'] > (int)$prior['revision']) {
            return 'revision';
        }
        foreach (['action', 'amount', 'cost_date', 'allocation', 'note'] as $field) {
            if (($prior[$field] ?? null) !== $entry[$field]) {
                throw new LocalizedException(__('This revision has different values. Use a higher revision.'));
            }
        }
        return 'duplicate';
    }
}
