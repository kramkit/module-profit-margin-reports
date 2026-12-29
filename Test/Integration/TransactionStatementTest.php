<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use KramKit\ProfitMarginReports\Block\Adminhtml\Sync;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use KramKit\ProfitMarginReports\Model\Sync\TransactionEvidenceLimitException;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\View\LayoutInterface;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

#[AppArea('adminhtml')]
#[DbIsolation]
class TransactionStatementTest extends TestCase
{
    use AdminUser;

    private const DAY = '2026-10-21';
    private const OTHER_DAY = '2026-10-22';
    private const HEADER = "day,currency,amount,external_id\n";

    public function testReadsExactSavedIdsAndCrossDayEvidenceWithoutChangingTheJournal(): void
    {
        $manager = $this->isolatedManager();
        $journal = $manager->get(Journal::class);
        $statement = $manager->get(Statement::class);
        $journal->save(1, 'stripe', self::DAY, 'binding-01', $this->snapshot([
            $this->event('Example-A', '1.000000', 'INV-<safe>'),
            $this->event('example-a', '-1.000000'),
            $this->event('001', '0.000000'),
            $this->event('1', '0.000000'),
        ]));
        $journal->save(1, 'stripe', self::OTHER_DAY, 'binding-01', $this->snapshot([$this->event('other-day', '1.000000')]));
        $journal->save(2, 'stripe', self::DAY, 'binding-02', $this->snapshot([$this->event('other-store', '1.000000')]));
        $journal->save(1, 'paypal', self::DAY, 'binding-01', $this->snapshot([$this->event('other-provider', '1.000000')]));

        $before = $journal->status(1, 'stripe', self::DAY);
        $csv = self::HEADER . "2026-10-21,EUR,1,Example-A\n2026-10-21,EUR,-1,example-a\n"
            . "2026-10-21,EUR,0,001\n2026-10-21,EUR,0,1\n";
        $result = $statement->verifyTransactions(1, 'stripe', $csv);
        self::assertSame('balanced', $result['state']);
        self::assertSame(['001', '1', 'Example-A', 'example-a'], array_column($result['days'][0]['events'], 'external_id'));
        self::assertSame($result['days'][0]['fingerprint'], $statement->transactionFingerprints(
            1,
            'stripe',
            [self::DAY]
        )[self::DAY]);

        $variance = str_replace([',1,Example-A', ',-1,example-a'], [',2,Example-A', ',-2,example-a'], $csv);
        $result = $statement->reconcile(1, 'stripe', $variance
            . "2026-10-21,EUR,1,other-day\n2026-10-21,EUR,1,other-store\n2026-10-21,EUR,1,other-provider\n");
        self::assertSame('review', $result['state']);
        $rows = array_column($result['days'][0]['events'], null, 'external_id');
        self::assertSame(['day_mismatch'], $rows['other-day']['issues']);
        self::assertSame(['journal_event_missing'], $rows['other-store']['issues']);
        self::assertSame(['journal_event_missing'], $rows['other-provider']['issues']);
        self::assertSame('1.000000', $rows['Example-A']['statement_observed_variance']);
        self::assertSame('-1.000000', $rows['example-a']['statement_observed_variance']);
        $this->assertAdminResult($csv);
        self::assertSame($before, $journal->status(1, 'stripe', self::DAY));
    }

    public function testRejectsOversizedSavedTargets(): void
    {
        $manager = $this->isolatedManager();
        $journal = $manager->get(Journal::class);
        $journal->save(1, 'stripe', self::DAY, 'binding-01', $this->snapshot([
            $this->event('oversize', '1.000000', str_repeat('x', 65536)),
        ]));

        $this->expectException(TransactionEvidenceLimitException::class);
        $this->expectExceptionMessage('Saved document targets exceed the comparison size limit');
        $manager->get(Statement::class)->verifyTransactions(1, 'stripe', self::HEADER . "2026-10-21,EUR,1,oversize\n");
    }

    private function assertAdminResult(string $csv): void
    {
        $manager = ObjectManager::getInstance();
        $request = $manager->get(RequestInterface::class);
        $params = $request->getParams();
        $method = $request->getMethod();
        $post = $request->getPostValue();
        try {
            $request->clearParams()->setMethod('POST')->setPostValue([
                'store_id' => '1', 'provider' => 'stripe', 'statement' => $csv,
            ]);
            $block = $manager->get(LayoutInterface::class)->createBlock(Sync::class);
            $block->setTemplate('KramKit_ProfitMarginReports::sync.phtml');
            $html = $block->toHtml();
            self::assertStringContainsString('Statement transactions match', $html);
            self::assertStringContainsString('INV-&lt;safe&gt;', $html);
            self::assertStringNotContainsString('INV-<safe>', $html);
            self::assertStringNotContainsString('binding-01', $html);
        } finally {
            $request->setMethod($method)->setPostValue($post)->clearParams()->setParams($params);
        }
    }

    private function isolatedManager(): \Magento\Framework\ObjectManagerInterface
    {
        $manager = ObjectManager::getInstance();
        $db = $manager->get(ResourceConnection::class)->getConnection('sales');
        self::assertGreaterThan(0, $db->getTransactionLevel(), 'Requires a rollback-only fixture.');
        return $manager;
    }

    private function snapshot(array $events): array
    {
        $observed = $posted = '0';
        foreach ($events as $event) {
            $observed = bcadd($observed, $event['observed'], 6);
            $posted = bcadd($posted, $event['posted'], 4);
        }
        return [
            'state' => 'complete', 'held_count' => 0, 'events' => $events,
            'totals' => ['EUR' => [
                'observed' => $observed, 'posted' => $posted, 'variance' => bcsub($observed, $posted, 6),
            ]],
        ];
    }

    private function event(string $id, string $amount, string $document = 'INV-01'): array
    {
        $posted = bcadd($amount, '0', 4);
        return [
            'external_id' => $id, 'category' => 'payment', 'kind' => 'invoice', 'currency' => 'EUR',
            'observed' => $amount, 'posted' => $posted, 'rule' => 'transaction', 'reason' => '',
            'targets' => [1 => ['document' => $document, 'amount' => $posted]],
        ];
    }
}
