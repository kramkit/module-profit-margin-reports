<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Job;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Index\Builder;
use KramKit\ProfitMarginReports\Model\Index\PeriodClose;
use KramKit\ProfitMarginReports\Model\Index\Storage;
use Magento\Framework\Exception\LocalizedException;
use Throwable;

/** Process one report without exposing partially published output. */
class Runner
{
    /**
     * @param Storage $storage
     * @param Queue $queue
     * @param Builder $builder
     * @param PeriodClose $close
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Queue $queue,
        private readonly Builder $builder,
        private readonly PeriodClose $close
    ) {
    }

    /**
     * Hold one non-expiring lock per queue on the sales connection used by the report transaction.
     *
     * @param int|null $store Limit a CLI worker to one store.
     * @param int|null $id Run a specific request in that store.
     */
    public function run(?int $store = null, ?int $id = null): ?array
    {
        $db = $this->storage->db();
        if ($db->getTransactionLevel() !== 0) {
            throw new LocalizedException(__('Run the job outside an existing sales transaction.'));
        }
        $job = $this->queue->next($store, $id);
        if ($job === null) {
            return null;
        }
        $lock = hash('sha256', (string)$db->fetchOne('SELECT DATABASE()') . ':' . $this->storage->table('job'));
        $acquired = (string)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]);
        if ($acquired === '0') {
            return null;
        }
        if ($acquired !== '1') {
            throw new LocalizedException(__('The sales database could not lock the report queue.'));
        }
        try {
            $job = $this->queue->next($store, $id);
            return $job === null ? null : $this->process($job, $lock);
        } finally {
            $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * Recover an abandoned attempt or claim and execute a queued request.
     *
     * @param array $job
     * @param string $lock
     */
    private function process(array $job, string $lock): ?array
    {
        if ($job['status'] === Queue::RUNNING) {
            return $this->finish($job, $lock, Queue::FAILED, null, 'interrupted');
        }
        if ($job['status'] !== Queue::QUEUED) {
            return $this->queue->receipt($job);
        }
        $claim = [
            'status' => Queue::RUNNING,
            'attempts' => (int)$job['attempts'] + 1,
            'started_at' => gmdate('Y-m-d H:i:s')
        ];
        if (!$this->transition($job, $lock, $claim)) {
            return null;
        }
        $job = array_replace($job, $claim);
        try {
            return $this->storage->atomic(function () use ($job, $lock): array {
                if (!(int)$this->storage->db()->fetchOne('SELECT IS_USED_LOCK(?) = CONNECTION_ID()', [$lock])) {
                    throw new LocalizedException(__('The report worker lost its lock.'));
                }
                $result = $this->execute($job);
                return $this->finish($job, $lock, Queue::SUCCEEDED, $result, null);
            });
        } catch (Throwable $error) {
            $code = $error instanceof InvalidArgumentException || $error instanceof LocalizedException
                ? 'report_rejected' : 'execution_error';
            return $this->finish($job, $lock, Queue::FAILED, null, $code);
        }
    }

    /**
     * Dispatch only known operations from the stored request.
     *
     * @param array $job
     */
    private function execute(array $job): int
    {
        $request = json_decode($job['request'], true, 512, JSON_THROW_ON_ERROR);
        $store = (int)$job['store_id'];
        $data = match ($job['operation']) {
            'build' => $this->builder->build($store, $request['from'], $request['to']),
            'refresh' => $this->builder->refresh($store, $request['edition_id']),
            'close' => $this->close->approve(
                $store,
                $request['edition_id'],
                $request['digest'],
                $request['actor'],
                $request['note']
            ),
            default => throw new InvalidArgumentException((string)__('Choose a supported report job operation.'))
        };
        return $data['edition_id'];
    }

    /**
     * Complete an attempt while still owning its database session lock.
     *
     * @param array $job
     * @param string $lock
     * @param string $status
     * @param int|null $edition
     * @param string|null $code
     */
    private function finish(array $job, string $lock, string $status, ?int $edition, ?string $code): array
    {
        $completion = [
            'status' => $status, 'request_key' => null, 'result_id' => $edition, 'failure_code' => $code,
            'finished_at' => gmdate('Y-m-d H:i:s')
        ];
        if (!$this->transition($job, $lock, $completion)) {
            throw new LocalizedException(__('The job changed or the worker lost its lock. Check the job status.'));
        }
        return $this->queue->receipt(array_replace($job, $completion));
    }

    /**
     * Fence transitions by job, store, attempt, and the connection that owns the lock.
     *
     * @param array $job
     * @param string $lock
     * @param array $update
     */
    private function transition(array $job, string $lock, array $update): bool
    {
        $db = $this->storage->db();
        return $db->update($this->storage->table('job'), $update, [
            'job_id = ?' => (int)$job['job_id'],
            'store_id = ?' => (int)$job['store_id'],
            'status = ?' => $job['status'],
            'attempts = ?' => (int)$job['attempts'],
            $db->quoteInto('IS_USED_LOCK(?) = CONNECTION_ID()', $lock)
        ]) === 1;
    }
}
