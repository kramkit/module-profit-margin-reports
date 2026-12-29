<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use KramKit\ProfitMarginReports\Block\Adminhtml\Overview;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Report\Export;
use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use KramKit\ProfitMarginReports\Model\Csv;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http;
use Magento\Framework\View\LayoutInterface;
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
class ComparisonTest extends TestCase
{
    use AdminUser;

    private ResourceConnection $resources;
    private AdapterInterface $db;
    private Ledger $ledger;
    private Report $report;
    private string $timezone;
    private string $prefix;

    protected function setUp(): void
    {
        $om = ObjectManager::getInstance();
        $this->resources = $om->get(ResourceConnection::class);
        $this->db = $this->resources->getConnection('sales');
        self::assertGreaterThan(0, $this->db->getTransactionLevel(), 'Requires a rollback-only fixture.');
        $this->ledger = $om->get(Ledger::class);
        $this->report = $om->get(Report::class);
        $this->timezone = (string)$om->get(ScopeConfigInterface::class)->getValue(
            'general/locale/timezone',
            ScopeInterface::SCOPE_STORE,
            1
        );
        $this->prefix = 'PM-C-' . bin2hex(random_bytes(4));
    }

    public function testComparisonExplainsContributionChangeAndRequiresCompleteCosts(): void
    {
        $sku = '=Mug-東京<&' . $this->prefix . "-'Q?";
        $previous = $this->invoice('2026-11-12', $sku, 2, 100, 0, 20, 'P');
        $current = $this->invoice('2026-11-13', $sku, 3, 165, 5, 21, 'C');
        $costs = [];
        foreach ([
            [$previous, '2026-11-12', ['shipping' => '5', 'payment' => '2', 'advertising' => '3']],
            [$current, '2026-11-13', ['shipping' => '6', 'payment' => '3']]
        ] as [$document, $date, $amounts]) {
            foreach ($amounts as $category => $amount) {
                $costs[] = $this->cost($document, $date, $category, $amount);
            }
        }
        self::assertTrue($this->ledger->process(1, $costs, true, 'cli')['applied']);

        $read = fn (): array => $this->report->run(
            1,
            '2026-11-13',
            '2026-11-13',
            'previous',
            'actual',
            $sku
        );
        $incomplete = $read()['currencies']['EUR'];
        self::assertNull($incomplete['totals']['contribution']);
        self::assertSame('incomplete', $incomplete['comparison']['state']);
        self::assertSame([], $incomplete['comparison']['drivers']);
        self::assertNull($incomplete['comparison']['delta']);

        $advertising = $this->cost($current, '2026-11-13', 'advertising', '5');
        self::assertTrue($this->ledger->process(1, [$advertising], true, 'cli')['applied']);
        $result = $read();
        self::assertSame(['from' => '2026-11-12', 'to' => '2026-11-12'], $result['baseline']);
        $data = $result['currencies']['EUR'];
        self::assertSame('83.00000000', $data['totals']['contribution']);
        self::assertCount(1, $data['rows']);
        $this->checkViews($result);
        foreach ([$data['comparison'], $data['rows'][0]['comparison']] as $comparison) {
            self::assertSame('complete', $comparison['state']);
            self::assertSame('50.00000000', $comparison['previous_contribution']);
            self::assertSame('33.00000000', $comparison['delta']);
            foreach ([
                'volume' => '30.00000000', 'price' => '15.00000000', 'discount' => '-5.00000000',
                'unit_cost' => '-3.00000000', 'refunds' => '0.00000000', 'shipping_income' => '0.00000000',
                'adjustments' => '0.00000000', 'shipping_cost' => '-1.00000000', 'payment_cost' => '-1.00000000',
                'returns_cost' => '0.00000000', 'advertising_cost' => '-2.00000000'
            ] as $driver => $amount) {
                self::assertSame($amount, $comparison['drivers'][$driver], $driver);
            }
        }
    }

    public function testYearViewShowsPriorOnlyWithoutInventingAMargin(): void
    {
        $sku = $this->prefix . '-retired';
        $document = $this->invoice('2025-11-01', $sku, 1, 30, 0, 9, 'Y');
        $rows = [];
        foreach (['shipping', 'advertising', 'payment'] as $category) {
            $rows[] = $this->cost($document, '2025-11-01', $category, '1');
        }
        self::assertTrue($this->ledger->process(1, $rows, true, 'cli')['applied']);
        $result = $this->report->run(1, '2026-11-01', '2026-11-01', 'year', 'actual', $sku);
        $change = $result['currencies']['EUR']['comparison'];
        self::assertSame('previous_only', $change['activity']);
        self::assertSame('-18.00000000', $change['delta']);
        self::assertNull($change['margin_points']);
    }

    private function checkViews(array $result): void
    {
        $manager = ObjectManager::getInstance();
        $request = $manager->get(RequestInterface::class);
        $params = $request->getParams();
        try {
            $request->clearParams()->setParams([
                'store_id' => '1', 'from' => $result['from'], 'to' => $result['to'],
                'sku' => $result['sku'], 'group' => 'previous', 'returns' => 'actual'
            ]);
            $block = $manager->get(LayoutInterface::class)->createBlock(Overview::class);
            $block->setTemplate('KramKit_ProfitMarginReports::report.phtml');
            $html = $block->toHtml();
            self::assertStringContainsString('+33.00', $html);
            self::assertStringContainsString('+1.88', $html);
            self::assertStringContainsString('=Mug-東京&lt;&amp;', $html);
            self::assertStringNotContainsString('=Mug-東京<&', $html);
            self::assertStringContainsString('from=2026-11-12', $html);
            self::assertStringContainsString('from=2026-11-13', $html);
            self::assertStringContainsString('Show breakdown', $html);
            $response = $manager->create(Http::class);
            $manager->create(Export::class)->execute()->renderResult($response);
            self::assertSame($manager->get(Csv::class)->render($result), $response->getBody());
            $lines = explode("\n", trim($response->getBody()));
            self::assertCount(3, $lines);
            $header = str_getcsv($lines[0], ',', '"', '');
            foreach (array_slice($lines, 1) as $line) {
                $values = array_combine($header, str_getcsv($line, ',', '"', ''));
                self::assertSame('2026-11-12', $values['baseline_from']);
                self::assertSame('33.00000000', $values['delta']);
                self::assertSame('-5.00000000', $values['impact_discount']);
                self::assertSame('1.88', $values['margin_points']);
                self::assertSame('complete', $values['comparison_state']);
            }
            self::assertSame("'" . $result['sku'], $values['key']);
        } finally {
            $request->clearParams()->setParams($params);
        }
    }

    private function invoice(
        string $date,
        string $sku,
        int $qty,
        int $subtotal,
        int $discount,
        int $cost,
        string $suffix
    ): string
    {
        $created = (new \DateTimeImmutable($date . ' 12:00:00', new \DateTimeZone($this->timezone)))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $order = $this->insert('sales_order', [
            'store_id' => 1, 'increment_id' => $this->prefix . '-O' . $suffix, 'base_currency_code' => 'EUR'
        ]);
        $item = $this->insert('sales_order_item', [
            'order_id' => $order, 'sku' => $sku, 'product_type' => 'simple', 'base_cost' => $cost
        ]);
        $number = $this->prefix . '-I' . $suffix;
        $invoice = $this->insert('sales_invoice', [
            'order_id' => $order, 'store_id' => 1, 'increment_id' => $number, 'base_currency_code' => 'EUR',
            'base_subtotal' => $subtotal, 'created_at' => $created, 'state' => 2
        ]);
        $this->insert('sales_invoice_item', [
            'parent_id' => $invoice, 'order_item_id' => $item, 'qty' => $qty,
            'base_row_total' => $subtotal, 'base_discount_amount' => $discount
        ]);
        return $number;
    }

    private function cost(string $document, string $date, string $category, string $amount): array
    {
        return [
            'type' => 'invoice', 'document' => $document, 'category' => $category, 'amount' => $amount,
            'currency' => 'EUR', 'source' => 'integration', 'reference' => $document . '-' . $category,
            'date' => $date
        ];
    }

    private function insert(string $table, array $row): int
    {
        $name = $this->resources->getTableName($table, 'sales');
        $this->db->insert($name, $row);
        return (int)$this->db->lastInsertId($name);
    }
}
