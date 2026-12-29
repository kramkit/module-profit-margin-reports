<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Index;

use Generator;
use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Calculator;
use KramKit\ProfitMarginReports\Model\Index\Book;
use KramKit\ProfitMarginReports\Model\Index\Priorities;
use KramKit\ProfitMarginReports\Model\MarginTarget;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Totals;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class PrioritiesTest extends TestCase
{
    public function testRanksExposureVerifiedLossAndTargetGapWithoutMixingCurrencies(): void
    {
        $source = [
            $this->source('Zulu-gap', 'EUR', null, '200'),
            $this->source('Alpha-loss', 'EUR', '120'),
            $this->source('Beta-loss', 'EUR', '110'),
            $this->source('Met', 'EUR', '50'),
            $this->source('Dollar-loss', 'USD', '130')
        ];
        $data = $this->model($source)->rank(1, 2, '20', 1);
        self::assertSame('incomplete', $data['state']);
        self::assertTrue($data['reconciliation']['matched']);
        self::assertSame(5, $data['reconciliation']['scanned_skus']);
        $eur = $data['currencies']['EUR'];
        self::assertNull($eur['totals']['contribution']);
        self::assertSame('20.00000000', $eur['known_contribution_sum']);
        self::assertSame(1, $eur['counts']['unknown_contribution']);
        self::assertSame('Zulu-gap', $eur['rankings']['evidence_gaps']['rows'][0]['key']);
        self::assertSame('200.00000000', $eur['rankings']['evidence_gaps']['amount']);
        self::assertSame(2, $eur['rankings']['contribution_losses']['count']);
        self::assertSame(1, $eur['rankings']['contribution_losses']['omitted']);
        self::assertSame('Alpha-loss', $eur['rankings']['contribution_losses']['rows'][0]['key']);
        self::assertSame('20.00000000', $eur['rankings']['contribution_losses']['rows'][0]['rank_amount']);
        self::assertSame('50.00000000', $eur['rankings']['target_shortfalls']['rows'][0]['rank_amount']);
        self::assertSame(
            'Dollar-loss',
            $data['currencies']['USD']['rankings']['contribution_losses']['rows'][0]['key']
        );
        self::assertSame('30.00000000', $data['currencies']['USD']['rankings']['contribution_losses']['amount']);
    }

    public function testTieOrderingUsesBinarySkuAndSubcentLossesAreExact(): void
    {
        $source = [
            $this->source('z', 'EUR', '120'), $this->source('a', 'EUR', '120'),
            $this->source('A', 'EUR', '120'), $this->source('small', 'EUR', '100.0001')
        ];
        $data = $this->model($source)->rank(1, 2, '20', 2);
        $ranking = $data['currencies']['EUR']['rankings']['contribution_losses'];
        self::assertSame(['A', 'a'], array_column($ranking['rows'], 'key'));
        self::assertSame('60.00010000', $ranking['amount']);
        self::assertSame(4, $ranking['count']);
    }

    public function testCreditZeroAndIncompleteCasesWithholdScenarioActions(): void
    {
        $source = [
            ['kind' => 'creditmemo', 'recovered_qty' => '0'] + $this->source('Refund', 'EUR', '20'),
            $this->source('Zero', 'EUR', '20', '0'),
            ['missing_costs' => ['payment']] + $this->source('Settlement-gap', 'EUR', '20'),
            $this->source('Unknown', 'EUR', null)
        ];
        $currency = $this->model($source)->rank(1, 2, '20')['currencies']['EUR'];
        self::assertSame(
            ['below' => 0, 'met' => 0, 'review' => 0, 'incomplete' => 2, 'ineligible' => 2],
            $currency['target_status_counts']
        );
        self::assertSame(2, $currency['rankings']['evidence_gaps']['count']);
        self::assertSame(2, $currency['rankings']['contribution_losses']['count']);
        self::assertSame(0, $currency['rankings']['target_shortfalls']['count']);
        self::assertSame(
            ['Unknown', 'Settlement-gap'],
            array_column($currency['rankings']['evidence_gaps']['rows'], 'key')
        );
        self::assertSame(
            ['Refund', 'Zero'],
            array_column($currency['rankings']['contribution_losses']['rows'], 'key')
        );
        foreach ($currency['rankings']['contribution_losses']['rows'] as $loss) {
            self::assertSame('ineligible', $loss['target_status']);
            self::assertNull($loss['target_revenue']);
            self::assertNull($loss['price_gap']);
        }
    }

    public function testProviderIncidentOpenedDuringScanWithholdsAllScenarioAmounts(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::exactly(2))->method('latestIssue')->with(1)->willReturnOnConsecutiveCalls([], [
            'provider' => 'stripe', 'report_day' => '2026-01-01'
        ]);
        $source = [$this->source('Loss', 'EUR', '120'), $this->source('Gap', 'EUR', null)];
        $data = $this->model($source, $journal)->rank(1, 2, '20');
        self::assertSame('review', $data['state']);
        self::assertTrue($data['provider_review']);
        $currency = $data['currencies']['EUR'];
        self::assertSame(2, $currency['target_status_counts']['review']);
        self::assertSame([], $currency['rankings']['contribution_losses']['rows']);
        self::assertSame([], $currency['rankings']['target_shortfalls']['rows']);
        $gap = $currency['rankings']['evidence_gaps']['rows'][0];
        self::assertSame('review', $gap['target_status']);
        self::assertNull($gap['price_gap']);
        self::assertNull($gap['target_revenue']);
    }

    public function testIssueClearedDuringScanStillRequiresANewReviewedRun(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::exactly(2))->method('latestIssue')->willReturnOnConsecutiveCalls([
            'provider' => 'stripe', 'report_day' => '2026-01-01'
        ], []);
        $data = $this->model([$this->source('Loss', 'EUR', '120')], $journal)->rank(1, 2, '20');
        self::assertSame('review', $data['state']);
        self::assertSame([], $data['currencies']['EUR']['rankings']['contribution_losses']['rows']);
        self::assertSame([], $data['currencies']['EUR']['rankings']['target_shortfalls']['rows']);
        self::assertSame(1, $data['currencies']['EUR']['target_status_counts']['review']);
    }

    public function testClosedEditionUsesFrozenEvidenceWithoutConsultingCurrentJournal(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::never())->method('latestIssue');
        $data = $this->model([$this->source('Loss', 'EUR', '120')], $journal, ['state' => 'closed'])->rank(1, 2, '20');
        self::assertFalse($data['provider_review']);
        self::assertSame('ready', $data['state']);
        self::assertSame(1, $data['currencies']['EUR']['rankings']['contribution_losses']['count']);
    }

    public function testMissingRowsChangedTotalsAndOutOfOrderCursorsFailClosed(): void
    {
        $source = [$this->source('Loss', 'EUR', '120')];
        foreach ([['sku_count' => 2], ['lines' => 2], ['totals' => []]] as $header) {
            try {
                $this->model($source, null, $header)->rank(1, 2, '20');
                self::fail('An unreconciled balance stream must fail.');
            } catch (LocalizedException $error) {
                self::assertStringContainsString('do not reconcile', $error->getMessage());
            }
        }
        [$header, $rows] = $this->fixture([$this->source('A'), $this->source('B')]);
        $rows[1]['row_id'] = $rows[0]['row_id'];
        $this->expectException(LocalizedException::class);
        $this->fromRows($header, $rows)->rank(1, 2, '20');
    }

    public function testChangedFinancialTotalAndUnknownNullNeverReconcileAsZero(): void
    {
        foreach ([['contribution' => '0'], ['cogs' => '0'], ['payment_cost' => '1']] as $override) {
            [$header, $rows] = $this->fixture([$this->source('Unknown', 'EUR', null)]);
            $rows[0] = $override + $rows[0];
            try {
                $this->fromRows($header, $rows)->rank(1, 2, '20');
                self::fail('A changed or zero-substituted financial value must fail.');
            } catch (LocalizedException $error) {
                self::assertStringContainsString('do not reconcile', $error->getMessage());
            }
        }
    }

    public function testMixedReturnsKeepHistoricalLossButWithholdPricingScenario(): void
    {
        $source = [
            $this->source('Mixed', 'EUR', '110'),
            ['kind' => 'creditmemo', 'recovered_qty' => '0'] + $this->source('Mixed', 'EUR', '20', '10')
        ];
        [$header, $rows] = $this->fixture($source);
        $header['sku_count'] = 1;
        $row = ['row_id' => 1, 'key' => 'Mixed', 'currency' => 'EUR'] + $header['totals']['EUR'];
        $currency = $this->fromRows($header, [$row])->rank(1, 2, '20')['currencies']['EUR'];
        self::assertSame('-20.00000000', $currency['totals']['contribution']);
        self::assertSame(1, $currency['rankings']['contribution_losses']['count']);
        $loss = $currency['rankings']['contribution_losses']['rows'][0];
        self::assertSame('Mixed', $loss['key']);
        self::assertSame('20.00000000', $loss['rank_amount']);
        self::assertSame('ineligible', $loss['target_status']);
        self::assertNull($loss['price_gap']);
        self::assertSame([], $currency['rankings']['target_shortfalls']['rows']);
    }

    public function testInvalidRequestsNeverReadEdition(): void
    {
        $book = $this->createMock(Book::class);
        $book->expects(self::never())->method('header');
        $model = new Priorities($book, $this->createStub(Journal::class), new MarginTarget());
        foreach ([[0, 2, '20', 1], [1, 0, '20', 1], [1, 2, '100', 1], [1, 2, '20', 1001]] as $args) {
            try {
                $model->rank(...$args);
                self::fail('An invalid request must fail.');
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testPartialIteratorExceptionCannotReturnAPartialRanking(): void
    {
        [$header, $rows] = $this->fixture([$this->source('Loss', 'EUR', '120')]);
        $book = $this->createStub(Book::class);
        $book->method('header')->willReturn($header);
        $book->method('balances')->willReturnCallback(static function () use ($rows): Generator {
            yield $rows[0];
            throw new RuntimeException('Partial source');
        });
        $model = new Priorities($book, $this->createStub(Journal::class), new MarginTarget());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Partial source');
        $model->rank(1, 2, '20');
    }

    public function testTwoHundredThousandSkuCatalogHasBoundedMemoryAndExactFullCounts(): void
    {
        [$header, $rows] = $this->fixture([$this->source('Base', 'EUR', '110')]);
        $count = 200000;
        $header['sku_count'] = $header['lines'] = $count;
        foreach ($header['totals']['EUR'] as $field => &$value) {
            if (is_int($value)) {
                $value *= $count;
            } elseif ($value !== null
                && !in_array(
                    $field,
                    ['missing_costs', 'coverage', 'value_coverage', 'margin', 'contribution_margin'],
                    true
                )
            ) {
                $value = bcmul($value, (string)$count, 8);
            }
        }
        unset($value);
        $book = $this->createStub(Book::class);
        $book->method('header')->willReturn($header);
        $book->method('balances')->willReturnCallback(static function () use ($rows, $count): Generator {
            for ($i = 1; $i <= $count; ++$i) {
                yield ['row_id' => $i, 'key' => sprintf('SKU-%06d', $count - $i)] + $rows[0];
            }
        });
        $model = new Priorities($book, $this->createStub(Journal::class), new MarginTarget());
        $before = memory_get_usage(true);
        $data = $model->rank(1, 2, '20', 3);
        self::assertLessThan(8388608, memory_get_usage(true) - $before);
        self::assertSame($count, $data['reconciliation']['scanned_skus']);
        $ranking = $data['currencies']['EUR']['rankings']['contribution_losses'];
        self::assertSame($count, $ranking['count']);
        self::assertSame('2000000.00000000', $ranking['amount']);
        self::assertSame(['SKU-000000', 'SKU-000001', 'SKU-000002'], array_column($ranking['rows'], 'key'));
        self::assertSame(3, $ranking['shown']);
        self::assertSame(199997, $ranking['omitted']);
    }

    private function model(array $source, ?Journal $journal = null, array $overrides = []): Priorities
    {
        [$header, $rows] = $this->fixture($source);
        return $this->fromRows($overrides + $header, $rows, $journal);
    }

    private function fromRows(array $header, array $rows, ?Journal $journal = null): Priorities
    {
        $book = $this->createStub(Book::class);
        $book->method('header')->willReturn($header);
        $book->method('balances')->willReturnCallback(static function () use ($rows): Generator {
            yield from $rows;
        });
        if ($journal === null) {
            $journal = $this->createStub(Journal::class);
            $journal->method('latestIssue')->willReturn([]);
        }
        return new Priorities($book, $journal, new MarginTarget());
    }

    private function fixture(array $source): array
    {
        $rows = $totals = [];
        $calculator = new Calculator();
        foreach ($source as $index => $line) {
            $args = $calculator->arguments($line, 'actual');
            $single = new Totals();
            $single->add(...$args);
            ($totals[$line['currency']] ??= new Totals())->add(...$args);
            $rows[] = ['row_id' => $index + 1, 'key' => $line['sku'], 'currency' => $line['currency']]
                + $single->metrics();
        }
        foreach ($totals as &$total) {
            $total = $total->metrics();
        }
        unset($total);
        return [[
            'edition_id' => 2, 'store_id' => 1, 'state' => 'ready', 'from_day' => '2026-01-01',
            'to_day' => '2026-01-31', 'timezone' => 'UTC', 'digest' => str_repeat('a', 64),
            'sku_count' => count($source), 'lines' => count($source), 'totals' => $totals
        ], $rows];
    }

    private function source(string $sku, string $currency = 'EUR', ?string $cost = '20', string $revenue = '100'): array
    {
        return [
            'kind' => 'invoice', 'row_id' => 1, 'sku' => $sku, 'currency' => $currency, 'qty' => '1',
            'subtotal' => $revenue, 'discount' => '0', 'compensation' => '0', 'unit_cost' => $cost,
            'missing_costs' => [], 'shipping_income' => '0', 'adjustments' => '0', 'shipping_cost' => '0',
            'payment_cost' => '0', 'advertising_cost' => '0', 'returns_cost' => '0', 'recovered_qty' => null
        ];
    }
}
