<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use KramKit\ProfitMarginReports\Model\Sync\Feed;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\ProviderInterface;
use KramKit\ProfitMarginReports\Model\Sync\Runner;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[AppArea('adminhtml')]
#[DbIsolation]
class SyncTest extends TestCase
{
    use AdminUser;

    private const DAY = '2026-06-10';
    private const START = '2026-06-10 00:00:00';
    private const END = '2026-06-11 00:00:00';

    private ResourceConnection $resources;
    private AdapterInterface $db;

    protected function setUp(): void
    {
        $this->resources = ObjectManager::getInstance()->get(ResourceConnection::class);
        $this->db = $this->resources->getConnection('sales');
        self::assertGreaterThan(0, $this->db->getTransactionLevel(), 'Requires a rollback-only fixture.');
    }

    public function testPaymentPreviewMatchingReplayCorrectionAndFailure(): void
    {
        [$first] = $this->invoice('PM-API-P1', 'PM-API-I1', '100', 'PM-API-T1');
        [$second] = $this->invoice('PM-API-P2', 'PM-API-I2', '100', 'PM-API-T2');
        [$manual] = $this->invoice('PM-API-P3', 'PM-API-I3', '100', 'PM-API-T3');
        $this->invoice('PM-API-NEXT', 'PM-API-INEXT', '100', 'PM-API-TNEXT', self::END);
        $ledger = ObjectManager::getInstance()->get(Ledger::class);
        $manualResult = $ledger->process(1, [[
            'type' => 'invoice', 'document' => 'PM-API-I3', 'category' => 'payment',
            'amount' => '5', 'currency' => 'EUR', 'source' => 'integration',
            'reference' => 'PM-API-MANUAL', 'date' => self::DAY
        ]], true, 'cli');
        self::assertTrue($manualResult['valid']);

        $events = [
            $this->event('PM-API-E1', 'payment', '2.35', ['transactions' => ['PM-API-T1']]),
            $this->event('PM-API-E2', 'payment', '3.10', ['transactions' => ['PM-API-LATER']]),
            $this->event('PM-API-E3', 'payment', '1.00', ['transactions' => ['PM-API-T3']])
        ];
        $config = $this->config();
        $fail = false;
        $runner = $this->runner('stripe', $events, $config, $fail);
        $journal = ObjectManager::getInstance()->get(Journal::class);
        $preview = $runner->run(1, 'stripe', self::DAY);
        self::assertFalse($preview['applied']);
        self::assertSame('review', $preview['state']);
        self::assertSame(2, $preview['held_count']);
        self::assertSame([], $journal->status(1, 'stripe', self::DAY)['days']);
        self::assertSame(0, $this->costCount('api.stripe'));
        self::assertArrayHasKey($first, $preview['events'][0]['targets']);
        self::assertNotSame('', $preview['events'][1]['reason']);
        self::assertNotSame('', $preview['events'][2]['reason']);

        $applied = $runner->run(1, 'stripe', self::DAY, true);
        self::assertSame(2, $applied['held_count']);
        self::assertSame(1, $this->costCount('api.stripe'));
        $status = $journal->status(1, 'stripe', self::DAY);
        self::assertSame('review', $status['days'][0]['state']);
        self::assertSame(2, (int)$status['days'][0]['held_count']);
        self::assertSame('6.450000', $status['days'][0]['totals']['EUR']['observed']);
        self::assertSame('2.3500', $status['days'][0]['totals']['EUR']['posted']);
        self::assertCount(3, $status['events']);

        $this->db->update($this->table('sales_invoice'), ['transaction_id' => 'PM-API-LATER'], ['entity_id = ?' => $second]);
        $events[0]['amount'] = '2.50';
        $resolved = $runner->run(1, 'stripe', self::DAY, true);
        self::assertSame(1, $resolved['held_count']);
        self::assertArrayHasKey($second, $resolved['events'][1]['targets']);
        self::assertSame(3, $this->costCount('api.stripe'));
        $runner->run(1, 'stripe', self::DAY, true);
        self::assertSame(3, $this->costCount('api.stripe'));
        self::assertSame('5.6000', $journal->status(1, 'stripe', self::DAY)['days'][0]['totals']['EUR']['posted']);

        $fail = true;
        try {
            $runner->run(1, 'stripe', self::DAY, true);
            self::fail('A failed provider must reject the day.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('No partial day', $error->getMessage());
        }
        self::assertSame(3, $this->costCount('api.stripe'));
        $status = $journal->status(1, 'stripe', self::DAY);
        self::assertSame('failed', $status['days'][0]['state']);
        self::assertSame('5.6000', $status['days'][0]['totals']['EUR']['posted']);
        self::assertCount(3, $status['events']);
    }

    public function testMigrateLegacySourceWithoutAllowingManualChangesToProviderEvidence(): void
    {
        [$invoice] = $this->invoice('PM-OLD-O', 'PM-OLD-I', '20', 'PM-OLD-T');
        $ledger = ObjectManager::getInstance()->get(Ledger::class);
        $legacy = [
            'type' => 'invoice', 'document' => 'PM-OLD-I', 'category' => 'payment',
            'amount' => '4', 'currency' => 'EUR', 'source' => 'legacy',
            'reference' => 'PM-OLD-COST', 'date' => self::DAY
        ];
        self::assertTrue($ledger->process(1, [$legacy], true, 'cli')['valid']);
        // This source was permitted in the manual-only release.
        $legacy['source'] = 'api.paypal';
        $this->db->update($this->table('kramkit_profit_cost'), [
            'source' => $legacy['source'],
            'event_key' => hash('sha256', $legacy['source'] . "\0" . $legacy['reference'])
        ], ['document_id = ?' => $invoice, 'source = ?' => 'legacy']);
        self::assertFalse($ledger->process(1, [$legacy], false, 'cli')['valid']);
        $events = [$this->event('txn_old', 'payment', '3', ['transactions' => ['PM-OLD-T']])];
        $config = $this->config();
        $fail = false;
        $runner = $this->runner('paypal', $events, $config, $fail);
        self::assertSame(1, $runner->run(1, 'paypal', self::DAY, true)['held_count']);
        $void = ['action' => 'void', 'amount' => '0', 'revision' => '2'] + $legacy;
        self::assertTrue($ledger->process(1, [$void], true, 'cli')['valid']);
        self::assertSame(0, $runner->run(1, 'paypal', self::DAY, true)['held_count']);
        $void['reference'] = 'txn_old#' . $invoice;
        self::assertFalse($ledger->process(1, [$void], true, 'cli')['valid']);
        $legacy['source'] = 'another-import';
        self::assertFalse($ledger->process(1, [$legacy], true, 'cli')['valid']);
        $events = [];
        $missing = $runner->run(1, 'paypal', self::DAY, true);
        self::assertSame(1, $missing['held_count']);
        self::assertSame('3.0000', $missing['totals']['EUR']['posted']);
        self::assertSame('0.000000', $missing['totals']['EUR']['variance']);
        self::assertStringContainsString('Missing on refresh', $missing['events'][0]['reason']);
        self::assertSame(3, $this->costCount('api.paypal'));
    }

    public function testTrackingMatchesOnlyTheLinkedShipment(): void
    {
        [$invoice, $order] = $this->invoice('PM-API-S1', 'PM-API-SI1', '80', 'PM-API-ST1');
        $this->invoice('PM-API-S2', 'PM-API-SI2', '80', 'PM-API-ST2');
        $shipment = $this->insert('sales_shipment', [
            'order_id' => $order, 'store_id' => 1, 'increment_id' => 'PM-API-SHIP', 'created_at' => self::START
        ]);
        $this->insert('sales_shipment_track', [
            'parent_id' => $shipment, 'order_id' => $order, 'track_number' => 'PM-API-TRACK'
        ]);
        $events = [
            $this->event('PM-API-SHIP-E', 'shipping', '4.25', ['tracking' => 'PM-API-TRACK']),
            $this->event('PM-API-SHIP-MISSING', 'shipping', '2.00', ['tracking' => 'PM-API-UNKNOWN'])
        ];
        $config = $this->config();
        $fail = false;
        $result = $this->runner('shippo', $events, $config, $fail)->run(1, 'shippo', self::DAY, true);
        self::assertSame(1, $result['held_count']);
        self::assertArrayHasKey($invoice, $result['events'][0]['targets']);
        self::assertSame([], $result['events'][1]['targets']);
        self::assertSame(1, $this->costCount('api.shippo'));
    }

    public function testStoreDayAdvertisingReallocationVoidsRetiredShares(): void
    {
        [$first, $order] = $this->invoice('PM-API-A1', 'PM-API-AI1', '100', 'PM-API-AT1', self::START);
        [$second] = $this->invoice('PM-API-A2', 'PM-API-AI2', '100', 'PM-API-AT2', self::START);
        $this->db->update($this->table('sales_order'), ['coupon_code' => 'PM-API-COUPON'], ['entity_id = ?' => $order]);
        $this->invoice('PM-API-A3', 'PM-API-AI3', '100', 'PM-API-AT3', self::END);
        $events = [$this->event('PM-API-AD', 'advertising', '1.0001', ['campaign' => 'PM-API-CAMPAIGN'])];
        $config = $this->config();
        $config['ad_rule'] = 'store';
        $fail = false;
        $runner = $this->runner('google_ads', $events, $config, $fail);
        $preview = $runner->run(1, 'google_ads', self::DAY);
        self::assertSame(0, $this->costCount('api.google_ads'));
        $targets = $preview['events'][0]['targets'];
        self::assertCount(2, $targets);
        self::assertSame('1.0001', bcadd($targets[$first]['amount'], $targets[$second]['amount'], 4));
        self::assertSame('0.5001', $targets[$first]['amount']);
        self::assertSame('0.5000', $targets[$second]['amount']);
        $runner->run(1, 'google_ads', self::DAY, true);
        self::assertSame(2, $this->costCount('api.google_ads'));

        $config['campaigns']['PM-API-CAMPAIGN'] = 'coupon:PM-API-COUPON';
        $changed = $runner->run(1, 'google_ads', self::DAY, true);
        self::assertSame([$first], array_keys($changed['events'][0]['targets']));
        self::assertSame('1.0001', $changed['events'][0]['targets'][$first]['amount']);
        self::assertSame(4, $this->costCount('api.google_ads'));
        $last = $this->db->fetchRow($this->db->select()->from($this->table('kramkit_profit_cost'))
            ->where('source = ?', 'api.google_ads')->where('document_id = ?', $second)->order('revision DESC')->limit(1));
        self::assertSame('void', $last['action']);
        self::assertSame('0.0000', $last['amount']);
        $runner->run(1, 'google_ads', self::DAY, true);
        self::assertSame(4, $this->costCount('api.google_ads'));
        $status = ObjectManager::getInstance()->get(Journal::class)->status(1, 'google_ads', self::DAY);
        self::assertSame('complete', $status['days'][0]['state']);
        self::assertSame('1.0001', $status['days'][0]['totals']['EUR']['posted']);
    }

    private function runner(string $name, array &$events, array &$config, bool &$fail): Runner
    {
        $provider = $this->createStub(ProviderInterface::class);
        $provider->method('fetch')->willReturnCallback(static function () use (&$events, &$fail): array {
            if ($fail) {
                throw new RuntimeException('Synthetic transport failure');
            }
            return $events;
        });
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(static function () use (&$config): array {
            return $config;
        });
        $settings->method('lastDay')->willReturn('2026-06-30');
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $locks->method('unlock')->willReturn(true);
        return ObjectManager::getInstance()->create(Runner::class, [
            'settings' => $settings, 'feed' => new Feed([$name => $provider]), 'locks' => $locks
        ]);
    }

    private function config(): array
    {
        return [
            'account_id' => '101', 'timezone' => 'UTC', 'matches' => [],
            'campaigns' => [], 'ad_rule' => 'hold', 'allocation' => 'sales'
        ];
    }

    private function event(string $id, string $category, string $amount, array $extra): array
    {
        return $extra + [
            'id' => $id, 'date' => self::DAY, 'amount' => $amount,
            'currency' => 'EUR', 'type' => 'invoice', 'category' => $category
        ];
    }

    private function invoice(
        string $orderNumber,
        string $number,
        string $amount,
        string $transaction,
        string $created = '2026-06-01 11:00:00'
    ): array {
        $order = $this->insert('sales_order', [
            'store_id' => 1, 'increment_id' => $orderNumber, 'base_currency_code' => 'EUR'
        ]);
        $item = $this->insert('sales_order_item', [
            'order_id' => $order, 'sku' => $orderNumber, 'product_type' => 'simple', 'base_cost' => 10
        ]);
        $invoice = $this->insert('sales_invoice', [
            'order_id' => $order, 'store_id' => 1, 'increment_id' => $number, 'transaction_id' => $transaction,
            'base_currency_code' => 'EUR', 'base_subtotal' => $amount, 'created_at' => $created, 'state' => 2
        ]);
        $this->insert('sales_invoice_item', [
            'parent_id' => $invoice, 'order_item_id' => $item, 'qty' => 1, 'base_row_total' => $amount,
            'base_discount_amount' => 0, 'base_discount_tax_compensation_amount' => 0
        ]);
        return [$invoice, $order];
    }

    private function costCount(string $source): int
    {
        return (int)$this->db->fetchOne(
            $this->db->select()->from($this->table('kramkit_profit_cost'), 'COUNT(*)')->where('source = ?', $source)->where('cost_date = ?', self::DAY)
        );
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
