<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console\Command;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Csv;
use KramKit\ProfitMarginReports\Model\Report;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class ReportCommand extends Command
{
    /**
     * Initialize the report command.
     *
     * @param Report $report
     * @param Csv $csv
     */
    public function __construct(private readonly Report $report, private readonly Csv $csv)
    {
        parent::__construct('kramkit:profit:report');
    }

    /**
     * Configure report options.
     */
    protected function configure(): void
    {
        $this->setDescription('Report gross profit and contribution for a store and date range.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'First date (YYYY-MM-DD)')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Last date (YYYY-MM-DD)')
            ->addOption(
                'group',
                null,
                InputOption::VALUE_REQUIRED,
                'View sku/order/day/line/issues/loss/previous/year',
                'sku'
            )
            ->addOption(
                'returns',
                null,
                InputOption::VALUE_REQUIRED,
                'Refund cost treatment (reverse, retain or actual)',
                'reverse'
            )
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Filter by SKU', '')
            ->addOption('order', null, InputOption::VALUE_REQUIRED, 'Filter by order number', '')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'Target contribution margin in percent', '')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: table, json or csv', 'table');
    }

    /**
     * Run the report and write the selected format.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = (string)$input->getOption('store');
        $from = (string)$input->getOption('from');
        $to = (string)$input->getOption('to');
        $format = (string)$input->getOption('format');
        if (!preg_match('/\A[1-9][0-9]*\z/', $store)
            || filter_var($store, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || $from === '' || $to === '') {
            $this->error($output, 'Provide --store as a positive integer and both --from and --to.');
            return Command::INVALID;
        }
        if (!in_array($format, ['table', 'json', 'csv'], true)) {
            $this->error($output, 'Choose table, json or csv for --format.');
            return Command::INVALID;
        }

        try {
            $result = $this->report->run(
                (int)$store,
                $from,
                $to,
                (string)$input->getOption('group'),
                (string)$input->getOption('returns'),
                (string)$input->getOption('sku'),
                (string)$input->getOption('order'),
                (string)$input->getOption('target')
            );
            if ($format === 'json') {
                $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            } elseif ($format === 'csv') {
                $output->write($this->csv->render($result), false, OutputInterface::OUTPUT_RAW);
            } else {
                $this->table($result, $output);
            }
            return Command::SUCCESS;
        } catch (InvalidArgumentException $exception) {
            $this->error($output, $exception->getMessage());
            return Command::INVALID;
        } catch (LocalizedException $exception) {
            $this->error($output, $exception->getMessage());
            return Command::FAILURE;
        } catch (Throwable) {
            $this->error($output, 'Unable to generate the profit report.');
            return Command::FAILURE;
        }
    }

    /**
     * Write a safe error message.
     *
     * @param OutputInterface $output
     * @param string $message
     */
    private function error(OutputInterface $output, string $message): void
    {
        $output->writeln($this->plain($message), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Remove control characters from console text.
     *
     * @param string $value
     */
    private function plain(string $value): string
    {
        return preg_replace('/[\p{Cc}]/u', ' ', $value) ?? '';
    }

    /**
     * Render report totals and rows as tables.
     *
     * @param array $result
     * @param OutputInterface $output
     */
    private function table(array $result, OutputInterface $output): void
    {
        if (!empty($result['provider_review'])) {
            $output->writeln('Review provider costs. Only posted costs are included. Margin targets are on hold.');
        }
        if (($result['target'] ?? '') !== '') {
            $output->writeln('Target contribution margin ' . $result['target'] . '%', OutputInterface::OUTPUT_RAW);
        }
        if (!$result['currencies']) {
            $output->writeln('No matching merchandise lines.');
        }
        if (isset($result['baseline'])) {
            $output->writeln(sprintf(
                'Previous %s to %s | Current %s to %s | Margin change in percentage points',
                $result['baseline']['from'],
                $result['baseline']['to'],
                $result['from'],
                $result['to']
            ));
        }
        foreach ($result['currencies'] as $currency => $data) {
            $output->writeln($this->plain('Currency: ' . $currency), OutputInterface::OUTPUT_RAW);
            $table = new Table($output);
            $columns = ['key', 'units', 'net', 'cogs', 'profit', 'margin', 'coverage', 'missing'];
            if (in_array($result['group'], ['line', 'issues', 'loss'], true)) {
                $columns = ['key', 'document', 'order', 'sku', 'units', 'net', 'cogs', 'profit', 'source', 'reason'];
            }
            array_push($columns, 'after_fulfillment', 'contribution', 'contribution_margin', 'missing_costs');
            if (isset($data['totals']['target_status'])) {
                array_push($columns, 'target_status', 'break_even_revenue', 'target_revenue');
                array_push($columns, 'discount_room', 'price_gap');
            }
            if (isset($data['comparison'])) {
                $columns = [
                    'key', 'state', 'activity', 'previous_contribution', 'contribution', 'delta', 'margin_points'
                ];
                $data['totals']['comparison'] = $data['comparison'];
                if (isset($data['totals']['target_status'])) {
                    array_push($columns, 'target_status', 'discount_room', 'price_gap');
                }
            }
            $table->setHeaders($columns);
            $rows = [['key' => 'Total'] + $data['totals'], ...$data['rows']];
            foreach ($rows as $row) {
                $row += $row['comparison'] ?? [];
                $table->addRow(array_map(
                    fn (string $column): string => OutputFormatter::escape($this->plain((string)($row[$column] ?? ''))),
                    $columns
                ));
            }
            $table->render();
            if (!empty($data['comparison']['drivers'])) {
                $effects = new Table($output);
                $effects->setHeaders(['Contribution driver', 'Impact']);
                foreach ($data['comparison']['drivers'] as $field => $impact) {
                    $effects->addRow([$field, $impact]);
                }
                $effects->render();
            }
        }
    }
}
