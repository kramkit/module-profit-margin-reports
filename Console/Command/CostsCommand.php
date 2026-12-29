<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console\Command;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Cost\Input;
use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use KramKit\ProfitMarginReports\Console\LocalCsv;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class CostsCommand extends Command
{
    /**
     * Initialize the cost import command.
     *
     * @param Input $input
     * @param Ledger $ledger
     * @param LocalCsv $files
     */
    public function __construct(
        private readonly Input $input,
        private readonly Ledger $ledger,
        private readonly LocalCsv $files
    ) {
        parent::__construct('kramkit:profit:costs');
    }

    /**
     * Configure cost import options.
     */
    protected function configure(): void
    {
        $this->setDescription('Preview or apply a cost ledger CSV for a store view.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Local CSV file path')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Apply the validated records')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: table or json', 'table');
    }

    /**
     * Validate the file and process the records.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = $input->getOption('store');
        $format = $input->getOption('format');
        if (!is_string($store) || !preg_match('/\A[1-9][0-9]*\z/', $store)
            || filter_var($store, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error($output, $format, (string)__('Provide --store as a positive integer.'));
            return Command::INVALID;
        }
        if (!in_array($format, ['table', 'json'], true)) {
            $this->error($output, 'table', (string)__('Choose table or json for --format.'));
            return Command::INVALID;
        }
        try {
            $csv = $this->files->read($input->getOption('file'), Input::MAX_BYTES);
            $rows = $this->input->parse($csv);
        } catch (InvalidArgumentException $exception) {
            $this->error($output, $format, $exception->getMessage());
            return Command::INVALID;
        } catch (Throwable) {
            $this->error($output, $format, (string)__('Unable to read the cost CSV.'));
            return Command::FAILURE;
        }

        try {
            $result = $this->ledger->process((int)$store, $rows, (bool)$input->getOption('apply'), 'cli');
            if ($format === 'json') {
                $output->writeln(
                    json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                        | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    OutputInterface::OUTPUT_RAW
                );
            } else {
                $this->table($output, $result);
            }
            return $result['valid'] ? Command::SUCCESS : Command::INVALID;
        } catch (InvalidArgumentException) {
            $this->error($output, $format, (string)__('Check the store view and cost records.'));
            return Command::INVALID;
        } catch (Throwable) {
            $this->error($output, $format, (string)__('Unable to process the cost ledger.'));
            return Command::FAILURE;
        }
    }

    /**
     * Write a safe error in the selected format.
     *
     * @param OutputInterface $output
     * @param mixed $format
     * @param string $message
     */
    private function error(OutputInterface $output, mixed $format, string $message): void
    {
        $message = preg_replace('/[\p{Cc}]/u', ' ', $message) ?? '';
        $output->writeln(
            $format === 'json'
                ? json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : $message,
            OutputInterface::OUTPUT_RAW
        );
    }

    /**
     * Render the ledger result as a table.
     *
     * @param OutputInterface $output
     * @param array $result
     */
    private function table(OutputInterface $output, array $result): void
    {
        $output->writeln(
            $result['applied'] ? (string)__('Applied') : (string)__('Preview'),
            OutputInterface::OUTPUT_RAW
        );
        $columns = ['row', 'status', 'document', 'category', 'previous_amount', 'amount', 'currency',
            'source', 'reference',
            'revision', 'action', 'message'];
        if (in_array('unit_cost', array_column($result['rows'], 'category'), true)) {
            array_push($columns, 'line', 'unit_before', 'unit_after', 'note');
        }
        $table = new Table($output);
        $table->setHeaders($columns);
        foreach ($result['rows'] as $row) {
            $table->addRow(array_map(static function (string $column) use ($row): string {
                $value = preg_replace('/[\p{Cc}]/u', ' ', (string)($row[$column] ?? '')) ?? '';
                return OutputFormatter::escape($value);
            }, $columns));
        }
        $table->render();
    }
}
