<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use KramKit\ProfitMarginReports\Block\Adminhtml\Sync;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\LayoutInterface;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

#[AppArea('adminhtml')]
#[DbIsolation]
class StatementTest extends TestCase
{
    use AdminUser;

    public function testComparesSavedProviderDaysWithoutChangingTheJournal(): void
    {
        $manager = ObjectManager::getInstance();
        $db = $manager->get(ResourceConnection::class)->getConnection('sales');
        self::assertGreaterThan(0, $db->getTransactionLevel(), 'Requires a rollback-only fixture.');
        $journal = $manager->get(Journal::class);
        $statement = $manager->get(Statement::class);

        $journal->save(1, 'stripe', '2026-11-21', '101', $this->snapshot('2026-11-21', [
            'EUR' => ['3.750000', '3.7500'],
        ]));
        $journal->save(1, 'stripe', '2026-11-22', '101', $this->snapshot('2026-11-22', [
            'EUR' => ['1.000001', '1.0000'],
            'USD' => ['2.350000', '2.3500'],
        ]));
        $journal->save(1, 'stripe', '2026-11-23', '101', $this->snapshot('2026-11-23', [
            'EUR' => ['-0.125000', '-0.1250'],
        ], 'Missing on refresh. Last known amounts were retained.'));
        $journal->save(1, 'stripe', '2026-11-24', '101', $this->snapshot('2026-11-24', [
            'EUR' => ['2.000000', '2.0000'],
        ]));
        $journal->failed(1, 'stripe', '2026-11-24', '101');

        $other = $this->snapshot('2026-11-25', ['EUR' => ['1.000000', '1.0000']]);
        $journal->save(2, 'stripe', '2026-11-25', '202', $other);
        $journal->save(1, 'paypal', '2026-11-25', '101', $other);
        $journal->save(1, 'stripe', '2026-11-26', '101', $this->snapshot('2026-11-26', [
            'EUR' => ['1.000000', '1.0000'],
        ]));
        $journal->failed(1, 'stripe', '2026-11-27', '101');

        $csv = "day,currency,amount\n2026-11-21,EUR,3.75\n";
        $balanced = $statement->compare(1, 'stripe', $statement->parse($csv));
        self::assertSame('balanced', $balanced['state']);
        self::assertSame('0.000000', $balanced['days'][0]['currencies'][0]['statement_posted_variance']);

        $input = $statement->parse($csv . "2026-11-22,EUR,1\n2026-11-23,EUR,-0.125\n"
            . "2026-11-24,EUR,2\n2026-11-25,EUR,1\n2026-11-27,EUR,0\n");
        $dates = array_keys($input);
        $before = $journal->dayTotals(1, 'stripe', $dates);
        self::assertCount(5, $before);
        self::assertArrayNotHasKey('2026-11-25', $before);
        self::assertArrayNotHasKey('2026-11-26', $before);
        self::assertSame(['report_day', 'state', 'held_count', 'totals'], array_keys($before['2026-11-21']));

        $result = $statement->compare(1, 'stripe', $input);
        self::assertSame('review', $result['state']);
        $days = $result['days'];
        self::assertSame($dates, array_column($days, 'day'));
        self::assertSame(['complete', 'complete', 'review', 'failed', 'unknown', 'failed'], array_column(
            $days,
            'journal_state'
        ));
        self::assertSame(['balanced', 'review', 'review', 'review', 'review', 'review'], array_column($days, 'state'));
        self::assertSame([0, 0, 1, 0, null, 0], array_column($days, 'held_count'));
        self::assertSame('-0.000001', $days[1]['currencies'][0]['statement_observed_variance']);
        self::assertSame('0.000001', $days[1]['currencies'][0]['observed_posted_variance']);
        self::assertSame('0.000000', $days[1]['currencies'][0]['statement_posted_variance']);
        self::assertSame(['statement_currency_missing'], $days[1]['currencies'][1]['issues']);
        self::assertNull($days[1]['currencies'][1]['statement']);
        self::assertSame([], $days[2]['currencies'][0]['issues']);
        self::assertSame('2.000000', $days[3]['currencies'][0]['posted']);
        self::assertNull($days[4]['currencies'][0]['observed']);
        self::assertNull($days[5]['currencies'][0]['posted']);
        $this->assertStatementForm($csv);
        self::assertEquals($before, $journal->dayTotals(1, 'stripe', $dates));
    }

    private function assertStatementForm(string $csv): void
    {
        $manager = ObjectManager::getInstance();
        $request = $manager->get(RequestInterface::class);
        $params = $request->getParams();
        $method = $request->getMethod();
        $post = $request->getPostValue();
        try {
            $request->clearParams()->setMethod('POST');
            $input = ['store_id' => '1', 'provider' => 'stripe'];
            $request->setPostValue($input + ['statement' => $csv]);
            $block = $manager->get(LayoutInterface::class)->createBlock(Sync::class);
            $block->setTemplate('KramKit_ProfitMarginReports::sync.phtml');
            $html = $block->toHtml();
            self::assertStringContainsString('Statement totals match', $html);
            self::assertStringNotContainsString($csv, $html);
            $request->setPostValue($input + ['statement' => str_replace('3.75', '3.76', $csv)]);
            $html = $block->toHtml();
            self::assertStringContainsString('Statement needs review', $html);
            self::assertStringContainsString('0.010000', $html);
            $request->setPostValue($input + ['statement' => ['bad']]);
            self::assertArrayHasKey('error', $block->screen()['statement']);
            $request->setPostValue(['store_id' => '99999', 'provider' => 'stripe', 'statement' => $csv]);
            self::assertArrayHasKey('error', $block->screen()['statement']);
            $request->setMethod('GET')->setParams(['statement' => $csv] + $input);
            self::assertSame([], $block->screen()['statement']);
        } finally {
            $request->setMethod($method)->setPostValue($post)->clearParams()->setParams($params);
        }
    }

    private function snapshot(string $day, array $amounts, string $reason = ''): array
    {
        $totals = $events = [];
        foreach ($amounts as $currency => [$observed, $posted]) {
            $totals[$currency] = [
                'observed' => $observed,
                'posted' => $posted,
                'variance' => bcsub($observed, $posted, 6),
            ];
            $events[] = [
                'external_id' => 'statement-fixture-' . $day . '-' . $currency,
                'category' => 'payment',
                'kind' => 'invoice',
                'currency' => $currency,
                'observed' => $observed,
                'posted' => $posted,
                'rule' => 'transaction',
                'reason' => $reason,
                'targets' => [],
            ];
        }
        return [
            'state' => $reason === '' ? 'complete' : 'review',
            'held_count' => $reason === '' ? 0 : count($events),
            'totals' => $totals,
            'events' => $events,
        ];
    }
}
