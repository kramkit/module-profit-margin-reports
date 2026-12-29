<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console\Command;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Runner;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SyncCommand extends Command
{
    /**
     * One closed day per explicit request, with offline status as a separate mode.
     *
     * @param Runner $runner
     * @param Journal $journal
     */
    public function __construct(private readonly Runner $runner, private readonly Journal $journal)
    {
        parent::__construct('kramkit:profit:sync');
    }

    /**
     * Make network reads and posting opt-in. Credentials never appear in arguments.
     */
    protected function configure(): void
    {
        $this->setDescription('Preview, apply or inspect one provider day. Output is JSON.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID')
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, implode(', ', Settings::PROVIDERS))
            ->addOption('day', null, InputOption::VALUE_REQUIRED, 'Closed provider day (YYYY-MM-DD)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Apply matched costs and save unresolved events')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Read saved results locally. The day is optional.');
    }

    /**
     * Keep operational failures distinct from entries held for review.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = (string)$input->getOption('store');
        $provider = (string)$input->getOption('provider');
        $day = (string)$input->getOption('day');
        $apply = (bool)$input->getOption('apply');
        $status = (bool)$input->getOption('status');
        try {
            if (!preg_match('/^[1-9][0-9]{0,4}$/D', $store) || (int)$store > 65535
                || !in_array($provider, Settings::PROVIDERS, true) || ($status && $apply)
                || (!$status && $day === '')
            ) {
                $output->writeln(
                    json_encode(['error' => 'Check --store, --provider, --day and the selected mode.']),
                    OutputInterface::OUTPUT_RAW
                );
                return Command::INVALID;
            }
            $data = $status ? $this->journal->status((int)$store, $provider, $day)
                : $this->runner->run((int)$store, $provider, $day, $apply);
            $code = ($data['held_count'] ?? 0) ? 3 : Command::SUCCESS;
        } catch (InvalidArgumentException $error) {
            $data = ['error' => $error->getMessage()];
            $code = Command::INVALID;
        } catch (LocalizedException $error) {
            $data = ['error' => $error->getMessage()];
            $code = Command::FAILURE;
        } catch (\Throwable) {
            $data = ['error' => 'Cannot synchronize costs. Check the provider settings and Magento installation.'];
            $code = Command::FAILURE;
        }
        $output->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return $code;
    }
}
