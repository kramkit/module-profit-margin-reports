<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console\Command;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use KramKit\ProfitMarginReports\Model\Sync\TransactionEvidenceLimitException;
use KramKit\ProfitMarginReports\Console\LocalCsv;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class StatementCommand extends Command
{
    private const REVIEW = 3;

    /**
     * Initialize the read-only comparison command.
     *
     * @param Statement $statement
     * @param LocalCsv $files
     */
    public function __construct(private readonly Statement $statement, private readonly LocalCsv $files)
    {
        parent::__construct('kramkit:profit:statement');
    }

    /**
     * Configure provider, store and input file options.
     */
    protected function configure(): void
    {
        $this->setDescription('Compare a provider statement with the saved API journal. Output is JSON.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID')
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, implode(', ', Settings::PROVIDERS))
            ->addOption(
                'file',
                null,
                InputOption::VALUE_REQUIRED,
                'Local CSV with day,currency,amount or day,currency,amount,external_id'
            );
    }

    /**
     * Compare submitted totals or transactions with the saved provider evidence.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = (string)$input->getOption('store');
        $provider = (string)$input->getOption('provider');
        if (!preg_match('/\A[1-9][0-9]{0,4}\z/', $store) || (int)$store > 65535
            || !in_array($provider, Settings::PROVIDERS, true)) {
            $this->json($output, ['error' => (string)__('Select a store view ID and a supported provider.')]);
            return Command::INVALID;
        }

        try {
            $csv = $this->files->read($input->getOption('file'), Statement::MAX_TRANSACTION_BYTES);
        } catch (InvalidArgumentException $error) {
            $this->json($output, ['error' => $error->getMessage()]);
            return Command::INVALID;
        } catch (Throwable) {
            $this->json($output, ['error' => (string)__('Unable to read the provider statement.')]);
            return Command::FAILURE;
        }

        try {
            $result = $this->statement->reconcile((int)$store, $provider, $csv);
            $this->json($output, $result);
            return $result['state'] === 'balanced' ? Command::SUCCESS : self::REVIEW;
        } catch (InvalidArgumentException $error) {
            $this->json($output, ['error' => $error->getMessage()]);
            return Command::INVALID;
        } catch (TransactionEvidenceLimitException $error) {
            $this->json($output, ['error' => $error->getMessage()]);
            return Command::FAILURE;
        } catch (Throwable) {
            $this->json($output, [
                'error' => (string)__('Unable to compare the statement with the saved API journal.'),
            ]);
            return Command::FAILURE;
        }
    }

    /**
     * Write only the reconciliation result or a safe diagnostic.
     *
     * @param OutputInterface $output
     * @param array $data
     */
    private function json(OutputInterface $output, array $data): void
    {
        $output->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }
}
