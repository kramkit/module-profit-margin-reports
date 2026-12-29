<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use KramKit\ProfitMarginReports\Block\Adminhtml\Overview;
use KramKit\ProfitMarginReports\Block\Adminhtml\Costs;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Costs\Apply;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Costs\Preview;
use KramKit\ProfitMarginReports\Model\Cost\Input;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use Magento\Framework\App\DeploymentConfig;
use Magento\Store\Model\StoreManagerInterface;
use KramKit\ProfitMarginReports\Model\Cost\PreviewState;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\User\Model\User;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Report\Index;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Report\Export;
use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use KramKit\ProfitMarginReports\Model\Csv;
use Magento\Framework\App\Response\Http;
use KramKit\ProfitMarginReports\Model\Report;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

#[AppArea('adminhtml')]
#[DbIsolation]
class ReportTest extends TestCase
{
    use AdminUser;

    private ResourceConnection $resources;
    private AdapterInterface $db;
    private Report $report;
    private string $start;
    private string $end;

    protected function setUp(): void
    {
        $om = ObjectManager::getInstance();
        $this->resources = $om->get(ResourceConnection::class);
        $this->db = $this->resources->getConnection('sales');
        self::assertGreaterThan(0, $this->db->getTransactionLevel(), 'Requires a rollback-only fixture.');
        $this->report = $om->get(Report::class);
        $zone = $om->get(ScopeConfigInterface::class)->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, 1);
        $local = new \DateTimeImmutable('2026-03-29', new \DateTimeZone($zone));
        $utc = new \DateTimeZone('UTC');
        $this->start = $local->setTimezone($utc)->format('Y-m-d H:i:s');
        $this->end = $local->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
    }

    public function testDocumentStatesLocalDateBoundariesAndReturnSensitivity(): void
    {
        $order = $this->order('PM-101');
        $item = $this->item($order, 'Café-東京', '30');
        $this->document($order, $item, 'INV-1', '100', '2', '10', '2');
        $this->document($order, $item, 'CM-1', '50', '1', '5', '1', true);
        $this->document($order, $item, 'UNPAID', '40', state: 1);
        $this->document($order, $item, 'CANCELED', '40', refund: true, state: 3);
        $this->document($order, $item, 'TOMORROW', '40', created: $this->end);
        $otherStore = $this->insert('store', [
            'code' => 'margin_alternate', 'name' => 'Alternate', 'website_id' => 1, 'group_id' => 1, 'is_active' => 1
        ]);
        $otherOrder = $this->insert('sales_order', [
            'store_id' => $otherStore, 'increment_id' => 'PM-101', 'base_currency_code' => 'EUR'
        ]);
        $this->document($otherOrder, $this->item($otherOrder, 'Café-東京', '8'), 'OTHER', '45', store: $otherStore);
        $report = $this->report->run(1, '2026-03-29', '2026-03-29', 'line', 'reverse', 'Café-東京', 'PM-101');
        $data = $report['currencies']['EUR'];
        self::assertCount(2, $data['rows']);
        self::assertSame('46.0000', $data['totals']['net']);
        self::assertSame('16.00000000', $data['totals']['profit']);
        self::assertSame('34.78', $data['totals']['margin']);
        self::assertSame('30.00000000', $data['totals']['credit_cost']);
        self::assertSame('100.00', $data['totals']['value_coverage']);
        self::assertSame('item_order', $data['rows'][0]['source']);
        $retained = $this->report->run(1, '2026-03-29', '2026-03-29', 'order', 'retain', '', 'PM-101');
        self::assertSame('-14.00000000', $retained['currencies']['EUR']['totals']['profit']);
        self::assertSame('PM-101', $retained['currencies']['EUR']['rows'][0]['key']);
        $nextDay = $this->report->run(1, '2026-03-30', '2026-03-30', 'day', order: 'PM-101');
        self::assertSame('2026-03-30', $nextDay['currencies']['EUR']['rows'][0]['key']);
        self::assertSame('10.00000000', $nextDay['currencies']['EUR']['totals']['profit']);
    }

    public function testVariantCreditCurrencyAndUnresolvedCosts(): void
    {
        $order = $this->order('PM-102');
        $item = $this->item($order, 'STYLE', '55', 'configurable');
        $variant = $this->item($order, 'PM-L', '25', parent: $item);
        $id = $this->document($order, $item, 'INV-V', '100');
        $this->insert('sales_invoice_item', [
            'order_item_id' => $variant, 'parent_id' => $id, 'qty' => '5', 'base_cost' => '20'
        ]);
        $this->document($order, $this->item($order, 'PM-L', null), 'INV-M', '50');
        $usd = $this->order('PM-103', 'USD');
        $this->document($usd, $this->item($usd, 'PM-L', '8'), 'CM-U', '10', refund: true, currency: 'USD');
        $result = $this->report->run(1, '2026-03-29', '2026-03-29', sku: 'PM-L')['currencies'];
        self::assertSame(['EUR', 'USD'], array_keys($result));
        self::assertSame(2, $result['EUR']['totals']['lines']);
        self::assertSame('80.00000000', $result['EUR']['totals']['covered_profit']);
        self::assertSame('50.00', $result['EUR']['totals']['coverage']);
        self::assertSame('66.67', $result['EUR']['totals']['value_coverage']);
        self::assertNull($result['EUR']['totals']['profit']);
        self::assertNull($result['USD']['totals']['margin']);
        self::assertSame('-2.00000000', $result['USD']['totals']['profit']);
    }

    public function testAdminTemplateAndAccessResource(): void
    {
        $order = $this->order('PM-104');
        $this->document($order, $this->item($order, '<draft>&', '15'), 'INV-UI', '10');
        $om = ObjectManager::getInstance();
        self::assertTrue($om->get(Builder::class)->getAcl()->hasResource(Index::ADMIN_RESOURCE));
        $request = $om->get(RequestInterface::class);
        $params = $request->getParams();
        try {
            $request->setParams(['from' => '2026-03-29', 'to' => '2026-03-29', 'store_id' => '1', 'order' => 'PM-104']);
            $block = $om->get(LayoutInterface::class)->createBlock(Overview::class);
            $block->setTemplate('KramKit_ProfitMarginReports::report.phtml');
            $html = $block->toHtml();
            self::assertStringContainsString('&lt;draft&gt;&amp;', $html);
            self::assertStringNotContainsString('<draft>', $html);
            self::assertStringContainsString('kkpm-loss', $html);
            self::assertStringContainsString('-50.00%', $html);
            self::assertStringContainsString('group=line', $html);
            $request->setParam('group', 'line');
            $details = $block->toHtml();
            self::assertStringContainsString('INV-UI', $details);
            self::assertStringContainsString('Order item', $details);
            $request->setParam('sku', ['bad']);
            self::assertArrayHasKey('error', $block->screen());
        } finally {
            $request->clearParams()->setParams($params);
        }
    }

    public function testAdminAndCliShareExportContentAndRefuseMalformedFilters(): void
    {
        $order = $this->order('PM-106');
        $this->document($order, $this->item($order, '=5+7', '10'), 'INV-CSV', '8');
        $om = ObjectManager::getInstance();
        self::assertTrue($om->get(Builder::class)->getAcl()->hasResource(Export::ADMIN_RESOURCE));
        $request = $om->get(RequestInterface::class);
        $params = $request->getParams();
        try {
            $request->setParams([
                'from' => '2026-03-29', 'to' => '2026-03-29', 'store_id' => '1',
                'order' => 'PM-106', 'group' => 'line', 'returns' => 'reverse'
            ]);
            $controller = $om->create(Export::class);
            $response = $om->create(Http::class);
            $controller->execute()->renderResult($response);
            $report = $this->report->run(1, '2026-03-29', '2026-03-29', 'line', order: 'PM-106');
            self::assertSame($om->get(Csv::class)->render($report), $response->getBody());
            self::assertStringContainsString("'=5+7", $response->getBody());
            self::assertStringContainsString('-2.00000000', $response->getBody());
            self::assertStringContainsString('no-store', $response->getHeader('Cache-Control')->getFieldValue());
            self::assertStringContainsString('attachment', $response->getHeader('Content-Disposition')->getFieldValue());
            $request->setParam('sku', ['bad']);
            $invalid = $om->create(Http::class);
            $controller->execute()->renderResult($invalid);
            self::assertSame(400, $invalid->getStatusCode());
            self::assertStringNotContainsString('PM-106', $invalid->getBody());
        } finally {
            $request->clearParams()->setParams($params);
        }
    }

    public function testConfiguredStoreAccessUsesTheRealAdminSessionAndStore(): void
    {
        $order = $this->order('PM-SCOPE');
        $this->document($order, $this->item($order, 'PM-SCOPE-SKU', '10'), 'INV-SCOPE', '25');
        $manager = ObjectManager::getInstance();
        $auth = $manager->get(AuthSession::class);
        $actor = (int)$auth->getUser()->getId();
        $stores = $manager->get(StoreManagerInterface::class);
        self::assertGreaterThan(0, $actor);
        self::assertSame(1, (int)$stores->getStore(1)->getId());
        $allowedDeployment = $manager->create(DeploymentConfig::class, ['overrideData' => [
            StoreAccess::CONFIG_KEY => [$actor => [1]]
        ]]);
        $deniedDeployment = $manager->create(DeploymentConfig::class, ['overrideData' => [
            StoreAccess::CONFIG_KEY => [$actor => []]
        ]]);
        $allowed = new StoreAccess($allowedDeployment, $auth, $stores);
        $denied = new StoreAccess($deniedDeployment, $auth, $stores);
        self::assertSame([1], array_keys($allowed->stores()));
        self::assertSame(1, $allowed->requireStore('1'));
        self::assertSame([], $denied->stores());
        $request = $manager->get(RequestInterface::class);
        $parameters = $request->getParams();
        try {
            $request->clearParams()->setParams([
                'from' => '2026-03-29', 'to' => '2026-03-29', 'store_id' => '1',
                'order' => 'PM-SCOPE', 'group' => 'line', 'returns' => 'actual'
            ]);
            $allowedBlock = $manager->get(LayoutInterface::class)->createBlock(
                Overview::class,
                '',
                ['storeAccess' => $allowed]
            );
            $allowedScreen = $allowedBlock->screen();
            self::assertArrayNotHasKey('error', $allowedScreen);
            self::assertSame(1, $allowedScreen['data']['currencies']['EUR']['totals']['lines']);
            $deniedBlock = $manager->get(LayoutInterface::class)->createBlock(
                Overview::class,
                '',
                ['storeAccess' => $denied]
            );
            $deniedScreen = $deniedBlock->screen();
            self::assertArrayHasKey('error', $deniedScreen);
            self::assertArrayNotHasKey('data', $deniedScreen);
            self::assertSame([], $deniedScreen['stores']);
            $allowedResponse = $manager->create(Http::class);
            $manager->create(Export::class, ['storeAccess' => $allowed])->execute()->renderResult($allowedResponse);
            self::assertSame(200, $allowedResponse->getStatusCode());
            self::assertStringContainsString('INV-SCOPE', $allowedResponse->getBody());
            $deniedResponse = $manager->create(Http::class);
            $manager->create(Export::class, ['storeAccess' => $denied])->execute()->renderResult($deniedResponse);
            self::assertSame(403, $deniedResponse->getStatusCode());
            self::assertStringNotContainsString('INV-SCOPE', $deniedResponse->getBody());
            self::assertStringNotContainsString('PM-SCOPE-SKU', $deniedResponse->getBody());
        } finally {
            $request->clearParams()->setParams($parameters);
        }
    }

    public function testSourceLimitCannotReturnPartialResults(): void
    {
        $order = $this->order('PM-105');
        $item = $this->item($order, 'PM-LIMIT', '5');
        $document = $this->document($order, $item, 'INV-LIMIT', '10');
        $table = $this->resources->getTableName('sales_invoice_item', 'sales');
        $rows = array_fill(0, 1000, ['parent_id' => $document, 'order_item_id' => $item, 'qty' => 1]);
        for ($i = 0; $i < 10; ++$i) {
            $this->db->insertMultiple($table, $rows);
        }
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('10,000');
        $this->report->run(1, '2026-03-29', '2026-03-29', order: 'PM-105');
    }

    public function testCostMatchingPreviewAndAtomicRejection(): void
    {
        $order = $this->order('PM-C201');
        $item = $this->item($order, 'PM-C201-A', '10');
        $invoice = $this->document($order, $item, 'INV-C201', '30');
        $invoiceTable = $this->resources->getTableName('sales_invoice', 'sales');
        $this->db->update($invoiceTable, ['transaction_id' => 'TX-C201'], ['entity_id = ?' => $invoice]);
        $this->insert('sales_shipment', [
            'order_id' => $order, 'store_id' => 1, 'increment_id' => 'SHIP-C201', 'created_at' => $this->start
        ]);
        $ledger = ObjectManager::getInstance()->get(Ledger::class);
        $selectors = [
            ['document' => 'INV-C201'],
            ['order' => 'PM-C201'],
            ['transaction' => 'TX-C201'],
            ['shipment' => 'SHIP-C201'],
        ];
        $rows = [];
        foreach ($selectors as $index => $selector) {
            $rows[] = $this->costRow('C201-' . $index, $selector);
        }
        $preview = $ledger->process(1, $rows, false, 'cli');
        self::assertTrue($preview['valid']);
        self::assertFalse($preview['applied']);
        self::assertSame(['new', 'new', 'new', 'new'], array_column($preview['rows'], 'status'));
        self::assertSame([$invoice, $invoice, $invoice, $invoice], array_column($preview['rows'], 'document_id'));
        self::assertSame(0, $this->costCount('C201'));

        $this->document($order, $item, 'INV-C201-SPLIT', '20');
        $bad = [
            $rows[0],
            $this->costRow('C201-ambiguous', ['order' => 'PM-C201']),
            $this->costRow('C201-currency', ['document' => 'INV-C201', 'currency' => 'USD']),
        ];
        $result = $ledger->process(1, $bad, true, 'cli');
        self::assertFalse($result['valid']);
        self::assertFalse($result['applied']);
        self::assertSame(['new', 'rejected', 'rejected'], array_column($result['rows'], 'status'));
        self::assertSame(0, $this->costCount('C201'));
    }

    public function testCostRevisionsAndStaleAdminApproval(): void
    {
        $order = $this->order('PM-C202');
        $invoice = $this->document($order, $this->item($order, 'PM-C202-A', '10'), 'INV-C202', '30');
        $ledger = ObjectManager::getInstance()->get(Ledger::class);
        $row = $this->costRow('C202-main', ['document' => 'INV-C202']);
        $first = $ledger->process(1, [$row], true, 'cli');
        self::assertSame('new', $first['rows'][0]['status']);
        self::assertSame('duplicate', $ledger->process(1, [$row], true, 'cli')['rows'][0]['status']);

        $preview = $ledger->process(1, [$row], false, 'admin:1');
        $approval = $row + [
            'expected_id' => $preview['rows'][0]['document_id'],
            'expected_revision' => $preview['rows'][0]['current_revision'],
        ];
        self::assertSame($invoice, $approval['expected_id']);
        $revision = array_replace($row, ['revision' => '2', 'amount' => '7']);
        self::assertSame('revision', $ledger->process(1, [$revision], true, 'cli')['rows'][0]['status']);
        $staleApproval = $ledger->process(1, [$approval], true, 'admin:1');
        self::assertFalse($staleApproval['valid']);
        self::assertFalse($staleApproval['applied']);
        self::assertSame('rejected', $staleApproval['rows'][0]['status']);
        self::assertSame('stale', $ledger->process(1, [$row], true, 'cli')['rows'][0]['status']);
        $void = array_replace($revision, ['revision' => '3', 'amount' => '0', 'action' => 'void']);
        self::assertSame('revision', $ledger->process(1, [$void], true, 'cli')['rows'][0]['status']);
        self::assertSame('duplicate', $ledger->process(1, [$void], true, 'cli')['rows'][0]['status']);
        self::assertFalse($ledger->process(1, [$row, $void], true, 'cli')['applied']);
        $conflict = ['amount' => '12', 'action' => 'post'] + $void;
        self::assertFalse($ledger->process(1, [$conflict], true, 'cli')['applied']);
        $move = ['revision' => '4', 'category' => 'payment'] + $row;
        self::assertFalse($ledger->process(1, [$move], true, 'cli')['applied']);
        self::assertSame(3, $this->costCount('C202'));
    }

    public function testActualRecoveryAndCostAllocationBeforeSkuFilter(): void
    {
        $order = $this->order('PM-C203');
        $itemA = $this->item($order, 'PM-C203-A', '10');
        $itemB = $this->item($order, 'PM-C203-B', '20');
        $invoice = $this->document($order, $itemA, 'INV-C203', '60', '2');
        $this->insert('sales_invoice_item', [
            'parent_id' => $invoice, 'order_item_id' => $itemB, 'qty' => 1, 'base_row_total' => 40,
            'base_discount_amount' => 0, 'base_discount_tax_compensation_amount' => 0,
        ]);
        $this->db->update(
            $this->resources->getTableName('sales_invoice', 'sales'),
            ['base_subtotal' => 100],
            ['entity_id = ?' => $invoice]
        );
        $credit = $this->document($order, $itemA, 'CM-C203', '30', '2', refund: true);
        $creditLine = (int)$this->db->fetchOne(
            $this->db->select()->from($this->resources->getTableName('sales_creditmemo_item', 'sales'), 'entity_id')
                ->where('parent_id = ?', $credit)
        );
        $ledger = ObjectManager::getInstance()->get(Ledger::class);
        $read = fn (string $sku = '') => $this->report->run(
            1, '2026-03-29', '2026-03-29', 'line', 'actual', $sku, 'PM-C203'
        )['currencies']['EUR'];
        self::assertNull($read()['totals']['profit']);
        $rows = [
            $this->costRow('C203-shipping', ['document' => 'INV-C203', 'category' => 'shipping', 'amount' => '10']),
            $this->costRow('C203-payment', ['document' => 'INV-C203', 'category' => 'payment', 'amount' => '2']),
            $this->costRow('C203-ads', ['document' => 'INV-C203', 'category' => 'advertising', 'amount' => '4']),
            $this->costRow('C203-cmpay', [
                'type' => 'creditmemo', 'document' => 'CM-C203', 'category' => 'payment', 'amount' => '1',
            ]),
            $this->costRow('C203-returns', [
                'type' => 'creditmemo', 'document' => 'CM-C203', 'category' => 'returns', 'amount' => '3',
            ]),
        ];
        self::assertTrue($ledger->process(1, $rows, true, 'cli')['valid']);
        self::assertNull($read()['totals']['profit']);
        $recovery = $this->costRow('C203-recovery', [
            'type' => 'creditmemo', 'document' => 'CM-C203', 'category' => 'recovery',
            'amount' => '1', 'line' => (string)$creditLine,
        ]);
        $excess = ['amount' => '2.0001'] + $recovery;
        self::assertFalse($ledger->process(1, [$excess], true, 'cli')['valid']);
        self::assertTrue($ledger->process(1, [$recovery], true, 'cli')['valid']);
        $secondSource = ['reference' => 'C203-conflict'] + $recovery;
        self::assertFalse($ledger->process(1, [$secondSource], true, 'cli')['valid']);
        $all = $read();
        self::assertSame('40.00000000', $all['totals']['profit']);
        self::assertSame('10.0000', $all['totals']['shipping_cost']);
        self::assertSame('3.0000', $all['totals']['payment_cost']);
        self::assertSame('3.0000', $all['totals']['returns_cost']);
        self::assertSame('4.0000', $all['totals']['advertising_cost']);
        self::assertSame('24.00000000', $all['totals']['after_fulfillment']);
        self::assertSame('20.00000000', $all['totals']['contribution']);
        $filtered = $read('PM-C203-A');
        $bySku = $this->report->run(1, '2026-03-29', '2026-03-29', 'line', 'actual', 'PM-C203-A');
        self::assertSame($filtered, $bySku['currencies']['EUR']);
        self::assertSame([], $this->report->run(1, '2026-03-29', '2026-03-29', sku: 'pm-c203-a')['currencies']);
        $invoiceRows = array_values(array_filter($filtered['rows'], static fn (array $row): bool => $row['kind'] === 'invoice'));
        self::assertCount(1, $invoiceRows);
        self::assertSame('6.0000', $invoiceRows[0]['shipping_cost']);
        self::assertSame('1.2000', $invoiceRows[0]['payment_cost']);
        self::assertSame('2.4000', $invoiceRows[0]['advertising_cost']);
        self::assertIsArray($invoiceRows[0]['cost_events']);
        self::assertNotEmpty($invoiceRows[0]['cost_events']);
    }

    public function testShippingOnlyRefundAndRevisionAuditInReports(): void
    {
        $order = $this->order('PM-C204');
        $this->insert('sales_creditmemo', [
            'order_id' => $order, 'store_id' => 1, 'increment_id' => 'CM-C204', 'base_currency_code' => 'EUR',
            'base_subtotal' => 0, 'created_at' => $this->start, 'state' => 2, 'base_shipping_amount' => 8,
            'base_discount_amount' => '-2', 'base_shipping_discount_tax_compensation_amnt' => '0.4',
            'base_adjustment_positive' => 3, 'base_adjustment_negative' => 1
        ]);
        $ledger = ObjectManager::getInstance()->get(Ledger::class);
        $target = ['document' => 'CM-C204', 'type' => 'creditmemo', 'date' => '2026-05-02'];
        $return = $this->costRow('C204-return', $target + ['category' => 'returns', 'amount' => '4']);
        $payment = $this->costRow('C204-<fee>', $target + ['category' => 'payment', 'amount' => '-0.5']);
        $report = fn () => $this->report->run(1, '2026-03-29', '2026-03-29', 'line', 'actual', '', 'PM-C204');
        self::assertTrue($ledger->process(1, [$return, $payment], true, 'cli')['applied']);
        $totals = $report()['currencies']['EUR']['totals'];
        self::assertSame('0.00000000', $totals['profit']);
        self::assertSame('-6.4000', $totals['shipping_income']);
        self::assertSame('-2.0000', $totals['adjustments']);
        self::assertSame('-11.90000000', $totals['contribution']);
        $second = ['revision' => '2', 'amount' => '0'] + $return;
        $preview = $ledger->process(1, [$second], false, 'admin:7')['rows'][0];
        self::assertSame('4.0000', $preview['previous_amount']);
        self::assertTrue($ledger->process(1, [$second + [
            'expected_id' => $preview['document_id'], 'expected_revision' => $preview['current_revision']
        ]], true, 'admin:7')['applied']);
        $updated = $report();
        $row = $updated['currencies']['EUR']['rows'][0];
        self::assertSame(0, $row['row_id']);
        self::assertSame('-7.90000000', $row['contribution']);
        self::assertSame(['admin:7', 'cli', 'cli'], array_column($row['cost_events'], 'actor'));
        self::assertSame([true, true, false], array_column($row['cost_events'], 'active'));
        $csv = ObjectManager::getInstance()->get(Csv::class)->render($updated);
        self::assertStringContainsString('C204-<fee>', $csv);
        self::assertStringContainsString('admin:7', $csv);
        $void = ['revision' => '3', 'action' => 'void'] + $second;
        self::assertTrue($ledger->process(1, [$void], true, 'cli')['applied']);
        $result = $report()['currencies']['EUR'];
        self::assertNull($result['totals']['contribution']);
        self::assertSame('returns', $result['totals']['missing_costs']);
        self::assertCount(4, $result['rows'][0]['cost_events']);
    }

    public function testAdminCsvPreviewBindsAnOperatorStoreAndOneUseToken(): void
    {
        $order = $this->order('PM-C205');
        $this->document($order, $this->item($order, 'PM-C205-A', '10'), 'INV-C205', '40');
        $om = ObjectManager::getInstance();
        $auth = $om->get(AuthSession::class);
        $oldUser = $auth->getUser();
        $request = $om->get(RequestInterface::class);
        $oldPost = $request->getPostValue();
        $originalParams = $request->getParams();
        $state = $om->get(PreviewState::class);
        $operator = $om->create(User::class)->setId(153);
        $row = $this->costRow('C205-<fee>', ['document' => 'INV-C205', 'category' => 'payment', 'amount' => '3']);
        $csv = implode(',', Input::COLUMNS) . "\n" . implode(',', $row);
        try {
            $auth->setUser($operator);
            $request->setPostValue(['mode' => 'csv', 'store_id' => '1', 'csv' => $csv]);
            $om->create(Preview::class)->execute();
            $pending = $state->read(153);
            self::assertTrue($pending['result']['valid']);
            self::assertSame(0, $this->costCount('C205'));
            // The preview controller redirects to a new GET without the POST's store filter.
            $request->setPostValue([])->clearParams();
            $block = $om->get(LayoutInterface::class)->createBlock(Costs::class);
            $block->setTemplate('KramKit_ProfitMarginReports::costs.phtml');
            self::assertStringContainsString('C205-&lt;fee&gt;', $block->toHtml());
            $token = $pending['token'];
            foreach ([['1', 'invalid'], ['2', $token]] as [$store, $testToken]) {
                $request->setPostValue(['store_id' => $store, 'token' => $testToken]);
                $om->create(Apply::class)->execute();
                self::assertSame(0, $this->costCount('C205'));
            }
            $request->setPostValue(['mode' => 'edit', 'token' => $token]);
            $om->create(Preview::class)->execute();
            self::assertSame('', $state->read(153)['token']);
            $request->setPostValue(['mode' => 'single', 'store_id' => '1', 'entry' => $row]);
            $om->create(Preview::class)->execute();
            $token = $state->read(153)['token'];
            $request->setPostValue(['store_id' => '1', 'token' => $token, 'entry' => ['amount' => '999']]);
            $om->create(Apply::class)->execute();
            self::assertSame([], $state->read(153));
            $om->create(Apply::class)->execute();
            self::assertSame(1, $this->costCount('C205'));
            $data = $this->report->run(1, '2026-03-29', '2026-03-29', 'line', order: 'PM-C205');
            $line = $data['currencies']['EUR']['rows'][0];
            self::assertSame('3.0000', $line['payment_cost']);
            self::assertSame('admin:153', $line['cost_events'][0]['actor']);
            $state->save($pending);
            self::assertSame([], $state->read(154));
            self::assertSame([], $state->read(153));
        } finally {
            $state->clear();
            $request->setPostValue($oldPost)->clearParams()->setParams($originalParams);
            $auth->setUser($oldUser);
        }
    }

    private function costRow(string $reference, array $changes): array
    {
        return array_replace([
            'type' => 'invoice', 'document' => '', 'order' => '', 'shipment' => '', 'transaction' => '',
            'category' => 'shipping', 'amount' => '5', 'currency' => 'EUR', 'source' => 'integration',
            'reference' => $reference, 'revision' => '1', 'allocation' => 'sales', 'line' => '',
            'date' => '2026-03-29', 'action' => 'post',
        ], $changes);
    }

    private function costCount(string $prefix): int
    {
        return (int)$this->db->fetchOne(
            $this->db->select()->from($this->resources->getTableName('kramkit_profit_cost', 'sales'), 'COUNT(*)')
                ->where('source = ?', 'integration')->where('reference LIKE ?', $prefix . '%')
        );
    }

    private function order(string $number, string $currency = 'EUR'): int
    {
        return $this->insert('sales_order', ['store_id' => 1, 'increment_id' => $number, 'base_currency_code' => $currency]);
    }

    private function item(int $order, string $sku, ?string $cost, string $type = 'simple', ?int $parent = null): int
    {
        return $this->insert('sales_order_item', [
            'order_id' => $order, 'sku' => $sku, 'product_type' => $type, 'base_cost' => $cost, 'parent_item_id' => $parent
        ]);
    }

    private function document(
        int $order,
        int $item,
        string $number,
        string $subtotal,
        string $qty = '1',
        string $discount = '0',
        string $compensation = '0',
        bool $refund = false,
        int $state = 2,
        ?string $created = null,
        string $currency = 'EUR',
        int $store = 1
    ): int {
        $table = $refund ? 'sales_creditmemo' : 'sales_invoice';
        $id = $this->insert($table, [
            'order_id' => $order, 'store_id' => $store, 'increment_id' => $number, 'base_currency_code' => $currency,
            'base_subtotal' => $subtotal, 'created_at' => $created ?? $this->start, 'state' => $state
        ]);
        $this->insert($table . '_item', [
            'parent_id' => $id, 'order_item_id' => $item, 'qty' => $qty, 'base_row_total' => $subtotal,
            'base_discount_amount' => $discount, 'base_discount_tax_compensation_amount' => $compensation
        ]);
        return $id;
    }

    private function insert(string $table, array $row): int
    {
        $name = $this->resources->getTableName($table, 'sales');
        $this->db->insert($name, $row);
        return (int)$this->db->lastInsertId($name);
    }
}
