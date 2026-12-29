<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use HashContext;
use Magento\Framework\Exception\LocalizedException;

/** Reuse only a fully matching calculation and keep the next report independent of its parent. */
class Parts
{
    private const MAX_SUMMARY = 25165824;

    /**
     * @param Storage $storage
     */
    public function __construct(private readonly Storage $storage)
    {
    }

    /**
     * Persist exact components and the contiguous evidence range bound to their input signature.
     *
     * @param int $id
     * @param array $part
     * @param int $first
     * @param int $last
     * @param array $summary
     */
    public function save(int $id, array $part, int $first, int $last, array $summary): void
    {
        $bytes = json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($bytes) > self::MAX_SUMMARY) {
            return;
        }
        $payload = zlib_encode($bytes, ZLIB_ENCODING_DEFLATE, 1);
        if ($payload === false || strlen($payload) > 12582912) {
            return;
        }
        $this->storage->db()->insert($this->storage->table('part'), [
            'edition_id' => $id, 'kind' => $part['kind'], 'first_id' => $part['first_id'],
            'signature' => $part['signature'], 'first_block' => $first, 'last_block' => $last,
            'summary' => $payload, 'checksum' => hash('sha256', $part['signature'] . $bytes)
        ]);
    }

    /**
     * Copy bounded source blocks in order. Any damaged block aborts the whole new edition.
     *
     * @param int $parent
     * @param int $id
     * @param array $part
     * @param HashContext $hash
     * @param int $sequence
     */
    public function reuse(int $parent, int $id, array $part, HashContext $hash, int &$sequence): ?array
    {
        $db = $this->storage->db();
        $record = $db->fetchRow($db->select()->from($this->storage->table('part'))
            ->where('edition_id = ?', $parent)->where('kind = ?', $part['kind'])
            ->where('first_id = ?', $part['first_id']));
        if (!$record || !hash_equals($record['signature'], $part['signature'])) {
            return null;
        }
        $bytes = zlib_decode($record['summary'], self::MAX_SUMMARY);
        if ($bytes === false || !hash_equals($record['checksum'], hash('sha256', $part['signature'] . $bytes))) {
            throw new LocalizedException(__('The saved calculation is damaged. Run a full build.'));
        }
        $summary = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        $table = $this->storage->table('trace');
        $cursor = (int)$record['first_block'];
        $last = (int)$record['last_block'];
        $checks = [];
        $count = 0;
        while ($cursor <= $last) {
            $blocks = $db->fetchAll($db->select()->from($table)
                ->where('edition_id = ?', $parent)->where('sequence_id >= ?', $cursor)
                ->where('sequence_id <= ?', $last)->order('sequence_id')->limit(4));
            if (!$blocks) {
                throw new LocalizedException(__('A source block is missing. Run a full build.'));
            }
            foreach ($blocks as $block) {
                $raw = zlib_decode($block['payload'], 4194304);
                if ((int)$block['sequence_id'] !== $cursor++ || $raw === false
                    || !hash_equals($block['checksum'], hash('sha256', $raw))
                ) {
                    throw new LocalizedException(__('A source block changed. Run a full build.'));
                }
                $checks[] = $block['checksum'];
                $count += substr_count($raw, "\n");
                hash_update($hash, $raw);
                $block['edition_id'] = $id;
                $block['sequence_id'] = ++$sequence;
                $db->insert($table, $block);
            }
        }
        if ($checks !== $summary['checks'] || $count !== $summary['lines']) {
            throw new LocalizedException(__('The saved calculation is incomplete. Run a full build.'));
        }
        return $summary;
    }
}
