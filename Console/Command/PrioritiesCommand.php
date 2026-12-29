<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console\Command;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Index\Priorities;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PrioritiesCommand extends Command
{
    /**
     * @param Priorities $priorities
     */
    public function __construct(private readonly Priorities $priorities)
    {
        parent::__construct('kramkit:profit:priorities');
    }

    /**
     * Configure the explicit frozen edition and target for bounded catalog-wide ranking.
     */
    protected function configure(): void
    {
        $this->setDescription('Rank all frozen SKU balances by evidence exposure, contribution loss and target gap.');
        foreach ([
            'store' => 'Store view ID', 'id' => 'Published edition ID',
            'target' => 'Required contribution margin percent from 0 to 99.99',
            'limit' => 'Maximum rows in each ranking and currency, 1 to 1000 (default 20)'
        ] as $name => $description) {
            $this->addOption($name, null, InputOption::VALUE_REQUIRED, $description);
        }
    }

    /**
     * Emit a single complete reconciled result or a separate safe error diagnostic.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $data = $this->priorities->rank(
                $this->positive($input->getOption('store')),
                $this->positive($input->getOption('id')),
                (string)$input->getOption('target'),
                $input->getOption('limit') === null ? 20 : $this->positive($input->getOption('limit'))
            );
            $output->writeln(
                json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW
            );
            return $data['state'] === 'ready' ? Command::SUCCESS : 3;
        } catch (Throwable $error) {
            $message = $error instanceof LocalizedException || $error instanceof InvalidArgumentException
                ? $error->getMessage() : 'Cannot verify the complete SKU priorities. Check the saved edition.';
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln(json_encode(['error' => $message], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $error instanceof InvalidArgumentException ? Command::INVALID : Command::FAILURE;
        }
    }

    /**
     * Reject missing, truncated and overflowing integer options.
     *
     * @param mixed $value
     */
    private function positive(mixed $value): int
    {
        if (!is_string($value) || (int)$value < 1 || (string)(int)$value !== $value) {
            throw new InvalidArgumentException('Provide store, edition and limit options as positive integers.');
        }
        return (int)$value;
    }
}
