<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Access;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Index\Storage;

/** Record successful Admin CSV generation without storing another copy of the report or sensitive filter values. */
class ExportLog
{
    /**
     * @param Storage $storage
     */
    public function __construct(private readonly Storage $storage)
    {
    }

    /**
     * Save a receipt before releasing an Admin response.
     *
     * @param int $store
     * @param int $actor
     * @param int|null $edition
     * @param array $filters
     * @param string $content
     */
    public function record(int $store, int $actor, ?int $edition, array $filters, string $content): void
    {
        if ($actor <= 0 || $store <= 0 || $content === '') {
            throw new InvalidArgumentException((string)__('Check the export identity and report content.'));
        }
        ksort($filters);
        $this->storage->db()->insert($this->storage->table('export'), [
            'store_id' => $store, 'admin_id' => $actor, 'edition_id' => $edition,
            'scope_hash' => hash('sha256', json_encode([$store, $edition, $filters], JSON_THROW_ON_ERROR)),
            'file_hash' => hash('sha256', $content), 'bytes' => strlen($content),
            'generated_at' => gmdate('Y-m-d H:i:s')
        ]);
    }

    /**
     * Read one store in reverse receipt order.
     *
     * @param int $store
     * @param int|null $before
     */
    public function recent(int $store, ?int $before): array
    {
        $this->storage->timezone($store);
        $db = $this->storage->db();
        $query = $db->select()->from($this->storage->table('export'))->where('store_id = ?', $store)
            ->order('export_id DESC')->limit(100);
        if ($before !== null) {
            $query->where('export_id < ?', $before);
        }
        return $db->fetchAll($query);
    }
}
