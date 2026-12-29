<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use KramKit\ProfitMarginReports\Model\DocumentReader;
use KramKit\ProfitMarginReports\Model\Period;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

#[AppArea('adminhtml')]
#[DbIsolation]
class DocumentStreamTest extends TestCase
{
    private const DAY = '2035-06-10';

    /** @var ResourceConnection */
    private ResourceConnection $resources;

    /** @var AdapterInterface */
    private AdapterInterface $db;

    /** @var DocumentReader */
    private DocumentReader $reader;

    /** @var Period */
    private Period $period;

    /** @var string */
    private string $prefix;

    protected function setUp(): void
    {
        $om = ObjectManager::getInstance();
        $this->resources = $om->get(ResourceConnection::class);
        $this->db = $this->resources->getConnection('sales');
        self::assertGreaterThan(0, $this->db->getTransactionLevel(), 'Requires a rollback-only fixture.');
        $this->reader = $om->get(DocumentReader::class);
        $day = match ($this->name()) {
            'testSourceRowsSplitAcrossDocumentsAndRejectOneOversizedDocument' => '2035-06-14',
            'testRevisionsSplitAcrossDocumentsAndRejectOneOversizedDocument' => '2035-06-15',
            'testSharesSplitAcrossDocumentsAndRejectOneOversizedDocument' => '2035-06-16',
            default => self::DAY
        };
        $this->period = new Period($day, $day, 'America/New_York');
        $this->prefix = 'PMS-' . substr(hash('sha256', $this->name()), 0, 8) . '-';
    }

    public function testRawParityEligibilityWholeDocumentsAndRevisionEvidence(): void
    {
        $order = $this->order();
        $parent = $this->insert('sales_order_item', [
            'order_id' => $order, 'sku' => 'Travel-bag', 'product_type' => 'configurable', 'base_cost' => '55'
        ]);
        $variant = $this->insert('sales_order_item', [
            'order_id' => $order, 'sku' => 'Travel-bag-café', 'product_type' => 'simple',
            'parent_item_id' => $parent, 'base_cost' => '20'
        ]);
        $other = $this->insert('sales_order_item', [
            'order_id' => $order, 'sku' => 'Umbrella', 'product_type' => 'simple', 'base_cost' => '3'
        ]);
        $invoice = $this->document($order, 'A', '80', values: ['base_shipping_amount' => '8']);
        $line = $this->item($invoice, $parent, '60');
        $this->item($invoice, $variant, '0');
        $sibling = $this->item($invoice, $other, '20');
        $second = $this->document($order, 'B', '20', values: ['created_at' => self::DAY . ' 21:00:00']);
        $this->item($second, $other, '20');
        $refund = $this->document($order, 'R', '0', 'creditmemo', ['base_shipping_amount' => '5']);
        $this->document($order, 'UNPAID', '0', values: ['state' => 1]);
        $this->document($order, 'CANCELED', '0', 'creditmemo', ['state' => 3]);
        $this->document($order, 'EARLY', '0', values: ['created_at' => self::DAY . ' 03:59:59']);
        $this->document($order, 'LATE', '0', values: ['created_at' => $this->period->endUtc]);
        $this->document($this->order(0), 'OTHER', '0', values: ['store_id' => 0]);

        $payment = $this->event($order, $invoice, 'payment') + ['source' => 'api.stripe', 'category' => 'payment'];
        $firstRevision = $this->insert('kramkit_profit_cost', $payment);
        $this->insert('kramkit_profit_cost', array_replace($payment, ['revision' => 2, 'amount' => '9']));
        $this->insert('kramkit_profit_cost', array_replace($payment, [
            'revision' => 3, 'action' => 'void', 'amount' => '0', 'cost_date' => '2035-06-11'
        ]));
        $adjusted = $this->event($order, $invoice, 'supplier') + [
            'source' => 'manual', 'line_id' => $line, 'note' => 'Supplier invoice', 'category' => 'unit_cost'
        ];
        $this->insert('kramkit_profit_cost', $adjusted);
        $lastRevision = $this->insert(
            'kramkit_profit_cost',
            array_replace($adjusted, ['revision' => 2, 'amount' => '18'])
        );
        $this->insert('kramkit_profit_cost', $this->event($order, $invoice, 'freight') + [
            'source' => 'api.shippo', 'category' => 'shipping'
        ]);
        $stripeDays = [['provider' => 'stripe', 'day' => self::DAY], ['provider' => 'stripe', 'day' => '2035-06-11']];

        $batches = iterator_to_array($this->reader->batches(1, $this->period, 1));
        self::assertSame([2, 1, 1], array_map('count', $batches));
        [$sale, $otherSale, $secondSale, $credit] = $flattened = array_merge(...$batches);
        self::assertSame([$invoice, $invoice, $second, $refund], array_column($flattened, 'document_id'));
        self::assertSame([$line, $sibling], array_column($batches[0], 'row_id'));
        self::assertSame($firstRevision, $sale['revision_ids'][0]);
        self::assertContains($lastRevision, $sale['revision_ids']);
        self::assertCount(6, $sale['revision_ids']);
        self::assertSame([['provider' => 'shippo', 'day' => self::DAY], ...$stripeDays], $sale['provider_days']);
        self::assertArrayNotHasKey('revision_ids', $otherSale);
        self::assertArrayNotHasKey('provider_days', $otherSale);
        self::assertSame([], $secondSale['revision_ids']);
        self::assertSame('Travel-bag-café', $sale['sku']);
        self::assertSame('18.0000', $sale['unit_cost']);
        self::assertSame('0.0000', $sale['payment_cost']);
        self::assertSame('6.0000', $sale['shipping_income']);
        self::assertSame('2.0000', $otherSale['shipping_income']);
        self::assertSame('3.0000', $sale['shipping_cost']);
        self::assertSame('1.0000', $otherSale['shipping_cost']);
        self::assertSame(0, $credit['row_id']);
        self::assertSame('-5.0000', $credit['shipping_income']);
        self::assertSame($flattened, array_merge(...iterator_to_array($this->reader->batches(1, $this->period, 20))));
        $streamed = array_map(static function (array $row): array {
            unset($row['revision_ids'], $row['provider_days']);
            return $row;
        }, $flattened);
        $raw = iterator_to_array($this->reader->lines(1, $this->period, '', false), false);
        self::assertSame($this->keyed($raw), $this->keyed($streamed));
    }

    public function testSourceRowsSplitAcrossDocumentsAndRejectOneOversizedDocument(): void
    {
        $order = $this->order();
        [$first, $second] = $this->invoicePair($order, 5001);
        $batches = iterator_to_array($this->reader->batches(1, $this->period));
        self::assertSame([5001, 5001], array_map('count', $batches));
        self::assertSame([$first, $second], [$batches[0][0]['document_id'], $batches[1][0]['document_id']]);
        unset($batches);
        $item = $this->db->fetchOne($this->db->select()->from($this->table('sales_order_item'), ['item_id'])
            ->where('order_id = ?', $order)->limit(1));
        $duplicates = array_fill(0, 500, ['parent_id' => $first, 'order_item_id' => $item, 'qty' => 1]);
        for ($i = 0; $i < 10; ++$i) {
            $this->db->insertMultiple($this->table('sales_invoice_item'), $duplicates);
        }
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('More than 10,000 source rows');
        $this->reader->batches(1, $this->period)->current();
    }

    public function testRevisionsSplitAcrossDocumentsAndRejectOneOversizedDocument(): void
    {
        $order = $this->order();
        [$first, $second] = $this->invoicePair($order, 1);
        $this->revisions($order, $first, 1, 10001);
        $this->revisions($order, $second, 1, 10001);
        $batches = iterator_to_array($this->reader->batches(1, $this->period));
        self::assertSame([1, 1], array_map('count', $batches));
        self::assertCount(10001, $batches[0][0]['revision_ids']);
        self::assertCount(10001, $batches[1][0]['revision_ids']);
        self::assertSame('4.0000', $batches[0][0]['payment_cost']);
        $this->revisions($order, $first, 10002, 20001);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('More than 20,000 cost revisions');
        $this->reader->batches(1, $this->period)->current();
    }

    public function testSharesSplitAcrossDocumentsAndRejectOneOversizedDocument(): void
    {
        $order = $this->order();
        [$first, $second] = $this->invoicePair($order, 400);
        $this->revisions($order, $first, 1, 75);
        $this->revisions($order, $second, 1, 75);
        $batches = iterator_to_array($this->reader->batches(1, $this->period));
        self::assertSame([800], array_map('count', $batches));
        $this->revisions($order, $second, 76, 76);
        $batches = iterator_to_array($this->reader->batches(1, $this->period));
        self::assertSame([400, 400], array_map('count', $batches));
        self::assertSame('0.0100', $batches[1][0]['payment_cost']);
        $this->revisions($order, $first, 76, 151);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('More than 60,000 cost allocations');
        $this->reader->batches(1, $this->period)->current();
    }

    private function order(int $store = 1): int
    {
        return $this->insert('sales_order', [
            'store_id' => $store, 'increment_id' => $this->prefix . 'O' . $store, 'base_currency_code' => 'EUR'
        ]);
    }

    private function document(
        int $order,
        string $number,
        string $subtotal,
        string $type = 'invoice',
        array $values = []
    ): int {
        return $this->insert('sales_' . $type, $values + [
            'order_id' => $order, 'store_id' => 1, 'increment_id' => $this->prefix . $number,
            'base_currency_code' => 'EUR', 'base_subtotal' => $subtotal,
            'created_at' => $this->period->startUtc, 'state' => 2
        ]);
    }

    private function item(int $document, int $orderItem, string $subtotal): int
    {
        return $this->insert('sales_invoice_item', [
            'parent_id' => $document, 'order_item_id' => $orderItem, 'qty' => 1, 'base_row_total' => $subtotal
        ]);
    }

    private function invoicePair(int $order, int $lines): array
    {
        $items = array_fill(0, $lines, [
            'order_id' => $order, 'product_type' => 'simple', 'sku' => 'Fixture', 'base_cost' => '2'
        ]);
        $table = $this->table('sales_order_item');
        foreach (array_chunk($items, 500) as $chunk) {
            $this->db->insertMultiple($table, $chunk);
        }
        $ids = $this->db->fetchCol($this->db->select()->from($table, ['item_id'])->where('order_id = ?', $order));
        $documents = [];
        foreach (['A', 'B'] as $number) {
            $document = $this->document($order, $number, (string)(5 * $lines));
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = array_map(static fn (int|string $id): array => [
                    'parent_id' => $document, 'order_item_id' => $id, 'qty' => 1, 'base_row_total' => 5
                ], $chunk);
                $this->db->insertMultiple($this->table('sales_invoice_item'), $rows);
            }
            $documents[] = $document;
        }
        return $documents;
    }

    private function event(int $order, int $document, string $reference): array
    {
        $reference = $this->prefix . $reference;
        return [
            'store_id' => 1, 'order_id' => $order, 'document_type' => 'invoice', 'document_id' => $document,
            'reference' => $reference, 'event_key' => hash('sha256', $reference), 'revision' => 1,
            'action' => 'post', 'currency' => 'EUR', 'allocation' => 'sales', 'amount' => '4',
            'cost_date' => self::DAY, 'actor' => 'integration'
        ];
    }

    private function revisions(int $order, int $document, int $start, int $end): void
    {
        $event = $this->event($order, $document, 'PAY-' . $document) + ['source' => 'manual', 'category' => 'payment'];
        $table = $this->table('kramkit_profit_cost');
        foreach (array_chunk(range($start, $end), 500) as $chunk) {
            $this->db->insertMultiple($table, array_map(
                static fn (int $revision): array => ['revision' => $revision] + $event,
                $chunk
            ));
        }
    }

    private function keyed(array $lines): array
    {
        $keyed = [];
        foreach ($lines as $line) {
            $keyed[$line['kind'] . '-' . $line['document_id'] . '-' . $line['row_id']] = $line;
        }
        ksort($keyed);
        return $keyed;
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
