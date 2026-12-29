<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console\Command;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Job\Queue;
use KramKit\ProfitMarginReports\Model\Job\Runner;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class JobsCommand extends Command
{
    /**
     * @param Queue $queue
     * @param Runner $runner
     */
    public function __construct(private readonly Queue $queue, private readonly Runner $runner)
    {
        parent::__construct('kramkit:profit:jobs');
    }

    /**
     * Define store-scoped operations and explicit close inputs.
     */
    protected function configure(): void
    {
        $this->setDescription('Queue profit report builds, refreshes and approvals. Inspect or run queued jobs.');
        foreach ([
            'action' => 'build, refresh, close, list, status, run, retry or cancel',
            'store' => 'Store view ID',
            'id' => 'Job ID',
            'edition' => 'Published report version ID',
            'from' => 'First date (YYYY-MM-DD)',
            'to' => 'Last date (YYYY-MM-DD)',
            'digest' => 'Exactly the reviewed source digest',
            'actor' => 'Reviewer account reference',
            'note' => 'Approval reason or control reference',
            'before' => 'List jobs older than this job ID'
        ] as $name => $description) {
            $this->addOption($name, null, InputOption::VALUE_REQUIRED, $description);
        }
    }

    /**
     * Write one JSON receipt or one safe error.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $store = $this->positive($input, 'store');
            $result = match ($input->getOption('action') ?? 'list') {
                'build' => $this->queue->build(
                    $store,
                    (string)$input->getOption('from'),
                    (string)$input->getOption('to')
                ),
                'refresh' => $this->queue->refresh($store, $this->positive($input, 'edition')),
                'close' => $this->queue->close(
                    $store,
                    $this->positive($input, 'edition'),
                    (string)$input->getOption('digest'),
                    'cli:' . (string)$input->getOption('actor'),
                    (string)$input->getOption('note')
                ),
                'list' => $this->queue->recent($store, $this->optionalId($input, 'before')),
                'status' => $this->queue->status($store, $this->positive($input, 'id')),
                'run' => $this->runner->run($store, $this->optionalId($input, 'id')),
                'retry' => $this->queue->retry($store, $this->positive($input, 'id')),
                'cancel' => $this->queue->cancel($store, $this->positive($input, 'id')),
                default => throw new InvalidArgumentException('Choose a supported job action.')
            };
            $output->writeln(json_encode($result, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $input->getOption('action') === 'run' && ($result['status'] ?? null) === Queue::FAILED
                ? Command::FAILURE : Command::SUCCESS;
        } catch (Throwable $error) {
            $message = $error instanceof InvalidArgumentException || $error instanceof LocalizedException
                ? $error->getMessage() : 'The report job could not be processed. Check the sales connection.';
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln(json_encode(['error' => $message], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $error instanceof InvalidArgumentException ? Command::INVALID : Command::FAILURE;
        }
    }

    /**
     * Accept a missing ID only where the command defines an optional cursor or target.
     *
     * @param InputInterface $input
     * @param string $option
     */
    private function optionalId(InputInterface $input, string $option): ?int
    {
        return $input->getOption($option) === null ? null : $this->positive($input, $option);
    }

    /**
     * Accept positive IDs without truncation or overflow.
     *
     * @param InputInterface $input
     * @param string $option
     */
    private function positive(InputInterface $input, string $option): int
    {
        $value = $input->getOption($option);
        if (!is_string($value) || (int)$value < 1 || (string)(int)$value !== $value) {
            throw new InvalidArgumentException(sprintf('Provide --%s as a positive integer.', $option));
        }
        return (int)$value;
    }
}
