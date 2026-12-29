<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use KramKit\ProfitMarginReports\Model\Totals;
use Magento\Framework\Exception\LocalizedException;

/** Merge only exact components when a high-cardinality SKU set spills to the sales database. */
class BalanceWriter
{
    /**
     * @param Storage $storage
     */
    public function __construct(private readonly Storage $storage)
    {
    }

    /**
     * Flush a bounded set of balances. Pages are addressed by row ID after publication.
     *
     * @param int $id
     * @param string $kind
     * @param array $buckets Currency followed by an exact day or SKU in each key.
     * @param bool $merge
     */
    public function write(int $id, string $kind, array $buckets, bool $merge): void
    {
        $db = $this->storage->db();
        $table = $this->storage->table('balance');
        foreach (array_chunk($buckets, 300, true) as $chunk) {
            $hashes = [];
            foreach ($chunk as $key => $total) {
                $hashes[$key] = hash('sha256', substr($key, 3));
            }
            if ($merge) {
                $query = $db->select()->from($table, ['bucket', 'currency', 'payload'])
                    ->where('edition_id = ?', $id)->where('kind = ?', $kind)
                    ->where('bucket_hash IN (?)', array_values($hashes));
                foreach ($db->fetchAll($query) as $old) {
                    $key = $old['currency'] . $old['bucket'];
                    if (isset($chunk[$key])) {
                        $chunk[$key]->merge(json_decode($old['payload'], true, 16, JSON_THROW_ON_ERROR)['components']);
                    }
                }
            }
            $rows = [];
            /** @var Totals $total */
            foreach ($chunk as $key => $total) {
                $bucket = substr($key, 3);
                if (mb_strlen($bucket) > 255) {
                    throw new LocalizedException(__('A financial SKU exceeds the report key limit.'));
                }
                $rows[] = [
                    'edition_id' => $id, 'kind' => $kind, 'bucket_hash' => $hashes[$key],
                    'bucket' => $bucket, 'currency' => substr($key, 0, 3),
                    'payload' => json_encode([
                        'components' => $total->components(), 'metrics' => $total->metrics()
                    ], JSON_THROW_ON_ERROR)
                ];
            }
            $db->insertOnDuplicate($table, $rows, ['payload']);
        }
    }

    /**
     * Store bounded, ordered source blocks so approved reports never depend on a later sales join.
     *
     * @param int $edition
     * @param int $sequence
     * @param string $buffer
     */
    public function trace(int $edition, int $sequence, string $buffer): string
    {
        $compressed = zlib_encode($buffer, ZLIB_ENCODING_DEFLATE, 1);
        if ($compressed === false) {
            throw new LocalizedException(__('Unable to preserve the source evidence.'));
        }
        $checksum = hash('sha256', $buffer);
        $this->storage->db()->insert($this->storage->table('trace'), [
            'edition_id' => $edition, 'sequence_id' => $sequence, 'payload' => $compressed,
            'checksum' => $checksum
        ]);
        return $checksum;
    }
}
