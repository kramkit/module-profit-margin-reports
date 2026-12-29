<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Cost;

use KramKit\ProfitMarginReports\Model\DocumentReader;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;

class Matcher
{
    /**
     * Resolve settlement identifiers against the sales connection.
     *
     * @param ResourceConnection $resources
     * @param DocumentReader $reader
     */
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly DocumentReader $reader
    ) {
    }

    /**
     * Require one exact, eligible financial document. An order match never guesses between split invoices.
     *
     * @param int $storeId
     * @param array $row
     */
    public function match(int $storeId, array $row): array
    {
        $db = $this->resources->getConnection('sales');
        $invoice = $row['type'] === 'invoice';
        $table = $this->resources->getTableName($invoice ? 'sales_invoice' : 'sales_creditmemo', 'sales');
        $orders = $this->resources->getTableName('sales_order', 'sales');
        $query = $db->select()->from(['d' => $table], [
            'entity_id', 'order_id', 'increment_id', 'base_currency_code'
        ])->joinInner(['o' => $orders], 'o.entity_id = d.order_id AND o.store_id = d.store_id', [
            'currency' => 'base_currency_code'
        ])->where('d.store_id = ?', $storeId)
            ->where('d.state = ?', $invoice ? Invoice::STATE_PAID : Creditmemo::STATE_REFUNDED);
        $filters = ['document' => 'd.increment_id', 'order' => 'o.increment_id', 'transaction' => 'd.transaction_id'];
        $tracking = $row['tracking'] ?? '';
        if (!empty($row['transactions'])) {
            $query->where('d.transaction_id IN (?)', $row['transactions'])
                ->where('CAST(d.transaction_id AS BINARY) IN (?)', $row['transactions']);
        }
        if ($row['shipment'] !== '' || $tracking !== '') {
            $shipments = $this->resources->getTableName('sales_shipment', 'sales');
            $query->joinInner(['s' => $shipments], 's.order_id = o.entity_id AND s.store_id = o.store_id', []);
            $filters['shipment'] = 's.increment_id';
            if ($tracking !== '') {
                $tracks = $this->resources->getTableName('sales_shipment_track', 'sales');
                $query->joinInner(['t' => $tracks], 't.parent_id = s.entity_id', [])->distinct();
                $filters['tracking'] = 't.track_number';
            }
        }
        foreach ($filters as $name => $field) {
            if ($row[$name] !== '') {
                $query->where($field . ' = ?', $row[$name])->where('CAST(' . $field . ' AS BINARY) = ?', $row[$name]);
            }
        }
        $matches = $db->fetchAll($query->limit(2));
        if (!$matches) {
            throw new LocalizedException(__('No paid invoice or refunded credit memo matches these identifiers.'));
        }
        if (count($matches) !== 1) {
            throw new LocalizedException(__('Multiple documents match. Specify the invoice or credit memo number.'));
        }
        $match = $matches[0];
        if ($row['currency'] !== $match['currency']
            || ($match['base_currency_code'] && $match['base_currency_code'] !== $row['currency'])
        ) {
            throw new LocalizedException(__('Enter costs in the historical base currency of the document.'));
        }
        return $match;
    }

    /**
     * Validate direct charges against financial rows, excluding Magento dummy children.
     *
     * @param array $quantities
     * @param array $row
     */
    public function validateLine(array $quantities, array $row): void
    {
        if ($row['line'] === '') {
            return;
        }
        $quantity = $quantities[(int)$row['line']] ?? null;
        if ($quantity === null) {
            throw new LocalizedException(__('This document has no matching financial line ID.'));
        }
        if ($row['category'] === 'recovery' && bccomp($row['amount'], $quantity, 4) > 0) {
            throw new LocalizedException(__('Recovered units cannot exceed credited units on this line.'));
        }
    }

    /**
     * Get financial lines keyed by their document row IDs.
     *
     * @param int $storeId
     * @param string $type
     * @param int $id
     */
    public function lines(int $storeId, string $type, int $id): array
    {
        return $this->reader->financialLines($storeId, $type, $id);
    }
}
