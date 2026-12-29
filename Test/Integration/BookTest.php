<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Block\Adminhtml\Book as AdminBook;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Book\Close;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Book\Export;
use KramKit\ProfitMarginReports\Model\Access\ExportLog;
use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use KramKit\ProfitMarginReports\Model\Index\Corrections;
use KramKit\ProfitMarginReports\Model\Index\BalanceWriter;
use KramKit\ProfitMarginReports\Model\Index\Book;
use KramKit\ProfitMarginReports\Model\Index\Builder;
use KramKit\ProfitMarginReports\Model\Index\Coverage;
use KramKit\ProfitMarginReports\Model\Index\PeriodClose;
use KramKit\ProfitMarginReports\Model\Index\Storage;
use KramKit\ProfitMarginReports\Model\Report;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Totals;
use Magento\Framework\Acl\Builder as Acl;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Response\Http;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\LayoutInterface;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

#[AppArea('adminhtml')]
#[DbIsolation]
class BookTest extends TestCase
{
    use AdminUser;

    private Storage $storage;
    private Book $book;
    private Builder $builder;
    private PeriodClose $close;
    private Ledger $ledger;

    protected function setUp(): void
    {
        $om = ObjectManager::getInstance();
        $this->storage = $om->get(Storage::class);
        self::assertGreaterThan(0, $this->storage->db()->getTransactionLevel(), 'Requires a rollback-only fixture.');
        $this->book = $om->get(Book::class);
        $this->builder = $om->get(Builder::class);
        $this->close = $om->get(PeriodClose::class);
        $this->ledger = $om->get(Ledger::class);
    }

    public function testApproveAndRebuildPreservesTheSignedEdition(): void
    {
        $day = '2023-05-14';
        $charges = $this->fixture($day);
        $draft = $this->builder->build(1, $day, $day);
        self::assertSame('incomplete', $draft['state']);
        $this->refuse($draft, 'completed past period');
        self::assertTrue($this->ledger->process(1, $charges, true, 'cli')['applied']);
        $ready = $this->builder->build(1, $day, $day);
        $id = $ready['edition_id'];
        self::assertSame('ready', $ready['state']);
        $raw = ObjectManager::getInstance()->get(Report::class)->run(1, $day, $day, 'sku', 'actual');
        self::assertSame($raw['currencies']['EUR']['totals'], $ready['totals']['EUR']);
        self::assertSame('60.00000000', $ready['totals']['EUR']['contribution']);
        $page = $this->book->read(1, $id, 'sku');
        $csv = $this->book->csv($page);
        self::assertStringContainsString("'=Café-世界", $csv);
        self::assertSame([], $this->book->read(1, $id, 'sku', 0, '=CAFÉ-世界')['rows']);
        $selected = $this->book->read(1, $id, 'day', 0, '=Café-世界');
        self::assertSame('sku', $selected['group']);
        self::assertCount(1, $selected['rows']);
        self::assertSame($selected, $this->book->read(1, $id, 'sku', 0, '=Café-世界'));
        $this->refuse(['digest' => str_repeat('1', 64)] + $ready, 'digest');
        $closed = $this->approve($ready);
        self::assertSame('closed', $closed['state']);
        self::assertSame('cli:finance', $closed['approved_by']);
        self::assertSame($closed, $this->close->approve(1, $id, $ready['digest'], 'cli:other', 'Retry'));
        $source = implode('', iterator_to_array($this->book->trace(1, $id)));
        $line = json_decode($source, true, 16, JSON_THROW_ON_ERROR);
        self::assertCount(3, $line['revision_ids']);
        $late = ['revision' => '2', 'amount' => '11'] + $charges[0];
        self::assertTrue($this->ledger->process(1, [$late], true, 'cli')['applied']);
        $next = $this->builder->build(1, $day, $day);
        $diff = $this->book->difference(1, $id, $next['edition_id']);
        self::assertTrue($diff['source_changed']);
        self::assertSame('-6.00000000', $diff['changes']['EUR']['contribution']);
        self::assertSame($csv, $this->book->csv($this->book->read(1, $id, 'sku')));
        self::assertSame($source, implode('', iterator_to_array($this->book->trace(1, $id))));
        self::assertSame($closed, $this->book->header(1, $id));
        $this->refuse($next, 'already covers');
        $this->admin($id, $csv);
    }

    public function testRefreshRechecksItemRowsAndLedgerAndKeepsIndependentEvidence(): void
    {
        $day = '2023-05-19';
        $charges = $this->fixture($day);
        self::assertTrue($this->ledger->process(1, $charges, true, 'cli')['applied']);
        $before = $this->builder->build(1, $day, $day);
        $same = $this->builder->refresh(1, $before['edition_id']);
        self::assertSame(1, $same['reused_parts']);
        self::assertSame(0, $same['built_parts']);
        self::assertSame($before['totals'], $same['totals']);
        self::assertSame($before['digest'], $same['digest']);
        $original = implode('', iterator_to_array($this->book->trace(1, $before['edition_id'])));
        $db = $this->storage->db();
        $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
        $invoice = (int)$db->fetchOne($db->select()->from($resource->getTableName('sales_invoice', 'sales'), [
            'entity_id'
        ])->where('increment_id = ?', $charges[0]['document']));
        $db->update(
            $resource->getTableName('sales_invoice_item', 'sales'),
            ['base_cost' => '19.5000'],
            ['parent_id = ?' => $invoice]
        );
        $changed = $this->builder->refresh(1, $same['edition_id']);
        self::assertSame(1, $changed['built_parts']);
        self::assertSame('51.00000000', $changed['totals']['EUR']['contribution']);
        $late = ['revision' => '2', 'amount' => '7'] + $charges[0];
        self::assertTrue($this->ledger->process(1, [$late], true, 'cli')['applied']);
        $after = $this->builder->refresh(1, $changed['edition_id']);
        $control = $this->builder->build(1, $day, $day);
        self::assertSame(0, $after['reused_parts']);
        self::assertSame($control['totals'], $after['totals']);
        self::assertSame($control['digest'], $after['digest']);
        $rows = ObjectManager::getInstance()->get(Corrections::class)
            ->rows(1, $before['edition_id'], $after['edition_id']);
        $changes = iterator_to_array($rows);
        self::assertCount(1, $changes);
        self::assertSame('-11.00000000', $changes[0]['contribution_delta']);
        self::assertTrue($changes[0]['ledger_evidence_changed']);
        self::assertSame('2.00000000', $changes[0]['deltas']['shipping_cost']);
        self::assertSame('9.00000000', $changes[0]['deltas']['cogs']);
        self::assertSame(1, $this->book->prune(1, $after['edition_id'], $after['digest'])['removed_parts']);
        $reloaded = $this->builder->refresh(1, $after['edition_id']);
        self::assertSame(1, $reloaded['built_parts']);
        self::assertSame($control['digest'], $reloaded['digest']);
        self::assertSame($original, implode('', iterator_to_array($this->book->trace(1, $same['edition_id']))));
        $db->delete($this->storage->table('trace'), ['edition_id = ?' => $before['edition_id']]);
        self::assertSame($original, implode('', iterator_to_array($this->book->trace(1, $same['edition_id']))));
        // The stale version has different inputs, so rebuilding must bypass its missing block.
        $repaired = $this->builder->refresh(1, $before['edition_id']);
        self::assertSame($control['digest'], $repaired['digest']);
        $db->delete($this->storage->table('trace'), ['edition_id = ?' => $control['edition_id']]);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('source block is missing');
        $this->builder->refresh(1, $control['edition_id']);
    }

    public function testGuardRestoresTheAdapterAndRejectsCorruptSummaries(): void
    {
        $day = '2023-05-20';
        $this->fixture($day);
        $db = $this->storage->db();
        $statement = $db->getStatementClass();
        $first = $this->builder->build(1, $day, $day);
        self::assertSame($statement, $db->getStatementClass());
        $db->update(
            $this->storage->table('part'),
            ['checksum' => str_repeat('0', 64)],
            ['edition_id = ?' => $first['edition_id']]
        );
        try {
            $this->builder->refresh(1, $first['edition_id']);
            self::fail('An invalid summary must abort publication.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('damaged', $error->getMessage());
        }
        self::assertSame($statement, $db->getStatementClass());
        self::assertSame($first, $this->book->header(1, $first['edition_id']));
    }

    public function testFailedBuildLeavesNoPartialEdition(): void
    {
        $day = '2023-05-18';
        $rows = $this->fixture($day);
        $original = $this->builder->build(1, $day, $day);
        $db = $this->storage->db();
        $table = $this->storage->table('edition');
        $before = $db->fetchCol($db->select()->from($table, ['edition_id'])->order('edition_id'));
        $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
        $db->update(
            $resource->getTableName('sales_invoice', 'sales'),
            ['base_subtotal' => 101],
            ['increment_id = ?' => $rows[0]['document']]
        );
        try {
            $this->builder->build(1, $day, $day);
            self::fail('An unreconciled document must stop the build.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('do not reconcile', $error->getMessage());
        }
        self::assertSame($before, $db->fetchCol($db->select()->from($table, ['edition_id'])->order('edition_id')));
        self::assertSame($original, $this->book->header(1, $original['edition_id']));
    }

    public function testStaleMissingOrChangedSourcesBlockClose(): void
    {
        $day = '2023-05-15';
        $charges = $this->fixture($day);
        self::assertTrue($this->ledger->process(1, $charges, true, 'cli')['applied']);
        $edition = $this->builder->build(1, $day, $day);
        $revision = ['revision' => '2', 'amount' => '6'] + $charges[0];
        self::assertTrue($this->ledger->process(1, [$revision], true, 'cli')['applied']);
        $this->refuse($edition, 'source changed');
        $latest = $this->builder->build(1, $day, $day);
        $db = $this->storage->db();
        $db->delete($this->storage->table('trace'), ['edition_id = ?' => $latest['edition_id']]);
        $this->refuse($latest, 'incomplete');
        self::assertSame('ready', $this->book->header(1, $latest['edition_id'])['state']);
        $this->expectException(InvalidArgumentException::class);
        $this->book->header(65535, $edition['edition_id']);
    }

    public function testReceiptRequiredAndChangedDocumentTargetInvalidatesIt(): void
    {
        $day = '2023-05-16';
        $charges = $this->fixture($day);
        self::assertTrue($this->ledger->process(1, $charges, true, 'cli')['applied']);
        $om = ObjectManager::getInstance();
        $journal = $om->get(Journal::class);
        $coverage = $om->get(Coverage::class);
        $event = [
            'external_id' => 'tx-1', 'category' => 'payment', 'kind' => 'invoice', 'currency' => 'EUR',
            'observed' => '2.000000', 'posted' => '2.0000', 'rule' => 'transaction', 'reason' => '',
            'targets' => [12 => ['document' => $charges[0]['document'], 'amount' => '2.0000']]
        ];
        $check = [
            'state' => 'complete', 'events' => [$event], 'held_count' => 0,
            'totals' => ['EUR' => ['observed' => '2.000000', 'posted' => '2.0000', 'variance' => '0.000000']]
        ];
        $journal->save(1, 'stripe', $day, '101', $check);
        $edition = $this->builder->build(1, $day, $day);
        self::assertSame(['stripe' => [$day]], $edition['required_days']);
        $this->refuse($edition, 'Verify the transactions');
        $csv = "day,currency,amount,external_id\n$day,EUR,2,tx-1\n";
        $review = $coverage->verify(1, 'stripe', str_replace('EUR,2', 'EUR,3', $csv), 'cli:finance');
        self::assertSame('review', $review['state']);
        $this->refuse($edition, 'Verify the transactions');
        $receipt = $coverage->verify(1, 'stripe', $csv, 'cli:finance');
        self::assertSame('balanced', $receipt['state']);
        $coverage->verify(1, 'stripe', str_replace('EUR,2', 'EUR,3', $csv), 'cli:finance');
        $this->refuse($edition, 'Verify the transactions');
        $coverage->verify(1, 'stripe', $csv, 'cli:finance');
        $check['events'][0]['targets'][12]['document'] = 'another-document';
        $journal->save(1, 'stripe', $day, '101', $check);
        $this->refuse($edition, 'Verify the transactions');
        $check['events'] = [$event];
        $journal->save(1, 'stripe', $day, '101', $check);
        $closed = $this->approve($edition);
        self::assertSame(hash('sha256', $csv), $closed['evidence']['statements']['stripe'][$day]['file_digest']);
    }

    public function testCloseChecksBusyDaysInSmallerBatchesAndValidatesEmptyDays(): void
    {
        $om = ObjectManager::getInstance();
        $journal = $om->get(Journal::class);
        $coverage = $om->get(Coverage::class);
        $days = ['2022-01-01', '2022-01-02', '2022-01-03'];
        $empty = ['state' => 'complete', 'held_count' => 0, 'events' => [], 'totals' => []];
        $journal->save(1, 'paypal', $days[2], '101', $empty);
        // Each day fits the comparison budget. Reading both together would exceed two MiB.
        foreach (array_slice($days, 0, 2) as $date) {
            $check = $empty;
            $csv = "day,currency,amount,external_id\n";
            $check['totals']['EUR'] = ['observed' => '22', 'posted' => '22', 'variance' => '0'];
            foreach (range(1, 22) as $sequence) {
                $id = 'split-' . $date . '-' . $sequence;
                $csv .= "$date,EUR,1,$id\n";
                $check['events'][] = [
                    'external_id' => $id, 'category' => 'payment', 'kind' => 'invoice', 'currency' => 'EUR',
                    'observed' => '1.000000', 'posted' => '1.0000', 'rule' => 'transaction', 'reason' => '',
                    'targets' => [12 => ['document' => str_repeat('x', 50000), 'amount' => '1.0000']]
                ];
            }
            $journal->save(1, 'paypal', $date, '101', $check);
            self::assertSame('balanced', $coverage->verify(1, 'paypal', $csv, 'cli:finance')['state']);
        }
        $proofs = $coverage->proofs(1, ['paypal' => $days]);
        self::assertSame($days, array_keys($proofs['paypal']));
        self::assertTrue($proofs['paypal'][$days[2]]['empty']);
        $journal->save(1, 'paypal', $days[0], '101', $empty);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Check the empty');
        $coverage->proofs(1, ['paypal' => $days]);
    }

    public function testExactComponentsMergeAcrossRepeatedSkuFlushesAndPages(): void
    {
        $day = '2023-05-17';
        $edition = $this->builder->build(1, $day, $day);
        $writer = ObjectManager::getInstance()->get(BalanceWriter::class);
        $id = $edition['edition_id'];
        $rows = [];
        for ($i = 0; $i < 51; $i++) {
            $bucket = new Totals();
            $bucket->add('1.1250', '3.0000', '1.23456789', false, false, ['missing_costs' => []]);
            $rows['EUR' . $i] = $bucket;
        }
        $writer->write($id, 'sku', $rows, false);
        $writer->write($id, 'sku', $rows, true);
        $first = $this->book->read(1, $id, 'sku');
        self::assertCount(50, $first['rows']);
        self::assertSame('2.46913578', $first['rows'][0]['cogs']);
        self::assertSame('3.53086422', $first['rows'][0]['contribution']);
        $last = $this->book->read(1, $id, 'sku', $first['next']);
        self::assertCount(1, $last['rows']);
        self::assertNull($last['next']);
        self::assertSame('50', $last['rows'][0]['key']);
    }

    private function admin(int $id, string $csv): void
    {
        $om = ObjectManager::getInstance();
        self::assertTrue($om->get(Acl::class)->getAcl()->hasResource(Close::ADMIN_RESOURCE));
        $request = $om->get(RequestInterface::class);
        $params = $request->getParams();
        try {
            $request->clearParams()->setParams(['store_id' => '1', 'id' => (string)$id, 'group' => 'sku']);
            $block = $om->get(LayoutInterface::class)->createBlock(AdminBook::class);
            $block->setTemplate('KramKit_ProfitMarginReports::book.phtml');
            $html = $block->toHtml();
            self::assertStringContainsString('Closed', $html);
            self::assertStringContainsString('cli:finance', $html);
            self::assertStringContainsString('=Café-世界', $html);
            self::assertStringNotContainsString('name="confirm"', $html);
            $response = $om->create(Http::class);
            $om->create(Export::class)->execute()->renderResult($response);
            self::assertSame($csv, $response->getBody());
            $log = $om->get(ExportLog::class)->recent(1, null);
            self::assertSame($id, (int)$log[0]['edition_id']);
            self::assertSame(hash('sha256', $csv), $log[0]['file_hash']);
            self::assertGreaterThan(0, (int)$log[0]['admin_id']);
        } finally {
            $request->clearParams()->setParams($params);
        }
    }

    private function fixture(string $day): array
    {
        $db = $this->storage->db();
        $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
        $prefix = 'PBOOK-' . bin2hex(random_bytes(4));
        $create = static function (string $name, array $row) use ($resource, $db): int {
            $table = $resource->getTableName($name, 'sales');
            $db->insert($table, $row);
            return (int)$db->lastInsertId($table);
        };
        $header = ['store_id' => 1, 'base_currency_code' => 'EUR', 'created_at' => $day . ' 12:00:00'];
        $order = $create('sales_order', ['increment_id' => $prefix . '-O'] + $header);
        $item = $create('sales_order_item', [
            'order_id' => $order, 'sku' => '=Café-世界', 'product_type' => 'simple', 'base_cost' => 15
        ]);
        $invoice = $create('sales_invoice', [
            'order_id' => $order, 'increment_id' => $prefix, 'state' => 2, 'base_subtotal' => 100
        ] + $header);
        $create('sales_invoice_item', [
            'parent_id' => $invoice, 'order_item_id' => $item, 'qty' => 2, 'base_row_total' => 100,
            'base_discount_amount' => 0
        ]);
        $rows = [];
        foreach (['shipping' => '5', 'payment' => '2', 'advertising' => '3'] as $type => $amount) {
            $rows[] = [
                'type' => 'invoice', 'document' => $prefix, 'category' => $type, 'amount' => $amount,
                'currency' => 'EUR', 'source' => 'manual', 'reference' => $prefix . '-' . $type, 'date' => $day
            ];
        }
        return $rows;
    }

    private function approve(array $edition): array
    {
        return $this->close->approve(1, $edition['edition_id'], $edition['digest'], 'cli:finance', 'Reviewed');
    }

    private function refuse(array $edition, string $reason): void
    {
        try {
            $this->approve($edition);
            self::fail('Approval should have been rejected.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
    }
}
