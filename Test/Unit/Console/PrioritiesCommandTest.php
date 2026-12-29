<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Console;

use KramKit\ProfitMarginReports\Console\Command\PrioritiesCommand;
use KramKit\ProfitMarginReports\Model\Index\Priorities;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class PrioritiesCommandTest extends TestCase
{
    public function testPassesFiltersAndProducesUnformattedJson(): void
    {
        $model = $this->createMock(Priorities::class);
        $model->expects(self::once())->method('rank')->with(1, 4, '20.25', 5)
            ->willReturn(['state' => 'ready', 'sku' => '<info>Café-世界']);
        $tester = new CommandTester(new PrioritiesCommand($model));
        self::assertSame(Command::SUCCESS, $tester->execute([
            '--store' => '1', '--id' => '4', '--target' => '20.25', '--limit' => '5'
        ]));
        self::assertSame(
            ['state' => 'ready', 'sku' => '<info>Café-世界'],
            json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR)
        );
    }

    public function testReviewAndIncompleteResultsHaveDistinctNonfatalExitCode(): void
    {
        foreach (['review', 'incomplete'] as $state) {
            $model = $this->createMock(Priorities::class);
            $model->expects(self::once())->method('rank')->with(1, 4, '20', 20)->willReturn(['state' => $state]);
            $tester = new CommandTester(new PrioritiesCommand($model));
            self::assertSame(3, $tester->execute(['--store' => '1', '--id' => '4', '--target' => '20']));
            self::assertSame($state, json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR)['state']);
        }
    }

    public function testMalformedIntegerOptionsNeverReadEdition(): void
    {
        $model = $this->createMock(Priorities::class);
        $model->expects(self::never())->method('rank');
        foreach (['0', '1.5', '01', '1e2', '-1', '9999999999999999999999'] as $bad) {
            $tester = new CommandTester(new PrioritiesCommand($model));
            self::assertSame(Command::INVALID, $tester->execute([
                '--store' => '1', '--id' => '4', '--target' => '20', '--limit' => $bad
            ]));
            self::assertArrayHasKey('error', json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR));
        }
    }

    public function testOperationalFailureHasNoPartialJsonAndHidesDetails(): void
    {
        $model = $this->createStub(Priorities::class);
        $model->method('rank')->willThrowException(new RuntimeException('private sales database'));
        $tester = new CommandTester(new PrioritiesCommand($model));
        self::assertSame(Command::FAILURE, $tester->execute([
            '--store' => '1', '--id' => '4', '--target' => '20'
        ], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getDisplay());
        self::assertStringNotContainsString('private', $tester->getErrorOutput());
        self::assertArrayHasKey('error', json_decode($tester->getErrorOutput(), true, 16, JSON_THROW_ON_ERROR));
    }
}
