<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Console;

use KramKit\ProfitMarginReports\Console\Command\JobsCommand;
use KramKit\ProfitMarginReports\Model\Job\Queue;
use KramKit\ProfitMarginReports\Model\Job\Runner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class JobsCommandTest extends TestCase
{
    public function testCloseOnlyEnqueuesTheNamedEditionAndReview(): void
    {
        $digest = str_repeat('a', 64);
        $receipt = ['job_id' => 19, 'status' => Queue::QUEUED];
        $queue = $this->createMock(Queue::class);
        $queue->expects(self::once())->method('close')
            ->with(2, 23, $digest, 'cli:alex', 'Monthly review')->willReturn($receipt);
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::never())->method('run');
        $command = new CommandTester(new JobsCommand($queue, $runner));

        self::assertSame(Command::SUCCESS, $command->execute([
            '--action' => 'close', '--store' => '2', '--edition' => '23',
            '--digest' => $digest, '--actor' => 'alex', '--note' => 'Monthly review'
        ]));
        self::assertSame($receipt, json_decode($command->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testRunUsesStoreAndJobAndReportsExecutionFailure(): void
    {
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::once())->method('run')->with(2, 19)->willReturn([
            'status' => Queue::FAILED, 'failure_code' => 'report_rejected'
        ]);
        $command = new CommandTester(new JobsCommand($this->createStub(Queue::class), $runner));

        self::assertSame(Command::FAILURE, $command->execute(['--action' => 'run', '--store' => '2', '--id' => '19']));
        self::assertStringContainsString('report_rejected', $command->getDisplay());
    }

    #[DataProvider('invalidIds')]
    public function testInvalidIdsAreRejectedBeforeDispatch(array $options): void
    {
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::never())->method('run');
        $command = new CommandTester(new JobsCommand($this->createStub(Queue::class), $runner));

        self::assertSame(Command::INVALID, $command->execute(['--action' => 'run'] + $options));
    }

    public static function invalidIds(): array
    {
        return [
            'missing store' => [['--id' => '19']],
            'zero store' => [['--store' => '0', '--id' => '19']],
            'non-numeric job' => [['--store' => '2', '--id' => '19a']],
            'overflow job' => [['--store' => '2', '--id' => str_repeat('9', 40)]]
        ];
    }
}
