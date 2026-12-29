<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console\Command;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Console\LocalCsv;
use KramKit\ProfitMarginReports\Model\Sync\Runner;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Compare independent transaction evidence directly with the configured provider, without posting costs. */
class CheckApiCommand extends Command
{
    /**
     * @param LocalCsv $files
     * @param Statement $statement
     * @param Runner $runner
     */
    public function __construct(
        private readonly LocalCsv $files,
        private readonly Statement $statement,
        private readonly Runner $runner
    ) {
        parent::__construct('kramkit:profit:check-api');
    }

    /**
     * Require an explicit account scope and an independent file before making any network request.
     */
    protected function configure(): void
    {
        $this->setDescription('Compare one transaction CSV with the provider API without posting or approving costs.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID')
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, implode(', ', Settings::PROVIDERS))
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'One day with day,currency,amount,external_id');
    }

    /**
     * Return aggregate counts and CSV row numbers only. Never echo provider payloads or account details.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = (string)$input->getOption('store');
        $provider = (string)$input->getOption('provider');
        try {
            if (!preg_match('/\A[1-9][0-9]{0,4}\z/', $store) || (int)$store > 65535
                || !in_array($provider, Settings::PROVIDERS, true)
            ) {
                throw new InvalidArgumentException((string)__('Select a store view ID and a supported provider.'));
            }
            $csv = $this->files->read($input->getOption('file'), Statement::MAX_TRANSACTION_BYTES);
            $statement = $this->statement->transactionDay($csv);
        } catch (InvalidArgumentException $error) {
            $this->writeResult($output, ['error' => $error->getMessage()]);
            return Command::INVALID;
        } catch (Throwable) {
            $this->writeResult($output, ['error' => (string)__('Unable to read the transaction statement.')]);
            return Command::FAILURE;
        }
        try {
            $day = $statement['day'];
            $api = $this->runner->readSource((int)$store, $provider, $day);
            $result = $this->compare($statement['rows'], $api);
            $this->writeResult($output, [
                'store_id' => (int)$store, 'provider' => $provider, 'day' => $day,
                'statement_sha256' => hash('sha256', $csv)
            ] + $result);
            return $result['state'] === 'matched' ? Command::SUCCESS : 3;
        } catch (Throwable) {
            $this->writeResult($output, [
                'error' => (string)__('API check failed. Check the connection, day, access and provider limits.')
            ]);
            return Command::FAILURE;
        }
    }

    /**
     * Check exact keys, currency and source precision in a single pass, before ledger rounding.
     *
     * @param array $expected
     * @param array $api
     */
    private function compare(#[\SensitiveParameter] array $expected, #[\SensitiveParameter] array $api): array
    {
        $apiCount = count($api);
        $missing = $currency = $amount = [];
        $number = 1;
        $matched = 0;
        foreach ($expected as $row) {
            ++$number;
            $id = $row['external_id'];
            $event = $api[$id] ?? null;
            unset($api[$id]);
            if ($event === null || $event['id'] !== $id) {
                $missing[] = $number;
            } elseif ($event['currency'] !== $row['currency']) {
                $currency[] = $number;
            } elseif (bccomp($event['observed'], $row['amount'], 6) !== 0) {
                $amount[] = $number;
            } else {
                ++$matched;
            }
        }
        return [
            'state' => $matched > 0 && $matched === count($expected) && !$api ? 'matched' : 'review',
            'statement_count' => count($expected), 'api_count' => $apiCount, 'matched_count' => $matched,
            'api_only_count' => count($api), 'missing_from_api_rows' => $missing,
            'wrong_currency_rows' => $currency, 'wrong_amount_rows' => $amount
        ];
    }

    /**
     * Write one JSON document without console formatting.
     *
     * @param OutputInterface $output
     * @param array $result
     */
    private function writeResult(OutputInterface $output, array $result): void
    {
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }
}
