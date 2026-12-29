<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Cron;

use KramKit\ProfitMarginReports\Model\Job\Queue;
use KramKit\ProfitMarginReports\Model\Job\Runner;
use Psr\Log\LoggerInterface;
use Throwable;

/** Run only previously queued report requests. */
class Reports
{
    /**
     * @param Runner $runner
     * @param LoggerInterface $logger
     */
    public function __construct(private readonly Runner $runner, private readonly LoggerInterface $logger)
    {
    }

    /**
     * Process or recover one job and keep report inputs out of logs.
     */
    public function execute(): void
    {
        try {
            $job = $this->runner->run();
            if (($job['status'] ?? null) === Queue::FAILED) {
                $this->logger->warning('A queued profit report job failed.', [
                    'job_id' => $job['job_id'], 'store_id' => $job['store_id'], 'failure_code' => $job['failure_code']
                ]);
            }
        } catch (Throwable) {
            $this->logger->error('The profit report queue could not be processed. Check the sales connection.');
        }
    }
}
