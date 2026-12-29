<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console\Command;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Index\Corrections;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class CorrectionsCommand extends Command
{
    /**
     * @param Corrections $corrections
     */
    public function __construct(private readonly Corrections $corrections)
    {
        parent::__construct('kramkit:profit:corrections');
    }

    /**
     * Read frozen editions without mutating reports, approvals or ledger entries.
     */
    protected function configure(): void
    {
        $this->setDescription('Export a verified correction register between editions of the same period.');
        foreach ([
            'store' => 'Store view ID', 'id' => 'Original edition ID', 'against' => 'Replacement edition ID',
            'level' => 'document (default) or line', 'materiality' => 'Non-negative base-currency amount (default 0)',
            'format' => 'jsonl (default) or csv'
        ] as $name => $description) {
            $this->addOption($name, null, InputOption::VALUE_REQUIRED, $description);
        }
    }

    /**
     * No exported bytes are written until both full source streams and the output have been validated.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $store = $this->positive($input->getOption('store'));
            $id = $this->positive($input->getOption('id'));
            $against = $this->positive($input->getOption('against'));
            foreach ($this->corrections->export(
                $store,
                $id,
                $against,
                (string)($input->getOption('level') ?? 'document'),
                (string)($input->getOption('materiality') ?? '0'),
                (string)($input->getOption('format') ?? 'jsonl')
            ) as $bytes) {
                $output->write($bytes, false, OutputInterface::OUTPUT_RAW);
            }
            return Command::SUCCESS;
        } catch (Throwable $error) {
            $message = $error instanceof InvalidArgumentException || $error instanceof LocalizedException
                ? $error->getMessage() : 'Cannot verify the complete correction register. Check the saved editions.';
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln(json_encode(['error' => $message], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $error instanceof InvalidArgumentException ? Command::INVALID : Command::FAILURE;
        }
    }

    /**
     * Reject truncated, missing and overflowing identifiers.
     *
     * @param mixed $value
     */
    private function positive(mixed $value): int
    {
        if (!is_string($value) || (int)$value < 1 || (string)(int)$value !== $value) {
            throw new InvalidArgumentException('Provide store and edition IDs as positive integers.');
        }
        return (int)$value;
    }
}
