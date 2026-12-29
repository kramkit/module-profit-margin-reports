<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TransactionStatementTest extends TestCase
{
    private const DAY = '2026-12-01';
    private const OTHER_DAY = '2026-12-02';
    private const HEADER = "day,currency,amount,external_id\n";

    public function testComparesCaseSensitiveIdsWithoutLosingLeadingZeros(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::never())->method('dayTotals');
        $journal->expects(self::once())->method('transactionEvidence')
            ->with(1, 'stripe', [self::DAY], ['A', 'a', '001', '1'], false)
            ->willReturn([
                'checkpoints' => [self::DAY => $this->checkpoint(4)],
                'events' => [$this->event('A', '2.000000'), $this->event('a', '-2.000000'),
                    $this->event('001', '1.000000'), $this->event('1', '0.000000')],
            ]);
        $statement = new Statement($journal);
        $result = $statement->reconcile(1, 'stripe', "\xEF\xBB\xBF" . self::HEADER
            . "2026-12-01,EUR,3,A\n2026-12-01,EUR,-3,a\n2026-12-01,EUR,1,001\n2026-12-01,EUR,0,\"1\"");

        self::assertSame('transactions', $result['mode']);
        self::assertSame('review', $result['state']);
        self::assertSame(['001', '1', 'A', 'a'], array_column($result['days'][0]['events'], 'external_id'));
        [$padded, $numeric, $upper, $lower] = $result['days'][0]['events'];
        self::assertSame([], $padded['issues']);
        self::assertSame([], $numeric['issues']);
        self::assertSame(['amount_variance'], $upper['issues']);
        self::assertSame(['amount_variance'], $lower['issues']);
        self::assertSame('1.000000', $upper['statement_observed_variance']);
        self::assertSame('-1.000000', $lower['statement_observed_variance']);
        self::assertSame('invoice-01', $upper['targets'][0]['document']);
        self::assertStringNotContainsString('private binding', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testReportsWrongDatesCurrenciesMissingHeldAndFailedEvidence(): void
    {
        $journal = $this->createStub(Journal::class);
        $remoteEvent = ['report_day' => self::OTHER_DAY, 'currency' => 'USD'] + $this->event('remote', '3.000000');
        $heldEvent = ['reason' => 'Document lookup pending', 'rule' => 'unassigned', 'targets' => []]
            + $this->event('held', '2.000000');
        $journal->method('transactionEvidence')->willReturn([
            'checkpoints' => [self::DAY => ['state' => 'failed', 'held_count' => 1] + $this->checkpoint(2)],
            'events' => [$heldEvent, $remoteEvent, $this->event('extra', '0.000000')],
        ]);
        $result = (new Statement($journal))->verifyTransactions(1, 'stripe', self::HEADER
            . "2026-12-01,EUR,3,remote\n2026-12-01,EUR,2,held\n2026-12-01,EUR,0,missing\n");
        $day = $result['days'][0];
        self::assertSame('review', $day['state']);
        self::assertSame(['journal_day_failed', 'journal_day_held'], $day['issues']);
        $rows = array_column($day['events'], null, 'external_id');
        self::assertSame(['statement_event_missing'], $rows['extra']['issues']);
        self::assertSame(['journal_event_missing'], $rows['missing']['issues']);
        self::assertSame(['event_held', 'event_unresolved'], $rows['held']['issues']);
        self::assertSame(['day_mismatch', 'currency_mismatch'], $rows['remote']['issues']);
        self::assertSame(self::OTHER_DAY, $rows['remote']['journal_day']);
        self::assertNull($rows['remote']['statement_observed_variance']);
    }

    public function testFingerprintCoversCompleteEvidenceAndIgnoresOrderingAndLastCheckedTime(): void
    {
        $journal = $this->createStub(Journal::class);
        $data = [
            'checkpoints' => [self::DAY => $this->checkpoint(1), self::OTHER_DAY => $this->checkpoint(0)],
            'events' => [$this->event('A', '2.000000')],
        ];
        for ($id = 2; $id <= 11; $id++) {
            $data['events'][0]['targets'][$id] = ['document' => 'invoice-' . $id, 'amount' => '0.0000'];
        }
        $journal->method('transactionEvidence')->willReturnCallback(static function () use (&$data): array {
            return $data;
        });
        $statement = new Statement($journal);
        $result = $statement->verifyTransactions(1, 'stripe', self::HEADER . "2026-12-01,EUR,2,A\n");
        self::assertSame('balanced', $result['state']);
        self::assertSame(11, $result['days'][0]['events'][0]['target_count']);
        self::assertCount(10, $result['days'][0]['events'][0]['targets']);
        $fingerprints = $statement->transactionFingerprints(1, 'stripe', [self::DAY, self::OTHER_DAY]);
        self::assertSame($fingerprints[self::DAY], $result['days'][0]['fingerprint']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $fingerprints[self::OTHER_DAY]);

        $data['checkpoints'][self::DAY]['checked_at'] = '2026-12-15 01:02:03';
        $data['events'][0]['targets'] = array_reverse($data['events'][0]['targets'], true);
        self::assertSame($fingerprints, $statement->transactionFingerprints(1, 'stripe', [self::DAY, self::OTHER_DAY]));

        foreach (['rule' => 'different_rule', 'reason' => 'held', 'observed' => '2.010000'] as $field => $value) {
            $original = $data['events'][0][$field];
            $data['events'][0][$field] = $value;
            self::assertNotSame($fingerprints, $statement->transactionFingerprints(1, 'stripe', [self::DAY, self::OTHER_DAY]));
            $data['events'][0][$field] = $original;
        }
        $data['events'][0]['targets'][2]['document'] = 'changed target';
        self::assertNotSame($fingerprints, $statement->transactionFingerprints(1, 'stripe', [self::DAY, self::OTHER_DAY]));
        $data['checkpoints'][self::OTHER_DAY]['account_id'] = 'different binding';
        self::assertNotSame($fingerprints[self::OTHER_DAY], $statement->transactionFingerprints(
            1,
            'stripe',
            [self::OTHER_DAY]
        )[self::OTHER_DAY]);
    }

    #[DataProvider('invalidStatements')]
    public function testInvalidTransactionsDoNotReadTheJournal(string $csv): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::never())->method('transactionEvidence');
        $this->expectException(InvalidArgumentException::class);
        (new Statement($journal))->verifyTransactions(1, 'stripe', $csv);
    }

    public static function invalidStatements(): array
    {
        return [
            'daily' => ["day,currency,amount\n2026-12-01,EUR,0\n"],
            'missing ID' => [self::HEADER . "2026-12-01,EUR,0,\n"],
            'duplicate across dates' => [self::HEADER . "2026-12-01,EUR,0,A\n2026-12-02,USD,2,A\n"],
            'ID with space' => [self::HEADER . "2026-12-01,EUR,0,bad ID\n"],
            'ID too long' => [self::HEADER . '2026-12-01,EUR,0,' . str_repeat('a', 181)],
            'row overflow' => [self::HEADER . str_repeat("2026-12-01,EUR,0,1\n", Statement::MAX_TRANSACTION_ROWS + 1)],
        ];
    }

    public function testCliSupportsMoreStatementRowsThanAdmin(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::once())->method('transactionEvidence')->willReturn(['checkpoints' => [], 'events' => []]);
        $rows = [];
        for ($id = 1; $id <= Statement::MAX_TRANSACTION_ROWS; $id++) {
            $rows[] = '2026-12-01,EUR,0,' . $id;
        }
        $csv = self::HEADER . implode("\n", $rows);
        $statement = new Statement($journal);
        $result = $statement->reconcile(1, 'stripe', $csv);
        self::assertCount(Statement::MAX_TRANSACTION_ROWS, $result['days'][0]['events']);
        $this->expectException(InvalidArgumentException::class);
        $statement->reconcile(1, 'stripe', $csv, true);
    }

    public function testBalancedStatementStillRejectsDamagedAllocationAndCheckpoint(): void
    {
        $journal = $this->createStub(Journal::class);
        $entry = $this->event('A', '3.000000');
        $entry['targets'][1]['amount'] = '2.9999';
        $journal->method('transactionEvidence')->willReturn([
            'checkpoints' => [self::DAY => $this->checkpoint(1)], 'events' => [$entry]
        ]);
        $check = (new Statement($journal))->verifyTransactions(1, 'stripe', self::HEADER . "2026-12-01,EUR,3,A\n");
        self::assertSame('review', $check['state']);
        self::assertSame(['journal_total_mismatch'], $check['days'][0]['issues']);
        self::assertSame(['allocation_mismatch'], $check['days'][0]['events'][0]['issues']);
    }

    private function checkpoint(int $count): array
    {
        return [
            'account_id' => 'private binding', 'state' => 'complete', 'event_count' => $count, 'held_count' => 0,
            'totals' => $count === 0 ? '{}' : json_encode(['EUR' => [
                'observed' => $count === 4 ? '1' : '2', 'posted' => $count === 4 ? '1' : '2', 'variance' => '0'
            ]], JSON_THROW_ON_ERROR),
        ];
    }

    private function event(string $id, string $amount): array
    {
        return [
            'external_id' => $id, 'report_day' => self::DAY, 'category' => 'payment', 'kind' => 'invoice',
            'currency' => 'EUR', 'observed' => $amount, 'posted' => bcadd($amount, '0', 4),
            'rule' => 'transaction', 'reason' => '', 'targets' => [1 => ['document' => 'invoice-01', 'amount' => $amount]],
        ];
    }
}
