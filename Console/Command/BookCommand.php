<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console\Command;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Console\LocalCsv;
use KramKit\ProfitMarginReports\Model\Access\ExportLog;
use KramKit\ProfitMarginReports\Model\Index\Book;
use KramKit\ProfitMarginReports\Model\Index\Builder;
use KramKit\ProfitMarginReports\Model\Index\Coverage;
use KramKit\ProfitMarginReports\Model\Index\PeriodClose;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class BookCommand extends Command
{
    /**
     * @param Builder $builder
     * @param Book $book
     * @param Coverage $coverage
     * @param PeriodClose $close
     * @param LocalCsv $files
     * @param ExportLog $exports
     */
    public function __construct(
        private readonly Builder $builder,
        private readonly Book $book,
        private readonly Coverage $coverage,
        private readonly PeriodClose $close,
        private readonly LocalCsv $files,
        private readonly ExportLog $exports
    ) {
        parent::__construct('kramkit:profit:book');
    }

    /**
     * Require explicit actions for every write.
     */
    protected function configure(): void
    {
        $this->setDescription('Build, inspect, reconcile and approve versioned profit reports.');
        foreach ([
            'action' => 'list, build, refresh, show, export, source, verify, close, compare, exports or prune',
            'store' => 'Store view ID', 'id' => 'Report version ID', 'against' => 'Second report ID for comparison',
            'from' => 'First date (YYYY-MM-DD)', 'to' => 'Last date (YYYY-MM-DD)',
            'group' => 'day or sku', 'after' => 'Row cursor for show', 'sku' => 'Exact SKU in the sku view',
            'provider' => 'Provider identifier for verification', 'file' => 'Local transaction CSV',
            'actor' => 'Reviewer account reference', 'note' => 'Approval reason or control reference',
            'before' => 'Earlier export receipts than this ID',
            'digest' => 'Reviewed source digest'
        ] as $name => $description) {
            $this->addOption($name, null, InputOption::VALUE_REQUIRED, $description);
        }
    }

    /**
     * Stream large outputs. Keep diagnostics separate from exported rows.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = $input->getOption('action') ?? 'list';
        try {
            $store = $this->positive($input->getOption('store'));
            $id = in_array($action, ['list', 'build', 'verify', 'exports'], true)
                ? 0 : $this->positive($input->getOption('id'));
            $group = (string)($input->getOption('group') ?? 'day');
            $sku = (string)$input->getOption('sku');
            $actor = 'cli:' . (string)$input->getOption('actor');
            if ($action === 'export') {
                foreach ($this->book->export($store, $id, $group, $sku) as $bytes) {
                    $output->write($bytes, false, OutputInterface::OUTPUT_RAW);
                }
                return Command::SUCCESS;
            }
            if ($action === 'source') {
                foreach ($this->book->trace($store, $id) as $bytes) {
                    $output->write($bytes, false, OutputInterface::OUTPUT_RAW);
                }
                return Command::SUCCESS;
            }
            $data = match ($action) {
                'list' => $this->book->recent($store),
                'exports' => $this->exports->recent(
                    $store,
                    $input->getOption('before') === null ? null : $this->positive($input->getOption('before'))
                ),
                'prune' => $this->book->prune($store, $id, (string)$input->getOption('digest')),
                'build' => $this->builder->build(
                    $store,
                    (string)$input->getOption('from'),
                    (string)$input->getOption('to')
                ),
                'refresh' => $this->builder->refresh($store, $id),
                'show' => $this->book->read(
                    $store,
                    $id,
                    $group,
                    $input->getOption('after') === null ? 0 : $this->positive($input->getOption('after')),
                    $sku
                ),
                'verify' => $this->coverage->verify(
                    $store,
                    (string)$input->getOption('provider'),
                    $this->files->read($input->getOption('file'), Statement::MAX_TRANSACTION_BYTES),
                    $actor
                ),
                'close' => $this->close->approve(
                    $store,
                    $id,
                    (string)$input->getOption('digest'),
                    $actor,
                    (string)$input->getOption('note')
                ),
                'compare' => $this->book->difference($store, $id, $this->positive($input->getOption('against'))),
                default => throw new InvalidArgumentException('Choose a supported book action.')
            };
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $output->writeln($json, OutputInterface::OUTPUT_RAW);
            return ($data['state'] ?? '') === 'review' ? 3 : Command::SUCCESS;
        } catch (Throwable $error) {
            $message = $error instanceof LocalizedException || $error instanceof InvalidArgumentException
                ? $error->getMessage() : 'Check the sales connection and financial report inputs.';
            $errors = $output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface
                ? $output->getErrorOutput() : $output;
            $errors->writeln(json_encode(['error' => $message], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $error instanceof InvalidArgumentException ? Command::INVALID : Command::FAILURE;
        }
    }

    /**
     * Parse positive IDs without accepting truncation or overflow.
     *
     * @param mixed $value
     */
    private function positive(mixed $value): int
    {
        if (!is_string($value) || (int)$value < 1 || (string)(int)$value !== $value) {
            throw new InvalidArgumentException('Provide the required store, report or cursor as a positive integer.');
        }
        return (int)$value;
    }
}
