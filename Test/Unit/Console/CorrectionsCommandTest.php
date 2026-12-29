<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Console;

use Generator;
use KramKit\ProfitMarginReports\Console\Command\CorrectionsCommand;
use KramKit\ProfitMarginReports\Model\Index\Corrections;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class CorrectionsCommandTest extends TestCase
{
    public function testOptionsArePassedExactlyAndRawOutputIsNotFormatted(): void
    {
        $model = $this->createMock(Corrections::class);
        $model->expects(self::once())->method('export')->with(1, 4, 9, 'line', '1.25', 'csv')
            ->willReturnCallback(static function (): Generator {
                yield "<info>,\"Café-世界\"\n";
            });
        $tester = new CommandTester(new CorrectionsCommand($model));
        self::assertSame(Command::SUCCESS, $tester->execute([
            '--store' => '1', '--id' => '4', '--against' => '9', '--level' => 'line',
            '--materiality' => '1.25', '--format' => 'csv'
        ]));
        self::assertSame("<info>,\"Café-世界\"\n", $tester->getDisplay());
    }

    public function testMalformedIdentifiersNeverReadEditions(): void
    {
        $model = $this->createMock(Corrections::class);
        $model->expects(self::never())->method('export');
        foreach (['0', '1.5', '01', '1e2', '-1', '9999999999999999999999', null] as $bad) {
            $tester = new CommandTester(new CorrectionsCommand($model));
            $options = ['--store' => '1', '--id' => '4', '--against' => '9'];
            if ($bad === null) {
                unset($options['--id']);
            } else {
                $options['--id'] = $bad;
            }
            self::assertSame(Command::INVALID, $tester->execute($options));
            self::assertArrayHasKey('error', json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR));
        }
    }

    public function testOperationalDetailsAreHiddenAndErrorsUseStderr(): void
    {
        $model = $this->createStub(Corrections::class);
        $model->method('export')->willThrowException(new RuntimeException('private database detail'));
        $tester = new CommandTester(new CorrectionsCommand($model));
        self::assertSame(Command::FAILURE, $tester->execute([
            '--store' => '1', '--id' => '4', '--against' => '9'
        ], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getDisplay());
        self::assertStringNotContainsString('private', $tester->getErrorOutput());
        self::assertArrayHasKey('error', json_decode($tester->getErrorOutput(), true, 16, JSON_THROW_ON_ERROR));
    }
}
