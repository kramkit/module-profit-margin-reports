<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use KramKit\ProfitMarginReports\Model\Report;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

#[AppArea('adminhtml')]
#[DbIsolation]
class UnitCostTest extends TestCase
{
    use AdminUser;

    private const DAY = '2026-02-11';

    private ResourceConnection $resources;
    private AdapterInterface $db;
    private Ledger $ledger;
    private Report $report;
    private string $created;
    private string $prefix;

    protected function setUp(): void
    {
        $this->prefix = 'UC-' . substr(hash('sha256', $this->name()), 0, 8) . '-';
        $om = ObjectManager::getInstance();
        $this->resources = $om->get(ResourceConnection::class);
        $this->db = $this->resources->getConnection('sales');
        self::assertGreaterThan(0, $this->db->getTransactionLevel(), 'Requires a rollback-only fixture.');
        $this->ledger = $om->get(Ledger::class);
        $this->report = $om->get(Report::class);
        $zone = $om->get(ScopeConfigInterface::class)->getValue(
            'general/locale/timezone',
            ScopeInterface::SCOPE_STORE,
            1
        );
        $this->created = (new \DateTimeImmutable(self::DAY . ' 12:00:00', new \DateTimeZone($zone)))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public function testCorrectOneFinancialLineWithoutChangingSalesEvidence(): void
    {
        [$order, $invoice, $line, $sibling, $item] = $this->fixture();
        $key = 'invoice-' . $line;
        $otherKey = 'invoice-' . $sibling;
        $before = $this->rows();
        self::assertNull($before[$key]['unit_cost']);
        self::assertSame('7.0000', $before[$otherKey]['unit_cost']);

        $row = $this->correction($this->prefix . 'INV', $line, '12.5', $this->prefix . 'EVIDENCE');
        self::assertTrue($this->ledger->process(1, [$row], false, 'cli')['valid']);
        self::assertNull($this->rows()[$key]['unit_cost']);
        self::assertTrue($this->ledger->process(1, [$row], true, 'cli')['valid']);
        $after = $this->rows();
        self::assertSame('12.5000', $after[$key]['unit_cost']);
        self::assertSame('correction', $after[$key]['source']);
        self::assertSame('25.00000000', $after[$key]['cogs']);
        self::assertSame('75.00000000', $after[$key]['profit']);
        self::assertSame('7.0000', $after[$otherKey]['unit_cost']);
        self::assertContains('Supplier invoice 42', array_column($after[$key]['cost_events'], 'note'));

        self::assertTrue($this->ledger->process(1, [$row], true, 'cli')['valid']);
        self::assertSame(1, (int)$this->db->fetchOne(
            $this->db->select()->from($this->table('kramkit_profit_cost'), 'COUNT(*)')
                ->where('source = ?', 'integration')->where('reference = ?', $this->prefix . 'EVIDENCE')
        ));
        $conflict = array_replace($row, ['reference' => 'PM-UC-OTHER']);
        self::assertFalse($this->ledger->process(1, [$conflict], true, 'cli')['valid']);
        self::assertSame('12.5000', $this->rows()[$key]['unit_cost']);

        $free = array_replace($row, ['amount' => '0', 'allocation' => 'free', 'revision' => '2']);
        self::assertTrue($this->ledger->process(1, [$free], true, 'cli')['valid']);
        self::assertSame('0.0000', $this->rows()[$key]['unit_cost']);
        self::assertSame('100.00000000', $this->rows()[$key]['profit']);
        $void = array_replace($row, ['action' => 'void', 'amount' => '0', 'revision' => '3']);
        self::assertTrue($this->ledger->process(1, [$void], true, 'cli')['valid']);
        self::assertNull($this->rows()[$key]['unit_cost']);
        $existing = $this->correction($this->prefix . 'INV', $sibling, '9', 'PM-UC-SIBLING');
        self::assertTrue($this->ledger->process(1, [$existing], true, 'cli')['valid']);
        self::assertSame('9.0000', $this->rows()[$otherKey]['unit_cost']);
        $restore = array_replace($existing, ['action' => 'void', 'amount' => '0', 'revision' => '2']);
        self::assertTrue($this->ledger->process(1, [$restore], true, 'cli')['valid']);
        self::assertSame('7.0000', $this->rows()[$otherKey]['unit_cost']);
        self::assertNull($this->db->fetchOne($this->db->select()->from($this->table('sales_order_item'), 'base_cost')
            ->where('item_id = ?', $item)));
        self::assertNull($this->db->fetchOne($this->db->select()->from($this->table('sales_invoice_item'), 'base_cost')
            ->where('entity_id = ?', $line)));
        self::assertSame($invoice, (int)$after[$key]['document_id']);
    }

    public function testApprovalRejectsChangedLineAndDoesNotApplySiblingCosts(): void
    {
        [, , $line, , $item] = $this->fixture();
        $row = $this->correction($this->prefix . 'INV', $line, '19', $this->prefix . 'EVIDENCE');
        $charges = [
            $row,
            array_replace($row, ['category' => 'shipping', 'amount' => '3', 'reference' => 'STALE-SHIPPING'])
        ];
        $batch = $this->ledger->process(1, $charges, false, 'admin:77');
        self::assertTrue($batch['valid']);
        foreach ($batch['rows'] as $i => $preview) {
            $charges[$i]['expected_id'] = $preview['document_id'];
            $charges[$i]['expected_revision'] = $preview['current_revision'];
            $charges[$i]['expected_line'] = $preview['line_snapshot'] ?? null;
        }
        $this->db->update($this->table('sales_order_item'), ['base_cost' => 18], ['item_id = ?' => $item]);
        self::assertFalse($this->ledger->process(1, $charges, true, 'admin:77')['applied']);
        $checked = $this->rows()['invoice-' . $line];
        self::assertSame('18.0000', $checked['unit_cost']);
        self::assertSame([], $checked['cost_events']);
    }

    public function testConflictingBatchAndCreditRecovery(): void
    {
        [, , $line, , , $creditLine] = $this->fixture();
        $row = $this->correction($this->prefix . 'INV', $line, '12.5', $this->prefix . 'EVIDENCE');
        $conflict = array_replace($row, ['reference' => 'PM-UC-OTHER']);
        self::assertFalse($this->ledger->process(1, [$row, $conflict], true, 'cli')['valid']);
        self::assertNull($this->rows()['invoice-' . $line]['unit_cost']);
        self::assertTrue($this->ledger->process(1, [$row], true, 'cli')['valid']);
        $credit = $this->correction($this->prefix . 'CM', $creditLine, '12.5', 'PM-UC-CREDIT');
        $credit['type'] = 'creditmemo';
        $recovery = [
            'type' => 'creditmemo', 'document' => $this->prefix . 'CM', 'line' => (string)$creditLine,
            'category' => 'recovery', 'amount' => '1', 'currency' => 'EUR', 'source' => 'integration',
            'reference' => 'PM-UC-RECOVERY', 'date' => self::DAY
        ];
        self::assertTrue($this->ledger->process(1, [$credit, $recovery], true, 'cli')['valid']);
        $result = $this->report->run(1, self::DAY, self::DAY, 'line', 'actual', order: $this->prefix . 'ORDER');
        $rows = array_column($result['currencies']['EUR']['rows'], null, 'key');
        self::assertSame('12.5000', $rows['creditmemo-' . $creditLine]['unit_cost']);
        self::assertSame('1.0000', $rows['creditmemo-' . $creditLine]['recovered_qty']);
        self::assertSame('19.50000000', $result['currencies']['EUR']['totals']['cogs']);
        self::assertSame('60.50000000', $result['currencies']['EUR']['totals']['profit']);
    }

    private function correction(string $document, int $line, string $amount, string $reference): array
    {
        return [
            'type' => 'invoice', 'document' => $document, 'line' => (string)$line,
            'category' => 'unit_cost', 'amount' => $amount, 'currency' => 'EUR',
            'source' => 'integration', 'reference' => $reference, 'date' => self::DAY,
            'note' => 'Supplier invoice 42'
        ];
    }

    private function rows(): array
    {
        $data = $this->report->run(1, self::DAY, self::DAY, 'line', order: $this->prefix . 'ORDER');
        return array_column($data['currencies']['EUR']['rows'], null, 'key');
    }

    private function fixture(): array
    {
        $order = $this->insert('sales_order', [
            'store_id' => 1, 'increment_id' => $this->prefix . 'ORDER', 'base_currency_code' => 'EUR'
        ]);
        $item = $this->insert('sales_order_item', [
            'order_id' => $order, 'sku' => 'PM-UC-A', 'product_type' => 'simple', 'base_cost' => null
        ]);
        $other = $this->insert('sales_order_item', [
            'order_id' => $order, 'sku' => 'PM-UC-B', 'product_type' => 'simple', 'base_cost' => 7
        ]);
        $invoice = $this->insert('sales_invoice', [
            'order_id' => $order, 'store_id' => 1, 'increment_id' => $this->prefix . 'INV', 'base_currency_code' => 'EUR',
            'base_subtotal' => 130, 'created_at' => $this->created, 'state' => 2
        ]);
        $line = $this->insert('sales_invoice_item', [
            'parent_id' => $invoice, 'order_item_id' => $item, 'qty' => 2, 'base_row_total' => 100
        ]);
        $sibling = $this->insert('sales_invoice_item', [
            'parent_id' => $invoice, 'order_item_id' => $other, 'qty' => 1, 'base_row_total' => 30
        ]);
        $credit = $this->insert('sales_creditmemo', [
            'order_id' => $order, 'store_id' => 1, 'increment_id' => $this->prefix . 'CM', 'base_currency_code' => 'EUR',
            'base_subtotal' => 50, 'created_at' => $this->created, 'state' => 2
        ]);
        $creditLine = $this->insert('sales_creditmemo_item', [
            'parent_id' => $credit, 'order_item_id' => $item, 'qty' => 1, 'base_row_total' => 50
        ]);
        return [$order, $invoice, $line, $sibling, $item, $creditLine];
    }

    private function table(string $name): string
    {
        return $this->resources->getTableName($name, 'sales');
    }

    private function insert(string $table, array $row): int
    {
        $name = $this->table($table);
        $this->db->insert($name, $row);
        return (int)$this->db->lastInsertId($name);
    }
}
