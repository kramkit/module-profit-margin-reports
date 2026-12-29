<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Job;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Index\Book;
use KramKit\ProfitMarginReports\Model\Index\Coverage;
use KramKit\ProfitMarginReports\Model\Index\Storage;
use KramKit\ProfitMarginReports\Model\Period;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;

/** Persist store-scoped requests and expose their progress without approval notes. */
class Queue
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';
    public const CANCELED = 'canceled';

    private const PAGE_SIZE = 50;

    /**
     * @param Storage $storage
     * @param Book $book
     * @param Coverage $coverage
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Book $book,
        private readonly Coverage $coverage
    ) {
    }

    /**
     * Queue a valid inclusive window in the store timezone.
     *
     * @param int $store
     * @param string $from
     * @param string $to
     */
    public function build(int $store, string $from, string $to): array
    {
        new Period($from, $to, $this->storage->timezone($store));
        return $this->enqueue($store, 'build', ['from' => $from, 'to' => $to]);
    }

    /**
     * Queue a new version for the same window as a published report.
     *
     * @param int $store
     * @param int $edition
     */
    public function refresh(int $store, int $edition): array
    {
        $this->book->header($store, $edition);
        return $this->enqueue($store, 'refresh', ['edition_id' => $edition]);
    }

    /**
     * Queue closure of one reviewed version. The worker revalidates the source at approval time.
     *
     * @param int $store
     * @param int $edition
     * @param string $digest
     * @param string $actor
     * @param string $note
     */
    public function close(int $store, int $edition, string $digest, string $actor, string $note): array
    {
        $this->coverage->operator($actor);
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 255 || preg_match('/[[:cntrl:]]/u', $note) !== 0
            || !preg_match('/\A[a-f0-9]{64}\z/', $digest)
        ) {
            throw new InvalidArgumentException((string)__('Provide the reviewed digest and a valid approval note.'));
        }
        $report = $this->book->header($store, $edition);
        if (!hash_equals($report['digest'], $digest)) {
            throw new LocalizedException(__('The digest does not match the reviewed report.'));
        }
        return $this->enqueue($store, 'close', [
            'edition_id' => $edition, 'digest' => $digest, 'actor' => $actor, 'note' => $note
        ]);
    }

    /**
     * Read recent jobs within a store. Use the final job ID as the next page cursor.
     *
     * @param int $store
     * @param int|null $before
     */
    public function recent(int $store, ?int $before = null): array
    {
        $this->storage->timezone($store);
        $db = $this->storage->db();
        $select = $db->select()->from($this->storage->table('job'))->where('store_id = ?', $store)
            ->order('job_id DESC')->limit(self::PAGE_SIZE);
        if ($before !== null) {
            $select->where('job_id < ?', $before);
        }
        return array_map($this->receipt(...), $db->fetchAll($select));
    }

    /**
     * Read a single job within a store.
     *
     * @param int $store
     * @param int $id
     */
    public function status(int $store, int $id): array
    {
        $this->storage->timezone($store);
        return $this->receipt($this->required($store, $id));
    }

    /**
     * Return a failed job to the queue with its original inputs and attempt count.
     *
     * @param int $store
     * @param int $id
     */
    public function retry(int $store, int $id): array
    {
        $this->storage->timezone($store);
        $row = $this->required($store, $id);
        if ($row['status'] !== self::FAILED) {
            throw new LocalizedException(__('Only failed jobs can be retried.'));
        }
        $db = $this->storage->db();
        try {
            $changed = $db->update($this->storage->table('job'), [
                'status' => self::QUEUED,
                'request_key' => $this->key($store, $row['operation'], $row['request']),
                'queued_at' => gmdate('Y-m-d H:i:s'),
                'started_at' => null,
                'finished_at' => null,
                'failure_code' => null
            ], [
                'store_id = ?' => $store, 'job_id = ?' => $id, 'status = ?' => self::FAILED,
                'attempts = ?' => (int)$row['attempts']
            ]);
        } catch (DuplicateException) {
            throw new LocalizedException(__('An equivalent job is already queued or running.'));
        }
        if ($changed !== 1) {
            throw new LocalizedException(__('The job changed. Check its current status.'));
        }
        return $this->receipt($this->required($store, $id));
    }

    /**
     * Cancel a queued job. A worker that already claimed it owns the attempt.
     *
     * @param int $store
     * @param int $id
     */
    public function cancel(int $store, int $id): array
    {
        $this->storage->timezone($store);
        $changed = $this->storage->db()->update($this->storage->table('job'), [
            'status' => self::CANCELED, 'request_key' => null, 'finished_at' => gmdate('Y-m-d H:i:s')
        ], ['store_id = ?' => $store, 'job_id = ?' => $id, 'status = ?' => self::QUEUED]);
        if ($changed !== 1) {
            throw new LocalizedException(__('Choose a queued job in this store view.'));
        }
        return $this->receipt($this->required($store, $id));
    }

    /**
     * Find the oldest active request, optionally limited to one store or one job.
     *
     * @param int|null $store
     * @param int|null $id
     */
    public function next(?int $store, ?int $id): ?array
    {
        if ($id !== null) {
            if ($store === null) {
                throw new InvalidArgumentException((string)__('Provide the store view ID for this job.'));
            }
            return $this->required($store, $id);
        }
        $db = $this->storage->db();
        $select = $db->select()->from($this->storage->table('job'))
            ->where('status IN (?)', [self::QUEUED, self::RUNNING])
            ->order('job_id ASC')->limit(1);
        if ($store !== null) {
            $select->where('store_id = ?', $store);
        }
        return $db->fetchRow($select) ?: null;
    }

    /**
     * Fetch one job with its stored inputs for worker use.
     *
     * @param int $store
     * @param int $id
     */
    private function required(int $store, int $id): array
    {
        $db = $this->storage->db();
        $row = $db->fetchRow($db->select()->from($this->storage->table('job'))
            ->where('store_id = ?', $store)->where('job_id = ?', $id));
        if (!$row) {
            throw new LocalizedException(__('Choose an existing job in this store view.'));
        }
        return $row;
    }

    /**
     * Deduplicate equivalent active jobs. The row stays locked until the receipt is read.
     *
     * @param int $store
     * @param string $operation
     * @param array $parameters
     */
    private function enqueue(int $store, string $operation, array $parameters): array
    {
        $request = json_encode($parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $key = $this->key($store, $operation, $request);
        return $this->storage->atomic(function () use ($store, $operation, $request, $key): array {
            $db = $this->storage->db();
            $table = $this->storage->table('job');
            $db->insertOnDuplicate($table, [
                'store_id' => $store, 'operation' => $operation, 'status' => self::QUEUED,
                'request_key' => $key, 'request' => $request, 'queued_at' => gmdate('Y-m-d H:i:s')
            ], ['request_key']);
            $row = $db->fetchRow($db->select()->from($table)->where('request_key = ?', $key));
            return $this->receipt($row);
        });
    }

    /**
     * Use a fixed-length, case-sensitive identity for deduplication.
     *
     * @param int $store
     * @param string $operation
     * @param string $request
     */
    private function key(int $store, string $operation, string $request): string
    {
        return hash('sha256', $store . ':' . $operation . ':' . $request);
    }

    /**
     * Keep approval inputs and report details out of routine job output.
     *
     * @param array $row
     */
    public function receipt(array $row): array
    {
        $request = json_decode($row['request'], true, 512, JSON_THROW_ON_ERROR);
        return [
            'job_id' => (int)$row['job_id'], 'store_id' => (int)$row['store_id'], 'operation' => $row['operation'],
            'status' => $row['status'], 'attempts' => (int)$row['attempts'],
            'target' => array_intersect_key($request, array_flip(['from', 'to', 'edition_id'])),
            'result_edition_id' => $row['result_id'] === null ? null : (int)$row['result_id'],
            'failure_code' => $row['failure_code'],
            'queued_at' => $row['queued_at'], 'started_at' => $row['started_at'], 'finished_at' => $row['finished_at']
        ];
    }
}
