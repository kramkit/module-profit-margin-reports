<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use KramKit\ProfitMarginReports\Model\Index\Builder;
use KramKit\ProfitMarginReports\Model\Index\PeriodClose;
use KramKit\ProfitMarginReports\Model\Index\Storage;
use KramKit\ProfitMarginReports\Model\Job\Queue;
use KramKit\ProfitMarginReports\Model\Job\Runner;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class JobRunnerTest extends TestCase
{
    /** @var Queue&MockObject */
    private Queue $queue;

    /** @var Builder&MockObject */
    private Builder $builder;

    /** @var PeriodClose&MockObject */
    private PeriodClose $close;

    /** @var AdapterInterface&MockObject */
    private AdapterInterface $db;

    /** @var Runner */
    private Runner $runner;

    protected function setUp(): void
    {
        $this->queue = $this->createPartialMock(Queue::class, ['next']);
        $this->builder = $this->createMock(Builder::class);
        $this->close = $this->createMock(PeriodClose::class);
        $this->db = $this->createMock(AdapterInterface::class);
        $storage = $this->createMock(Storage::class);
        $storage->method('db')->willReturn($this->db);
        $storage->method('table')->with('job')->willReturn('test_kramkit_profit_job');
        $storage->method('atomic')->willReturnCallback(static fn (callable $work): array => $work());
        $this->db->method('getTransactionLevel')->willReturn(0);
        $this->db->method('quoteInto')->willReturn('IS_USED_LOCK(\'lock\') = CONNECTION_ID()');
        $this->runner = new Runner($storage, $this->queue, $this->builder, $this->close);
    }

    #[DataProvider('operations')]
    public function testRunsOneJobWithItsImmutableParameters(
        string $operation,
        string $method,
        array $parameters,
        array $arguments
    ): void {
        $job = $this->job(Queue::QUEUED, $operation, $parameters);
        $this->queue->expects(self::exactly(2))->method('next')->with(2, 19)->willReturn($job);
        $this->db->expects(self::exactly(4))->method('fetchOne')->willReturnOnConsecutiveCalls('sales', '1', '1', '1');
        $this->db->expects(self::exactly(2))->method('update')->willReturnCallback(
            function (string $table, array $bind, array $where): int {
                self::assertSame('test_kramkit_profit_job', $table);
                self::assertSame(2, $where['store_id = ?']);
                self::assertSame(19, $where['job_id = ?']);
                self::assertSame("IS_USED_LOCK('lock') = CONNECTION_ID()", $where[0]);
                if ($bind['status'] === Queue::RUNNING) {
                    self::assertSame(Queue::QUEUED, $where['status = ?']);
                    self::assertSame(0, $where['attempts = ?']);
                    self::assertSame(1, $bind['attempts']);
                } else {
                    self::assertSame(Queue::RUNNING, $where['status = ?']);
                    self::assertSame(1, $where['attempts = ?']);
                    self::assertSame(23, $bind['result_id']);
                }
                return 1;
            }
        );
        $service = $operation === 'close' ? $this->close : $this->builder;
        $service->expects(self::once())->method($method)->with(...$arguments)->willReturn(['edition_id' => 23]);
        if ($operation === 'close') {
            $this->builder->expects(self::never())->method('build');
        } else {
            $this->close->expects(self::never())->method('approve');
        }

        $receipt = $this->runner->run(2, 19);

        self::assertSame(Queue::SUCCEEDED, $receipt['status']);
        self::assertSame(1, $receipt['attempts']);
        self::assertSame(23, $receipt['result_edition_id']);
    }

    public static function operations(): array
    {
        $digest = str_repeat('a', 64);
        return [
            'build' => [
                'build', 'build', ['from' => '2026-01-01', 'to' => '2026-01-31'],
                [2, '2026-01-01', '2026-01-31']
            ],
            'refresh' => ['refresh', 'refresh', ['edition_id' => 22], [2, 22]],
            'close' => [
                'close', 'approve',
                ['edition_id' => 23, 'digest' => $digest, 'actor' => 'cli:reviewer', 'note' => 'Révisé'],
                [2, 23, $digest, 'cli:reviewer', 'Révisé']
            ]
        ];
    }

    public function testExpectedDatabaseFailureUsesSafeCode(): void
    {
        $this->queue->expects(self::exactly(2))->method('next')->willReturn($this->job(Queue::QUEUED));
        $this->db->method('fetchOne')->willReturnOnConsecutiveCalls('sales', '1', '1', '1');
        $this->db->expects(self::exactly(2))->method('update')->willReturn(1);
        $this->close->expects(self::never())->method('approve');
        $this->builder->expects(self::once())->method('build')->willThrowException(
            new RuntimeException('SELECT values from secret_book')
        );

        $receipt = $this->runner->run();

        self::assertSame(Queue::FAILED, $receipt['status']);
        self::assertSame('execution_error', $receipt['failure_code']);
        self::assertNull($receipt['result_edition_id']);
        self::assertStringNotContainsString('secret_book', json_encode($receipt, JSON_THROW_ON_ERROR));
    }

    public function testRecoversInterruptedAttemptWithoutRerunningIt(): void
    {
        $this->queue->expects(self::exactly(2))->method('next')->willReturn($this->job(Queue::RUNNING));
        $this->db->method('fetchOne')->willReturnOnConsecutiveCalls('sales', '1', '1');
        $this->db->expects(self::once())->method('update')->willReturn(1);
        $this->builder->expects(self::never())->method('build');
        $this->close->expects(self::never())->method('approve');

        $receipt = $this->runner->run();

        self::assertSame(Queue::FAILED, $receipt['status']);
        self::assertSame('interrupted', $receipt['failure_code']);
        self::assertSame(1, $receipt['attempts']);
    }

    public function testBusyLockLeavesTheQueueUntouched(): void
    {
        $this->queue->expects(self::once())->method('next')->willReturn($this->job(Queue::QUEUED));
        $this->db->expects(self::exactly(2))->method('fetchOne')->willReturnOnConsecutiveCalls('sales', '0');
        $this->db->expects(self::never())->method('update');
        $this->builder->expects(self::never())->method('build');
        $this->close->expects(self::never())->method('approve');

        self::assertNull($this->runner->run());
    }

    public function testEmptyQueueDoesNotAcquireALock(): void
    {
        $this->queue->expects(self::once())->method('next')->willReturn(null);
        $this->db->expects(self::never())->method('fetchOne');
        $this->builder->expects(self::never())->method('build');
        $this->close->expects(self::never())->method('approve');

        self::assertNull($this->runner->run());
    }

    public function testLostSessionCannotRunOrFinalizeAClaimedJob(): void
    {
        $this->queue->expects(self::exactly(2))->method('next')->willReturn($this->job(Queue::QUEUED));
        $this->db->method('fetchOne')->willReturnOnConsecutiveCalls('sales', '1', null, null);
        $this->db->expects(self::exactly(2))->method('update')->willReturnOnConsecutiveCalls(1, 0);
        $this->builder->expects(self::never())->method('build');
        $this->close->expects(self::never())->method('approve');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('worker lost its lock');
        $this->runner->run();
    }

    private function job(string $status, string $operation = 'build', ?array $parameters = null): array
    {
        return [
            'job_id' => '19', 'store_id' => '2', 'operation' => $operation, 'status' => $status,
            'attempts' => $status === Queue::RUNNING ? '1' : '0',
            'queued_at' => '2026-02-03 10:15:30', 'started_at' => null, 'finished_at' => null,
            'result_id' => null, 'failure_code' => null,
            'request' => json_encode($parameters ?? ['from' => '2026-01-01', 'to' => '2026-01-31'], JSON_THROW_ON_ERROR)
        ];
    }
}
