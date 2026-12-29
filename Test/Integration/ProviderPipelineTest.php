<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProfitMarginReports\Block\Adminhtml\Sync as SyncBlock;
use KramKit\ProfitMarginReports\Console\Command\CheckApiCommand;
use KramKit\ProfitMarginReports\Console\Command\SyncCommand;
use KramKit\ProfitMarginReports\Console\LocalCsv;
use KramKit\ProfitMarginReports\Cron\Sync;
use KramKit\ProfitMarginReports\Model\Report;
use KramKit\ProfitMarginReports\Model\Sync\Feed;
use KramKit\ProfitMarginReports\Model\Sync\Http;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Provider;
use KramKit\ProfitMarginReports\Model\Sync\Runner;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

#[AppArea('adminhtml')]
#[DbIsolation]
class ProviderPipelineTest extends TestCase
{
    use AdminUser;

    private const DAY = '2026-08-12';
    private const CREATED = self::DAY . 'T12:00:00Z';

    public function testAutomaticCostsAcrossAllSixConnectors(): void
    {
        $om = ObjectManager::getInstance();
        $this->invoice('A', '100', 'pi_first');
        $this->invoice('B', '60', 'CAPTUREB');
        $responses = array_map(
            static fn (array $data) => new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR)),
            [...$this->responses(), ...$this->responses()]
        );
        $stack = HandlerStack::create(new MockHandler($responses));
        $history = [];
        $stack->push(Middleware::history($history));
        $http = new Http(new Client(['handler' => $stack]));
        $feed = new Feed([
            'stripe' => new Provider\Stripe($http), 'paypal' => new Provider\PayPal($http),
            'shippo' => new Provider\Shippo($http), 'easypost' => new Provider\EasyPost($http),
            'google_ads' => new Provider\GoogleAds($http), 'meta_ads' => new Provider\MetaAds($http)
        ]);
        $settings = $this->settings();
        $runner = $om->create(Runner::class, ['settings' => $settings, 'feed' => $feed]);
        $journal = $om->get(Journal::class);
        $this->checkSources($runner, $journal);
        self::assertCount(9, $history);
        $history = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $logger->expects(self::never())->method('warning');
        $worker = new Sync($settings, $journal, $runner, $logger);
        $worker->execute();
        self::assertCount(9, $history);
        foreach (Settings::PROVIDERS as $provider) {
            $result = $journal->status(1, $provider, self::DAY);
            self::assertSame('complete', $result['days'][0]['state']);
            self::assertCount(1, $result['events']);
            self::assertSame('0.000000', $result['days'][0]['totals']['USD']['variance']);
        }
        $worker->execute();
        self::assertCount(9, $history, 'The current checkpoints must skip repeated hourly runs.');
        $report = $om->get(Report::class)->run(1, self::DAY, self::DAY, 'line', 'actual')['currencies']['USD'];
        $total = $report['totals'];
        self::assertSame('120.00000000', $total['profit']);
        self::assertSame('9.5000', $total['shipping_cost']);
        self::assertSame('4.0000', $total['payment_cost']);
        self::assertSame('12.0000', $total['advertising_cost']);
        self::assertSame('94.50000000', $total['contribution']);
        self::assertSame('59.06', $total['contribution_margin']);
        self::assertCount(4, $report['rows'][0]['cost_events']);
        self::assertCount(4, $report['rows'][1]['cost_events']);
        $command = new CommandTester(new SyncCommand($runner, $journal));
        self::assertSame(0, $command->execute([
            '--store' => '1', '--provider' => 'meta_ads', '--day' => self::DAY, '--status' => true
        ]));
        self::assertStringContainsString('22:' . self::DAY, $command->getDisplay());
        self::assertStringNotContainsString('sample-credential', $command->getDisplay());
        $request = $om->get(RequestInterface::class);
        $params = $request->getParams();
        try {
            $request->setParams(['store_id' => '1', 'provider' => 'google_ads', 'day' => self::DAY]);
            $block = $om->get(LayoutInterface::class)->createBlock(SyncBlock::class);
            $block->setTemplate('KramKit_ProfitMarginReports::sync.phtml');
            $html = $block->toHtml();
            self::assertStringContainsString('11:' . self::DAY, $html);
            self::assertStringContainsString('PM-INVOICE-A', $html);
            self::assertStringContainsString('PM-INVOICE-B', $html);
            self::assertStringContainsString('5.0000', $html);
            self::assertStringNotContainsString('sample-credential', $html);
        } finally {
            $request->clearParams()->setParams($params);
        }
        self::assertCount(9, $history, 'Inspection must not make network calls.');
    }

    private function checkSources(Runner $runner, Journal $journal): void
    {
        $om = ObjectManager::getInstance();
        $expected = [
            'easypost' => '6.50,shp_first', 'shippo' => '3,' . str_repeat('2', 32),
            'stripe' => '2.50,txn_first', 'paypal' => '1.50,CAPTUREB',
            'google_ads' => '8,11:' . self::DAY, 'meta_ads' => '4,22:' . self::DAY
        ];
        self::assertSame(Settings::PROVIDERS, array_keys($expected));
        foreach ($expected as $provider => $values) {
            $before = $journal->status(1, $provider, self::DAY);
            $files = $this->createStub(LocalCsv::class);
            $files->method('read')->willReturn("day,currency,amount,external_id\n" . self::DAY . ',USD,' . $values);
            $check = $om->create(CheckApiCommand::class, ['files' => $files, 'runner' => $runner]);
            $command = new CommandTester($check);
            $code = $command->execute(['--store' => '1', '--provider' => $provider, '--file' => 'statement.csv']);
            self::assertSame(0, $code, $command->getDisplay());
            $result = json_decode($command->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
            self::assertSame(1, $result['matched_count']);
            self::assertSame('matched', $result['state']);
            self::assertSame($before, $journal->status(1, $provider, self::DAY));
        }
    }

    private function settings(): Settings
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $profiles = [
            'stripe' => ['api_key' => 'rk_live_synthetic'],
            'paypal' => ['client_id' => 'local', 'client_secret' => 'sample-credential'],
            'easypost' => ['api_key' => 'sample-credential'],
            'shippo' => ['api_key' => 'sample-credential'],
            'google_ads' => [
                'client_id' => 'local', 'client_secret' => 'sample-credential',
                'developer_token' => 'sample-credential', 'refresh_token' => 'sample-credential'
            ],
            'meta_ads' => ['access_token' => 'sample-credential']
        ];
        foreach ($profiles as $provider => $options) {
            $profiles[$provider] = $options + [
                'enabled' => true, 'automatic' => true, 'start_date' => self::DAY, 'account_id' => '101',
                'account_timezone' => 'UTC', 'ad_rule' => 'store'
            ];
        }
        $deployment->method('getConfigData')->willReturn([1 => $profiles]);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturn('UTC');
        $settings = $this->getMockBuilder(Settings::class)->onlyMethods(['lastDay'])->setConstructorArgs([
            $deployment, ObjectManager::getInstance()->get(StoreManagerInterface::class), $scope
        ])->getMock();
        $settings->expects(self::exactly(24))->method('lastDay')->willReturn(self::DAY);
        return $settings;
    }

    private function responses(): array
    {
        $shipment = str_repeat('1', 32);
        return [
            ['has_more' => false, 'shipments' => [[
                'id' => 'shp_first', 'mode' => 'production', 'created_at' => self::CREATED,
                'reference' => 'invoice:PM-INVOICE-A', 'is_return' => false,
                'fees' => [['type' => 'PostageFee', 'amount' => '6.50000', 'charged' => true, 'refunded' => false]]
            ]]],
            ['next' => null, 'results' => [[
                'object_id' => str_repeat('2', 32), 'object_created' => self::CREATED, 'test' => false,
                'metadata' => 'order:PM-ORDER-B', 'status' => 'SUCCESS',
                'rate' => ['amount' => '3', 'currency' => 'USD', 'object_id' => str_repeat('3', 32), 'shipment' => $shipment]
            ]]],
            ['object_id' => $shipment, 'extra' => ['is_return' => false]],
            ['has_more' => false, 'data' => [[
                'id' => 'txn_first', 'type' => 'charge', 'status' => 'available', 'fee' => 250,
                'currency' => 'usd', 'created' => strtotime(self::CREATED),
                'source' => ['id' => 'ch_first', 'payment_intent' => 'pi_first', 'status' => 'succeeded']
            ]]],
            ['access_token' => 'sample-credential'],
            ['page' => 1, 'total_items' => 1, 'total_pages' => 1, 'transaction_details' => [['transaction_info' => [
                'transaction_id' => 'CAPTUREB', 'transaction_event_code' => 'T0006', 'transaction_status' => 'S',
                'transaction_amount' => ['value' => '60.00'], 'transaction_initiation_date' => self::CREATED,
                'fee_amount' => ['value' => '-1.50', 'currency_code' => 'USD']
            ]]]],
            ['access_token' => 'sample-credential'],
            ['results' => [[
                'customer' => ['id' => '101', 'currencyCode' => 'USD'], 'campaign' => ['id' => '11'],
                'segments' => ['date' => self::DAY], 'metrics' => ['costMicros' => '8000000']
            ]]],
            ['data' => [[
                'campaign_id' => '22', 'account_id' => '101', 'account_currency' => 'USD', 'spend' => '4.00',
                'date_start' => self::DAY, 'date_stop' => self::DAY
            ]]]
        ];
    }

    private function invoice(string $suffix, string $amount, string $transaction): void
    {
        $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
        $db = $resource->getConnection('sales');
        self::assertGreaterThan(0, $db->getTransactionLevel());
        $insert = static function (string $name, array $values) use ($resource, $db): int {
            $table = $resource->getTableName($name, 'sales');
            $db->insert($table, $values);
            return (int)$db->lastInsertId($table);
        };
        $base = ['store_id' => 1, 'base_currency_code' => 'USD'];
        $order = $insert('sales_order', $base + ['increment_id' => 'PM-ORDER-' . $suffix]);
        $item = $insert('sales_order_item', [
            'order_id' => $order, 'sku' => 'PM-ITEM-' . $suffix, 'base_cost' => '20', 'product_type' => 'simple'
        ]);
        $invoice = $insert('sales_invoice', $base + [
            'order_id' => $order, 'increment_id' => 'PM-INVOICE-' . $suffix, 'transaction_id' => $transaction,
            'state' => 2, 'base_subtotal' => $amount, 'created_at' => self::DAY . ' 12:00:00'
        ]);
        $insert('sales_invoice_item', [
            'parent_id' => $invoice, 'order_item_id' => $item, 'qty' => 1, 'base_row_total' => $amount
        ]);
    }
}
